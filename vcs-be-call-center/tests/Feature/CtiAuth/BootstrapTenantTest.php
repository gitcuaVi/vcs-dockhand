<?php

declare(strict_types=1);

namespace Tests\Feature\CtiAuth;

use App\Http\Middleware\CtiAppKey;
use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\CtiAuth\CtiTokenService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TenantAdminTest;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Môi trường trống: Admin mặc định đăng nhập lần đầu thì tự tạo tenant tối thiểu (tài liệu 39 mục 3.2).
 */
final class BootstrapTenantTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'vcsadmin@viettel.com.vn';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent();
        TenantAdminTest::createTenantTables();
        Schema::create('group_config', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            $t->text('list_extension_webrtc')->nullable();
            $t->text('list_extension_softphone')->nullable();
        });
        Schema::create('group_context_did', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('did');
            $t->string('type');
            $t->string('status');
        });
        // Môi trường trống: chưa có tenant, chưa có Agent
        DB::table('groups')->delete();
        DB::table('group_hotline')->delete();
        DB::table('freshdesk_config')->delete();
        config([
            'cti_auth.bootstrap_admin_emails' => [self::ADMIN_EMAIL],
            'cti_auth.bootstrap_tenant_name' => 'Tenant VCS',
        ]);
        Http::fake();
    }

    #[Test]
    public function first_login_creates_minimal_tenant_agent_and_admin(): void
    {
        $response = $this->login('5555')->assertOk()->assertJsonPath('success.user.type', 'hotdesk');

        $tenant = DB::table('groups')->first();
        $this->assertSame('Tenant VCS', $tenant->groupName);
        $this->assertSame(32, strlen((string) $tenant->secret));
        $this->assertSame(['active', 'enable'], [$tenant->status, $tenant->api_status]);
        $this->assertSame(1, DB::table('group_hotline')->where('groupId', $tenant->id)->count());
        $this->assertSame((int) $tenant->id, (int) DB::table('freshdesk_config')->where('fd_userId', '5555')->value('groupId'));
        $claims = CtiAuthConfig::tokenService()->verify((string) $response->json('success.cti_auth.access_token'), CtiTokenService::TYPE_ACCESS);
        $this->assertSame('cti_admin', $claims['role']);
        $this->assertSame((int) $tenant->id, $claims['gid']);
        $this->assertSame(1, DB::table('data_history')->where('action', 'insert')->where('action_type', 'group')->count());
        $this->assertSame(['LUNCH', 'WC', 'MEETING', 'TRAINING', 'ACW', 'OTHER'], DB::table('cti_aux_reasons')->where('tenant_id', $tenant->id)->orderBy('sort_order')->pluck('reason_code')->all());

        // Admin vào được tab cấu hình ngay, tab báo các mục còn thiếu
        $this->getJson('/api/v1/cti-admin/tenant', ['Authorization' => 'Bearer '.$response->json('success.cti_auth.access_token')])
            ->assertOk()->assertJsonPath('data.general.group_name', 'Tenant VCS')
            ->assertJsonFragment(['Freshdesk (domain, API key)']);
    }

    #[Test]
    public function second_bootstrap_admin_joins_existing_tenant_only_with_the_emergency_switch(): void
    {
        // Mặc định (finding A1/N3) Admin mặc định thứ hai KHÔNG được tự tạo khi tenant đã có Admin; công tắc khẩn quay về hành vi cũ
        config(['cti_auth.bootstrap_admin_emails' => [self::ADMIN_EMAIL, 'quan.le@example.test'], 'cti_auth.bootstrap_always' => true]);
        $this->login('5555')->assertOk();
        $this->postJson('/api/v1/cti-auth/login', ['fd_email' => 'quan.le@example.test', 'fd_userId' => '6666'], [
            CtiAppKey::HEADER => (string) config('cti_auth.app_key'),
        ])->assertOk();

        $this->assertSame(1, DB::table('groups')->count());
        $this->assertSame(2, DB::table('cti_user_roles')->where('role_code', 'cti_admin')->count());
    }

    #[Test]
    public function second_bootstrap_email_is_not_created_once_the_tenant_has_an_admin(): void
    {
        config(['cti_auth.bootstrap_admin_emails' => [self::ADMIN_EMAIL, 'quan.le@example.test']]);
        $this->login('5555')->assertOk();

        $this->postJson('/api/v1/cti-auth/login', ['fd_email' => 'quan.le@example.test', 'fd_userId' => '6666'], [
            CtiAppKey::HEADER => (string) config('cti_auth.app_key'),
        ])->assertStatus(406);

        $this->assertDatabaseMissing('freshdesk_config', ['fd_userId' => '6666']);
        $this->assertSame(1, DB::table('cti_user_roles')->where('role_code', 'cti_admin')->count());
    }

    #[Test]
    public function no_tenant_name_means_no_tenant_is_created(): void
    {
        config(['cti_auth.bootstrap_tenant_name' => '']);

        $this->login('5555')->assertStatus(406);
        $this->assertSame(0, DB::table('groups')->count());
    }

    private function login(string $userId): TestResponse
    {
        return $this->postJson('/api/v1/cti-auth/login', ['fd_email' => self::ADMIN_EMAIL, 'fd_userId' => $userId], [
            CtiAppKey::HEADER => (string) config('cti_auth.app_key'),
        ]);
    }
}
