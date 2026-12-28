<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Managers\CallTicketController;
use App\Http\Middleware\CtiAuth;
use App\Services\Freshdesk\FreshdeskApi;
use App\Services\RecordingConverter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsMissedCallFixture;
use Tests\TestCase;

/**
 * Yêu cầu gán / tạo Ticket của một cuộc gọi có thể tới máy chủ hai lần (trình duyệt hoặc proxy tự gửi lại khi kết nối đứt):
 * mỗi Ticket chỉ được có một Private Note thông tin cuộc gọi, trừ khi lần sau có thêm file ghi âm.
 */
final class PrivateNoteNotDuplicatedTest extends TestCase
{
    use BuildsMissedCallFixture;
    use RefreshDatabase;

    private const CALL = '9999000070.1';

    private const TICKET = '777';

    private const OTHER_TICKET = '888';

    private const FIRST_NOTE = '5001';

    private string $recordingDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMissedCallFixture();
        Schema::table('call_ticket_associations', function (Blueprint $t): void {
            $t->string('recording_note_status', 16)->nullable();
            $t->unsignedSmallInteger('recording_note_attempts')->default(0);
            $t->dateTime('recording_note_next_at')->nullable();
            $t->text('recording_note_payload')->nullable();
            $t->string('recording_note_error', 255)->nullable();
        });
        $this->recordingDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cti-note-'.bin2hex(random_bytes(6));
        config(['filesystems.disks.recordings.work_dir' => $this->recordingDir]);
        $this->controller->noteReplies = [];
        $this->app->instance(CallTicketController::class, $this->controller);
        $this->app['request']->attributes->set(CtiAuth::CLAIMS_ATTRIBUTE, ['gid' => 1]);
        Http::fake(static fn (HttpRequest $request) => Http::response(CustomerTicketsTest::ticket((int) basename($request->url()), 4242, 2)));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->recordingDir);
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function assign(array $extra = [], string $ticketId = self::TICKET): void
    {
        $response = $this->controller->assignTicket(Request::create('/', 'POST', $extra + [
            'call_uniqueid' => self::CALL, 'ticket_id' => $ticketId, 'customer_phone' => self::PHONE, 'agent_extension' => '2000', 'groupId' => 1,
        ]));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    private function row(): object
    {
        return DB::table('call_ticket_associations')->where('call_uniqueid', self::CALL)->first();
    }

    private function notesOn(string $ticketId = self::TICKET): int
    {
        return count($this->controller->requests('POST', "#/tickets/{$ticketId}/notes$#"));
    }

    private function makeRecording(): void
    {
        $converter = new RecordingConverter;
        $path = $converter->getStorageDir().DIRECTORY_SEPARATOR.$converter->oggFilename(self::CALL);
        $this->assertStringStartsWith($this->recordingDir, $path, 'Không ghi vào kho ghi âm thật');
        exec(sprintf('sox -n -r 8000 -c 1 %s trim 0 0.5 2>&1', escapeshellarg($path)));
        if (! is_file($path)) {
            file_put_contents($path, 'OggS');
        }
    }

    #[Test]
    public function an_unanswered_outbound_call_sent_twice_gets_one_note(): void
    {
        $unanswered = ['note_body' => 'Khach khong nghe may', 'is_unanswered' => true];

        $this->assign($unanswered);
        $this->assign($unanswered);

        $this->assertSame(1, $this->notesOn());
        $this->assertSame(self::FIRST_NOTE, $this->row()->freshdesk_note_id);
    }

    #[Test]
    public function assigning_a_call_without_recording_twice_gets_one_note(): void
    {
        $this->assign();
        $this->assign();

        $this->assertSame(1, $this->notesOn());
        $this->assertSame(self::FIRST_NOTE, $this->row()->freshdesk_note_id);
    }

    #[Test]
    public function creating_a_ticket_twice_for_a_call_without_recording_gets_one_ticket_and_one_note(): void
    {
        $request = Request::create('/', 'POST', [
            'call_uniqueid' => self::CALL, 'customer_phone' => self::PHONE, 'subject' => 'Thu nghiem', 'agent_extension' => '2000', 'groupId' => 1,
        ]);

        $this->assertSame(200, $this->controller->createTicketAndAssign($request)->getStatusCode());
        $this->assertSame(200, $this->controller->createTicketAndAssign($request)->getStatusCode());

        $this->assertCount(1, $this->controller->requests('POST', '#/api/v2/tickets$#'));
        $this->assertCount(1, $this->controller->requests('POST', '#/notes$#'));
    }

    #[Test]
    public function changing_to_another_ticket_still_writes_a_note_there(): void
    {
        $this->assign();
        $this->assign([], self::OTHER_TICKET);

        $this->assertSame(1, $this->notesOn());
        $this->assertSame(1, $this->notesOn(self::OTHER_TICKET));
    }

    #[Test]
    public function a_note_rejected_by_freshdesk_is_written_by_the_next_request(): void
    {
        $this->controller->noteReplies = [['code' => 500, 'data' => ['description' => 'loi gia lap']]];
        $this->assign();
        $this->assertNull($this->row()->freshdesk_note_id);

        $this->assign();

        $this->assertSame(2, $this->notesOn(), 'Lần đầu Freshdesk từ chối nên lần sau phải ghi lại');
        $this->assertSame(self::FIRST_NOTE, $this->row()->freshdesk_note_id);
    }

    #[Test]
    public function a_recording_that_arrives_later_is_still_sent_to_the_ticket(): void
    {
        $this->assign();
        $this->makeRecording();
        // Freshdesk đang giới hạn: bước gửi file dừng trước khi ra mạng và được hẹn thử lại
        FreshdeskApi::markRateLimited('one.freshdesk.com', 300);

        $this->assign();

        $this->assertStringContainsString('.ogg', (string) $this->row()->recording_url);
        $this->assertSame('pending', $this->row()->recording_note_status, 'Note kèm ghi âm phải được hẹn gửi, không bị bỏ qua');
    }
}
