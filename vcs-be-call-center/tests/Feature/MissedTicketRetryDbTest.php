<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Freshdesk\FreshdeskApi;
use App\Services\MissedTicketRetryTracker;
use App\Services\RetrySchedule;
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
 * Ticket cuộc nhỡ tạo lỗi: trạng thái thử lại lưu trong bảng call_ticket_associations (không mất khi tạo lại container),
 * lịch giãn cách theo RetrySchedule, Freshdesk giới hạn (429) thì hoãn và không tính lần thử.
 */
final class MissedTicketRetryDbTest extends TestCase
{
    use CreatesMitekTables;
    use FakesDatabaseLocks;
    use RefreshDatabase;

    private const CALL_ID = '9999000050.1';

    private const NOW = 1796030000;

    private string $alertLog;

    /** @var array<string, mixed> */
    private array $call = [
        'call_uniqueid' => self::CALL_ID,
        'customer_phone' => '0901234567',
        'call_time' => '2026-11-30 14:34:59',
        'queue' => '20000',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
        $this->alertLog = sys_get_temp_dir().'/missed_retry_db_'.uniqid().'.log';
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
            $t->unique(['tenant_id', 'call_uniqueid']);
            foreach (['ticket_id', 'previous_ticket_id', 'ticket_subject', 'contact_id', 'contact_name', 'customer_phone', 'direction',
                'agent_extension', 'agent_name', 'recording_url', 'missed_reason', 'status', 'reassign_reason', 'reassigned_by', 'freshdesk_note_id'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('duration_seconds')->default(0);
            $t->boolean('is_missed_call')->default(false);
            $t->string('missed_ticket_status', 16)->nullable();
            $t->unsignedSmallInteger('missed_ticket_attempts')->default(0);
            $t->dateTime('missed_ticket_next_at')->nullable();
            $t->string('missed_ticket_error', 255)->nullable();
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

    /** Cuộc nhỡ đã ghi nhận nhưng chưa có Ticket (lần tạo đầu lỗi) */
    private function failedRow(array $override = []): int
    {
        return (int) DB::table('call_ticket_associations')->insertGetId($override + [
            'tenant_id' => 1, 'call_uniqueid' => self::CALL_ID, 'customer_phone' => '0901234567', 'status' => 'unassigned',
            'is_missed_call' => 1, 'missed_reason' => 'NO ANSWER',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function row(int $id): object
    {
        return DB::table('call_ticket_associations')->where('id', $id)->first();
    }

    private function alerts(): string
    {
        return is_file($this->alertLog) ? (string) file_get_contents($this->alertLog) : '';
    }

    #[Test]
    public function first_failure_is_stored_in_the_database_and_not_in_the_cache(): void
    {
        $id = $this->failedRow();

        (new MissedTicketRetryTracker)->recordFailure($this->call + ['tenant_id' => 1], 0, 'HTTP 500', self::NOW);

        $row = $this->row($id);
        $this->assertSame('pending', $row->missed_ticket_status);
        $this->assertSame(1, (int) $row->missed_ticket_attempts);
        $this->assertSame(date('Y-m-d H:i:s', self::NOW + 30), $row->missed_ticket_next_at);
        $this->assertSame('HTTP 500', $row->missed_ticket_error);
        $this->assertNull(Cache::get('missed_ticket_retry:'.self::CALL_ID));
        $this->assertStringContainsString('lần 1/7', $this->alerts());
    }

    #[Test]
    public function every_failed_attempt_waits_longer_following_the_shared_schedule(): void
    {
        $id = $this->failedRow();
        $tracker = new MissedTicketRetryTracker;

        $waits = [];
        for ($previous = 0; $previous < RetrySchedule::MAX_RETRIES; $previous++) {
            $tracker->recordFailure($this->call + ['tenant_id' => 1], $previous, 'HTTP 500', self::NOW);
            $waits[] = strtotime($this->row($id)->missed_ticket_next_at) - self::NOW;
        }

        $this->assertSame(RetrySchedule::DELAYS_SECONDS, $waits);
    }

    #[Test]
    public function rate_limit_after_the_first_failure_is_deferred_and_not_counted(): void
    {
        $id = $this->failedRow(['missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 2]);

        (new MissedTicketRetryTracker)->recordFailure($this->call + ['tenant_id' => 1], 2, 'Freshdesk quá hạn mức (429)', self::NOW, 90);

        $row = $this->row($id);
        $this->assertSame('pending', $row->missed_ticket_status);
        $this->assertSame(2, (int) $row->missed_ticket_attempts, 'Hạn mức Freshdesk không tính vào số lần thử');
        $this->assertSame(date('Y-m-d H:i:s', self::NOW + 90), $row->missed_ticket_next_at);
        $this->assertStringContainsString('429', (string) $row->missed_ticket_error);
    }

    #[Test]
    public function rate_limit_wait_is_capped(): void
    {
        $id = $this->failedRow(['missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 1]);

        (new MissedTicketRetryTracker)->recordFailure($this->call + ['tenant_id' => 1], 1, 'Freshdesk quá hạn mức (429)', self::NOW, 99999);

        $this->assertSame(date('Y-m-d H:i:s', self::NOW + RetrySchedule::MAX_RATE_LIMIT_WAIT_SECONDS), $this->row($id)->missed_ticket_next_at);
    }

    #[Test]
    public function rate_limit_on_the_very_first_failure_still_counts_one_attempt(): void
    {
        $id = $this->failedRow();

        (new MissedTicketRetryTracker)->recordFailure($this->call + ['tenant_id' => 1], 0, 'Freshdesk quá hạn mức (429)', self::NOW, 60);

        $row = $this->row($id);
        $this->assertSame(1, (int) $row->missed_ticket_attempts);
        $this->assertSame(date('Y-m-d H:i:s', self::NOW + 60), $row->missed_ticket_next_at);
    }

    #[Test]
    public function running_out_of_retries_marks_failed_and_asks_for_a_manual_ticket_once(): void
    {
        $id = $this->failedRow(['missed_ticket_status' => 'pending', 'missed_ticket_attempts' => RetrySchedule::MAX_RETRIES]);
        $tracker = new MissedTicketRetryTracker;

        $tracker->recordFailure($this->call + ['tenant_id' => 1], RetrySchedule::MAX_RETRIES, 'HTTP 500', self::NOW);
        $tracker->markExhaustedAlert($this->call + ['tenant_id' => 1], RetrySchedule::MAX_RETRIES + 1, self::NOW);

        $row = $this->row($id);
        $this->assertSame('failed', $row->missed_ticket_status);
        $this->assertSame(RetrySchedule::MAX_RETRIES + 1, (int) $row->missed_ticket_attempts);
        $this->assertNull($row->missed_ticket_next_at);
        $this->assertSame(1, substr_count($this->alerts(), 'CẦN TẠO TICKET THỦ CÔNG'), 'Chỉ cảnh báo một lần');
    }

    #[Test]
    public function recovery_clears_the_pending_state(): void
    {
        $id = $this->failedRow(['missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 2, 'missed_ticket_next_at' => date('Y-m-d H:i:s', self::NOW), 'missed_ticket_error' => 'HTTP 500']);

        (new MissedTicketRetryTracker)->recordRecovered($this->call + ['tenant_id' => 1], 2, '20168');

        $row = $this->row($id);
        $this->assertSame('created', $row->missed_ticket_status);
        $this->assertNull($row->missed_ticket_next_at);
        $this->assertNull($row->missed_ticket_error);
        $this->assertStringContainsString('Ticket #20168 ở lần thử thứ 3', $this->alerts());
    }

    #[Test]
    public function an_unwritable_alert_log_never_breaks_the_retry_state(): void
    {
        // /dev/null là file, không thể tạo file con: kênh log cảnh báo ném lỗi khi ghi (giống thư mục logs/alerts không có quyền ghi)
        config(['logging.channels.'.MissedTicketRetryTracker::LOG_CHANNEL.'.path' => '/dev/null/missed-ticket.log']);
        $tracker = new MissedTicketRetryTracker;
        $id = $this->failedRow();

        $tracker->recordFailure($this->call + ['tenant_id' => 1], 0, 'HTTP 500', self::NOW);
        $this->assertSame('pending', $this->row($id)->missed_ticket_status);
        $this->assertSame(1, (int) $this->row($id)->missed_ticket_attempts);

        $tracker->recordFailure($this->call + ['tenant_id' => 1], 1, 'Freshdesk quá hạn mức (429)', self::NOW, 90);
        $this->assertSame(1, (int) $this->row($id)->missed_ticket_attempts, '429 vẫn hoãn, không tính lần thử');
        $this->assertSame(date('Y-m-d H:i:s', self::NOW + 90), $this->row($id)->missed_ticket_next_at);

        $tracker->recordRecovered($this->call + ['tenant_id' => 1], 1, '20168');
        $this->assertSame('created', $this->row($id)->missed_ticket_status, 'Ghi log lỗi không được làm mất bước xóa trạng thái chờ');

        $exhausted = $this->failedRow(['call_uniqueid' => '9999000099.1']);
        $tracker->recordFailure(['call_uniqueid' => '9999000099.1', 'customer_phone' => '0901234567', 'call_time' => 'x', 'queue' => '20000', 'tenant_id' => 1], RetrySchedule::MAX_RETRIES, 'HTTP 500', self::NOW);
        $this->assertSame('failed', $this->row($exhausted)->missed_ticket_status);
    }

    #[Test]
    public function due_time_comes_from_the_stored_next_at(): void
    {
        $tracker = new MissedTicketRetryTracker;
        $future = (object) ['call_uniqueid' => self::CALL_ID, 'missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 2, 'missed_ticket_next_at' => date('Y-m-d H:i:s', self::NOW + 100)];
        $past = (object) ['call_uniqueid' => self::CALL_ID, 'missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 2, 'missed_ticket_next_at' => date('Y-m-d H:i:s', self::NOW - 1)];

        $futureState = $tracker->stateOfRow($future, 0);
        $pastState = $tracker->stateOfRow($past, 0);

        $this->assertSame(2, $futureState['attempts']);
        $this->assertFalse(MissedTicketRetryTracker::isDue($futureState['attempts'], $futureState['last'], self::NOW));
        $this->assertTrue(MissedTicketRetryTracker::isDue($pastState['attempts'], $pastState['last'], self::NOW));
    }

    #[Test]
    public function a_row_without_stored_state_counts_as_one_failed_attempt_from_its_last_update(): void
    {
        $row = (object) ['call_uniqueid' => self::CALL_ID, 'missed_ticket_status' => null, 'missed_ticket_attempts' => 0, 'missed_ticket_next_at' => null];

        $state = (new MissedTicketRetryTracker)->stateOfRow($row, self::NOW - 40);

        $this->assertSame(['attempts' => 1, 'last' => self::NOW - 40, 'alerted' => false], $state);
    }

    #[Test]
    public function cron_says_a_rate_limited_retry_is_postponed_and_does_not_count_it(): void
    {
        Schema::table('groups', function (Blueprint $t): void {
            $t->text('config')->nullable();
        });
        DB::table('groups')->where('id', 1)->update(['config' => json_encode(['domain' => 'one.freshdesk.com', 'api_key' => 'khoa-1'])]);
        FreshdeskApi::markRateLimited('one.freshdesk.com', 300);
        $id = $this->failedRow(['updated_at' => date('Y-m-d H:i:s', time() - 3600)]);

        $this->artisan('calls:sync-missed-tickets', ['--minutes' => 10])
            ->expectsOutputToContain('không tính lần thử')
            ->doesntExpectOutputToContain('(lần 2)')
            ->assertExitCode(0);

        $row = $this->row($id);
        $this->assertSame('pending', $row->missed_ticket_status);
        $this->assertSame(1, (int) $row->missed_ticket_attempts, 'Chờ hết cờ 429 không tính lần thử');
        $this->assertGreaterThan(time() + 200, strtotime((string) $row->missed_ticket_next_at));
        $this->assertStringStartsWith('Freshdesk quá hạn mức (429)', (string) $row->missed_ticket_error);
    }

    #[Test]
    public function cron_only_retries_rows_whose_time_has_come(): void
    {
        $waiting = $this->failedRow(['call_uniqueid' => '9999000051.1', 'missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 1, 'missed_ticket_next_at' => date('Y-m-d H:i:s', time() + 600)]);
        $due = $this->failedRow(['call_uniqueid' => '9999000052.1', 'missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 1, 'missed_ticket_next_at' => date('Y-m-d H:i:s', time() - 5)]);

        $this->artisan('calls:sync-missed-tickets', ['--minutes' => 10])->assertExitCode(0);

        $this->assertSame(1, (int) $this->row($waiting)->missed_ticket_attempts, 'Chưa tới giờ hẹn: không thử');
        $this->assertSame(2, (int) $this->row($due)->missed_ticket_attempts, 'Tới giờ hẹn: thử lại và tính một lần');
        $this->assertGreaterThan(time() + 30, strtotime($this->row($due)->missed_ticket_next_at), 'Lần sau chờ theo lịch tăng dần');
    }
}
