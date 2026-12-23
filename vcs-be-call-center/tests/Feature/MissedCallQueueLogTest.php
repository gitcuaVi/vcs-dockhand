<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Managers\CallTicketController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsMissedCallFixture;
use Tests\Support\WritesQueueLog;
use Tests\TestCase;

/**
 * Ticket nhỡ khi hàng đợi, thông báo ghi âm hoặc IVR nhấc máy thay cho Agent: chặng CDR ghi ANSWERED nhưng không ai nghe.
 * Dạng dữ liệu lấy từ cuộc thật trên UAT 23/12/2026 16:22 (mọi Agent tạm nghỉ, hết 120 giây rồi phát bản ghi âm)
 * và từ các cuộc chạy thử trên Asterisk 22.
 */
final class MissedCallQueueLogTest extends TestCase
{
    use BuildsMissedCallFixture;
    use RefreshDatabase;
    use WritesQueueLog;

    private const CALL_ID = '9999000050.1';

    private const TRUNK = 'PJSIP/FPT_MobiTrunk-0000001f';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMissedCallFixture();
        $this->createQueueLogTable();
        DB::table('group_hotline')->insert(['groupId' => 1, 'status' => 'publish', 'queues' => '20001,20002']);
        $this->app->instance(CallTicketController::class, $this->controller);
    }

    /** @param array<string, mixed> $values */
    private function leg(array $values): void
    {
        DB::connection('asteriskcdrdb')->table('cdr')->insert($values + [
            'uniqueid' => self::CALL_ID, 'linkedid' => self::CALL_ID, 'src' => self::PHONE, 'dst' => '20001',
            'channel' => self::TRUNK, 'dstchannel' => '', 'dcontext' => 'ext-queues', 'lastapp' => 'Queue',
            'disposition' => 'ANSWERED', 'billsec' => 15, 'calldate' => $this->at(),
        ]);
    }

    private function ringLeg(string $disposition, int $billsec = 0): void
    {
        $this->leg([
            'uniqueid' => self::CALL_ID.'9', 'dst' => '2000', 'channel' => 'Local/2000@from-queue-00000011;2',
            'dstchannel' => 'PJSIP/2000-00000012', 'dcontext' => 'from-queue', 'lastapp' => 'Dial',
            'disposition' => $disposition, 'billsec' => $billsec,
        ]);
    }

    private function recordingLeg(): void
    {
        $this->leg(['dst' => '12', 'dcontext' => 'play-system-recording', 'lastapp' => 'Hangup', 'billsec' => 149]);
    }

    private function at(int $secondsAgo = 300): string
    {
        return date('Y-m-d H:i:s', time() - $secondsAgo);
    }

    private function runCron(): void
    {
        $this->artisan('calls:sync-missed-tickets', ['--minutes' => 10])->assertExitCode(0);
    }

    private function association(): ?object
    {
        return DB::table('call_ticket_associations')->where('call_uniqueid', self::CALL_ID)->first();
    }

    private function assertTicketCreatedForQueue(string $queue): void
    {
        $this->assertNotNull($this->association(), 'Cuộc nhỡ phải được ghi nhận');
        $this->assertNotEmpty($this->association()->ticket_id);
        $payload = $this->lastTicketPayload('one.freshdesk.com');
        $this->assertSame('1 cuộc gọi nhỡ từ '.self::PHONE, $payload['subject']);
        $this->assertStringContainsString("Hàng đợi: {$queue} - NO ANSWER", $payload['description']);
    }

    #[Test]
    public function timeout_then_recording_without_any_agent_ringing_creates_a_ticket(): void
    {
        // Cuộc thật 16:22: CDR chỉ còn một chặng phát bản ghi âm, không còn dấu vết hàng đợi
        $this->recordingLeg();
        $this->queueEvents(self::CALL_ID, '20001', ['DID', 'ENTERQUEUE', 'EXITWITHTIMEOUT'], $this->at());

        $this->runCron();

        $this->assertTicketCreatedForQueue('20001');
    }

    #[Test]
    public function timeout_then_recording_after_an_agent_phone_rang_creates_a_ticket(): void
    {
        $this->ringLeg('NO ANSWER');
        $this->leg(['disposition' => 'NO ANSWER', 'dstchannel' => 'Local/2000@from-queue-00000011;1', 'billsec' => 120]);
        $this->recordingLeg();
        $this->queueEvents(self::CALL_ID, '20001', ['DID', 'ENTERQUEUE', 'RINGNOANSWER', 'EXITWITHTIMEOUT'], $this->at());

        $this->runCron();

        $this->assertTicketCreatedForQueue('20001');
    }

    #[Test]
    public function customer_hanging_up_while_no_agent_is_available_creates_a_ticket(): void
    {
        $this->leg([]);
        $this->queueEvents(self::CALL_ID, '20001', ['DID', 'ENTERQUEUE', 'ABANDON'], $this->at());

        $this->runCron();

        $this->assertTicketCreatedForQueue('20001');
    }

    #[Test]
    public function queue_refusing_the_caller_because_nobody_is_logged_in_creates_a_ticket(): void
    {
        // Join Empty = strict: tổng đài không ghi ENTERQUEUE, chỉ có DID (FreePBX ghi ngay trước khi vào Queue)
        $this->leg(['lastapp' => 'Hangup', 'billsec' => 2]);
        $this->queueEvents(self::CALL_ID, '20002', ['DID'], $this->at());

        $this->runCron();

        $this->assertTicketCreatedForQueue('20002');
    }

    #[Test]
    public function a_missed_call_is_ticketed_only_once(): void
    {
        $this->recordingLeg();
        $this->queueEvents(self::CALL_ID, '20001', ['DID', 'ENTERQUEUE', 'EXITWITHTIMEOUT'], $this->at());

        $this->runCron();
        $this->runCron();

        $this->assertCount(1, $this->controller->requests('POST', '#/api/v2/tickets$#'));
    }

    #[Test]
    public function call_answered_by_an_agent_is_not_a_missed_call(): void
    {
        $this->ringLeg('ANSWERED', 40);
        $this->leg(['dstchannel' => 'Local/2000@from-queue-00000011;1', 'billsec' => 50]);
        $this->queueEvents(self::CALL_ID, '20001', ['DID', 'ENTERQUEUE', 'CONNECT', 'COMPLETECALLER'], $this->at());

        $this->runCron();

        $this->assertNull($this->association());
    }

    #[Test]
    public function connect_event_alone_proves_the_call_was_answered(): void
    {
        // Thành viên hàng đợi là số ngoài: chặng CDR của người nghe có thể chưa ghi kịp
        $this->leg(['billsec' => 50]);
        $this->queueEvents(self::CALL_ID, '20001', ['DID', 'ENTERQUEUE', 'CONNECT'], $this->at());

        $this->runCron();

        $this->assertNull($this->association());
    }

    #[Test]
    public function overflow_destination_answered_by_another_phone_is_not_a_missed_call(): void
    {
        // Hết giờ chờ, Fail Over Destination là một máy nhánh và máy đó đã nghe
        $this->leg(['dst' => '2005', 'dstchannel' => 'PJSIP/2005-00000020', 'dcontext' => 'ext-local', 'lastapp' => 'Dial', 'billsec' => 60]);
        $this->queueEvents(self::CALL_ID, '20001', ['DID', 'ENTERQUEUE', 'EXITWITHTIMEOUT'], $this->at());

        $this->runCron();

        $this->assertNull($this->association());
    }

    #[Test]
    public function customer_hanging_up_in_the_ivr_or_recording_notice_is_not_ticketed(): void
    {
        $this->leg(['dst' => 's', 'dcontext' => 'ivr-7', 'lastapp' => 'BackGround']);
        // Thông báo ghi âm của hàng đợi phát trước khi ghi DID, vẫn ở context ext-queues
        $this->leg(['uniqueid' => '9999000051.1', 'linkedid' => '9999000051.1', 'lastapp' => 'Playback']);

        $this->runCron();

        $this->assertSame(0, DB::table('call_ticket_associations')->count());
    }

    #[Test]
    public function call_still_waiting_in_the_queue_is_not_ticketed_yet(): void
    {
        // Lượt đổ chuông đầu đã xong nên CDR có chặng của máy nhánh, nhưng chặng của khách chỉ ghi khi cuộc gọi kết thúc
        $this->ringLeg('NO ANSWER');
        $this->queueEvents(self::CALL_ID, '20001', ['DID', 'ENTERQUEUE', 'RINGNOANSWER'], $this->at());

        $this->runCron();

        $this->assertNull($this->association());
    }

    #[Test]
    public function cdr_queue_leg_is_enough_when_queue_log_cannot_be_read(): void
    {
        config(['database.connections.voice_server_1' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('voice_server_1');
        $this->leg([]);

        $this->runCron();

        $this->assertTicketCreatedForQueue('20001');
    }

    #[Test]
    public function api_refuses_a_call_that_never_reached_a_queue(): void
    {
        $this->leg(['dst' => 's', 'dcontext' => 'ivr-7', 'lastapp' => 'WaitExten']);

        $this->missed(self::CALL_ID);

        $this->assertNull($this->association());
    }

    #[Test]
    public function listening_to_the_ivr_does_not_count_as_having_reached_the_customer(): void
    {
        // Cuộc nhỡ 12:00 có Ticket, 12:10 khách gọi lại nhưng cúp trong IVR, 12:30 nhỡ tiếp: vẫn gộp vào Ticket cũ
        DB::table('groups')->where('id', '<>', 1)->delete();
        $this->previousMissedTicket(1, '9999000029.1', '555');
        $this->leg(['uniqueid' => '9999000052.1', 'linkedid' => '9999000052.1', 'dst' => 's', 'dcontext' => 'ivr-7', 'lastapp' => 'WaitExten', 'calldate' => '2026-12-01 12:10:00']);

        $result = $this->missed('9999000030.1');

        $this->assertSame('555', (string) $result['ticket_id']);
        $this->assertTrue($result['throttled'] ?? false);
    }

    #[Test]
    public function retry_keeps_the_queue_number_found_only_in_queue_log(): void
    {
        $this->recordingLeg();
        $this->queueEvents(self::CALL_ID, '20001', ['DID', 'ENTERQUEUE', 'EXITWITHTIMEOUT'], $this->at());
        DB::table('call_ticket_associations')->insert([
            'tenant_id' => 1, 'call_uniqueid' => self::CALL_ID, 'customer_phone' => self::PHONE, 'status' => 'unassigned',
            'is_missed_call' => 1, 'missed_reason' => 'NO ANSWER', 'created_at' => $this->at(), 'updated_at' => $this->at(3600),
        ]);

        $this->runCron();

        $this->assertTicketCreatedForQueue('20001');
    }
}
