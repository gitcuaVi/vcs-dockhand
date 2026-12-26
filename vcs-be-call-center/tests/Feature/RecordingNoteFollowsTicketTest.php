<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Managers\CallTicketController;
use App\Http\Middleware\CtiAuth;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsMissedCallFixture;
use Tests\TestCase;

/**
 * Cuộc gọi chuyển sang Ticket khác (gỡ rồi gán, gỡ rồi tạo mới, hoặc đổi thẳng) thì Ticket mới phải có Private Note ghi âm riêng;
 * gán lại đúng Ticket cũ thì không ghi trùng.
 */
final class RecordingNoteFollowsTicketTest extends TestCase
{
    use BuildsMissedCallFixture;
    use RefreshDatabase;

    private const CALL = '9999000060.1';

    private const TICKET_A = '777';

    private const TICKET_B = '888';

    private const NOTE_ON_A = '4444';

    private const NEW_NOTE = '5001';

    private const NOTE_ERROR = ['code' => 500, 'data' => ['description' => 'loi gia lap']];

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
        $this->controller->noteReplies = [];
        $this->app->instance(CallTicketController::class, $this->controller);
        $this->app['request']->attributes->set(CtiAuth::CLAIMS_ATTRIBUTE, ['gid' => 1]);
        Http::fake(static fn (HttpRequest $request) => Http::response(CustomerTicketsTest::ticket((int) basename($request->url()), 4242, 2)));

        // Cuộc đã gán Ticket A, Note kèm ghi âm đã nằm trên Ticket A
        DB::table('call_ticket_associations')->insert([
            'tenant_id' => 1, 'call_uniqueid' => self::CALL, 'ticket_id' => self::TICKET_A, 'customer_phone' => self::PHONE,
            'status' => 'assigned', 'freshdesk_note_id' => self::NOTE_ON_A, 'recording_url' => 'https://s3.example.test/ghi-am/cuoc.ogg',
        ]);
    }

    private function assign(string $ticketId): void
    {
        $response = $this->controller->assignTicket(Request::create('/', 'POST', [
            'call_uniqueid' => self::CALL, 'ticket_id' => $ticketId, 'customer_phone' => self::PHONE, 'agent_extension' => '2000', 'groupId' => 1,
        ]));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    private function unlink(): void
    {
        $response = $this->controller->unlinkTicket(Request::create('/', 'POST', ['call_uniqueid' => self::CALL]));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    private function row(): object
    {
        return DB::table('call_ticket_associations')->where('call_uniqueid', self::CALL)->first();
    }

    private function notesOn(string $ticketId): int
    {
        return count($this->controller->requests('POST', "#/tickets/{$ticketId}/notes$#"));
    }

    /** Lệnh thử lại chạy khi đã tới giờ hẹn */
    private function runRetry(): void
    {
        DB::table('call_ticket_associations')->update(['recording_note_next_at' => date('Y-m-d H:i:s', time() - 5)]);
        $this->artisan('calls:retry-recording-notes')->assertSuccessful();
    }

    #[Test]
    public function unlink_then_assign_to_another_ticket_writes_a_note_on_the_new_ticket(): void
    {
        $this->unlink();
        $this->assign(self::TICKET_B);

        $this->assertSame(1, $this->notesOn(self::TICKET_B));
        $this->assertSame(self::NEW_NOTE, $this->row()->freshdesk_note_id);
        $this->assertSame(self::TICKET_A, $this->row()->previous_ticket_id, 'Vẫn lưu Ticket cũ');
    }

    #[Test]
    public function unlink_then_assign_back_to_the_same_ticket_does_not_duplicate_the_note(): void
    {
        $this->unlink();
        $this->assign(self::TICKET_A);

        $this->assertSame(0, $this->notesOn(self::TICKET_A));
        $this->assertSame(self::NOTE_ON_A, $this->row()->freshdesk_note_id);
    }

    #[Test]
    public function assigning_the_current_ticket_again_does_not_duplicate_the_note(): void
    {
        $this->assign(self::TICKET_A);

        $this->assertSame(0, $this->notesOn(self::TICKET_A));
        $this->assertSame(self::NOTE_ON_A, $this->row()->freshdesk_note_id);
    }

    #[Test]
    public function a_note_rejected_after_unlink_and_assign_is_retried_on_the_new_ticket(): void
    {
        $this->controller->noteReplies = [self::NOTE_ERROR];
        $this->unlink();
        $this->assign(self::TICKET_B);
        $this->assertNull($this->row()->freshdesk_note_id, 'Không giữ mã Note của Ticket cũ');
        $this->assertSame('pending', $this->row()->recording_note_status);

        $this->runRetry();

        $this->assertSame(2, $this->notesOn(self::TICKET_B));
        $this->assertSame(self::NEW_NOTE, $this->row()->freshdesk_note_id);
    }

    #[Test]
    public function a_note_rejected_when_changing_ticket_directly_is_retried_on_the_new_ticket(): void
    {
        $this->controller->noteReplies = [self::NOTE_ERROR];
        $this->assign(self::TICKET_B);
        $this->assertSame('reassigned', $this->row()->status);
        $this->assertNull($this->row()->freshdesk_note_id, 'Không giữ mã Note của Ticket cũ');

        $this->runRetry();

        $this->assertSame(2, $this->notesOn(self::TICKET_B));
        $this->assertSame(self::NEW_NOTE, $this->row()->freshdesk_note_id);
    }

    #[Test]
    public function a_note_rejected_after_unlink_and_create_ticket_is_retried_on_the_new_ticket(): void
    {
        $this->controller->noteReplies = [self::NOTE_ERROR];
        $this->unlink();
        $response = $this->controller->createTicketAndAssign(Request::create('/', 'POST', [
            'call_uniqueid' => self::CALL, 'customer_phone' => self::PHONE, 'subject' => 'Thu nghiem', 'agent_extension' => '2000', 'groupId' => 1,
        ]));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $newTicket = (string) $this->row()->ticket_id;
        $this->assertNull($this->row()->freshdesk_note_id, 'Không giữ mã Note của Ticket cũ');

        $this->runRetry();

        $this->assertSame(2, $this->notesOn($newTicket));
        $this->assertSame(self::NEW_NOTE, $this->row()->freshdesk_note_id);
    }
}
