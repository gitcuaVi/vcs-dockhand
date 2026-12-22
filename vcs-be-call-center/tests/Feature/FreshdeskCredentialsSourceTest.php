<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Managers\CallTicketController;
use App\Http\Middleware\CtiAuth;
use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Finding T10: domain và API key Freshdesk chỉ lấy từ cấu hình của tenant (groups.config).
 * Giá trị client gửi lên (domain / freshdesk_domain / api_key) không bao giờ được dùng để gọi Freshdesk,
 * kể cả khi tenant chưa cấu hình: khi đó nơi gọi báo "Chưa cấu hình kết nối Freshdesk".
 */
final class FreshdeskCredentialsSourceTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        Schema::table('groups', function (Blueprint $table): void {
            $table->text('config')->nullable();
        });
        $this->seedTenantAndAgent('cti_admin');
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{domain: ?string, api_key: ?string}
     */
    private function credentialsFor(array $body): array
    {
        $this->app['request']->attributes->set(CtiAuth::CLAIMS_ATTRIBUTE, ['gid' => 1]);
        $method = new \ReflectionMethod(CallTicketController::class, 'getFreshdeskCredentials');

        return $method->invoke(new CallTicketController, Request::create('/x', 'POST', $body));
    }

    #[Test]
    public function tenant_configuration_wins_and_client_values_are_ignored(): void
    {
        DB::table('groups')->where('id', 1)->update(['config' => json_encode(['domain' => 'https://acme.freshdesk.com/', 'api_key' => 'tenant-key'])]);

        $creds = $this->credentialsFor(['domain' => 'evil.freshdesk.com', 'freshdesk_domain' => 'evil2.freshdesk.com', 'api_key' => 'evil-key']);

        $this->assertSame('acme.freshdesk.com', $creds['domain']);
        $this->assertSame('tenant-key', $creds['api_key']);
    }

    #[Test]
    public function tenant_without_configuration_gets_nothing_instead_of_the_client_values(): void
    {
        $creds = $this->credentialsFor(['domain' => 'evil.freshdesk.com', 'api_key' => 'evil-key']);

        $this->assertNull($creds['domain']);
        $this->assertNull($creds['api_key']);
    }

    #[Test]
    public function tenant_with_domain_but_no_key_does_not_borrow_the_client_key(): void
    {
        DB::table('groups')->where('id', 1)->update(['config' => json_encode(['domain' => 'acme.freshdesk.com'])]);

        $creds = $this->credentialsFor(['api_key' => 'evil-key']);

        $this->assertSame('acme.freshdesk.com', $creds['domain']);
        $this->assertNull($creds['api_key']);
    }

    #[Test]
    public function sync_groups_reports_missing_configuration_without_calling_the_client_supplied_domain(): void
    {
        $token = CtiAuthConfig::tokenService()->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_admin'])['access_token'];

        $this->postJson('/api/v1/freshdesk/sync-groups', ['domain' => 'evil.freshdesk.com', 'api_key' => 'evil-key'], ['Authorization' => 'Bearer '.$token, 'X-Secret' => 'tenant-secret-1'])
            ->assertStatus(406)
            ->assertJsonPath('code', 406);
    }
}
