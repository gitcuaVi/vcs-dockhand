<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * POST /api/v1/cti-admin/retry-status/rearm-note: Admin kích hoạt lại Private Note đã hết lượt (failed) của một Ticket.
 * Route chỉ đặt lại trạng thái chờ, cron calls:retry-recording-notes mới là nơi gọi Freshdesk (giữ nguyên mọi rào của cron).
 */
final class RetryNoteRearmApiTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const URL = '/api/v1/cti-admin/retry-status/rearm-note';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_admin');
        $this->createAssociationsTable(withRetryColumns: true);
    }

    private function createAssociationsTable(bool $withRetryColumns): void
    {
        Schema::dropIfExists('call_ticket_associations');
        Schema::create('call_ticket_associations', function (Blueprint $t) use ($withRetryColumns): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(0);
            $t->string('call_uniqueid', 64);
            $t->string('ticket_id')->nullable();
            $t->string('customer_phone')->nullable();
            if ($withRetryColumns) {
                $t->string('recording_note_status', 16)->nullable();
                $t->unsignedSmallInteger('recording_note_attempts')->default(0);
                $t->dateTime('recording_note_next_at')->nullable();
                $t->text('recording_note_payload')->nullable();
                $t->string('recording_note_error', 255)->nullable();
            }
            $t->timestamps();
        });
    }

    private function headers(string $role = 'cti_admin', int $tenantId = 1): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => $tenantId, 'em' => 'ops@example.test', 'uid' => '1001', 'role' => $role])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }

    private function note(string $callId, string $status, array $override = []): int
    {
        return (int) DB::table('call_ticket_associations')->insertGetId($override + [
            'tenant_id' => 1, 'call_uniqueid' => $callId, 'ticket_id' => '777', 'customer_phone' => '0901234567',
            'recording_note_status' => $status, 'recording_note_attempts' => $status === 'failed' ? 6 : 2,
            'recording_note_next_at' => $status === 'pending' ? date('Y-m-d H:i:s', time() + 300) : null,
            'recording_note_payload' => json_encode(['groupId' => 1, 'note_body' => 'x']),
            'recording_note_error' => 'Freshdesk không nhận Note',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function row(int $id): object
    {
        return DB::table('call_ticket_associations')->where('id', $id)->first();
    }

    #[Test]
    public function only_admin_may_use_it(): void
    {
        $this->postJson(self::URL, ['ticket_id' => '777'])->assertStatus(401);
        $this->postJson(self::URL, ['ticket_id' => '777'], $this->headers('cti_agent'))->assertStatus(403);
        $this->postJson(self::URL, ['ticket_id' => '777'], $this->headers('cti_supervisor'))->assertStatus(403);
    }

    #[Test]
    public function rearms_the_failed_notes_of_the_ticket_so_the_cron_picks_them_up(): void
    {
        $id = $this->note('9999000060.1', 'failed');

        $response = $this->postJson(self::URL, ['ticket_id' => '777'], $this->headers())->assertOk();

        $response->assertJsonPath('code', 200)
            ->assertJsonPath('data.ticket_id', '777')
            ->assertJsonPath('data.rearmed', ['9999000060.1'])
            ->assertJsonPath('data.already_pending', []);
        $row = $this->row($id);
        $this->assertSame('pending', $row->recording_note_status);
        $this->assertSame(0, (int) $row->recording_note_attempts);
        $this->assertNull($row->recording_note_error);
        $this->assertLessThanOrEqual(date('Y-m-d H:i:s'), $row->recording_note_next_at, 'Đến giờ ngay, cron lượt tới sẽ xử lý');
        $this->assertNotEmpty($row->recording_note_payload);
    }

    #[Test]
    public function never_touches_other_tenants_other_tickets_or_finished_notes(): void
    {
        $otherTenant = $this->note('9999000061.1', 'failed', ['tenant_id' => 2]);
        $otherTicket = $this->note('9999000062.1', 'failed', ['ticket_id' => '888']);
        $created = $this->note('9999000063.1', 'created');
        $mine = $this->note('9999000064.1', 'failed');

        $this->postJson(self::URL, ['ticket_id' => '777'], $this->headers('cti_admin', 1))->assertOk()
            ->assertJsonPath('data.rearmed', ['9999000064.1']);

        $this->assertSame('failed', $this->row($otherTenant)->recording_note_status);
        $this->assertSame('failed', $this->row($otherTicket)->recording_note_status);
        $this->assertSame('created', $this->row($created)->recording_note_status);
        $this->assertSame('pending', $this->row($mine)->recording_note_status);
    }

    #[Test]
    public function a_ticket_of_another_tenant_is_simply_not_found(): void
    {
        $this->note('9999000065.1', 'failed', ['tenant_id' => 2]);

        $this->postJson(self::URL, ['ticket_id' => '777'], $this->headers('cti_admin', 1))->assertStatus(404)
            ->assertJsonPath('code', 404);
    }

    #[Test]
    public function a_note_that_is_already_waiting_is_reported_and_left_alone(): void
    {
        $id = $this->note('9999000066.1', 'pending');

        $this->postJson(self::URL, ['ticket_id' => '777'], $this->headers())->assertOk()
            ->assertJsonPath('data.rearmed', [])
            ->assertJsonPath('data.already_pending', ['9999000066.1']);
        $this->assertSame(2, (int) $this->row($id)->recording_note_attempts);
    }

    #[Test]
    public function calling_it_twice_is_safe(): void
    {
        $id = $this->note('9999000067.1', 'failed');

        $this->postJson(self::URL, ['ticket_id' => '777'], $this->headers())->assertOk()->assertJsonPath('data.rearmed', ['9999000067.1']);
        $this->postJson(self::URL, ['ticket_id' => '777'], $this->headers())->assertOk()
            ->assertJsonPath('data.rearmed', [])
            ->assertJsonPath('data.already_pending', ['9999000067.1']);
        $this->assertSame('pending', $this->row($id)->recording_note_status);
    }

    #[Test]
    public function can_be_narrowed_to_one_call(): void
    {
        $a = $this->note('9999000068.1', 'failed');
        $b = $this->note('9999000069.1', 'failed');

        $this->postJson(self::URL, ['ticket_id' => '777', 'call_uniqueid' => '9999000069.1'], $this->headers())->assertOk()
            ->assertJsonPath('data.rearmed', ['9999000069.1']);

        $this->assertSame('failed', $this->row($a)->recording_note_status);
        $this->assertSame('pending', $this->row($b)->recording_note_status);
    }

    #[Test]
    public function too_many_matching_rows_ask_for_a_narrower_request_and_change_nothing(): void
    {
        $first = 0;
        for ($i = 0; $i <= 20; $i++) {
            $id = $this->note(sprintf('99991%04d.1', $i), 'failed');
            $first = $first ?: $id;
        }

        $this->postJson(self::URL, ['ticket_id' => '777'], $this->headers())->assertStatus(422)
            ->assertJsonPath('code', 422);

        $this->assertSame('failed', $this->row($first)->recording_note_status);
    }

    #[Test]
    public function validates_the_input(): void
    {
        $this->postJson(self::URL, [], $this->headers())->assertStatus(422);
        $this->postJson(self::URL, ['ticket_id' => 'abc'], $this->headers())->assertStatus(422);
        $this->postJson(self::URL, ['ticket_id' => '777; drop table'], $this->headers())->assertStatus(422);
        $this->postJson(self::URL, ['ticket_id' => str_repeat('9', 30)], $this->headers())->assertStatus(422);
    }

    #[Test]
    public function a_malformed_call_id_is_stopped_by_the_shared_input_guard(): void
    {
        // CtiInputGuard (cti.input) kiểm định dạng call_uniqueid cho mọi route CTI và trả 400 trước khi tới controller
        $id = $this->note('9999000070.1', 'failed');

        $this->postJson(self::URL, ['ticket_id' => '777', 'call_uniqueid' => 'khong-hop-le'], $this->headers())->assertStatus(400);

        $this->assertSame('failed', $this->row($id)->recording_note_status);
    }

    #[Test]
    public function says_so_when_the_tracking_columns_do_not_exist_yet(): void
    {
        $this->createAssociationsTable(withRetryColumns: false);

        $this->postJson(self::URL, ['ticket_id' => '777'], $this->headers())->assertStatus(409)
            ->assertJsonPath('code', 409);
    }

    #[Test]
    public function is_limited_to_ten_calls_a_minute_per_account(): void
    {
        $headers = $this->headers();
        for ($i = 1; $i <= 10; $i++) {
            $this->postJson(self::URL, ['ticket_id' => '777'], $headers)->assertStatus(404);
        }

        $this->postJson(self::URL, ['ticket_id' => '777'], $headers)->assertStatus(429)->assertJsonPath('code', 429);
        // Route xem trạng thái có hạn mức riêng, không bị ảnh hưởng
        $this->getJson('/api/v1/cti-admin/retry-status', $headers)->assertOk();
    }
}
