<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Mỗi tài khoản chỉ một nơi giữ Softphone (POST /api/v1/agent-status/session-check).
 * Lỗi 28/11/2026: đang OFFLINE mà có cuộc gọi, gác máy xong Softphone ghi OFFLINE -> tự sinh mã phiên mới -> xin quyền
 * cho mã mới bị từ chối vì mã cũ của chính nó còn "bận" -> tự nhường, hủy đăng ký SIP.
 */
final class SoftphoneSessionTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const OLD_KEY = '2000-oldkey-aaaaaa';

    private const NEW_KEY = '2000-newkey-bbbbbb';

    private const OTHER_PLACE_KEY = '2000-other-cccccc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent();
        // Bảng tạo bằng SQL patch trên DB thật, test dựng lại các cột API ghi trạng thái dùng
        Schema::create('agent_status_logs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->string('fd_user_id', 64);
            $t->string('agent_name', 128)->nullable();
            $t->string('extension', 32);
            $t->string('hotdesk_session_key', 64);
            $t->string('status', 32);
            $t->string('reason_name', 128)->nullable();
            $t->string('reason_note', 255)->nullable();
            $t->string('call_id', 64)->nullable();
            $t->dateTime('started_at');
            $t->dateTime('ended_at')->nullable();
            $t->unsignedInteger('duration_seconds')->nullable();
            $t->dateTime('last_seen_at')->nullable();
        });
    }

    #[Test]
    public function same_place_rotating_key_after_busy_call_keeps_softphone(): void
    {
        // Nơi này đang giữ và vừa báo "bận" (đang trong cuộc gọi)
        $this->check(self::OLD_KEY, ['claim' => true])->assertJsonPath('data.is_owner', true);
        $this->check(self::OLD_KEY, ['busy' => true])->assertJsonPath('data.is_owner', true);

        // Gác máy, ghi OFFLINE -> mã mới, xin quyền kèm mã cũ của chính nó
        $this->check(self::NEW_KEY, ['claim' => true, 'previous_session_key' => self::OLD_KEY])
            ->assertJsonPath('data.is_owner', true)
            ->assertJsonPath('data.owner_busy', false);

        // Mã mới là nơi giữ; mã cũ không còn giữ
        $this->check(self::NEW_KEY)->assertJsonPath('data.is_owner', true);
        $this->check(self::OLD_KEY)->assertJsonPath('data.is_owner', false);
    }

    #[Test]
    public function other_place_cannot_take_over_while_owner_is_busy(): void
    {
        $this->check(self::OLD_KEY, ['claim' => true]);
        $this->check(self::OLD_KEY, ['busy' => true]);

        $this->check(self::OTHER_PLACE_KEY, ['claim' => true])
            ->assertJsonPath('data.is_owner', false)
            ->assertJsonPath('data.owner_busy', true);
        $this->check(self::OLD_KEY)->assertJsonPath('data.is_owner', true);
    }

    #[Test]
    public function wrong_previous_key_does_not_bypass_busy_owner(): void
    {
        $this->check(self::OLD_KEY, ['claim' => true]);
        $this->check(self::OLD_KEY, ['busy' => true]);

        $this->check(self::OTHER_PLACE_KEY, ['claim' => true, 'previous_session_key' => 'doan-sai-ma'])
            ->assertJsonPath('data.is_owner', false);
        $this->check(self::OLD_KEY)->assertJsonPath('data.is_owner', true);
    }

    #[Test]
    public function peek_with_previous_key_never_takes_ownership(): void
    {
        $this->check(self::OLD_KEY, ['claim' => true]);

        $this->check(self::NEW_KEY, ['peek' => true, 'previous_session_key' => self::OLD_KEY])
            ->assertJsonPath('data.is_owner', false);
        $this->check(self::OLD_KEY)->assertJsonPath('data.is_owner', true);
    }

    #[Test]
    public function owner_logging_offline_after_call_frees_softphone_even_without_previous_key(): void
    {
        // QA 29/11/2026 13:34: 2001 OFFLINE gọi ra, gác máy -> ghi OFFLINE -> mã mới xin quyền KHÔNG kèm mã cũ
        // (trình duyệt chạy JS cũ). Trước đây bị từ chối vì mã cũ còn "bận" -> Softphone tự hủy đăng ký SIP.
        $this->check(self::OLD_KEY, ['claim' => true]);
        $this->check(self::OLD_KEY, ['busy' => true]);

        $this->logStatus(self::OLD_KEY, 'OFFLINE')->assertJsonPath('code', 200);

        $this->check(self::NEW_KEY, ['claim' => true])
            ->assertJsonPath('data.is_owner', true)
            ->assertJsonPath('data.owner_busy', false);
    }

    #[Test]
    public function owner_logging_non_offline_status_stays_busy_for_other_places(): void
    {
        // Ghi trạng thái khác OFFLINE (đang gọi) không làm nơi khác giành được Softphone
        $this->check(self::OLD_KEY, ['claim' => true]);
        $this->check(self::OLD_KEY, ['busy' => true]);

        $this->logStatus(self::OLD_KEY, 'IN_CALL')->assertJsonPath('code', 200);

        $this->check(self::OTHER_PLACE_KEY, ['claim' => true])
            ->assertJsonPath('data.is_owner', false)
            ->assertJsonPath('data.owner_busy', true);
    }

    #[Test]
    public function offline_logged_by_non_owner_does_not_free_busy_owner(): void
    {
        $this->check(self::OLD_KEY, ['claim' => true]);
        $this->check(self::OLD_KEY, ['busy' => true]);

        // Nơi khác (không giữ Softphone) ghi OFFLINE bị từ chối, nơi giữ vẫn bận
        $this->logStatus(self::OTHER_PLACE_KEY, 'OFFLINE')->assertStatus(409);

        $this->check(self::NEW_KEY, ['claim' => true])->assertJsonPath('data.is_owner', false);
    }

    #[Test]
    public function owner_changes_and_refused_claims_are_logged_so_a_place_that_keeps_reclaiming_can_be_traced(): void
    {
        $messages = [];
        Log::listen(static function ($event) use (&$messages): void {
            if (str_contains((string) $event->message, '[SoftphoneSession]')) {
                $messages[] = (string) $event->message;
            }
        });

        $this->check(self::OLD_KEY, ['claim' => true]);
        $this->check(self::OLD_KEY);
        $this->assertCount(1, $messages, 'nơi đang giữ báo định kỳ không sinh thêm dòng');
        $this->assertStringContainsString('chưa có -> '.self::OLD_KEY, $messages[0]);

        $this->check(self::OTHER_PLACE_KEY, ['claim' => true]);
        $this->assertCount(2, $messages);
        $this->assertStringContainsString(self::OLD_KEY.' -> '.self::OTHER_PLACE_KEY, $messages[1]);

        $this->check(self::OTHER_PLACE_KEY, ['busy' => true]);
        $this->check(self::OLD_KEY, ['claim' => true]);
        $this->assertCount(3, $messages);
        $this->assertStringContainsString('Từ chối giành quyền của '.self::OLD_KEY, $messages[2]);
        $this->assertStringContainsString('chủ đang bận', $messages[2]);
    }

    #[Test]
    public function other_place_can_take_over_when_owner_is_idle(): void
    {
        $this->check(self::OLD_KEY, ['claim' => true]);

        $this->check(self::OTHER_PLACE_KEY, ['claim' => true])->assertJsonPath('data.is_owner', true);
        $this->check(self::OLD_KEY)->assertJsonPath('data.is_owner', false);
    }

    #[Test]
    public function heartbeat_stores_last_seen_on_the_open_status_row_at_most_once_a_minute(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11 08:00:00'));
        $this->check(self::OLD_KEY, ['claim' => true]);
        $this->logStatus(self::OLD_KEY, 'AVAILABLE')->assertJsonPath('code', 200);
        $this->assertNull($this->lastSeen());

        // Lần báo đầu sau khi đã có dòng trạng thái mở: ghi mốc
        $this->check(self::OLD_KEY);
        $this->assertSame('2026-12-11 08:00:00', $this->lastSeen());

        // 30 giây sau: trong khoảng giới hạn, không ghi lại
        Carbon::setTestNow(Carbon::parse('2026-12-11 08:00:30'));
        $this->check(self::OLD_KEY);
        $this->assertSame('2026-12-11 08:00:00', $this->lastSeen());

        // Quá một phút: ghi mốc mới
        Carbon::setTestNow(Carbon::parse('2026-12-11 08:01:10'));
        $this->check(self::OLD_KEY);
        $this->assertSame('2026-12-11 08:01:10', $this->lastSeen());
        Carbon::setTestNow();
    }

    #[Test]
    public function heartbeat_still_succeeds_when_the_table_has_no_last_seen_column(): void
    {
        Schema::table('agent_status_logs', function (Blueprint $t): void {
            $t->dropColumn('last_seen_at');
        });

        $this->check(self::OLD_KEY, ['claim' => true])->assertJsonPath('data.is_owner', true);
    }

    private function lastSeen(): ?string
    {
        $value = DB::table('agent_status_logs')->where('hotdesk_session_key', self::OLD_KEY)->value('last_seen_at');

        return $value === null ? null : (string) $value;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function check(string $sessionKey, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/agent-status/session-check', array_merge([
            'fd_user_id' => '1001',
            'hotdesk_session_key' => $sessionKey,
        ], $extra), $this->headers())->assertOk();
    }

    private function logStatus(string $sessionKey, string $status): TestResponse
    {
        return $this->postJson('/api/v1/agent-status/log', [
            'fd_user_id' => '1001',
            'extension' => '2000',
            'hotdesk_session_key' => $sessionKey,
            'status' => $status,
        ], $this->headers());
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_agent'])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }
}
