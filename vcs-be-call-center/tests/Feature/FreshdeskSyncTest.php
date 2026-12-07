<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Freshdesk\FreshdeskApi;
use App\Services\Freshdesk\FreshdeskMirror;
use App\Services\Freshdesk\FreshdeskSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Đồng bộ bản sao Freshdesk (ADR-0020): Ticket thay đổi, xóa / spam, Contact, nạp dần theo khách, nạp sẵn,
 * và ngân sách lệnh của tác vụ nền.
 */
final class FreshdeskSyncTest extends TestCase
{
    use RefreshDatabase;

    private const DOMAIN = 'acme.freshdesk.com';

    private FreshdeskSync $sync;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->sync = new FreshdeskSync(1, new FreshdeskApi(self::DOMAIN, 'k'));
    }

    #[Test]
    public function first_run_only_sets_cursor_without_calling_freshdesk(): void
    {
        Http::fake();

        $this->assertSame(0, $this->sync->syncTicketChanges());

        Http::assertNothingSent();
        $this->assertNotNull(FreshdeskMirror::state(1, 'tickets')->cursor_updated_at);
    }

    #[Test]
    public function ticket_changes_add_open_remove_closed_and_advance_cursor(): void
    {
        $this->setCursor('tickets', '2026-11-30 06:00:00');
        FreshdeskMirror::applyTicket(1, CustomerTicketsTest::ticket(501, 77, 2));
        Http::fake([self::DOMAIN.'/api/v2/tickets*' => Http::response([
            array_merge(CustomerTicketsTest::ticket(501, 77, 4), ['updated_at' => '2026-11-30T06:30:00Z']),
            array_merge(CustomerTicketsTest::ticket(502, 78, 2), ['updated_at' => '2026-11-30T06:45:00Z']),
        ])]);

        $this->assertSame(2, $this->sync->syncTicketChanges());

        $this->assertDatabaseMissing('cti_fd_open_tickets', ['ticket_id' => 501]);
        $this->assertDatabaseHas('cti_fd_open_tickets', ['ticket_id' => 502, 'requester_id' => 78, 'status' => 2]);
        $this->assertSame('2026-11-30 06:45:00', FreshdeskMirror::state(1, 'tickets')->cursor_updated_at);
        // Hỏi lùi mốc 2 phút, sắp theo updated_at tăng dần
        Http::assertSent(fn (HttpRequest $r): bool => str_contains(urldecode($r->url()), 'updated_since=2026-11-30T05:58:00Z')
            && str_contains($r->url(), 'order_by=updated_at') && str_contains($r->url(), 'order_type=asc'));
    }

    #[Test]
    public function deleted_and_spam_tickets_are_removed(): void
    {
        $this->setCursor('tickets_deleted', '2026-11-30 06:00:00');
        FreshdeskMirror::applyTicket(1, CustomerTicketsTest::ticket(601, 77, 2));
        Http::fake([self::DOMAIN.'/api/v2/tickets*' => Http::response([CustomerTicketsTest::ticket(601, 77, 2)])]);

        $this->sync->syncTicketChanges('deleted');

        $this->assertDatabaseMissing('cti_fd_open_tickets', ['ticket_id' => 601]);
        Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->url(), 'filter=deleted'));
    }

    #[Test]
    public function contact_changes_store_every_phone_number_normalized(): void
    {
        $this->setCursor('contacts', '2026-11-30 06:00:00');
        FreshdeskMirror::applyContact(1, ['id' => 77, 'name' => 'Cũ', 'phone' => '0900000000']);
        Http::fake([self::DOMAIN.'/api/v2/contacts*' => Http::response([
            ['id' => 77, 'name' => 'Nguyễn Văn A', 'phone' => '+84 365 186 563', 'mobile' => '0911000111', 'other_phone_numbers' => ['0084 912 345 678'], 'updated_at' => '2026-11-30T07:00:00Z'],
        ])]);

        $this->sync->syncContactChanges();

        $keys = DB::table('cti_fd_contact_phones')->where('contact_id', 77)->orderBy('phone_key')->pluck('phone_key')->all();
        $this->assertSame(['0365186563', '0911000111', '0912345678'], $keys);
        $this->assertSame('Nguyễn Văn A', FreshdeskMirror::contactsForPhone(1, '0365186563')[0]->contact_name);
        Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->url(), '_updated_since='));
    }

    #[Test]
    public function background_sync_stops_when_freshdesk_quota_is_low(): void
    {
        $this->setCursor('tickets', '2026-11-30 06:00:00');
        // Freshdesk vừa báo còn 10 lệnh trong phút (< 20 chừa cho Agent)
        Cache::put('fd:ratelimit-remaining:'.self::DOMAIN, 10, 60);
        Http::fake();

        $this->assertSame(0, $this->sync->syncTicketChanges());

        Http::assertNothingSent();
        $state = FreshdeskMirror::state(1, 'tickets');
        $this->assertSame('running', $state->status);
        $this->assertSame('2026-11-30 06:00:00', $state->cursor_updated_at);
    }

    #[Test]
    public function background_calls_are_capped_per_minute(): void
    {
        DB::table('cti_fd_sync_state')->insert(['tenant_id' => 1, 'scope' => 'requester:77', 'status' => 'running', 'next_page' => 2]);
        $full = array_map(static fn (int $i): array => CustomerTicketsTest::ticket(2000 + $i, 77, 2), range(1, 100));
        Http::fake([self::DOMAIN.'/api/v2/tickets*' => Http::response($full)]);

        $this->sync->continueBackfills();

        // Khách có rất nhiều trang: dừng ở trần 15 lệnh/phút, lưu trang tiếp theo để phút sau đọc tiếp
        Http::assertSentCount(FreshdeskApi::BACKGROUND_CALLS_PER_MINUTE);
        $this->assertSame(2 + FreshdeskApi::BACKGROUND_CALLS_PER_MINUTE, (int) FreshdeskMirror::state(1, 'requester:77')->next_page);
    }

    #[Test]
    public function backfill_finishes_on_short_page(): void
    {
        DB::table('cti_fd_sync_state')->insert(['tenant_id' => 1, 'scope' => 'requester:77', 'status' => 'running', 'next_page' => 2]);
        Http::fake(function (HttpRequest $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $page = (int) $q['page'];
            $size = $page < 4 ? 100 : 7;

            return Http::response(array_map(static fn (int $i): array => CustomerTicketsTest::ticket($page * 1000 + $i, 77, 2), range(1, $size)));
        });

        $this->sync->continueBackfills();

        $this->assertSame('done', FreshdeskMirror::state(1, 'requester:77')->status);
        $this->assertSame(207, DB::table('cti_fd_open_tickets')->where('requester_id', 77)->count());
        $this->assertTrue($this->sync->isRequesterComplete(77));
    }

    #[Test]
    public function preload_splits_date_ranges_over_300_results_and_marks_done(): void
    {
        Http::fake(function (HttpRequest $r) {
            if (str_contains($r->url(), 'ticket_fields')) {
                return Http::response([['name' => 'status', 'choices' => ['2' => ['Open'], '3' => ['Pending'], '4' => ['Resolved'], '5' => ['Closed'], '6' => ['Chờ khách']]]]);
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            preg_match("/created_at:>'([\d-]+)' AND created_at:<'([\d-]+)'/", (string) $q['query'], $m);
            $days = (strtotime($m[2]) - strtotime($m[1])) / 86400;
            // Khoảng dài hơn 7 ngày: 500 kết quả (phải chia nhỏ); ngắn hơn: 2 Ticket mỗi khoảng
            if ($days > 7) {
                return Http::response(['results' => [], 'total' => 500]);
            }
            $id = crc32($m[1]);

            return Http::response(['results' => [CustomerTicketsTest::ticket($id, 77, 2), CustomerTicketsTest::ticket($id + 1, 78, 6)], 'total' => 2]);
        });

        $result = $this->sync->preloadOpenTickets('2026-11-01', static fn () => null, static fn () => null);

        $this->assertSame([], $result['overflow_days']);
        $this->assertGreaterThan(1, $result['ranges']);
        $this->assertSame('done', FreshdeskMirror::state(1, 'preload')->status);
        $this->assertTrue($this->sync->isRequesterComplete(999));
        // Trạng thái tự tạo (6) cũng là đang mở; truy vấn không gồm Resolved / Closed
        Http::assertSent(fn (HttpRequest $r): bool => str_contains(urldecode($r->url()), 'status:6') && ! str_contains(urldecode($r->url()), 'status:4'));
    }

    #[Test]
    public function apply_ticket_keeps_only_open_tickets(): void
    {
        FreshdeskMirror::applyTicket(1, CustomerTicketsTest::ticket(701, 77, 2));
        FreshdeskMirror::applyTicket(1, array_merge(CustomerTicketsTest::ticket(702, 77, 2), ['spam' => true]));
        FreshdeskMirror::applyTicket(1, CustomerTicketsTest::ticket(703, 77, 5));

        $this->assertSame([701], DB::table('cti_fd_open_tickets')->pluck('ticket_id')->map(fn ($v) => (int) $v)->all());
    }

    private function setCursor(string $scope, string $cursor): void
    {
        DB::table('cti_fd_sync_state')->insert(['tenant_id' => 1, 'scope' => $scope, 'status' => 'idle', 'cursor_updated_at' => $cursor]);
    }
}
