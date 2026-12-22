<?php

declare(strict_types=1);

namespace Tests\Feature\CtiAuth;

use App\Http\Middleware\CtiAppKey;
use App\Services\CtiAuth\BootstrapAdmin;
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
 * Admin mặc định theo CTI_BOOTSTRAP_ADMIN_EMAILS: chỉ gán quyền cho Agent đã có trong tenant của key, không tạo Agent (finding N3).
 */
final class BootstrapAdminTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'vcsadmin@viettel.com.vn';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_supervisor');
        // Agent hotdesk chưa chọn máy: đăng nhập không cần cấu hình SIP (phần SIP có test riêng ở MitekNativeTest)
        DB::table('freshdesk_config')->where('fd_userId', '1001')->update(['extension' => null]);
        $this->createLoginTables();
        config(['cti_auth.bootstrap_admin_emails' => [self::ADMIN_EMAIL]]);
        Http::fake();
    }

    #[Test]
    public function existing_agent_with_bootstrap_email_becomes_admin_on_login(): void
    {
        config(['cti_auth.bootstrap_admin_emails' => ['agent@example.test']]);
        $this->assertTrue(BootstrapAdmin::isBootstrapEmail(' AGENT@Example.test '));

        $response = $this->login('agent@example.test', '1001')->assertOk();

        $this->assertSame('cti_admin', $this->roleInToken($response));
        $this->assertSame('cti_admin', DB::table('cti_user_roles')->where('tenant_id', 1)->where('fd_user_id', '1001')->value('role_code'));
    }

    #[Test]
    public function bootstrap_email_is_not_promoted_when_the_tenant_already_has_an_admin(): void
    {
        DB::table('cti_user_roles')->insert(['tenant_id' => 1, 'fd_user_id' => '9001', 'role_code' => 'cti_admin']);
        config(['cti_auth.bootstrap_admin_emails' => ['agent@example.test']]);

        $response = $this->login('agent@example.test', '1001')->assertOk();

        $this->assertSame('cti_supervisor', $this->roleInToken($response), 'Tenant đã có Admin: không tự gán lại quyền Admin khi đăng nhập');
    }

    #[Test]
    public function bootstrap_always_switch_promotes_on_every_login_like_before(): void
    {
        DB::table('cti_user_roles')->insert(['tenant_id' => 1, 'fd_user_id' => '9001', 'role_code' => 'cti_admin']);
        config(['cti_auth.bootstrap_admin_emails' => ['agent@example.test'], 'cti_auth.bootstrap_always' => true]);

        $this->assertSame('cti_admin', $this->roleInToken($this->login('agent@example.test', '1001')->assertOk()));
    }

    #[Test]
    public function login_never_creates_an_agent_from_the_user_id_sent_by_the_client(): void
    {
        // Kể cả khi hệ thống chỉ có 1 tenant và bật công tắc khẩn: fd_userId do client khai nên không được dùng để tạo Agent (N3)
        DB::table('groups')->where('id', 2)->delete();
        config(['cti_auth.bootstrap_always' => true]);

        $this->login(self::ADMIN_EMAIL, '5555')->assertStatus(406)
            ->assertJsonPath('error.errors.info', 'Tài khoản chưa được cấu hình');

        $this->assertDatabaseMissing('freshdesk_config', ['fd_userId' => '5555']);
        $this->assertDatabaseMissing('cti_user_roles', ['fd_user_id' => '5555']);
    }

    #[Test]
    public function env_key_does_not_promote_an_agent_of_another_tenant(): void
    {
        // Key .env thuộc tenant 1; Agent mang email mặc định nằm ở tenant 2
        $this->insertAgent('5555', self::ADMIN_EMAIL, 2);

        $this->login(self::ADMIN_EMAIL, '5555')->assertStatus(406);

        $this->assertDatabaseMissing('cti_user_roles', ['fd_user_id' => '5555']);
    }

    #[Test]
    public function env_key_promotes_only_the_agent_row_of_its_configured_tenant(): void
    {
        // Cùng tài khoản có ở 2 tenant, key .env trỏ tenant 2: chỉ tenant 2 được gán Admin
        config(['cti_auth.app_key_tenant' => 2]);
        $this->insertAgent('5555', self::ADMIN_EMAIL, 1);
        $this->insertAgent('5555', self::ADMIN_EMAIL, 2);
        DB::table('group_hotline')->insert(['groupId' => 2, 'extensions' => '', 'queues' => '', 'queue_config' => '{}']);

        $response = $this->login(self::ADMIN_EMAIL, '5555')->assertOk();

        $this->assertSame('cti_admin', $this->roleInToken($response));
        $this->assertSame([2], DB::table('cti_user_roles')->where('fd_user_id', '5555')->pluck('tenant_id')->map(static fn ($id): int => (int) $id)->all());
    }

    #[Test]
    public function other_emails_keep_their_role(): void
    {
        $response = $this->login('agent@example.test', '1001')->assertOk();

        $this->assertSame('cti_supervisor', $this->roleInToken($response));
    }

    #[Test]
    public function admin_cannot_demote_bootstrap_admin_but_others_still_can_be_changed(): void
    {
        DB::table('freshdesk_config')->insert([
            'fd_userId' => '5555', 'fd_email' => self::ADMIN_EMAIL, 'fd_name' => 'VCS', 'groupId' => 1,
            'status' => 'active', 'type' => 'hotdesk', 'device' => 'webrtc',
        ]);
        $headers = $this->adminHeaders();

        $this->postJson('/api/v1/cti/users/update-role', ['fd_userId' => '5555', 'role_code' => 'cti_agent'], $headers)
            ->assertStatus(403);
        $this->postJson('/api/v1/cti/users/update-role', ['fd_userId' => '5555', 'role_code' => 'cti_admin'], $headers)
            ->assertOk();
        $this->postJson('/api/v1/cti/users/update-role', ['fd_userId' => '1001', 'role_code' => 'cti_agent'], $headers)
            ->assertOk();
        $this->assertSame('cti_agent', DB::table('cti_user_roles')->where('fd_user_id', '1001')->value('role_code'));
    }

    #[Test]
    public function empty_setting_means_no_bootstrap_admin(): void
    {
        config(['cti_auth.bootstrap_admin_emails' => []]);
        DB::table('groups')->where('id', 2)->delete();

        $this->login(self::ADMIN_EMAIL, '5555')->assertStatus(406);
        $this->assertDatabaseMissing('freshdesk_config', ['fd_userId' => '5555']);
    }

    private function insertAgent(string $userId, string $email, int $tenantId): void
    {
        DB::table('freshdesk_config')->insert([
            'fd_userId' => $userId, 'fd_email' => $email, 'fd_name' => 'VCS', 'groupId' => $tenantId,
            'status' => 'active', 'type' => 'hotdesk', 'device' => 'webrtc',
        ]);
    }

    private function login(string $email, string $userId): TestResponse
    {
        return $this->postJson('/api/v1/cti-auth/login', ['fd_email' => $email, 'fd_userId' => $userId], [
            CtiAppKey::HEADER => (string) config('cti_auth.app_key'),
        ]);
    }

    private function roleInToken(TestResponse $response): string
    {
        $claims = CtiAuthConfig::tokenService()->verify((string) $response->json('success.cti_auth.access_token'), CtiTokenService::TYPE_ACCESS);

        return (string) $claims['role'];
    }

    /**
     * @return array<string, string>
     */
    private function adminHeaders(): array
    {
        DB::table('freshdesk_config')->insert([
            'fd_userId' => '9001', 'fd_email' => 'other-admin@example.test', 'fd_name' => 'Admin', 'groupId' => 1,
            'status' => 'active', 'type' => 'hotdesk', 'device' => 'webrtc',
        ]);
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 2, 'gid' => 1, 'em' => 'other-admin@example.test', 'uid' => '9001', 'role' => 'cti_admin'])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }
}
