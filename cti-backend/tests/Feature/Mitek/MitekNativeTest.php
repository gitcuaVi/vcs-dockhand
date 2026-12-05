<?php

declare(strict_types=1);

namespace Tests\Feature\Mitek;

use App\Http\Middleware\CtiAppKey;
use App\Http\Middleware\CtiAuth;
use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\MitekNative\BlacklistService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * API Mitek tự xử lý (tài liệu 37): không gọi mibe, định dạng giống mibe v1.0.4.
 */
final class MitekNativeTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_supervisor');
        $this->createExtraTables();
        $this->registerSqliteMd5();
        config([
            'mibe.micti_host' => 'micti.test',
            'mibe.micti_cti_port' => 3002,
            'database.connections.pbx_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'mibe.pbx_connection' => 'pbx_test',
            'mibe.sip_turn_url' => 'turn:turn.test:3478',
            'mibe.sip_turn_username' => 'turn-user',
            'mibe.sip_turn_password' => 'turn-pass',
            'mibe.sip_config_key' => 'KEY',
        ]);
        Schema::connection('pbx_test')->create('sip', function (Blueprint $t): void {
            $t->string('id');
            $t->string('keyword');
            $t->string('data');
        });
        DB::connection('pbx_test')->table('sip')->insert(['id' => '2000', 'keyword' => 'secret', 'data' => 'sip-pass']);
    }

    #[Test]
    public function read_apis_answer_without_calling_mibe_and_keep_mitek_format(): void
    {
        Http::fake();
        $headers = $this->ctiHeaders();

        $this->getJson('/api/v1/call/getextensions?secret=tenant-secret-2', $headers)->assertOk()
            ->assertExactJson(['code' => 200, 'message' => 'Success', 'data' => ['extension' => ['2000', '2001'], 'did' => ['19001234']]]);
        // Hàng đợi "0" bị bỏ bằng unset như mibe: khóa không liên tiếp thành object
        $this->getJson('/api/v1/getQueueBySecret/tenant-secret-2', $headers)->assertOk()
            ->assertExactJson(['0' => '5000', '2' => '5001']);
        $this->getJson('/api/v1/getExtensionNameBySecret/x', $headers)->assertOk()
            ->assertJsonPath('code', 200)->assertJsonPath('data.2000.name', 'Quầy 1');

        Http::assertNothingSent();
    }

    #[Test]
    public function list_users_needs_only_cti_token_and_carries_roles_from_own_table(): void
    {
        Http::fake();
        $cti = substr($this->ctiHeaders()['Authorization'], 7);

        $this->postJson('/api/v1/integration/freshdesk/getListUsers', ['groupId' => 2], [
            'Authorization' => 'Bearer anything',
            CtiAuth::CTI_TOKEN_HEADER => 'Bearer '.$cti,
        ])->assertOk()
            ->assertJsonPath('code', 200)
            ->assertJsonPath('data.0.fd_userId', '1001')
            ->assertJsonPath('data.0.editmode', 'false')
            ->assertJsonPath('data.0.role_code', 'cti_supervisor')
            ->assertJsonPath('extension.list_extension_webrtc', ['2000', '2001']);

        Http::assertNothingSent();
    }

    #[Test]
    public function add_blacklist_calls_micti_then_stores_cleaned_reason(): void
    {
        Http::fake(['http://micti.test:3002/*' => Http::response(['code' => 200, 'message' => 'add black list success'], 200)]);

        $this->postJson('/api/v1/call/addBlacklist', ['phone' => '84912345678', 'reason' => "Spam \"gọi\"\nrác"], $this->ctiHeaders())
            ->assertOk()->assertExactJson(['code' => 200, 'message' => 'add blacklist success']);

        Http::assertSent(fn (ClientRequest $r): bool => $r->url() === 'http://micti.test:3002/addBlacklist'
            && $r['data'] === [['reason' => 'Spam gọi rác', 'caller' => '0912345678']]);
        $this->assertDatabaseHas('customer_blacklist', ['phone' => '0912345678', 'groupId' => 1, 'calltype' => 'in', 'reason' => 'Spam gọi rác']);
    }

    #[Test]
    public function add_blacklist_does_not_store_when_micti_fails(): void
    {
        Http::fake(['http://micti.test:3002/*' => Http::response(['code' => 500], 200)]);

        $this->postJson('/api/v1/call/addBlacklist', ['phone' => '0912345678', 'reason' => 'Spam'], $this->ctiHeaders())
            ->assertOk()->assertExactJson(['code' => 406, 'message' => 'add blacklist failed']);

        $this->assertDatabaseMissing('customer_blacklist', ['phone' => '0912345678']);
    }

    #[Test]
    public function remove_blacklist_calls_micti_and_deletes_row_of_own_tenant_only(): void
    {
        Http::fake(['http://micti.test:3002/*' => Http::response(['code' => 200], 200)]);
        DB::table('customer_blacklist')->insert([
            ['phone' => '0912345678', 'groupId' => 1, 'calltype' => 'in', 'reason' => 'a'],
            ['phone' => '0912345678', 'groupId' => 2, 'calltype' => 'in', 'reason' => 'b'],
        ]);

        $this->postJson('/api/v1/call/removeBlacklist', ['phone' => '0912345678', 'reason' => 'gỡ'], $this->ctiHeaders())
            ->assertOk()->assertExactJson(['code' => 200, 'message' => 'remove blacklist success']);

        $this->assertDatabaseMissing('customer_blacklist', ['phone' => '0912345678', 'groupId' => 1]);
        $this->assertDatabaseHas('customer_blacklist', ['phone' => '0912345678', 'groupId' => 2]);
        $this->postJson('/api/v1/call/getBlacklist', [], $this->ctiHeaders())->assertOk()->assertJsonPath('data', []);
    }

    #[Test]
    public function login_builds_sip_config_like_mibe_and_logs_login(): void
    {
        Http::fake();

        $response = $this->postJson('/api/v1/cti-auth/login', ['fd_email' => 'agent@example.test', 'fd_userId' => '1001'], [
            CtiAppKey::HEADER => (string) config('cti_auth.app_key'),
        ])->assertOk();

        $expected = base64_encode(base64_encode(base64_encode(implode('KEY', array_map('base64_encode', [
            'sip.test', '8089', 'proxy.test', '2000', 'sip-pass', 'turn:turn.test:3478', 'turn-user', 'turn-pass',
        ])))));
        $response->assertJsonPath('success.data', $expected)
            ->assertJsonPath('success.user.extension', '2000')
            ->assertJsonPath('success.user.agentid', '20000')
            ->assertJsonPath('success.user.queues', '5000,0,5001')
            ->assertJsonPath('success.user.secret', 'tenant-secret-1')
            ->assertJsonPath('success.user.list_extension', [])
            ->assertJsonPath('success.user.list_did', [['text' => '02873001234', 'value' => '02873001234']]);
        $this->assertNotEmpty($response->json('success.cti_auth.access_token'));
        $this->assertDatabaseHas('user_cti_logs', ['extension' => '2000', 'fd_email' => 'agent@example.test', 'type' => 'login']);
        Http::assertNothingSent();
    }

    #[Test]
    public function login_returns_structured_sip_object_next_to_legacy_string(): void
    {
        Http::fake();

        $response = $this->loginAsAgent()->assertOk();

        $response->assertJsonPath('success.sip', [
            'domain' => 'sip.test',
            'proxy' => 'proxy.test',
            'port_wss' => '8089',
            'extension' => '2000',
            'password' => 'sip-pass',
            'turn' => ['urls' => 'turn:turn.test:3478', 'username' => 'turn-user', 'credential' => 'turn-pass'],
        ]);
        $response->assertJsonPath('success.sip_error', null);
        $this->assertNotEmpty($response->json('success.data'));
    }

    #[Test]
    public function login_works_without_legacy_key_and_turn(): void
    {
        Http::fake();
        config(['mibe.sip_config_key' => '', 'mibe.sip_turn_url' => '']);

        $response = $this->loginAsAgent()->assertOk();

        $response->assertJsonPath('success.data', null)
            ->assertJsonPath('success.sip.password', 'sip-pass')
            ->assertJsonPath('success.sip.turn', null);
        $this->assertNotEmpty($response->json('success.cti_auth.access_token'));
    }

    #[Test]
    public function login_is_not_blocked_when_tenant_sip_settings_are_missing(): void
    {
        Http::fake();
        DB::table('groups')->where('id', 1)->update(['mifone_config' => null]);

        $response = $this->loginAsAgent()->assertOk();

        $response->assertJsonPath('success.sip', null)
            ->assertJsonPath('success.data', null)
            ->assertJsonPath('success.sip_error', \App\Services\PbxAdmin\TenantConfigService::SIP_MISSING)
            ->assertJsonPath('success.user.extension', '2000');
        $this->assertNotEmpty($response->json('success.cti_auth.access_token'));
    }

    #[Test]
    public function login_is_not_blocked_when_extension_is_missing_on_pbx(): void
    {
        Http::fake();
        DB::connection('pbx_test')->table('sip')->where('id', '2000')->delete();

        $response = $this->loginAsAgent()->assertOk();

        $response->assertJsonPath('success.sip', null)
            ->assertJsonPath('success.sip_error', 'Không tồn tại máy nhánh.');
        $this->assertNotEmpty($response->json('success.cti_auth.access_token'));
    }

    #[Test]
    public function login_returns_mitek_style_error_when_account_not_configured(): void
    {
        Http::fake();
        DB::table('freshdesk_config')->where('fd_userId', '1001')->update(['device' => null]);

        $this->postJson('/api/v1/cti-auth/login', ['fd_email' => 'agent@example.test', 'fd_userId' => '1001'], [
            CtiAppKey::HEADER => (string) config('cti_auth.app_key'),
        ])->assertStatus(406)
            ->assertExactJson(['error' => ['errors' => ['info' => 'Tài khoản chưa được cấu hình']], 'code' => 406, 'message' => 'Invalid parameters']);
    }

    #[Test]
    public function phone_is_normalized_like_mibe_helper(): void
    {
        $this->assertSame('0912345678', BlacklistService::normalizePhone('84912345678'));
        $this->assertSame('0912345678', BlacklistService::normalizePhone('912345678'));
        $this->assertSame('19001234', BlacklistService::normalizePhone('1900-1234'));
        $this->assertSame('', BlacklistService::normalizePhone('abc'));
    }

    private function loginAsAgent(): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/cti-auth/login', ['fd_email' => 'agent@example.test', 'fd_userId' => '1001'], [
            CtiAppKey::HEADER => (string) config('cti_auth.app_key'),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function ctiHeaders(): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_supervisor'])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }

    private function createExtraTables(): void
    {
        Schema::table('groups', function (Blueprint $t): void {
            $t->text('mifone_config')->nullable();
        });
        Schema::create('group_hotline', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            $t->text('extensions')->nullable();
            $t->text('queues')->nullable();
            $t->text('queue_config')->nullable();
            $t->text('fixed_number')->nullable();
            $t->string('status')->nullable();
        });
        Schema::create('group_config', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            $t->text('list_extension_webrtc')->nullable();
            $t->text('list_extension_softphone')->nullable();
        });
        Schema::create('extension_config', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            $t->string('extension');
            $t->string('name')->nullable();
        });
        Schema::create('customer_blacklist', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('phone');
            $t->string('did')->nullable();
            $t->unsignedInteger('groupId');
            $t->string('calltype')->nullable();
            $t->string('reason')->nullable();
            $t->string('voice_server')->nullable();
            $t->integer('created_by')->nullable();
            $t->dateTime('created_at')->nullable();
        });
        Schema::create('group_context_did', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('did');
            $t->string('type');
            $t->string('status');
        });

        DB::table('groups')->where('id', 1)->update(['mifone_config' => json_encode(['domain' => 'sip.test', 'port' => '5060', 'port_wss' => '8089', 'proxy' => 'proxy.test'])]);
        DB::table('group_hotline')->insert([
            ['groupId' => 1, 'extensions' => '2000,2001', 'queues' => '5000,0,5001', 'queue_config' => '{}', 'fixed_number' => '["19001234"]', 'status' => 'publish'],
            ['groupId' => 2, 'extensions' => '9000', 'queues' => '9999', 'queue_config' => '{}', 'fixed_number' => '[]', 'status' => 'publish'],
        ]);
        DB::table('group_config')->insert(['groupId' => 1, 'list_extension_webrtc' => '["2000","2001"]', 'list_extension_softphone' => null]);
        DB::table('extension_config')->insert(['groupId' => 1, 'extension' => '2000', 'name' => 'Quầy 1']);
        DB::table('group_context_did')->insert([
            ['did' => '02873001234', 'type' => 'outbound', 'status' => 'active'],
            ['did' => '02873009999', 'type' => 'inbound', 'status' => 'active'],
        ]);
    }

    private function registerSqliteMd5(): void
    {
        $pdo = DB::connection()->getPdo();
        if ($pdo instanceof \Pdo\Sqlite) {
            $pdo->createFunction('md5', 'md5', 1);
        } elseif (method_exists($pdo, 'sqliteCreateFunction')) {
            $pdo->sqliteCreateFunction('md5', 'md5', 1);
        }
    }
}
