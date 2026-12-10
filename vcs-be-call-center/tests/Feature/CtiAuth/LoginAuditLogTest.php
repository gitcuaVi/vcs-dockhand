<?php

declare(strict_types=1);

namespace Tests\Feature\CtiAuth;

use App\Http\Middleware\CtiAppKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Finding A1 (review DH01 vòng 2): ghi log đăng nhập để người vận hành phát hiện bất thường.
 * Không ghi IP / trình duyệt vì mọi yêu cầu đăng nhập đi qua máy chủ Freshdesk (invokeTemplate).
 */
final class LoginAuditLogTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->createMitekTables();
        $this->createLoginTables();
        $this->seedTenantAndAgent('cti_agent');
        DB::table('freshdesk_config')->where('fd_userId', '1001')->update(['extension' => null]);
        Http::fake();
    }

    private function login(): TestResponse
    {
        return $this->postJson('/api/v1/cti-auth/login', ['fd_email' => 'agent@example.test', 'fd_userId' => '1001'], [
            CtiAppKey::HEADER => (string) config('cti_auth.app_key'),
        ]);
    }

    private function makeAdmin(): void
    {
        DB::table('cti_user_roles')->where('fd_user_id', '1001')->update(['role_code' => 'cti_admin']);
    }

    #[Test]
    public function successful_login_logs_user_id_role_and_key_type(): void
    {
        Log::spy();

        $this->login()->assertOk();

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => $message === '[CtiAuth] login'
            && ($context['fd_userId'] ?? null) === '1001' && ($context['role'] ?? null) === 'cti_agent' && ($context['app_key'] ?? null) === 'env')->once();
    }

    #[Test]
    public function admin_first_login_is_warned_once(): void
    {
        $this->makeAdmin();
        Log::spy();

        $this->login()->assertOk();
        $this->login()->assertOk();

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'ADMIN ĐĂNG NHẬP LẦN ĐẦU'))->once();
    }

    #[Test]
    public function agent_first_login_is_not_warned(): void
    {
        Log::spy();

        $this->login()->assertOk();

        Log::shouldNotHaveReceived('warning');
    }

    #[Test]
    public function clearing_the_cache_warns_again_for_the_same_admin(): void
    {
        $this->makeAdmin();
        Log::spy();
        $this->login()->assertOk();

        Cache::flush();
        $this->login()->assertOk();

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'ADMIN ĐĂNG NHẬP LẦN ĐẦU'))->twice();
    }

    #[Test]
    public function rate_limited_login_is_logged(): void
    {
        config(['cti_auth.login_max_attempts' => 1]);
        Log::spy();

        $this->login()->assertOk();
        $this->login()->assertStatus(429);

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'ĐĂNG NHẬP BỊ GIỚI HẠN'))->once();
    }
}
