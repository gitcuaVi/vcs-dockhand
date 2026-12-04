<?php

declare(strict_types=1);

namespace Tests\Feature\Mitek;

use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Route API Mitek còn giữ: xác thực / phân quyền trước khi xử lý; route đã bỏ trả 404. Không route nào gọi mibe.
 */
final class MitekProxyTest extends TestCase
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
     * @return array<string, string>
     */
    private function ctiHeaders(string $role = 'cti_agent'): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => $role])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * 10 route Mitek đã bỏ: app không gọi, log production 27/11–01/12 không có request nào.
     *
     * @return array<string, array{string, string}>
     */
    public static function removedMitekRoutes(): array
    {
        return [
            'cdr/getCallsLogv2' => ['POST', '/api/v1/cdr/getCallsLogv2'],
            'call/loginQueue' => ['POST', '/api/v1/call/loginQueue'],
            'call/logoutQueue' => ['POST', '/api/v1/call/logoutQueue'],
            'call/queueStatus' => ['POST', '/api/v1/call/queueStatus'],
            'getExtensionQueueBySecret' => ['GET', '/api/v1/getExtensionQueueBySecret/x'],
            'call/getstatusagent' => ['GET', '/api/v1/call/getstatusagent'],
            'logoutCtiCustom' => ['POST', '/api/v1/logoutCtiCustom'],
            'call/pauseAllQueueMember' => ['POST', '/api/v1/call/pauseAllQueueMember'],
            'getUsersByGroupId' => ['POST', '/api/v1/getUsersByGroupId'],
            'reason/getList' => ['GET', '/api/v1/reason/getList/1'],
        ];
    }

    #[Test]
    #[DataProvider('removedMitekRoutes')]
    public function removed_mitek_route_is_not_found_and_calls_nothing(string $method, string $uri): void
    {
        Http::fake();

        $this->json($method, $uri, [], $this->ctiHeaders())->assertNotFound();

        Http::assertNothingSent();
    }

    #[Test]
    public function token_and_permission_are_enforced_before_handling(): void
    {
        Http::fake();

        $this->getJson('/api/v1/groupBySecret/x', $this->ctiHeaders('cti_agent'))->assertForbidden();
        $this->postJson('/api/v1/call/getBlacklist')->assertUnauthorized();

        Http::assertNothingSent();
    }
}
