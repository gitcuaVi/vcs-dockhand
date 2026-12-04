<?php

declare(strict_types=1);

namespace Tests\Feature\CtiAuth;

use App\Http\Middleware\CtiAppKey;
use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\CtiAuth\CtiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Finding A1 (phần 1) review DH01: app key theo tenant.
 * Key trong .env (CTI_APP_KEY) là key của tenant đầu tiên để app đang chạy không phải cấu hình lại;
 * tenant khác dùng key riêng cấp bằng lệnh cti:tenant-app-key. Key chỉ đăng nhập được người của đúng tenant.
 */
final class ReviewDh01AppKeyTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const LOGIN_URL = '/api/v1/cti-auth/login';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->createLoginTables();
        Http::fake();
        // Tenant 1: Agent 1001 (hotdesk chưa chọn máy). Tenant 2: Agent 2001.
        $this->seedTenantAndAgent();
        DB::table('freshdesk_config')->where('fd_userId', '1001')->update(['extension' => null]);
        DB::table('freshdesk_config')->insert([
            'fd_userId' => '2001', 'fd_email' => 'agent2@example.test', 'fd_name' => 'Agent T2', 'extension' => null,
            'groupId' => 2, 'status' => 'active', 'type' => 'hotdesk', 'device' => 'webrtc',
        ]);
        DB::table('group_hotline')->insert(['groupId' => 2, 'extensions' => '3000', 'queues' => '6000', 'queue_config' => '{}']);
    }

    private function login(string $email, string $userId, string $appKey): TestResponse
    {
        return $this->postJson(self::LOGIN_URL, ['fd_email' => $email, 'fd_userId' => $userId], [CtiAppKey::HEADER => $appKey]);
    }

    private function envKey(): string
    {
        return (string) config('cti_auth.app_key');
    }

    private function issueKey(int $tenantId): string
    {
        Artisan::call('cti:tenant-app-key', ['tenant' => $tenantId]);
        $this->assertSame(1, preg_match('/\b([0-9a-f]{64})\b/', Artisan::output(), $m), 'Lệnh phải in key mới');

        return $m[1];
    }

    #[Test]
    public function env_key_still_logs_in_first_tenant(): void
    {
        $this->login('agent@example.test', '1001', $this->envKey())->assertOk();
    }

    /** Tài khoản ở tenant khác: trả đúng như tài khoản không tồn tại (406 kiểu Mitek), không cấp token */
    private function assertDeniedAsUnknownAccount(TestResponse $response): void
    {
        $response->assertStatus(406)->assertJsonMissingPath('success.cti_auth');
    }

    #[Test]
    public function env_key_cannot_log_in_another_tenant(): void
    {
        $this->assertDeniedAsUnknownAccount($this->login('agent2@example.test', '2001', $this->envKey()));
    }

    #[Test]
    public function tenant_key_logs_in_only_its_own_tenant(): void
    {
        $key2 = $this->issueKey(2);

        $token = $this->login('agent2@example.test', '2001', $key2)->assertOk()->json('success.cti_auth.access_token');
        $this->assertSame(2, CtiAuthConfig::tokenService()->verify($token, CtiTokenService::TYPE_ACCESS)['gid']);

        $this->assertDeniedAsUnknownAccount($this->login('agent@example.test', '1001', $key2));
    }

    #[Test]
    public function reissuing_key_revokes_old_key(): void
    {
        $old = $this->issueKey(2);
        $new = $this->issueKey(2);

        $this->login('agent2@example.test', '2001', $old)->assertStatus(401);
        $this->login('agent2@example.test', '2001', $new)->assertOk();
    }

    #[Test]
    public function only_key_hash_is_stored(): void
    {
        $key = $this->issueKey(2);

        $stored = json_encode(DB::table('cti_tenant_app_keys')->get());
        $this->assertStringNotContainsString($key, (string) $stored);
        $this->assertStringContainsString(hash('sha256', $key), (string) $stored);
    }

    #[Test]
    public function wrong_key_is_rejected(): void
    {
        $this->issueKey(2);

        $this->login('agent2@example.test', '2001', str_repeat('a', 64))->assertStatus(401);
    }
}
