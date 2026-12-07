<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Đổi vai trò CTI: Admin đổi được cho người khác nhưng không tự đổi vai trò của chính mình.
 */
final class UpdateUserCtiRoleTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_admin');
        DB::table('freshdesk_config')->insert([
            'fd_userId' => '1002', 'fd_email' => 'b@example.test', 'fd_name' => 'Agent B', 'extension' => '2001', 'groupId' => 1, 'status' => 'active',
        ]);
    }

    #[Test]
    public function admin_cannot_change_own_role(): void
    {
        $this->postJson('/api/v1/cti/users/update-role', ['fd_userId' => '1001', 'role_code' => 'cti_agent'], $this->adminHeaders())
            ->assertStatus(403)
            ->assertJsonPath('message', 'Không thể tự đổi vai trò của chính mình. Nhờ Admin khác đổi giúp.');

        $this->assertDatabaseHas('cti_user_roles', ['tenant_id' => 1, 'fd_user_id' => '1001', 'role_code' => 'cti_admin']);
    }

    #[Test]
    public function admin_can_change_role_of_another_agent(): void
    {
        $this->postJson('/api/v1/cti/users/update-role', ['fd_userId' => '1002', 'role_code' => 'cti_supervisor'], $this->adminHeaders())
            ->assertOk()
            ->assertJsonPath('data.updated', 1);

        $this->assertDatabaseHas('cti_user_roles', ['tenant_id' => 1, 'fd_user_id' => '1002', 'role_code' => 'cti_supervisor']);
    }

    /**
     * @return array<string, string>
     */
    private function adminHeaders(): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_admin'])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }
}
