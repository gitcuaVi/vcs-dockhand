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
 * GET /api/v1/cti-admin/retry-status: Admin xem trạng thái thử lại Ticket cuộc nhỡ / Private Note và log cảnh báo
 * của cron qua API (không cần vào hạ tầng). Chỉ Admin, chỉ dữ liệu của tenant trong token, không lộ số khách.
 */
final class RetryStatusApiTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const URL = '/api/v1/cti-admin/retry-status';

    private const PHONE = '0901234567';

    private string $logDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_admin');
        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(0);
            $t->string('call_uniqueid', 64);
            $t->string('ticket_id')->nullable();
            $t->string('customer_phone')->nullable();
            $t->string('recording_note_status', 16)->nullable();
            $t->unsignedSmallInteger('recording_note_attempts')->default(0);
            $t->dateTime('recording_note_next_at')->nullable();
            $t->text('recording_note_payload')->nullable();
            $t->string('recording_note_error', 255)->nullable();
            $t->string('missed_ticket_status', 16)->nullable();
            $t->unsignedSmallInteger('missed_ticket_attempts')->default(0);
            $t->dateTime('missed_ticket_next_at')->nullable();
            $t->string('missed_ticket_error', 255)->nullable();
            $t->timestamps();
        });
        $this->logDir = sys_get_temp_dir().'/retry_api_'.uniqid();
        mkdir($this->logDir);
        config(['logging.channels.missed_ticket_alerts.path' => $this->logDir.'/missed-ticket.log']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->logDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->logDir);
        parent::tearDown();
    }

    private function headers(string $role = 'cti_admin', int $tenantId = 1): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => $tenantId, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => $role])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }

    private function row(string $callId, array $values = [], int $tenantId = 1): void
    {
        DB::table('call_ticket_associations')->insert($values + [
            'tenant_id' => $tenantId, 'call_uniqueid' => $callId, 'customer_phone' => self::PHONE,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function pendingTicket(string $callId, int $tenantId = 1): void
    {
        $this->row($callId, ['missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 3, 'missed_ticket_next_at' => date('Y-m-d H:i:s', time() + 90), 'missed_ticket_error' => 'HTTP 500'], $tenantId);
    }

    private function writeLog(array $lines): void
    {
        file_put_contents($this->logDir.'/missed-ticket-'.date('Y-m-d').'.log', implode("\n", $lines)."\n");
    }

    #[Test]
    public function only_admin_may_read_it(): void
    {
        $this->getJson(self::URL, $this->headers('cti_agent'))->assertStatus(403);
        $this->getJson(self::URL, $this->headers('cti_supervisor'))->assertStatus(403);
        $this->getJson(self::URL)->assertStatus(401);
        $this->getJson(self::URL, $this->headers())->assertOk();
    }

    #[Test]
    public function returns_status_rows_totals_and_the_schedule(): void
    {
        $this->pendingTicket('9999000070.1');
        $this->row('9999000071.1', ['ticket_id' => '777', 'recording_note_status' => 'pending', 'recording_note_attempts' => 2, 'recording_note_next_at' => date('Y-m-d H:i:s', time() + 30), 'recording_note_error' => 'Freshdesk giới hạn số lệnh gọi (429)']);

        $response = $this->getJson(self::URL, $this->headers())->assertOk();

        $response->assertJsonPath('code', 200)
            ->assertJsonPath('data.max_retries', 6)
            ->assertJsonPath('data.schedule_seconds', [30, 60, 120, 240, 480, 960])
            ->assertJsonPath('data.items.ticket.totals.pending', 1)
            ->assertJsonPath('data.items.ticket.rows.0.call_uniqueid', '9999000070.1')
            ->assertJsonPath('data.items.ticket.rows.0.status', 'pending')
            ->assertJsonPath('data.items.ticket.rows.0.retries_used', 2)
            ->assertJsonPath('data.items.ticket.rows.0.error', 'HTTP 500')
            ->assertJsonPath('data.items.note.rows.0.call_uniqueid', '9999000071.1')
            ->assertJsonPath('data.items.note.rows.0.retries_used', 2)
            ->assertJsonPath('data.items.note.rows.0.error', 'Freshdesk giới hạn số lệnh gọi (429)');
        $this->assertNotEmpty($response->json('data.items.ticket.rows.0.next_at'));
    }

    #[Test]
    public function totals_are_always_an_object_even_when_empty(): void
    {
        $empty = (string) $this->getJson(self::URL, $this->headers())->assertOk()->getContent();
        $this->assertStringContainsString('"totals":{}', $empty);
        $this->assertStringNotContainsString('"totals":[]', $empty);

        $this->pendingTicket('9999000069.1');
        $filled = (string) $this->getJson(self::URL.'?type=ticket', $this->headers())->assertOk()->getContent();
        $this->assertStringContainsString('"totals":{"pending":1}', $filled);
    }

    #[Test]
    public function only_shows_rows_of_the_tenant_in_the_token(): void
    {
        $this->pendingTicket('9999000072.1', 1);
        $this->pendingTicket('9999000073.1', 2);

        $body = $this->getJson(self::URL, $this->headers('cti_admin', 1))->assertOk()->json();

        $ids = array_column($body['data']['items']['ticket']['rows'], 'call_uniqueid');
        $this->assertSame(['9999000072.1'], $ids);
        $this->assertSame(1, $body['data']['items']['ticket']['totals']['pending']);
    }

    #[Test]
    public function never_returns_the_customer_phone_number(): void
    {
        $this->pendingTicket('9999000074.1');

        $this->assertStringNotContainsString(self::PHONE, (string) $this->getJson(self::URL.'?status=all', $this->headers())->assertOk()->getContent());
    }

    #[Test]
    public function phone_numbers_inside_the_stored_error_text_are_masked_too(): void
    {
        // Freshdesk đôi khi nhắc số điện thoại trong thông báo lỗi (ví dụ trùng Contact)
        $this->row('9999000084.1', ['missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 2, 'missed_ticket_next_at' => date('Y-m-d H:i:s', time() + 60), 'missed_ticket_error' => 'HTTP 409: phone '.self::PHONE.' has already been taken']);
        $this->row('9999000085.1', ['ticket_id' => '5', 'recording_note_status' => 'pending', 'recording_note_attempts' => 1, 'recording_note_next_at' => date('Y-m-d H:i:s', time() + 60), 'recording_note_error' => 'Loi so +84901234567 sai']);

        $content = (string) $this->getJson(self::URL, $this->headers())->assertOk()->getContent();

        $this->assertStringNotContainsString(self::PHONE, $content);
        $this->assertStringNotContainsString('84901234567', $content);
        $this->assertStringContainsString('*******567', $content, 'Vẫn giữ 3 số cuối để đối chiếu');
        $this->assertStringContainsString('has already been taken', $content, 'Phần còn lại của thông báo lỗi giữ nguyên');
    }

    #[Test]
    public function masking_stays_on_for_the_api_even_when_the_log_masking_switch_is_off(): void
    {
        config(['app.log_mask_phone' => false]);
        $this->row('9999000086.1', ['missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 2, 'missed_ticket_next_at' => date('Y-m-d H:i:s', time() + 60), 'missed_ticket_error' => 'phone '.self::PHONE.' trung']);
        $this->writeLog(['cuoc 9999000086.1 so '.self::PHONE.' loi']);

        $content = (string) $this->getJson(self::URL.'?log_lines=10', $this->headers())->assertOk()->getContent();

        $this->assertStringNotContainsString(self::PHONE, $content);
        $this->assertStringContainsString('*******567', $content);
    }

    #[Test]
    public function filters_by_type_status_and_window(): void
    {
        $this->pendingTicket('9999000075.1');
        $this->row('9999000076.1', ['missed_ticket_status' => 'failed', 'missed_ticket_attempts' => 7]);
        $this->row('9999000077.1', ['ticket_id' => '9', 'recording_note_status' => 'pending', 'recording_note_attempts' => 1, 'recording_note_next_at' => date('Y-m-d H:i:s', time() + 30)]);
        $this->row('9999000078.1', ['missed_ticket_status' => 'failed', 'missed_ticket_attempts' => 7, 'updated_at' => date('Y-m-d H:i:s', time() - 5 * 86400)]);

        $onlyFailed = $this->getJson(self::URL.'?type=ticket&status=failed', $this->headers())->assertOk()->json('data.items');
        $this->assertSame(['ticket'], array_keys($onlyFailed));
        $this->assertSame(['9999000076.1'], array_column($onlyFailed['ticket']['rows'], 'call_uniqueid'));

        $wide = $this->getJson(self::URL.'?type=ticket&status=failed&hours=240', $this->headers())->assertOk()->json('data.items.ticket.rows');
        $this->assertCount(2, $wide);
    }

    #[Test]
    public function rejects_unknown_filters_and_out_of_range_numbers(): void
    {
        $this->getJson(self::URL.'?type=abc', $this->headers())->assertStatus(422);
        $this->getJson(self::URL.'?status=abc', $this->headers())->assertStatus(422);
        $this->getJson(self::URL.'?hours=0', $this->headers())->assertStatus(422);
        $this->getJson(self::URL.'?limit=100000', $this->headers())->assertStatus(422);
        $this->getJson(self::URL.'?log_lines=100000', $this->headers())->assertStatus(422);
    }

    #[Test]
    public function log_lines_are_only_included_when_asked_for(): void
    {
        $this->pendingTicket('9999000079.1');
        $this->writeLog(['[2026-12-16 10:00:00] local.WARNING: Tạo Ticket cuộc nhỡ 9999000079.1 lỗi (lần 1/7)']);

        $this->getJson(self::URL, $this->headers())->assertOk()->assertJsonMissingPath('data.log');
        $this->getJson(self::URL.'?log_lines=20', $this->headers())->assertOk()
            ->assertJsonPath('data.log.lines.0', '[2026-12-16 10:00:00] local.WARNING: Tạo Ticket cuộc nhỡ 9999000079.1 lỗi (lần 1/7)');
    }

    #[Test]
    public function log_lines_of_other_tenants_and_unrelated_calls_are_left_out(): void
    {
        $this->pendingTicket('9999000080.1', 1);
        $this->pendingTicket('9999000081.1', 2);
        $this->writeLog([
            'line cua tenant 1 cuoc 9999000080.1 loi',
            'line cua tenant 2 cuoc 9999000081.1 loi',
            'line khong lien quan cuoc 1111111111.1',
        ]);

        $lines = $this->getJson(self::URL.'?log_lines=50', $this->headers('cti_admin', 1))->assertOk()->json('data.log.lines');

        $this->assertSame(['line cua tenant 1 cuoc 9999000080.1 loi'], $lines);
    }

    #[Test]
    public function log_keeps_the_newest_lines_in_order_and_hides_phone_numbers(): void
    {
        $this->pendingTicket('9999000082.1');
        $this->writeLog([
            'cuoc 9999000082.1 lan 1',
            'cuoc 9999000082.1 lan 2 so '.self::PHONE,
            'cuoc 9999000082.1 lan 3',
        ]);

        $lines = $this->getJson(self::URL.'?log_lines=2', $this->headers())->assertOk()->json('data.log.lines');

        $this->assertSame(['cuoc 9999000082.1 lan 2 so *******567', 'cuoc 9999000082.1 lan 3'], $lines);
    }

    #[Test]
    public function allows_sixty_requests_a_minute_then_answers_429_with_retry_after(): void
    {
        $headers = $this->headers();
        for ($i = 1; $i <= 60; $i++) {
            $this->getJson(self::URL, $headers)->assertOk();
        }

        $blocked = $this->getJson(self::URL, $headers)->assertStatus(429);

        $blocked->assertJsonPath('code', 429);
        $this->assertStringContainsString('thử lại sau', (string) $blocked->json('message'));
        $this->assertGreaterThan(0, (int) $blocked->headers->get('Retry-After'));
    }

    #[Test]
    public function the_limit_belongs_to_this_api_only(): void
    {
        $headers = $this->headers();
        for ($i = 1; $i <= 61; $i++) {
            $this->getJson(self::URL, $headers);
        }
        $this->getJson(self::URL, $headers)->assertStatus(429);

        // Route khác của cùng tài khoản không bị ảnh hưởng
        $this->postJson('/api/v1/cti/my-permissions', [], $headers)->assertStatus(200);
    }

    #[Test]
    public function each_tenant_has_its_own_budget(): void
    {
        $tenantOne = $this->headers('cti_admin', 1);
        for ($i = 1; $i <= 61; $i++) {
            $this->getJson(self::URL, $tenantOne);
        }
        $this->getJson(self::URL, $tenantOne)->assertStatus(429);

        $this->getJson(self::URL, $this->headers('cti_admin', 2))->assertOk();
    }

    #[Test]
    public function requests_that_are_not_allowed_do_not_use_up_the_admin_budget(): void
    {
        for ($i = 1; $i <= 70; $i++) {
            $this->getJson(self::URL, $this->headers('cti_agent'))->assertStatus(403);
        }

        $this->getJson(self::URL, $this->headers())->assertOk();
    }

    #[Test]
    public function missing_log_file_gives_an_empty_list_not_an_error(): void
    {
        $this->pendingTicket('9999000083.1');

        $this->getJson(self::URL.'?log_lines=20', $this->headers())->assertOk()->assertJsonPath('data.log.lines', []);
    }
}
