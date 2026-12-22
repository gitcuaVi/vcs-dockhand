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
use Illuminate\Testing\PendingCommand;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TenantAdminTest;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Môi trường trống: lệnh cti:create-admin tạo tenant tối thiểu + Admin đầu tiên; đăng nhập không tự tạo gì (finding N3).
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
    public function login_on_an_empty_system_creates_nothing(): void
    {
        $this->login('5555')->assertStatus(406);

        $this->assertSame([0, 0, 0], [
            DB::table('groups')->count(), DB::table('freshdesk_config')->count(), DB::table('cti_user_roles')->where('role_code', 'cti_admin')->count(),
        ]);
    }

    #[Test]
    public function command_creates_minimal_tenant_agent_and_admin_who_can_log_in(): void
    {
        // Lệnh không cần CTI_BOOTSTRAP_ADMIN_EMAILS
        config(['cti_auth.bootstrap_admin_emails' => []]);

        $this->createAdmin('5555', ['--apply' => true])->assertSuccessful();

        $tenant = DB::table('groups')->first();
        $this->assertSame('Tenant VCS', $tenant->groupName);
        $this->assertSame(32, strlen((string) $tenant->secret));
        $this->assertSame(['active', 'enable'], [$tenant->status, $tenant->api_status]);
        $this->assertSame(1, DB::table('group_hotline')->where('groupId', $tenant->id)->count());
        $agent = DB::table('freshdesk_config')->where('fd_userId', '5555')->first();
        $this->assertSame((int) $tenant->id, (int) $agent->groupId);
        $this->assertSame(['active', 'hotdesk', 'webrtc', 'vcsadmin'], [$agent->status, $agent->type, $agent->device, $agent->fd_name]);
        $this->assertSame(1, DB::table('data_history')->where('action', 'insert')->where('action_type', 'group')->count());
        $this->assertSame(['LUNCH', 'WC', 'MEETING', 'TRAINING', 'ACW', 'OTHER'], DB::table('cti_aux_reasons')->where('tenant_id', $tenant->id)->orderBy('sort_order')->pluck('reason_code')->all());

        $response = $this->login('5555')->assertOk()->assertJsonPath('success.user.type', 'hotdesk');
        $claims = CtiAuthConfig::tokenService()->verify((string) $response->json('success.cti_auth.access_token'), CtiTokenService::TYPE_ACCESS);
        $this->assertSame('cti_admin', $claims['role']);
        $this->assertSame((int) $tenant->id, $claims['gid']);

        // Admin vào được tab cấu hình ngay, tab báo các mục còn thiếu
        $this->getJson('/api/v1/cti-admin/tenant', ['Authorization' => 'Bearer '.$response->json('success.cti_auth.access_token')])
            ->assertOk()->assertJsonPath('data.general.group_name', 'Tenant VCS')
            ->assertJsonFragment(['Freshdesk (domain, API key)']);
    }

    #[Test]
    public function command_is_a_dry_run_without_apply(): void
    {
        $this->createAdmin('5555')->expectsOutputToContain('--apply')->assertSuccessful();

        $this->assertSame([0, 0], [DB::table('groups')->count(), DB::table('freshdesk_config')->count()]);
    }

    #[Test]
    public function running_the_command_twice_changes_nothing(): void
    {
        $this->createAdmin('5555', ['--apply' => true])->assertSuccessful();
        $this->createAdmin('5555', ['--apply' => true])->expectsOutputToContain('đã là Admin')->assertSuccessful();

        $this->assertSame([1, 1, 1], [
            DB::table('groups')->count(), DB::table('freshdesk_config')->count(), DB::table('cti_user_roles')->where('role_code', 'cti_admin')->count(),
        ]);
    }

    #[Test]
    public function command_needs_a_tenant_name_when_there_is_no_tenant(): void
    {
        config(['cti_auth.bootstrap_tenant_name' => '']);

        $this->createAdmin('5555', ['--apply' => true])->expectsOutputToContain('CTI_TENANT_NAME')->assertFailed();

        $this->assertSame([0, 0], [DB::table('groups')->count(), DB::table('freshdesk_config')->count()]);
    }

    private function createAdmin(string $userId, array $options = []): PendingCommand
    {
        $command = $this->artisan('cti:create-admin', ['email' => self::ADMIN_EMAIL, 'fd_userId' => $userId] + $options);
        assert($command instanceof PendingCommand);

        return $command;
    }

    private function login(string $userId): TestResponse
    {
        return $this->postJson('/api/v1/cti-auth/login', ['fd_email' => self::ADMIN_EMAIL, 'fd_userId' => $userId], [
            CtiAppKey::HEADER => (string) config('cti_auth.app_key'),
        ]);
    }
}
