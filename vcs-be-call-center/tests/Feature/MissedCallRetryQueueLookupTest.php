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
 * Finding N14 (review DH01 vòng 2): cron thử lại cuộc nhỡ lấy hàng đợi của cả danh sách bằng một truy vấn CDR
 * thay vì mỗi cuộc một truy vấn (N+1).
 */
final class MissedCallRetryQueueLookupTest extends TestCase
{
    use CreatesMitekTables;
    use FakesDatabaseLocks;
    use RefreshDatabase;

    private string $alertLog;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->alertLog = sys_get_temp_dir().'/retry_queue_'.uniqid().'.log';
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
        DB::table('group_hotline')->insert(['groupId' => 1, 'status' => 'publish', 'queues' => '20000,20001']);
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
            $t->unique(['tenant_id', 'call_uniqueid']);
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
    }

    protected function tearDown(): void
    {
        @unlink($this->alertLog);
        parent::tearDown();
    }

    /** Cuộc nhỡ đã ghi nhận nhưng tạo Ticket lỗi, đến lượt thử lại (lần thử trước cách đây 1 giờ) */
    private function failedCall(string $callId, ?string $queueRow, string $queueApp = 'Queue'): void
    {
        $now = date('Y-m-d H:i:s');
        DB::table('call_ticket_associations')->insert([
            'tenant_id' => 1, 'call_uniqueid' => $callId, 'customer_phone' => '0901234567', 'status' => 'unassigned',
            'is_missed_call' => 1, 'missed_reason' => 'NO ANSWER', 'created_at' => $now, 'updated_at' => date('Y-m-d H:i:s', time() - 3600),
        ]);
        if ($queueRow !== null) {
            DB::connection('asteriskcdrdb')->table('cdr')->insert([
                'uniqueid' => $callId, 'linkedid' => $callId, 'src' => '0901234567', 'dst' => $queueRow, 'dcontext' => 'ext-queues',
                'lastapp' => $queueApp, 'disposition' => 'NO ANSWER', 'billsec' => 0, 'calldate' => $now,
            ]);
        }
    }

    /** @return array<int, string> */
    private function cronQueueLookups(): array
    {
        $lookups = [];
        DB::connection('asteriskcdrdb')->listen(function ($query) use (&$lookups): void {
            // Truy vấn lấy hàng đợi: lọc chặng Queue theo mã cuộc gọi, không có điều kiện thời gian / kết quả như các truy vấn khác
            if (str_contains($query->sql, '"lastapp" = ?') && str_contains($query->sql, '"linkedid"')
                && ! str_contains($query->sql, '"disposition"') && ! str_contains($query->sql, '"calldate" >=')) {
                $lookups[] = $query->sql;
            }
        });
        $this->artisan('calls:sync-missed-tickets', ['--minutes' => 30])->assertExitCode(0);

        return $lookups;
    }

    private function alerts(): string
    {
        return is_file($this->alertLog) ? (string) file_get_contents($this->alertLog) : '';
    }

    #[Test]
    public function the_queue_of_every_retried_call_comes_from_a_single_query(): void
    {
        $this->failedCall('9999000040.1', '20000');
        $this->failedCall('9999000041.1', '20001');
        $this->failedCall('9999000042.1', '20000');

        $lookups = $this->cronQueueLookups();

        $this->assertCount(1, $lookups, 'Một truy vấn cho cả 3 cuộc, không phải mỗi cuộc một truy vấn');
        $this->assertStringContainsString('"linkedid" in', $lookups[0]);
    }

    #[Test]
    public function each_call_keeps_its_own_queue(): void
    {
        $this->failedCall('9999000040.1', '20000');
        $this->failedCall('9999000041.1', '20001');

        $this->cronQueueLookups();

        $log = $this->alerts();
        $this->assertMatchesRegularExpression('/9999000040\.1.*"hang_doi":"20000"/s', $log);
        $this->assertMatchesRegularExpression('/9999000041\.1.*"hang_doi":"20001"/s', $log);
    }

    #[Test]
    public function a_call_without_a_queue_leg_falls_back_to_the_default_queue(): void
    {
        $this->failedCall('9999000043.1', null);
        $this->failedCall('9999000044.1', '20000', 'Dial');

        $this->cronQueueLookups();

        $log = $this->alerts();
        $this->assertMatchesRegularExpression('/9999000043\.1.*"hang_doi":"CSKH"/s', $log);
        $this->assertMatchesRegularExpression('/9999000044\.1.*"hang_doi":"CSKH"/s', $log);
    }

    #[Test]
    public function an_empty_queue_number_falls_back_to_the_default_queue(): void
    {
        $this->failedCall('9999000045.1', '  ');

        $this->cronQueueLookups();

        $this->assertMatchesRegularExpression('/9999000045\.1.*"hang_doi":"CSKH"/s', $this->alerts());
    }

    #[Test]
    public function no_lookup_is_made_when_nothing_needs_a_retry(): void
    {
        $this->assertSame([], $this->cronQueueLookups());
    }
}
