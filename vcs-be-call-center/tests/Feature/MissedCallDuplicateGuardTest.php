<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsMissedCallFixture;
use Tests\TestCase;

/**
 * Finding N5 (review DH01 vòng 2): một cuộc nhỡ không được tạo hai Ticket khi hai lượt xử lý chồng nhau
 * hoặc khi lần trước đã tạo Ticket nhưng không nhận được phản hồi (timeout).
 */
final class MissedCallDuplicateGuardTest extends TestCase
{
    use BuildsMissedCallFixture;
    use RefreshDatabase;

    private const CALL = '9999000030.1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMissedCallFixture();
    }

    private function ticketPosts(): int
    {
        return count($this->controller->requests('POST', '#/api/v2/tickets$#'));
    }

    /** @return array<string, mixed> */
    private function listedTicket(int $id, string $callId): array
    {
        return ['id' => $id, 'description_text' => "Cuộc gọi nhỡ từ số 0901234567\nMã cuộc gọi: {$callId}", 'description' => '<p>x</p>'];
    }

    // ---------- khóa theo cuộc gọi ----------

    #[Test]
    public function an_overlapping_run_for_the_same_call_does_not_create_a_second_ticket(): void
    {
        $inner = null;
        $this->controller->beforeTicketCreate = function () use (&$inner): void {
            $this->controller->beforeTicketCreate = null;
            $inner = $this->missed(self::CALL);
        };

        $outer = $this->missed(self::CALL);

        $this->assertTrue($inner['is_locked'] ?? false, 'Lượt chen vào phải bị chặn');
        $this->assertSame(1, $this->ticketPosts());
        $this->assertNotEmpty($outer['ticket_id']);
        $this->assertSame(1, DB::table('call_ticket_associations')->where('call_uniqueid', self::CALL)->count());
    }

    #[Test]
    public function the_lock_is_released_after_a_run(): void
    {
        $first = $this->missed(self::CALL);
        $second = $this->missed(self::CALL);

        $this->assertArrayNotHasKey('is_locked', $second);
        $this->assertSame('Cuộc gọi nhỡ này đã được tạo Ticket trước đó.', $second['message']);
        $this->assertSame(1, $this->ticketPosts());
        $this->assertNotEmpty($first['ticket_id']);
    }

    #[Test]
    public function the_lock_is_released_even_when_processing_throws(): void
    {
        $this->controller->beforeTicketCreate = function (): void {
            throw new \RuntimeException('loi bat ngo');
        };
        try {
            $this->missed(self::CALL);
            $this->fail('Phải ném lỗi');
        } catch (\RuntimeException) {
            // đúng
        }
        $this->controller->beforeTicketCreate = null;

        $retry = $this->missed(self::CALL);

        $this->assertArrayNotHasKey('is_locked', $retry);
        $this->assertNotEmpty($retry['ticket_id']);
    }

    #[Test]
    public function different_calls_do_not_block_each_other(): void
    {
        $inner = null;
        $this->controller->beforeTicketCreate = function () use (&$inner): void {
            $this->controller->beforeTicketCreate = null;
            $inner = $this->missed('9999000031.1', null, '0907654321');
        };

        $this->missed(self::CALL);

        $this->assertArrayNotHasKey('is_locked', $inner);
        $this->assertSame(2, $this->ticketPosts());
    }

    #[Test]
    public function the_same_call_id_of_another_tenant_is_not_blocked(): void
    {
        $inner = null;
        $this->controller->beforeTicketCreate = function () use (&$inner): void {
            $this->controller->beforeTicketCreate = null;
            $inner = $this->missed(self::CALL, $this->tenantTwoRequest());
        };

        $this->missed(self::CALL);

        $this->assertArrayNotHasKey('is_locked', $inner);
    }

    #[Test]
    public function with_the_guard_off_overlapping_runs_behave_as_before(): void
    {
        config(['app.missed_call_guard' => false]);
        $this->controller->beforeTicketCreate = function (): void {
            $this->controller->beforeTicketCreate = null;
            $this->missed(self::CALL);
        };

        $this->missed(self::CALL);

        $this->assertSame(2, $this->ticketPosts(), 'Công tắc quay lui: không khóa (cách cũ)');
    }

    // ---------- tìm Ticket đã tạo ở lần trước ----------

    #[Test]
    public function the_ticket_description_carries_the_call_id(): void
    {
        $this->missed(self::CALL);

        $this->assertStringContainsString('Mã cuộc gọi: '.self::CALL, $this->lastTicketPayload('one.freshdesk.com')['description']);
    }

    #[Test]
    public function a_retry_adopts_the_ticket_created_by_the_earlier_timed_out_attempt(): void
    {
        $this->controller->failTicketCreate = true;
        $this->missed(self::CALL);
        $this->assertSame(1, $this->ticketPosts());
        $this->controller->failTicketCreate = false;
        $this->controller->listedTickets = [$this->listedTicket(7777, self::CALL)];

        $retry = $this->missed(self::CALL);

        $this->assertSame(1, $this->ticketPosts(), 'Không tạo thêm Ticket');
        $this->assertSame('7777', (string) $retry['ticket_id']);
        $this->assertFalse($retry['ticket_failed']);
        $row = DB::table('call_ticket_associations')->where('call_uniqueid', self::CALL)->first();
        $this->assertSame(['7777', 'assigned'], [$row->ticket_id, $row->status]);
    }

    #[Test]
    public function a_retry_creates_a_ticket_when_none_was_made_before(): void
    {
        $this->controller->failTicketCreate = true;
        $this->missed(self::CALL);
        $this->controller->failTicketCreate = false;
        $this->controller->listedTickets = [];

        $retry = $this->missed(self::CALL);

        $this->assertSame(2, $this->ticketPosts());
        $this->assertNotEmpty($retry['ticket_id']);
    }

    #[Test]
    public function a_ticket_of_a_similar_call_id_is_not_mistaken_for_this_call(): void
    {
        $this->controller->failTicketCreate = true;
        $this->missed(self::CALL);
        $this->controller->failTicketCreate = false;
        $this->controller->listedTickets = [$this->listedTicket(7778, self::CALL.'2'), $this->listedTicket(7779, '1'.self::CALL)];

        $retry = $this->missed(self::CALL);

        $this->assertSame(2, $this->ticketPosts(), 'Mã 9999000030.12 / 19999000030.1 không phải mã này');
        $this->assertNotSame('7778', (string) $retry['ticket_id']);
    }

    #[Test]
    public function the_first_attempt_never_searches_freshdesk_for_an_earlier_ticket(): void
    {
        $this->controller->listedTickets = [$this->listedTicket(7777, self::CALL)];

        $this->missed(self::CALL);

        $this->assertSame([], $this->controller->requests('GET', '#/api/v2/tickets\?#'));
        $this->assertSame(1, $this->ticketPosts());
    }

    #[Test]
    public function with_the_guard_off_a_retry_does_not_search_for_an_earlier_ticket(): void
    {
        config(['app.missed_call_guard' => false]);
        $this->controller->failTicketCreate = true;
        $this->missed(self::CALL);
        $this->controller->failTicketCreate = false;
        $this->controller->listedTickets = [$this->listedTicket(7777, self::CALL)];

        $this->missed(self::CALL);

        $this->assertSame(2, $this->ticketPosts());
    }

    // ---------- lịch chạy ----------

    #[Test]
    public function the_missed_call_cron_does_not_overlap_itself(): void
    {
        $events = array_values(array_filter(
            app(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'calls:sync-missed-tickets')
        ));

        $this->assertCount(1, $events);
        $this->assertTrue($events[0]->withoutOverlapping);
    }
}
