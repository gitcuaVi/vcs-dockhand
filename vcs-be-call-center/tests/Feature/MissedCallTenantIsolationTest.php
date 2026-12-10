<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsMissedCallFixture;
use Tests\TestCase;

/**
 * Finding N4: cách ly tenant trong processMissedCallLogic. Cuộc nhỡ của tenant 2 không được gộp vào Ticket của tenant 1,
 * không bị blacklist của tenant 1 chặn, không bị tính là "đã liên hệ" bởi cuộc gọi của tenant 1, và liên kết ghi đúng tenant.
 *
 * Tenant được xác định bằng yêu cầu có secret và groupId (đường API) hoặc tham số tenant tường minh (lệnh chạy nền).
 */
final class MissedCallTenantIsolationTest extends TestCase
{
    use BuildsMissedCallFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMissedCallFixture();
    }

    /**
     * @return array<string, mixed>
     */
    private function missedForTenantTwoByParameter(string $callId = '9999000050.1'): array
    {
        return $this->controller->processMissedCallLogic($callId, self::PHONE, '30000', 'NO ANSWER', self::CALL_TIME, null, 2);
    }

    #[Test]
    public function tenant_two_missed_call_is_not_merged_into_ticket_of_tenant_one(): void
    {
        $this->previousMissedTicket(1, 'prev.t1', '555');

        $result = $this->missed('9999000040.1', $this->tenantTwoRequest());

        $this->assertSame([], $this->controller->requests('PUT', '#/tickets/555$#'), 'Không được gộp vào Ticket của tenant 1');
        $this->assertSame(9001, (int) $result['ticket_id']);
        $this->assertNotEmpty($this->lastTicketPayload('two.freshdesk.com'), 'Phải tạo Ticket mới trên Freshdesk của tenant 2');
    }

    #[Test]
    public function association_of_tenant_two_call_belongs_to_tenant_two(): void
    {
        $this->missed('9999000041.1', $this->tenantTwoRequest());

        $this->assertSame(2, (int) DB::table('call_ticket_associations')->where('call_uniqueid', '9999000041.1')->value('tenant_id'));
    }

    #[Test]
    public function blacklist_of_tenant_one_does_not_block_tenant_two(): void
    {
        DB::table('customer_blacklist')->insert(['groupId' => 1, 'phone' => self::PHONE, 'calltype' => 'in', 'is_blacklist' => 1]);

        $result = $this->missed('9999000042.1', $this->tenantTwoRequest());

        $this->assertArrayNotHasKey('is_blacklisted', $result);
        $this->assertNotEmpty($this->lastTicketPayload('two.freshdesk.com'));
    }

    #[Test]
    public function contact_by_an_agent_of_another_tenant_does_not_prevent_merge_for_tenant_two(): void
    {
        $this->previousMissedTicket(2, 'prev.t2', '777');
        $this->answeredCdr('9999000043.1', '2026-12-01 12:10:00', 'PJSIP/2000-0001'); // máy 2000 thuộc tenant 1

        $result = $this->missed('9999000044.1', $this->tenantTwoRequest());

        $this->assertTrue($result['throttled'] ?? false, 'Cuộc gọi của tenant 1 không được tính là đã liên hệ khách của tenant 2');
        $this->assertCount(1, $this->controller->requests('PUT', '#/tickets/777$#'));
    }

    // ---------- Lệnh chạy nền: tenant truyền tường minh (không có yêu cầu HTTP) ----------

    #[Test]
    public function explicit_tenant_uses_that_tenants_freshdesk_and_records_its_tenant_id(): void
    {
        $result = $this->missedForTenantTwoByParameter();

        $this->assertSame(9001, (int) $result['ticket_id']);
        $this->assertNotEmpty($this->lastTicketPayload('two.freshdesk.com'));
        $this->assertEmpty($this->lastTicketPayload('one.freshdesk.com'), 'Không được gọi Freshdesk của tenant 1');
        $this->assertSame(2, (int) DB::table('call_ticket_associations')->where('call_uniqueid', '9999000050.1')->value('tenant_id'));
    }

    #[Test]
    public function explicit_tenant_without_freshdesk_config_never_falls_back_to_another_tenants_freshdesk(): void
    {
        DB::table('groups')->where('id', 2)->update(['config' => null]);

        $result = $this->missedForTenantTwoByParameter();

        $this->assertTrue($result['ticket_failed']);
        $this->assertSame([], $this->controller->calls, 'Không có Freshdesk của tenant 2 thì không gọi Freshdesk nào (không rơi sang tenant 1)');
    }

    // ---------- Finding A4: cùng mã cuộc gọi ở hai tenant ----------

    #[Test]
    public function same_call_id_in_another_tenant_neither_blocks_nor_is_overwritten(): void
    {
        $this->previousMissedTicket(1, '9999000060.1', '555');

        $result = $this->missedForTenantTwoByParameter('9999000060.1');

        $this->assertSame(9001, (int) $result['ticket_id']);
        $rows = DB::table('call_ticket_associations')->where('call_uniqueid', '9999000060.1')->orderBy('tenant_id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['555', '9001'], [(string) $rows[0]->ticket_id, (string) $rows[1]->ticket_id]);
        $this->assertSame([1, 2], [(int) $rows[0]->tenant_id, (int) $rows[1]->tenant_id]);
    }

    #[Test]
    public function blacklist_record_for_a_shared_call_id_does_not_overwrite_the_other_tenant(): void
    {
        $this->previousMissedTicket(1, '9999000061.1', '555');
        DB::table('customer_blacklist')->insert(['groupId' => 2, 'phone' => self::PHONE, 'calltype' => 'in', 'is_blacklist' => 1]);

        $result = $this->missedForTenantTwoByParameter('9999000061.1');

        $this->assertTrue($result['is_blacklisted']);
        $this->assertSame('555', (string) DB::table('call_ticket_associations')->where('tenant_id', 1)->where('call_uniqueid', '9999000061.1')->value('ticket_id'));
        $this->assertSame('BLACKLIST_BLOCKED', (string) DB::table('call_ticket_associations')->where('tenant_id', 2)->where('call_uniqueid', '9999000061.1')->value('missed_reason'));
    }

    #[Test]
    public function explicit_tenant_does_not_merge_into_or_rename_tickets_of_other_tenants(): void
    {
        $this->previousMissedTicket(1, 'prev.t1', '555');

        $this->missedForTenantTwoByParameter();

        $this->assertSame([], $this->controller->requests('PUT', '#/tickets/555$#'));
        $this->assertSame('1 cuộc gọi nhỡ từ '.self::PHONE, DB::table('call_ticket_associations')->where('call_uniqueid', 'prev.t1')->value('ticket_subject'));
    }

    #[Test]
    public function explicit_tenant_merges_only_within_its_own_tenant_and_updates_only_its_own_rows(): void
    {
        $this->previousMissedTicket(2, 'prev.t2', '555');
        $this->previousMissedTicket(1, 'prev.t1', '555'); // cùng mã Ticket 555 nhưng ở Freshdesk của tenant 1

        $result = $this->missedForTenantTwoByParameter();

        $this->assertTrue($result['throttled']);
        $this->assertSame('2 cuộc gọi nhỡ từ '.self::PHONE, DB::table('call_ticket_associations')->where('call_uniqueid', 'prev.t2')->value('ticket_subject'));
        $this->assertSame('1 cuộc gọi nhỡ từ '.self::PHONE, DB::table('call_ticket_associations')->where('call_uniqueid', 'prev.t1')->value('ticket_subject'), 'Dòng của tenant 1 không bị đổi tiêu đề');
    }
}
