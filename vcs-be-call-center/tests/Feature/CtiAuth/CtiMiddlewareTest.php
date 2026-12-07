<?php

declare(strict_types=1);

namespace Tests\Feature\CtiAuth;

use App\Http\Middleware\CtiAuth;
use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

final class CtiMiddlewareTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent();

        $echo = static fn (Request $request, ?string $secret = null): array => [
            'body_secret' => $request->input('secret'),
            'query_secret' => $request->query('secret'),
            'route_secret' => $secret,
            'groupId' => $request->input('groupId'),
            'api_key' => $request->input('api_key'),
        ];
        Route::middleware(['api', 'cti'])->post('/api/v1/__test/echo', $echo);
        Route::middleware(['api', 'cti'])->get('/api/v1/__test/by-secret/{secret?}', $echo);
        Route::middleware(['api', 'cti', 'cti.perm:admin.manage_users'])->post('/api/v1/__test/admin', $echo);
    }

    private function bearer(string $role = 'cti_agent', int $groupId = 1): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => $groupId, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => $role])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }

    #[Test]
    public function request_without_token_is_rejected(): void
    {
        $this->postJson('/api/v1/__test/echo')->assertStatus(401);
    }

    #[Test]
    public function client_tenant_values_are_overridden_by_token_tenant_everywhere(): void
    {
        $this->postJson('/api/v1/__test/echo?secret=tenant-secret-2&groupId=2', [
            'secret' => 'tenant-secret-2',
            'groupId' => 2,
            'api_key' => 'stolen',
        ], $this->bearer())
            ->assertOk()
            ->assertJson([
                'body_secret' => 'tenant-secret-1',
                'query_secret' => 'tenant-secret-1',
                'groupId' => 1,
                'api_key' => null,
            ]);

        $this->getJson('/api/v1/__test/by-secret/tenant-secret-2', $this->bearer())
            ->assertOk()
            ->assertJson(['route_secret' => 'tenant-secret-1']);
    }

    #[Test]
    public function cti_token_header_takes_priority_over_mitek_authorization_header(): void
    {
        $ctiToken = substr($this->bearer()['Authorization'], 7);

        $this->postJson('/api/v1/__test/echo', [], [
            'Authorization' => 'Bearer mitek-jwt-token',
            CtiAuth::CTI_TOKEN_HEADER => 'Bearer '.$ctiToken,
        ])->assertOk();
    }

    #[Test]
    public function token_of_deleted_tenant_is_rejected(): void
    {
        DB::table('groups')->where('id', 2)->delete();

        $this->postJson('/api/v1/__test/echo', [], $this->bearer('cti_agent', 2))->assertStatus(401);
    }

    #[Test]
    public function malformed_input_is_rejected_with_400(): void
    {
        $this->postJson('/api/v1/__test/echo', ['extension' => "2000' OR 1=1"], $this->bearer())->assertStatus(400);
    }

    #[Test]
    public function permission_is_checked_against_role_matrix(): void
    {
        $this->postJson('/api/v1/__test/admin', [], $this->bearer('cti_agent'))->assertStatus(403);
        $this->postJson('/api/v1/__test/admin', [], $this->bearer('cti_admin'))->assertOk();

        DB::table('cti_roles')->insert(['role_code' => 'cti_agent', 'permissions' => json_encode(['admin.manage_users'])]);
        cache()->flush();

        $this->postJson('/api/v1/__test/admin', [], $this->bearer('cti_agent'))->assertOk();
    }

    #[Test]
    public function enforce_off_lets_request_through_for_emergency_rollback(): void
    {
        config(['cti_auth.enforce' => false]);

        $this->postJson('/api/v1/__test/echo')->assertOk();
    }
}
