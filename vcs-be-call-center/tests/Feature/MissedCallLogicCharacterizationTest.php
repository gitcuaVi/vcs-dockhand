<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsMissedCallFixture;
use Tests\TestCase;

/**
 * Đặc tả hành vi hiện tại của processMissedCallLogic với MỘT tenant (nền để sửa finding N4 mà không làm lùi):
 * cuộc đã nghe, blacklist, tạo Ticket, chống trùng, gộp theo ca trực, không gộp khi Ticket đã đóng / khác ca / khách đã được liên hệ,
 * và tạo Ticket lỗi.
 */
final class MissedCallLogicCharacterizationTest extends TestCase
{
    use BuildsMissedCallFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMissedCallFixture();
    }

    private function association(string $callId): ?object
    {
        return DB::table('call_ticket_associations')->where('call_uniqueid', $callId)->first();
    }

    #[Test]
    public function answered_call_creates_no_ticket_and_no_association(): void
    {
        $this->answeredCdr('9999000030.1', '2026-12-01 12:29:00');

        $result = $this->missed('9999000030.1');

        $this->assertTrue($result['is_answered']);
        $this->assertSame(0, DB::table('call_ticket_associations')->count());
        $this->assertSame([], $this->controller->calls);
    }

    #[Test]
    public function blacklisted_number_is_recorded_without_calling_freshdesk(): void
    {
        DB::table('customer_blacklist')->insert(['groupId' => 1, 'phone' => self::PHONE, 'calltype' => 'in', 'is_blacklist' => 1]);

        $result = $this->missed();

        $this->assertTrue($result['is_blacklisted']);
        $this->assertSame('BLACKLIST_BLOCKED', $this->association('9999000030.1')->missed_reason);
        $this->assertSame([], $this->controller->requests('POST', '#/tickets$#'));
    }

    #[Test]
    public function blacklist_row_with_null_flag_also_blocks_the_number(): void
    {
        DB::table('customer_blacklist')->insert(['groupId' => 1, 'phone' => self::PHONE, 'calltype' => 'in', 'is_blacklist' => null]);

        $this->assertTrue($this->missed()['is_blacklisted']);
    }

    #[Test]
    public function new_missed_call_creates_ticket_on_the_tenant_freshdesk_without_group(): void
    {
        $result = $this->missed();

        $this->assertSame(9001, (int) $result['ticket_id']);
        $this->assertFalse($result['ticket_failed']);
        $payload = $this->lastTicketPayload('one.freshdesk.com');
        $this->assertSame('1 cuộc gọi nhỡ từ '.self::PHONE, $payload['subject']);
        $this->assertSame(4242, $payload['requester_id']);
        $this->assertStringContainsString('Hàng đợi: 20000 - NO ANSWER', $payload['description']);
        $this->assertArrayNotHasKey('group_id', $payload);

        $record = $this->association('9999000030.1');
        $this->assertSame('9001', $record->ticket_id);
        $this->assertSame('assigned', $record->status);
        $this->assertSame(1, (int) $record->is_missed_call);
        $this->assertSame(1, (int) $record->tenant_id);
    }

    #[Test]
    public function same_call_is_not_ticketed_twice(): void
    {
        $this->missed();
        $second = $this->missed();

        $this->assertStringContainsString('đã được tạo Ticket trước đó', $second['message']);
        $this->assertCount(1, $this->controller->requests('POST', '#/tickets$#'));
        $this->assertSame(1, DB::table('call_ticket_associations')->count());
    }

    #[Test]
    public function missed_call_in_same_shift_is_merged_into_open_ticket(): void
    {
        $this->previousMissedTicket(1, 'prev.1', '555');

        $result = $this->missed();

        $this->assertTrue($result['throttled']);
        $this->assertSame('555', (string) $result['ticket_id']);
        $this->assertSame('2 cuộc gọi nhỡ từ '.self::PHONE, $result['ticket_subject']);
        $this->assertSame([], $this->controller->requests('POST', '#/tickets$#'), 'Gộp thì không tạo Ticket mới');
        $put = $this->controller->requests('PUT', '#/tickets/555$#');
        $this->assertCount(1, $put);
        $this->assertSame('2 cuộc gọi nhỡ từ '.self::PHONE, json_decode((string) $put[0]['data'], true)['subject']);
        $this->assertSame('555', $this->association('9999000030.1')->ticket_id);
    }

    #[Test]
    public function closed_ticket_is_not_merged_and_a_new_one_is_created(): void
    {
        $this->previousMissedTicket(1, 'prev.1', '555');
        $this->controller->ticketStatus = 5;

        $result = $this->missed();

        $this->assertSame(9001, (int) $result['ticket_id']);
        $this->assertCount(1, $this->controller->requests('POST', '#/tickets$#'));
        $this->assertSame([], $this->controller->requests('PUT', '#/tickets/555$#'));
    }

    #[Test]
    public function ticket_of_previous_day_is_not_merged(): void
    {
        $this->previousMissedTicket(1, 'prev.1', '555', '2026-11-30 23:00:00');

        $result = $this->missed();

        $this->assertSame(9001, (int) $result['ticket_id']);
        $this->assertSame([], $this->controller->requests('PUT', '#/tickets/555$#'));
    }

    #[Test]
    public function customer_already_contacted_after_first_missed_call_gets_a_new_ticket(): void
    {
        $this->previousMissedTicket(1, 'prev.1', '555');
        $this->answeredCdr('9999000031.1', '2026-12-01 12:10:00');

        $result = $this->missed();

        $this->assertSame(9001, (int) $result['ticket_id']);
        $this->assertSame([], $this->controller->requests('PUT', '#/tickets/555$#'));
    }

    #[Test]
    public function freshdesk_rejection_keeps_the_call_unassigned_for_retry(): void
    {
        $this->controller->failTicketCreate = true;

        $result = $this->missed();

        $this->assertTrue($result['ticket_failed']);
        $record = $this->association('9999000030.1');
        $this->assertNull($record->ticket_id);
        $this->assertSame('unassigned', $record->status);
        $this->assertSame(1, (int) $record->is_missed_call);
    }
}
