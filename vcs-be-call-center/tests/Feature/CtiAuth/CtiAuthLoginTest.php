<?php

declare(strict_types=1);

namespace Tests\Feature\CtiAuth;

use App\Http\Controllers\CtiAuthController;
use App\Http\Middleware\CtiAppKey;
use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\CtiAuth\CtiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Đăng nhập CTI tự dựng dữ liệu Agent (không còn gọi mibe). Phần cấu hình SIP có test riêng ở MitekNativeTest.
 */
final class CtiAuthLoginTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const LOGIN_URL = '/api/v1/cti-auth/login';

    private const REFRESH_URL = '/api/v1/cti-auth/refresh';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->createLoginTables();
        Http::fake();
    }

    #[Test]
    public function login_without_app_key_is_rejected(): void
    {
        $this->postJson(self::LOGIN_URL, ['fd_email' => 'agent@example.test', 'fd_userId' => '1001'])
            ->assertStatus(401);

        Http::assertNothingSent();
    }

    #[Test]
    public function login_returns_agent_data_with_cti_tokens_carrying_role_from_own_table_without_calling_out(): void
    {
        $this->seedHotdeskAgent('cti_supervisor');

        $response = $this->login(['api_key' => 'client-must-be-ignored'])
            ->assertOk()
            ->assertJsonPath('success.user.type', 'hotdesk')
            ->assertJsonPath('success.user.secret', 'tenant-1')
            ->assertDontSee('tenant-secret-1')
            ->assertJsonStructure(['success' => ['cti_auth' => ['access_token', 'expires_in', 'refresh_token', 'refresh_expires_in']]]);

        $claims = CtiAuthConfig::tokenService()->verify($response->json('success.cti_auth.access_token'), CtiTokenService::TYPE_ACCESS);
        $this->assertSame('cti_supervisor', $claims['role']);
        $this->assertSame(1, $claims['gid']);
        Http::assertNothingSent();
    }

    #[Test]
    public function login_is_rate_limited_per_account(): void
    {
        config(['cti_auth.login_max_attempts' => 2]);
        $this->seedHotdeskAgent();

        $this->login()->assertOk();
        $this->login()->assertOk();
        $this->login()->assertStatus(429);
    }

    #[Test]
    public function refresh_issues_new_access_token_and_rejects_disabled_account(): void
    {
        $this->seedHotdeskAgent();
        $refresh = $this->login()->assertOk()->json('success.cti_auth.refresh_token');

        $this->postJson(self::REFRESH_URL, [], [CtiAuthController::REFRESH_HEADER => $refresh])
            ->assertOk()
            ->assertJsonStructure(['data' => ['access_token', 'expires_in']]);

        DB::table('freshdesk_config')->update(['status' => 'disabled']);

        $this->postJson(self::REFRESH_URL, [], [CtiAuthController::REFRESH_HEADER => $refresh])
            ->assertStatus(401);
    }

    #[Test]
    public function refresh_rejects_access_token(): void
    {
        $this->seedTenantAndAgent();
        $access = CtiAuthConfig::tokenService()->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'a', 'uid' => '1001', 'role' => 'cti_agent'])['access_token'];

        $this->postJson(self::REFRESH_URL, [], [CtiAuthController::REFRESH_HEADER => $access])
            ->assertStatus(401);
    }

    /**
     * Agent hotdesk chưa chọn máy: đăng nhập không cần cấu hình SIP của tổng đài.
     */
    private function seedHotdeskAgent(string $role = 'cti_agent'): void
    {
        $this->seedTenantAndAgent($role);
        DB::table('freshdesk_config')->where('fd_userId', '1001')->update(['extension' => null]);
    }

    /**
     * @param  array<string, string>  $extra
     */
    private function login(array $extra = []): TestResponse
    {
        return $this->postJson(self::LOGIN_URL, ['fd_email' => 'agent@example.test', 'fd_userId' => '1001'] + $extra, [
            CtiAppKey::HEADER => (string) config('cti_auth.app_key'),
        ]);
    }
}
