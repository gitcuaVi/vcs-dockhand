<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CtiRole;
use App\Services\CtiAuth\CtiPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Lệnh cti:role-permission: cấp / thu hồi một mã quyền của vai trò theo tenant (app chỉ có bảng quyền để xem).
 */
final class CtiRolePermissionCommandTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent();
    }

    /**
     * @return array<int, string>
     */
    private function permissionsOf(string $role, int $tenantId = 1): array
    {
        return CtiPermissions::resolve($role, CtiRole::findForTenant($tenantId, $role)?->permissions);
    }

    #[Test]
    public function dry_run_changes_nothing(): void
    {
        $this->artisan('cti:role-permission', ['action' => 'grant', 'role' => 'cti_agent', 'permission' => 'blacklist.manage'])
            ->expectsOutputToContain('Chạy thử')
            ->assertExitCode(0);

        $this->assertSame(0, DB::table('cti_roles')->count());
        $this->assertNotContains('blacklist.manage', $this->permissionsOf('cti_agent'));
    }

    #[Test]
    public function grant_creates_the_tenant_row_from_the_defaults_and_adds_the_permission(): void
    {
        $this->artisan('cti:role-permission', ['action' => 'grant', 'role' => 'cti_agent', 'permission' => 'blacklist.manage', '--apply' => true])->assertExitCode(0);

        $granted = $this->permissionsOf('cti_agent');
        $this->assertContains('blacklist.manage', $granted);
        $this->assertContains('app.cti_softphone', $granted, 'quyền mặc định của vai trò được giữ');
        $this->assertSame(1, (int) DB::table('cti_roles')->where('role_code', 'cti_agent')->value('tenant_id'));
    }

    #[Test]
    public function granting_twice_is_harmless_and_revoke_removes_only_that_permission(): void
    {
        $args = ['action' => 'grant', 'role' => 'cti_agent', 'permission' => 'blacklist.manage', '--apply' => true];
        $this->artisan('cti:role-permission', $args)->assertExitCode(0);
        $this->artisan('cti:role-permission', $args)->expectsOutputToContain('không đổi gì')->assertExitCode(0);
        $this->assertSame(1, count(array_keys($this->permissionsOf('cti_agent'), 'blacklist.manage', true)));

        // Thu hồi quyền mặc định của Agent (tenant không muốn Agent xem lịch sử của mình)
        $this->artisan('cti:role-permission', ['action' => 'revoke', 'role' => 'cti_agent', 'permission' => 'history.view_own', '--apply' => true])->assertExitCode(0);

        $left = $this->permissionsOf('cti_agent');
        $this->assertNotContains('history.view_own', $left);
        $this->assertContains('blacklist.manage', $left);
        $this->assertContains('app.ticket_top_nav', $left);
    }

    #[Test]
    public function changes_are_per_tenant_and_do_not_touch_other_roles(): void
    {
        $this->artisan('cti:role-permission', ['action' => 'grant', 'role' => 'cti_agent', 'permission' => 'blacklist.manage', '--tenant' => 2, '--apply' => true])->assertExitCode(0);

        $this->assertContains('blacklist.manage', $this->permissionsOf('cti_agent', 2));
        $this->assertNotContains('blacklist.manage', $this->permissionsOf('cti_agent', 1));
        $this->assertSame(CtiPermissions::DEFAULTS['cti_supervisor'], $this->permissionsOf('cti_supervisor', 2));
    }

    #[Test]
    public function invalid_input_is_rejected(): void
    {
        $this->artisan('cti:role-permission', ['action' => 'grant', 'role' => 'cti_boss', 'permission' => 'history.view_own'])->assertExitCode(1);
        $this->artisan('cti:role-permission', ['action' => 'grant', 'role' => 'cti_agent', 'permission' => 'Not A Code'])->assertExitCode(1);
        $this->artisan('cti:role-permission', ['action' => 'grant', 'role' => 'cti_agent', 'permission' => 'history.view_own', '--tenant' => 99])->assertExitCode(1);
        $this->artisan('cti:role-permission', ['action' => 'delete', 'role' => 'cti_agent'])->assertExitCode(1);
    }

    #[Test]
    public function list_shows_the_effective_permissions(): void
    {
        $this->artisan('cti:role-permission', ['action' => 'list', 'role' => 'cti_supervisor'])
            ->expectsOutputToContain('blacklist.manage')
            ->assertExitCode(0);
    }
}
