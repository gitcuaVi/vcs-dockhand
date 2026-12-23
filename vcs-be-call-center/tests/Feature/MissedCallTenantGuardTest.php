<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\MissedTicketRetryTracker;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\Support\FakesDatabaseLocks;
use Tests\TestCase;

/**
 * Finding N4: lệnh calls:sync-missed-tickets với nhiều tenant dùng chung một tổng đài.
 * - Chỉ có 1 tenant dùng hàng đợi: chạy đúng cách cũ (không truyền tenant).
 * - Từ 2 tenant: tenant của cuộc nhỡ xác định theo hàng đợi / hotline; không xác định được đúng 1 tenant thì không tạo Ticket
 *   và cảnh báo một lần cho mỗi cuộc (không ghi số khách).
 * - Công tắc CTI_MISSED_CALL_MULTI_TENANT=false: quay về chỉ chạy khi có đúng 1 tenant.
 */
final class MissedCallTenantGuardTest extends TestCase
{
    use CreatesMitekTables;
    use FakesDatabaseLocks;
    use RefreshDatabase;

    private const CALL_ID = '9999000020.1';

    private const OTHER_CALL_ID = '9999000022.1';

    private const CUSTOMER_PHONE = '0901234567';

    private string $alertLog;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->alertLog = sys_get_temp_dir().'/missed_alert_'.uniqid().'.log';
        config(['logging.channels.'.MissedTicketRetryTracker::LOG_CHANNEL => ['driver' => 'single', 'path' => $this->alertLog, 'level' => 'info']]);

        $this->createMitekTables();
        $this->registerDatabaseLocks();
        $this->seedTenantAndAgent('cti_admin');
        Schema::create('group_hotline', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            $t->string('status')->nullable();
            $t->text('queues')->nullable();
            $t->text('hotline_number')->nullable();
        });
        DB::table('group_hotline')->insert(['groupId' => 1, 'status' => 'publish', 'queues' => '20000']);
        Schema::create('cti_report_shifts', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedInteger('shift_order');
            $t->string('shift_name');
            $t->string('start_time');
            $t->string('end_time');
        });
        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(0);
            $t->string('call_uniqueid', 64);
            $t->unique(['tenant_id', 'call_uniqueid']); // finding A4: duy nhất theo tenant
            foreach (['ticket_id', 'previous_ticket_id', 'ticket_subject', 'contact_id', 'contact_name', 'customer_phone', 'direction',
                'agent_extension', 'agent_name', 'recording_url', 'missed_reason', 'status', 'reassign_reason', 'reassigned_by', 'freshdesk_note_id'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('duration_seconds')->default(0);
            $t->boolean('is_missed_call')->default(false);
            $t->timestamps();
        });
        config(['database.connections.asteriskcdrdb' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        Schema::connection('asteriskcdrdb')->create('cdr', function (Blueprint $t): void {
            foreach (['uniqueid', 'linkedid', 'src', 'dst', 'channel', 'dstchannel', 'dcontext', 'lastapp', 'disposition'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('calldate')->nullable();
            $t->integer('billsec')->default(0);
        });
        $this->unansweredCdr(self::CALL_ID, '20000');
    }

    protected function tearDown(): void
    {
        @unlink($this->alertLog);
        parent::tearDown();
    }

    /** Cuộc gọi vào một hàng đợi, không ai nghe */
    private function unansweredCdr(string $callId, string $queue): void
    {
        DB::connection('asteriskcdrdb')->table('cdr')->insert([
            'uniqueid' => $callId, 'linkedid' => $callId, 'src' => self::CUSTOMER_PHONE, 'dst' => $queue,
            'dcontext' => 'ext-queues', 'lastapp' => 'Queue', 'disposition' => 'NO ANSWER', 'billsec' => 0, 'calldate' => date('Y-m-d H:i:s'),
        ]);
    }

    private function runCron(): void
    {
        $this->artisan('calls:sync-missed-tickets', ['--minutes' => 30])->assertExitCode(0);
    }

    private function alerts(): string
    {
        return is_file($this->alertLog) ? (string) file_get_contents($this->alertLog) : '';
    }

    /** Chỉ các dòng cảnh báo về tenant (luồng thất bại cũ vẫn có thể ghi dòng cảnh báo thử lại có số khách) */
    private function tenantAlerts(): string
    {
        return implode("\n", array_filter(explode("\n", $this->alerts()), static fn (string $line): bool => str_contains($line, 'TENANT')));
    }

    private function tenantOf(string $callId): ?int
    {
        $value = DB::table('call_ticket_associations')->where('call_uniqueid', $callId)->value('tenant_id');

        return $value === null ? null : (int) $value;
    }

    private function addSecondTenant(string $queues = '30000'): void
    {
        DB::table('group_hotline')->insert(['groupId' => 2, 'status' => 'publish', 'queues' => $queues]);
    }

    #[Test]
    public function single_tenant_cron_still_records_missed_call(): void
    {
        $this->runCron();

        $record = DB::table('call_ticket_associations')->where('call_uniqueid', self::CALL_ID)->first();
        $this->assertNotNull($record, 'Cron một tenant phải ghi nhận cuộc nhỡ như trước');
        $this->assertSame(1, (int) $record->is_missed_call);
        $this->assertSame('', $this->tenantAlerts());
    }

    #[Test]
    public function multi_tenant_cron_assigns_each_call_to_the_tenant_owning_its_queue(): void
    {
        $this->addSecondTenant('30000');
        $this->unansweredCdr(self::OTHER_CALL_ID, '30000');

        $this->runCron();

        $this->assertSame(1, $this->tenantOf(self::CALL_ID));
        $this->assertSame(2, $this->tenantOf(self::OTHER_CALL_ID));
        $this->assertSame('', $this->tenantAlerts());
    }

    #[Test]
    public function multi_tenant_call_on_unknown_queue_is_not_ticketed_and_alerts_once_without_phone(): void
    {
        $this->addSecondTenant('30000');
        $this->unansweredCdr(self::OTHER_CALL_ID, '99999');

        $this->runCron();
        $this->runCron();
        $this->runCron();

        $this->assertNull($this->tenantOf(self::OTHER_CALL_ID), 'Không xác định được tenant thì không tạo liên kết');
        $this->assertSame(1, $this->tenantOf(self::CALL_ID), 'Cuộc nhỡ xác định được tenant vẫn được xử lý bình thường');
        $this->assertSame(1, substr_count($this->tenantAlerts(), 'KHÔNG XÁC ĐỊNH ĐƯỢC TENANT'));
        $this->assertStringContainsString(self::OTHER_CALL_ID, $this->tenantAlerts());
        $this->assertStringNotContainsString(self::CUSTOMER_PHONE, $this->tenantAlerts(), 'Cảnh báo về tenant không được ghi số khách');
    }

    #[Test]
    public function queue_shared_by_two_tenants_is_ambiguous_and_not_ticketed(): void
    {
        $this->addSecondTenant('20000');

        $this->runCron();

        $this->assertNull($this->tenantOf(self::CALL_ID));
        $this->assertStringContainsString('KHÔNG XÁC ĐỊNH ĐƯỢC TENANT', $this->tenantAlerts());
    }

    #[Test]
    public function multi_tenant_retry_uses_tenant_recorded_on_the_association(): void
    {
        $this->addSecondTenant('30000');
        $retryId = '9999000021.1';
        DB::table('call_ticket_associations')->insert([
            'tenant_id' => 2, 'call_uniqueid' => $retryId, 'customer_phone' => self::CUSTOMER_PHONE, 'is_missed_call' => 1,
            'status' => 'unassigned', 'missed_reason' => 'NO ANSWER',
            'created_at' => date('Y-m-d H:i:s', time() - 900), 'updated_at' => date('Y-m-d H:i:s', time() - 900),
        ]);

        $this->runCron();

        $this->assertSame(2, $this->tenantOf($retryId), 'Thử lại giữ nguyên tenant đã ghi trên liên kết');
        $this->assertStringNotContainsString($retryId, $this->tenantAlerts());
    }

    #[Test]
    public function kill_switch_turns_multi_tenant_processing_off_with_alert(): void
    {
        config(['app.missed_call_multi_tenant' => false]);
        $this->addSecondTenant('30000');

        $this->runCron();

        $this->assertSame(0, DB::table('call_ticket_associations')->count());
        $this->assertStringContainsString('CHƯA HỖ TRỢ ĐA TENANT', $this->tenantAlerts());
        $this->assertStringNotContainsString(self::CUSTOMER_PHONE, $this->tenantAlerts());
    }

    #[Test]
    public function kill_switch_does_not_affect_single_tenant(): void
    {
        config(['app.missed_call_multi_tenant' => false]);

        $this->runCron();

        $this->assertSame(1, $this->tenantOf(self::CALL_ID));
        $this->assertSame('', $this->tenantAlerts());
    }

    #[Test]
    public function same_call_id_recorded_for_another_tenant_does_not_hide_the_call_from_the_owning_tenant(): void
    {
        $this->addSecondTenant('30000');
        DB::table('call_ticket_associations')->insert(['tenant_id' => 2, 'call_uniqueid' => self::CALL_ID, 'is_missed_call' => 1, 'status' => 'unassigned']);

        $this->runCron();

        $this->assertSame(1, DB::table('call_ticket_associations')->where('tenant_id', 1)->where('call_uniqueid', self::CALL_ID)->count(), 'Tenant sở hữu hàng đợi vẫn được ghi nhận cuộc nhỡ');
        $this->assertSame(2, DB::table('call_ticket_associations')->where('call_uniqueid', self::CALL_ID)->count());
    }

    #[Test]
    public function call_already_recorded_for_the_owning_tenant_is_not_recorded_again(): void
    {
        $this->addSecondTenant('30000');
        DB::table('call_ticket_associations')->insert(['tenant_id' => 1, 'call_uniqueid' => self::CALL_ID, 'ticket_id' => '777', 'is_missed_call' => 1, 'status' => 'assigned']);

        $this->runCron();

        $this->assertSame(1, DB::table('call_ticket_associations')->where('call_uniqueid', self::CALL_ID)->count());
        $this->assertSame('777', (string) DB::table('call_ticket_associations')->where('call_uniqueid', self::CALL_ID)->value('ticket_id'));
    }

    #[Test]
    public function tenant_without_published_queues_does_not_count_as_second_tenant(): void
    {
        // Nhóm thử nghiệm bỏ quên: có dòng hotline nhưng chưa publish hoặc chưa có hàng đợi, không được tính là tenant thứ hai
        DB::table('group_hotline')->insert([
            ['groupId' => 2, 'status' => 'draft', 'queues' => '30000'],
            ['groupId' => 3, 'status' => 'publish', 'queues' => ''],
        ]);

        $this->runCron();

        $this->assertNotNull(DB::table('call_ticket_associations')->where('call_uniqueid', self::CALL_ID)->first());
        $this->assertSame('', $this->tenantAlerts());
    }
}
