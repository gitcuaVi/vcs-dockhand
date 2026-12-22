<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Managers\CallTicketController;
use App\Http\Middleware\CtiAuth;
use App\Services\Freshdesk\FreshdeskApi;
use App\Services\RecordingNoteRetry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsMissedCallFixture;
use Tests\TestCase;

/**
 * Finding T9: Private Note ghi âm lỗi thì lệnh calls:retry-recording-notes thử lại tối đa 6 lần.
 * Tenant 1 dùng one.freshdesk.com. Freshdesk được giả bằng FakeFreshdeskCallTicketController.
 */
final class RecordingNoteRetryTest extends TestCase
{
    use BuildsMissedCallFixture;
    use RefreshDatabase;

    private const CALL = '9999000040.1';

    private const DOMAIN = 'one.freshdesk.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMissedCallFixture();
        $this->addRetryColumns();
        $this->controller->noteReplies = [];
        $this->app->instance(CallTicketController::class, $this->controller);
    }

    private function addRetryColumns(): void
    {
        Schema::table('call_ticket_associations', function (Blueprint $t): void {
            $t->string('recording_note_status', 16)->nullable();
            $t->unsignedSmallInteger('recording_note_attempts')->default(0);
            $t->dateTime('recording_note_next_at')->nullable();
            $t->text('recording_note_payload')->nullable();
            $t->string('recording_note_error', 255)->nullable();
        });
    }

    /** Thao tác của Agent đi qua middleware nên có token; lệnh thử lại chạy nền thì không */
    private function actAsAgentOfTenantOne(): void
    {
        $this->app['request']->attributes->set(CtiAuth::CLAIMS_ATTRIBUTE, ['gid' => 1]);
    }

    /** Dòng đã được luồng gán Ticket đánh dấu chờ thử lại */
    private function pendingRow(array $override = []): int
    {
        return (int) DB::table('call_ticket_associations')->insertGetId($override + [
            'tenant_id' => 1, 'call_uniqueid' => self::CALL, 'ticket_id' => '777', 'customer_phone' => self::PHONE,
            'status' => 'assigned', 'recording_note_status' => 'pending', 'recording_note_attempts' => 0,
            'recording_note_next_at' => date('Y-m-d H:i:s', time() - 60),
            'recording_note_payload' => json_encode(['note_body' => 'Khach hoi gia goi cuoc', 'agent_extension' => '2000', 'groupId' => 1]),
        ]);
    }

    private function row(int $id): object
    {
        return DB::table('call_ticket_associations')->where('id', $id)->first();
    }

    private function runRetry(): void
    {
        $this->artisan('calls:retry-recording-notes')->assertSuccessful();
    }

    /** @return array<int, array{url: string, method: string, data: mixed}> */
    private function noteRequests(): array
    {
        return $this->controller->requests('POST', '#/tickets/777/notes$#');
    }

    // ---------- đánh dấu lúc lỗi ----------

    #[Test]
    public function mark_pending_saves_state_and_what_the_note_needs(): void
    {
        DB::table('call_ticket_associations')->insert(['tenant_id' => 1, 'call_uniqueid' => self::CALL, 'ticket_id' => '777', 'customer_phone' => self::PHONE]);
        $request = Request::create('/', 'POST', ['note_body' => 'Ghi chu cua Agent', 'agent_extension' => '2000', 'is_unanswered' => 'true', 'khong_can' => 'bo']);

        RecordingNoteRetry::markPending(self::CALL, $request, 1);

        $row = DB::table('call_ticket_associations')->first();
        $this->assertSame('pending', $row->recording_note_status);
        $this->assertSame(0, (int) $row->recording_note_attempts);
        $this->assertGreaterThan(date('Y-m-d H:i:s'), $row->recording_note_next_at);
        $payload = json_decode((string) $row->recording_note_payload, true);
        $this->assertSame('Ghi chu cua Agent', $payload['note_body']);
        $this->assertSame(1, $payload['groupId']);
        $this->assertArrayNotHasKey('khong_can', $payload);
    }

    #[Test]
    public function mark_pending_again_keeps_the_attempts_already_used(): void
    {
        $id = $this->pendingRow(['recording_note_attempts' => 3]);

        RecordingNoteRetry::markPending(self::CALL, Request::create('/', 'POST', ['note_body' => 'moi']), 1);

        $this->assertSame(3, (int) $this->row($id)->recording_note_attempts);
    }

    #[Test]
    public function mark_pending_never_breaks_the_caller_when_columns_are_missing(): void
    {
        Schema::drop('call_ticket_associations');
        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(0);
            $t->string('call_uniqueid', 64);
            $t->string('ticket_id')->nullable();
        });
        DB::table('call_ticket_associations')->insert(['tenant_id' => 1, 'call_uniqueid' => self::CALL, 'ticket_id' => '777']);

        RecordingNoteRetry::markPending(self::CALL, Request::create('/', 'POST'), 1);
        RecordingNoteRetry::markCreated(self::CALL, 1);
        $this->artisan('calls:retry-recording-notes')->assertSuccessful();

        $this->assertSame(1, DB::table('call_ticket_associations')->count());
    }

    #[Test]
    public function create_ticket_and_assign_marks_pending_when_freshdesk_rejects_the_note(): void
    {
        $this->actAsAgentOfTenantOne();
        $this->controller->noteReplies = [['code' => 500, 'data' => ['description' => 'loi gia lap']]];

        $response = $this->controller->createTicketAndAssign(Request::create('/', 'POST', [
            'call_uniqueid' => self::CALL, 'customer_phone' => self::PHONE, 'subject' => 'Thu nghiem',
            'agent_extension' => '2000', 'note_body' => 'Khach hoi gia', 'groupId' => 1,
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $row = DB::table('call_ticket_associations')->where('call_uniqueid', self::CALL)->first();
        $this->assertNotEmpty($row->ticket_id);
        $this->assertEmpty($row->freshdesk_note_id);
        $this->assertSame('pending', $row->recording_note_status);
        $this->assertSame('Khach hoi gia', json_decode((string) $row->recording_note_payload, true)['note_body']);
    }

    #[Test]
    public function create_ticket_and_assign_leaves_no_state_when_the_note_is_created(): void
    {
        $this->actAsAgentOfTenantOne();
        $this->controller->createTicketAndAssign(Request::create('/', 'POST', [
            'call_uniqueid' => self::CALL, 'customer_phone' => self::PHONE, 'subject' => 'Thu nghiem', 'groupId' => 1,
        ]));

        $row = DB::table('call_ticket_associations')->where('call_uniqueid', self::CALL)->first();
        $this->assertSame('5001', $row->freshdesk_note_id);
        $this->assertNull($row->recording_note_status);
    }

    // ---------- lệnh thử lại ----------

    #[Test]
    public function retry_creates_the_note_and_clears_the_state(): void
    {
        $id = $this->pendingRow();

        $this->runRetry();

        $row = $this->row($id);
        $this->assertSame('5001', $row->freshdesk_note_id);
        $this->assertSame('created', $row->recording_note_status);
        $this->assertNull($row->recording_note_payload);
        $this->assertCount(1, $this->noteRequests());
        $this->assertStringContainsString('Khach hoi gia goi cuoc', (string) json_decode((string) $this->noteRequests()[0]['data'], true)['body']);
    }

    #[Test]
    public function retry_without_a_token_uses_the_freshdesk_and_the_agent_name_of_the_rows_tenant(): void
    {
        Schema::create('agent_status_logs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            foreach (['fd_user_id', 'agent_name', 'extension', 'hotdesk_session_key', 'status'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('started_at')->nullable();
            $t->dateTime('ended_at')->nullable();
        });
        // Hai tenant dùng cùng số máy 2000 ở cùng thời điểm: Note phải ghi tên Agent của tenant sở hữu cuộc gọi
        foreach ([1 => 'Agent Tenant Mot', 2 => 'Agent Tenant Hai'] as $tenantId => $name) {
            DB::table('agent_status_logs')->insert([
                'tenant_id' => $tenantId, 'fd_user_id' => '700'.$tenantId, 'agent_name' => $name, 'extension' => '2000', 'hotdesk_session_key' => 's'.$tenantId,
                'status' => 'AVAILABLE', 'started_at' => date('Y-m-d H:i:s', time() - 3600), 'ended_at' => null,
            ]);
        }
        $this->pendingRow(['tenant_id' => 2]);

        $this->runRetry();

        $this->assertCount(1, $this->noteRequests());
        $this->assertStringStartsWith('https://two.freshdesk.com/', $this->noteRequests()[0]['url']);
        $body = (string) json_decode((string) $this->noteRequests()[0]['data'], true)['body'];
        $this->assertStringContainsString('Agent Tenant Hai', $body);
        $this->assertStringNotContainsString('Agent Tenant Mot', $body);
    }

    #[Test]
    public function a_failed_retry_counts_one_attempt_and_waits_before_the_next(): void
    {
        $id = $this->pendingRow();
        $this->controller->noteReplies = [['code' => 500, 'data' => []]];

        $this->runRetry();

        $row = $this->row($id);
        $this->assertSame('pending', $row->recording_note_status);
        $this->assertSame(1, (int) $row->recording_note_attempts);
        $this->assertGreaterThan(date('Y-m-d H:i:s'), $row->recording_note_next_at);
        $this->assertNotEmpty($row->recording_note_error);

        $this->runRetry(); // chưa tới giờ hẹn: không gọi lại
        $this->assertCount(1, $this->noteRequests());
    }

    #[Test]
    public function it_gives_up_after_exactly_six_retries_and_alerts_once(): void
    {
        $id = $this->pendingRow();
        $this->controller->noteReplies = array_fill(0, 10, ['code' => 500, 'data' => []]);
        $errors = [];
        Log::listen(static function ($event) use (&$errors): void {
            if ($event->level === 'error' && str_contains((string) $event->message, 'CẦN GHI NOTE THỦ CÔNG')) {
                $errors[] = $event->message;
            }
        });

        for ($i = 0; $i < 9; $i++) {
            DB::table('call_ticket_associations')->where('id', $id)->update(['recording_note_next_at' => date('Y-m-d H:i:s', time() - 5)]);
            $this->runRetry();
        }

        $row = $this->row($id);
        $this->assertCount(6, $this->noteRequests(), 'Đúng 6 lần thử lại, không hơn');
        $this->assertSame('failed', $row->recording_note_status);
        $this->assertSame(6, (int) $row->recording_note_attempts);
        $this->assertCount(1, $errors, 'Cảnh báo cần xử lý tay đúng một lần');
    }

    #[Test]
    public function rate_limit_postpones_without_using_an_attempt(): void
    {
        $id = $this->pendingRow(['recording_note_attempts' => 2]);
        FreshdeskApi::markRateLimited(self::DOMAIN, 120);

        $this->runRetry();

        $row = $this->row($id);
        $this->assertCount(0, $this->noteRequests(), 'Đang bị giới hạn thì không gọi Freshdesk');
        $this->assertSame(2, (int) $row->recording_note_attempts);
        $this->assertSame('pending', $row->recording_note_status);
        $this->assertGreaterThan(date('Y-m-d H:i:s', time() + 60), $row->recording_note_next_at);
    }

    #[Test]
    public function a_failed_note_can_be_rearmed_and_the_next_cron_run_creates_it(): void
    {
        $id = $this->pendingRow(['recording_note_status' => 'failed', 'recording_note_attempts' => 6, 'recording_note_next_at' => null, 'recording_note_error' => 'Freshdesk không nhận Note']);
        $this->runRetry();
        $this->assertCount(0, $this->noteRequests(), 'Đã hết lượt thì cron bỏ qua');

        $result = RecordingNoteRetry::rearmFailed(1, '777');

        $this->assertSame([self::CALL], $result['rearmed']);
        $row = $this->row($id);
        $this->assertSame('pending', $row->recording_note_status);
        $this->assertSame(0, (int) $row->recording_note_attempts, 'Đủ 6 lần thử lại mới');
        $this->assertNull($row->recording_note_error);
        $this->assertNotEmpty($row->recording_note_payload, 'Giữ dữ liệu dựng Note');

        $this->runRetry();
        $this->assertCount(1, $this->noteRequests());
        $this->assertSame('created', $this->row($id)->recording_note_status);
    }

    #[Test]
    public function rearm_only_touches_failed_notes_of_that_ticket_and_tenant(): void
    {
        $mine = $this->pendingRow(['recording_note_status' => 'failed', 'recording_note_attempts' => 6]);
        $otherTicket = $this->pendingRow(['call_uniqueid' => '9999000051.1', 'ticket_id' => '888', 'recording_note_status' => 'failed', 'recording_note_attempts' => 6]);
        $otherTenant = $this->pendingRow(['call_uniqueid' => '9999000052.1', 'tenant_id' => 2, 'recording_note_status' => 'failed', 'recording_note_attempts' => 6]);
        $created = $this->pendingRow(['call_uniqueid' => '9999000053.1', 'recording_note_status' => 'created', 'recording_note_attempts' => 2]);
        $pending = $this->pendingRow(['call_uniqueid' => '9999000054.1', 'recording_note_attempts' => 3]);

        $result = RecordingNoteRetry::rearmFailed(1, '777');

        $this->assertSame([self::CALL], $result['rearmed']);
        $this->assertSame(['9999000054.1'], $result['already_pending']);
        $this->assertSame('pending', $this->row($mine)->recording_note_status);
        $this->assertSame('failed', $this->row($otherTicket)->recording_note_status);
        $this->assertSame('failed', $this->row($otherTenant)->recording_note_status);
        $this->assertSame('created', $this->row($created)->recording_note_status);
        $this->assertSame(3, (int) $this->row($pending)->recording_note_attempts, 'Dòng đang chờ giữ nguyên số lần đã thử');
    }

    #[Test]
    public function rearm_can_be_narrowed_to_one_call_and_refuses_when_too_many_rows_match(): void
    {
        $ids = [];
        for ($i = 0; $i <= RecordingNoteRetry::REARM_LIMIT; $i++) {
            $ids[] = $this->pendingRow(['call_uniqueid' => sprintf('99990%04d.1', $i), 'recording_note_status' => 'failed', 'recording_note_attempts' => 6]);
        }

        $tooMany = RecordingNoteRetry::rearmFailed(1, '777');

        $this->assertTrue($tooMany['too_many']);
        $this->assertSame([], $tooMany['rearmed']);
        $this->assertSame('failed', $this->row($ids[0])->recording_note_status, 'Quá nhiều dòng thì không kích hoạt dòng nào');

        $one = RecordingNoteRetry::rearmFailed(1, '777', '999900000.1');

        $this->assertFalse($one['too_many']);
        $this->assertSame(['999900000.1'], $one['rearmed']);
        $this->assertSame('pending', $this->row($ids[0])->recording_note_status);
        $this->assertSame('failed', $this->row($ids[1])->recording_note_status);
    }

    #[Test]
    public function it_ignores_rows_that_were_never_marked_pending(): void
    {
        DB::table('call_ticket_associations')->insert(['tenant_id' => 1, 'call_uniqueid' => '9999000041.1', 'ticket_id' => '777', 'status' => 'assigned']);
        $failed = $this->pendingRow(['recording_note_status' => 'failed', 'recording_note_attempts' => 6]);

        $this->runRetry();

        $this->assertCount(0, $this->noteRequests(), 'Dữ liệu cũ và dòng đã hết lượt không bị ghi Note');
        $this->assertSame('failed', $this->row($failed)->recording_note_status);
    }

    #[Test]
    public function it_does_not_create_a_second_note_when_one_already_exists(): void
    {
        $id = $this->pendingRow(['freshdesk_note_id' => '4444']);

        $this->runRetry();

        $this->assertCount(0, $this->noteRequests());
        $this->assertSame('4444', $this->row($id)->freshdesk_note_id);
        $this->assertSame('created', $this->row($id)->recording_note_status);
    }

    #[Test]
    public function it_stops_when_the_ticket_was_unlinked_meanwhile(): void
    {
        $id = $this->pendingRow(['ticket_id' => null, 'status' => 'unlinked']);

        $this->runRetry();

        $this->assertCount(0, $this->noteRequests());
        $this->assertSame('created', $this->row($id)->recording_note_status);
    }

    #[Test]
    public function one_run_handles_at_most_the_batch_limit(): void
    {
        for ($i = 0; $i < RecordingNoteRetry::BATCH_LIMIT + 3; $i++) {
            $this->pendingRow(['call_uniqueid' => '9999000050.'.$i]);
        }

        $this->runRetry();

        $this->assertCount(RecordingNoteRetry::BATCH_LIMIT, $this->noteRequests());
    }

    #[Test]
    public function two_processes_cannot_take_the_same_row(): void
    {
        $id = $this->pendingRow();
        $row = $this->row($id);

        $this->assertTrue(RecordingNoteRetry::claim($row, time()));
        $this->assertFalse(RecordingNoteRetry::claim($row, time()), 'Dòng đang được xử lý thì tiến trình thứ hai bỏ qua');
    }

    #[Test]
    public function the_command_is_scheduled_every_minute(): void
    {
        $events = collect($this->app->make(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(static fn ($event): bool => str_contains((string) $event->command, 'calls:retry-recording-notes'));

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events->first()->expression);
        $this->assertTrue($events->first()->withoutOverlapping);
    }
}
