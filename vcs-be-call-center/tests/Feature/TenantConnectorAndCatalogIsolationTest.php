<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\PbxAdmin\TenantConnectorPolicy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Findings N2 và N6 (review DH01 vòng 2): màn Tenant không để Admin tenant này chọn tổng đài của tenant khác
 * (connector do người vận hành cấp trong CTI_TENANT_CONNECTORS) và không trả số gọi vào / ra của tenant khác.
 */
final class TenantConnectorAndCatalogIsolationTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const OWN_NUMBER = '02873000593';

    private const OTHER_TENANT_NUMBER = '02873000555';

    private const UNASSIGNED_NUMBER = '02873000999';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_admin');
        TenantAdminTest::createTenantTables();
        config([
            'mibe.micti_host' => 'micti.test',
            'mibe.micti_cti_port' => 3002,
            'database.connections.pbx_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.voice_server_2' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'mibe.pbx_connection' => 'pbx_test',
        ]);
        $this->createPbxTables();
        Http::fake(['http://micti.test:*' => Http::response('ok', 200)]);
        DB::table('group_hotline')->insert(['groupId' => 2, 'extensions' => '9000', 'fixed_number' => '["'.self::OTHER_TENANT_NUMBER.'"]', 'status' => 'publish']);
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_admin'])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }

    private function createPbxTables(): void
    {
        $pbx = Schema::connection('pbx_test');
        $pbx->create('incoming', function (Blueprint $t): void {
            $t->string('extension');
            $t->string('description')->nullable();
        });
        $pbx->create('outbound_routes', function (Blueprint $t): void {
            $t->string('outcid')->nullable();
        });
        $pbx->create('sip', function (Blueprint $t): void {
            $t->string('id');
            $t->string('keyword');
            $t->string('data');
        });
        foreach ([self::OWN_NUMBER => 'Tenant này', self::OTHER_TENANT_NUMBER => 'Tenant khác', self::UNASSIGNED_NUMBER => 'Chưa gán'] as $number => $description) {
            DB::connection('pbx_test')->table('incoming')->insert(['extension' => $number, 'description' => $description]);
            DB::connection('pbx_test')->table('outbound_routes')->insert(['outcid' => $number]);
        }
    }

    /**
     * @return array<int, string>
     */
    private function connectorsShown(): array
    {
        return $this->getJson('/api/v1/cti-admin/tenant', $this->headers())->assertOk()->json('data.connectors');
    }

    private function saveConnector(string $connector): \Illuminate\Testing\TestResponse
    {
        return $this->putJson('/api/v1/cti-admin/tenant/general', [
            'group_name' => 'POC', 'connector_server' => $connector, 'fixed_number' => [self::OWN_NUMBER],
        ], $this->headers());
    }

    private function storedConnector(): string
    {
        return (string) DB::table('groups')->where('id', 1)->value('connector_server');
    }

    // ---------- Cú pháp CTI_TENANT_CONNECTORS ----------

    #[Test]
    public function parse_reads_tenants_with_one_or_many_connectors_and_reports_bad_entries(): void
    {
        [$byTenant, $errors] = TenantConnectorPolicy::parse('1=voice_server_1, 2=voice_server_2|voice_server_3 ,abc,3=,4=a b');

        $this->assertSame([1 => ['voice_server_1'], 2 => ['voice_server_2', 'voice_server_3']], $byTenant);
        $this->assertSame(['abc', '3=', '4=a b'], $errors);
    }

    // ---------- N2: connector ----------

    #[Test]
    public function tenant_without_configuration_only_sees_its_current_connector(): void
    {
        $this->assertSame(['voice_server_1'], $this->connectorsShown());
    }

    #[Test]
    public function admin_cannot_switch_to_a_connector_the_operator_did_not_grant(): void
    {
        $this->saveConnector('voice_server_2')->assertStatus(422);

        $this->assertSame('voice_server_1', $this->storedConnector());
    }

    #[Test]
    public function admin_can_keep_saving_with_the_current_connector(): void
    {
        $this->saveConnector('voice_server_1')->assertOk();

        $this->assertSame('voice_server_1', $this->storedConnector());
    }

    #[Test]
    public function connector_granted_in_env_can_be_selected(): void
    {
        config(['cti_auth.tenant_connectors' => '1=voice_server_1|voice_server_2']);

        $this->assertEqualsCanonicalizing(['voice_server_1', 'voice_server_2'], $this->connectorsShown());
        $this->saveConnector('voice_server_2')->assertOk();
        $this->assertSame('voice_server_2', $this->storedConnector());
    }

    #[Test]
    public function connector_granted_to_another_tenant_does_not_apply(): void
    {
        config(['cti_auth.tenant_connectors' => '2=voice_server_2']);

        $this->assertSame(['voice_server_1'], $this->connectorsShown());
        $this->saveConnector('voice_server_2')->assertStatus(422);
    }

    #[Test]
    public function unknown_connector_name_in_env_is_ignored(): void
    {
        config(['cti_auth.tenant_connectors' => '1=voice_server_99']);

        $this->assertSame(['voice_server_1'], $this->connectorsShown());
    }

    #[Test]
    public function malformed_env_is_reported_and_grants_nothing(): void
    {
        config(['cti_auth.tenant_connectors' => 'voice_server_2']);

        $this->assertSame(['voice_server_2'], TenantConnectorPolicy::configurationErrors());
        $this->assertSame(['voice_server_1'], $this->connectorsShown());
    }

    #[Test]
    public function kill_switch_restores_the_full_connector_list(): void
    {
        config(['cti_auth.connector_tenant_edit' => true]);

        $this->assertEqualsCanonicalizing(['voice_server_1', 'voice_server_2'], $this->connectorsShown());
        $this->saveConnector('voice_server_2')->assertOk();
    }

    #[Test]
    public function tenant_screen_shows_the_tenant_id(): void
    {
        $this->getJson('/api/v1/cti-admin/tenant', $this->headers())->assertOk()->assertJsonPath('data.general.tenant_id', 1);
    }

    // ---------- N6: danh mục số của tổng đài ----------

    #[Test]
    public function catalog_hides_numbers_that_belong_to_another_tenant(): void
    {
        $data = $this->getJson('/api/v1/cti-admin/tenant', $this->headers())->assertOk()->json('data.pbx');

        $this->assertEqualsCanonicalizing([self::OWN_NUMBER, self::UNASSIGNED_NUMBER], array_column($data['incoming'], 'did'));
        $this->assertEqualsCanonicalizing([self::OWN_NUMBER, self::UNASSIGNED_NUMBER], $data['outbound']);
        $this->assertStringNotContainsString('Tenant khác', json_encode($data));
    }

    #[Test]
    public function catalog_kill_switch_returns_the_whole_pbx_catalog_again(): void
    {
        config(['cti_auth.pbx_catalog_all' => true]);

        $data = $this->getJson('/api/v1/cti-admin/tenant', $this->headers())->assertOk()->json('data.pbx');

        $this->assertContains(self::OTHER_TENANT_NUMBER, array_column($data['incoming'], 'did'));
        $this->assertContains(self::OTHER_TENANT_NUMBER, $data['outbound']);
    }

    #[Test]
    public function catalog_ignores_numbers_of_unpublished_hotlines_of_other_tenants(): void
    {
        DB::table('group_hotline')->where('groupId', 2)->update(['status' => 'draft']);

        $data = $this->getJson('/api/v1/cti-admin/tenant', $this->headers())->assertOk()->json('data.pbx');

        $this->assertContains(self::OTHER_TENANT_NUMBER, array_column($data['incoming'], 'did'));
    }
}
