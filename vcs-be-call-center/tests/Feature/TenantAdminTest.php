<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\Freshdesk\FreshdeskKey;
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
 * Tab "Tenant & Kết nối" (tài liệu 39).
 */
final class TenantAdminTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const OLD_KEY = 'oldKey1234ABCD';

    private const NEW_KEY = 'newKey5678WXYZ';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_admin');
        self::createTenantTables();
        config([
            'mibe.micti_host' => 'micti.test',
            'mibe.micti_cti_port' => 3002,
            'database.connections.pbx_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'mibe.pbx_connection' => 'pbx_test',
        ]);
        $this->createPbxTables();
        Http::fake([
            'http://micti.test:*' => Http::response('ok', 200),
            'https://acme.freshdesk.com/api/v2/agents/me' => Http::response(['id' => 1], 200),
            'https://wrong.freshdesk.com/api/v2/agents/me' => Http::response(['code' => 'invalid_credentials'], 401),
        ]);
    }

    #[Test]
    public function only_admin_can_use_tenant_api(): void
    {
        $this->getJson('/api/v1/cti-admin/tenant', $this->headers('cti_agent'))->assertStatus(403);
        $this->getJson('/api/v1/cti-admin/tenant', $this->headers('cti_supervisor'))->assertStatus(403);
        $this->putJson('/api/v1/cti-admin/tenant/sip', [], $this->headers('cti_supervisor'))->assertStatus(403);
    }

    #[Test]
    public function reads_config_with_masked_key_pbx_catalog_and_missing_items(): void
    {
        $response = $this->getJson('/api/v1/cti-admin/tenant', $this->headers())->assertOk();

        $response->assertJsonPath('data.general.group_name', 'POC')
            ->assertJsonPath('data.general.fixed_number', ['02873000593'])
            ->assertJsonPath('data.freshdesk.freshdesk_domain', 'acme.freshdesk.com')
            ->assertJsonPath('data.freshdesk.token_hint', '…ABCD')
            ->assertJsonPath('data.pbx.incoming.0.did', '02873000593')
            ->assertJsonPath('data.pbx.outbound', ['02873000593'])
            ->assertJsonMissingPath('data.general.did')
            ->assertJsonMissingPath('data.general.fixed_provider')
            ->assertJsonMissingPath('data.general.contextout')
            ->assertJsonMissingPath('data.pbx.contexts');
        $this->assertContains('SIP Softphone', $response->json('data.missing'));
        $this->assertContains('Webhook micti', $response->json('data.missing'));
        $this->assertStringNotContainsString(self::OLD_KEY, $response->getContent());
        $this->assertStringNotContainsString('tenant-secret-1', $response->getContent());
    }

    #[Test]
    public function saves_general_info_and_logs_history(): void
    {
        config(['cti_auth.recording_tenant_host' => true]); // chế độ Admin tự nhập máy chủ ghi âm (mặc định đã khoá theo RECORDING_URL, xem RecordingHostAllowListTest)
        $this->putJson('/api/v1/cti-admin/tenant/general', [
            'group_name' => 'POC TPLUS', 'fixed_number' => ['02873000593', '19006720'],
            'voice_mail_context' => 'voicebox-tplus', 'connector_server' => 'voice_server_1',
            'recording_url' => 'https://rec.example.test',
        ], $this->headers())->assertOk();

        $group = DB::table('groups')->where('id', 1)->first();
        $this->assertSame(['POC TPLUS', 'voicebox-tplus', 'voice_server_1', 'https://rec.example.test/'], [$group->groupName, $group->voice_mail_context, $group->connector_server, $group->recording_url]);
        $this->assertSame('["02873000593","19006720"]', DB::table('group_hotline')->where('groupId', 1)->value('fixed_number'));
        $history = DB::table('data_history')->where('action_type', 'group')->first();
        $this->assertStringContainsString('groupName', $history->text);
        Http::assertSent(fn (ClientRequest $r): bool => str_starts_with($r->url(), 'http://micti.test:3002/restartWebhook'));
    }

    #[Test]
    public function rejects_invalid_general_info(): void
    {
        config(['cti_auth.recording_tenant_host' => true]); // kiểm tra URL chỉ áp dụng khi Admin tự nhập máy chủ ghi âm
        DB::table('group_hotline')->insert(['groupId' => 2, 'extensions' => '9000', 'fixed_number' => '["19003017"]', 'status' => 'publish']);

        $this->putJson('/api/v1/cti-admin/tenant/general', [
            'group_name' => 'POC', 'fixed_number' => ['19003017'], 'connector_server' => 'khong_co',
            'recording_url' => 'ftp://x', 'voice_mail_context' => 'bad context;',
        ], $this->headers())->assertStatus(422)
            ->assertJsonFragment(['Số gọi vào đang thuộc tenant khác: 19003017.'])
            ->assertJsonFragment(['Địa chỉ máy chủ ghi âm phải là URL http / https.'])
            ->assertJsonFragment(['Voice mail context chỉ gồm chữ, số, dấu _ . - (tối đa 100 ký tự).']);
        $this->assertSame('POC', DB::table('groups')->where('id', 1)->value('groupName'));
        $this->assertSame(0, DB::table('data_history')->count());
    }

    #[Test]
    public function ignores_removed_fields_sent_by_older_app_versions(): void
    {
        $before = DB::table('groups')->where('id', 1)->first();
        $providerBefore = DB::table('group_hotline')->where('groupId', 1)->value('fixed_provider');

        $this->putJson('/api/v1/cti-admin/tenant/general', [
            'group_name' => 'POC', 'connector_server' => 'voice_server_1', 'recording_url' => 'https://rec.example.test',
            'fixed_number' => ['02873000593'], 'did' => ['1900638039'], 'fixed_provider' => 'CMC', 'contextout' => 'from-other',
        ], $this->headers())->assertOk();

        $after = DB::table('groups')->where('id', 1)->first();
        $this->assertSame([$before->did, $before->contextout], [$after->did, $after->contextout]);
        $this->assertSame($providerBefore, DB::table('group_hotline')->where('groupId', 1)->value('fixed_provider'));
    }

    #[Test]
    public function saves_sip_to_mifone_and_webrtc_config(): void
    {
        $this->putJson('/api/v1/cti-admin/tenant/sip', [
            'sip_domain' => 'pbx.example.test', 'proxy' => 'sipproxy.example.test', 'port' => '4533', 'port_wss' => '4533',
            'transports' => 'tcp', 'transports_wss' => 'wss',
        ], $this->headers())->assertOk()->assertJsonPath('data.sip.sip_domain', 'pbx.example.test');

        $group = DB::table('groups')->where('id', 1)->first();
        $this->assertSame('pbx.example.test', json_decode($group->mifone_config, true)['domain']);
        $this->assertSame($group->mifone_config, $group->webrtc_config);

        $this->putJson('/api/v1/cti-admin/tenant/sip', [
            'sip_domain' => 'pbx.example.test', 'proxy' => 'x', 'port' => '70000', 'port_wss' => '4533', 'transports' => 'abc', 'transports_wss' => 'wss',
        ], $this->headers())->assertStatus(422)->assertJsonFragment(['Port phải là số từ 1 đến 65535.']);
    }

    #[Test]
    public function freshdesk_key_is_verified_kept_when_blank_and_masked_in_history(): void
    {
        $this->putJson('/api/v1/cti-admin/tenant/freshdesk', ['freshdesk_domain' => 'wrong.freshdesk.com', 'freshdesk_token' => self::NEW_KEY], $this->headers())
            ->assertStatus(422)->assertJsonFragment(['API key Freshdesk không hợp lệ (Freshdesk trả 401).']);
        $this->assertSame(self::OLD_KEY, json_decode(DB::table('groups')->where('id', 1)->value('config'), true)['api_key']);

        // Domain kèm https:// bị CtiInputGuard chặn từ đầu (app tự bỏ https:// trước khi gửi)
        $this->putJson('/api/v1/cti-admin/tenant/freshdesk', ['freshdesk_domain' => 'https://acme.freshdesk.com/', 'freshdesk_token' => ''], $this->headers())
            ->assertStatus(400);
        $this->putJson('/api/v1/cti-admin/tenant/freshdesk', ['freshdesk_domain' => 'acme.freshdesk.com', 'freshdesk_token' => ''], $this->headers())
            ->assertOk()->assertJsonPath('data.freshdesk.token_hint', '…ABCD');
        $this->putJson('/api/v1/cti-admin/tenant/freshdesk', ['freshdesk_domain' => 'acme.freshdesk.com', 'freshdesk_token' => self::NEW_KEY], $this->headers())
            ->assertOk()->assertJsonPath('data.freshdesk.token_hint', '…WXYZ');

        $config = json_decode(DB::table('groups')->where('id', 1)->value('config'), true);
        // Finding N12: key lưu mã hóa; giải mã ra đúng key vừa nhập
        $this->assertTrue(FreshdeskKey::isEncrypted($config['api_key']));
        $this->assertSame(['freshdesk', 'acme.freshdesk.com', self::NEW_KEY], [$config['type'], $config['domain'], FreshdeskKey::decrypt($config['api_key'])]);
        $history = DB::table('data_history')->pluck('data_change')->implode(' ');
        $this->assertStringNotContainsString(self::NEW_KEY, $history);
        $this->assertStringNotContainsString(self::OLD_KEY, $history);
        Http::assertSent(fn (ClientRequest $r): bool => $r->url() === 'https://acme.freshdesk.com/api/v2/agents/me');
    }

    // ---------- Finding N12: API key Freshdesk lưu mã hóa ----------

    private function storedConfig(): string
    {
        return (string) DB::table('groups')->where('id', 1)->value('config');
    }

    #[Test]
    public function saved_key_is_encrypted_and_the_config_stays_valid_json_for_micti(): void
    {
        $this->putJson('/api/v1/cti-admin/tenant/freshdesk', ['freshdesk_domain' => 'acme.freshdesk.com', 'freshdesk_token' => self::NEW_KEY], $this->headers())->assertOk();

        $raw = $this->storedConfig();
        $this->assertStringNotContainsString(self::NEW_KEY, $raw);
        $this->assertStringNotContainsString(self::OLD_KEY, $raw);
        $config = json_decode($raw, true);
        $this->assertIsArray($config, 'micti chạy JSON.parse trên cột này');
        $this->assertStringStartsWith(FreshdeskKey::PREFIX, $config['api_key']);
        $this->assertSame('acme.freshdesk.com', $config['domain']);
    }

    #[Test]
    public function blank_token_keeps_the_encrypted_key_and_verifies_with_the_decrypted_one(): void
    {
        DB::table('groups')->where('id', 1)->update(['config' => json_encode([
            'type' => 'freshdesk', 'domain' => 'acme.freshdesk.com', 'api_key' => FreshdeskKey::encrypt(self::OLD_KEY),
        ])]);

        $this->putJson('/api/v1/cti-admin/tenant/freshdesk', ['freshdesk_domain' => 'acme.freshdesk.com', 'freshdesk_token' => ''], $this->headers())
            ->assertOk()->assertJsonPath('data.freshdesk.token_hint', '…ABCD');

        Http::assertSent(fn (ClientRequest $r): bool => $r->url() === 'https://acme.freshdesk.com/api/v2/agents/me'
            && $r->header('Authorization')[0] === 'Basic '.base64_encode(self::OLD_KEY.':X'));
        $config = json_decode($this->storedConfig(), true);
        $this->assertSame(self::OLD_KEY, FreshdeskKey::decrypt($config['api_key']));
        $this->assertStringNotContainsString('enc:v1:enc:v1:', $this->storedConfig(), 'Không mã hóa hai lần');
    }

    #[Test]
    public function the_screen_hint_works_for_an_encrypted_key_and_never_returns_the_key(): void
    {
        DB::table('groups')->where('id', 1)->update(['config' => json_encode([
            'type' => 'freshdesk', 'domain' => 'acme.freshdesk.com', 'api_key' => FreshdeskKey::encrypt(self::OLD_KEY),
        ])]);

        $response = $this->getJson('/api/v1/cti-admin/tenant', $this->headers())->assertOk()->assertJsonPath('data.freshdesk.token_hint', '…ABCD');

        $this->assertStringNotContainsString(self::OLD_KEY, $response->getContent());
        $this->assertStringNotContainsString('enc:v1:', $response->getContent());
    }

    #[Test]
    public function with_the_switch_off_the_key_is_saved_in_plain_text_like_before(): void
    {
        config(['app.encrypt_freshdesk_key' => false]);

        $this->putJson('/api/v1/cti-admin/tenant/freshdesk', ['freshdesk_domain' => 'acme.freshdesk.com', 'freshdesk_token' => self::NEW_KEY], $this->headers())->assertOk();

        $this->assertSame(self::NEW_KEY, json_decode($this->storedConfig(), true)['api_key']);
    }

    #[Test]
    public function an_undecryptable_stored_key_counts_as_missing_instead_of_being_verified(): void
    {
        DB::table('groups')->where('id', 1)->update(['config' => json_encode([
            'type' => 'freshdesk', 'domain' => 'acme.freshdesk.com', 'api_key' => FreshdeskKey::PREFIX.'khong-giai-ma-duoc',
        ])]);

        $this->putJson('/api/v1/cti-admin/tenant/freshdesk', ['freshdesk_domain' => 'acme.freshdesk.com', 'freshdesk_token' => ''], $this->headers())
            ->assertStatus(422)->assertJsonFragment(['Chưa có API key Freshdesk: nhập API key.']);
    }

    #[Test]
    public function the_history_masks_a_key_in_every_position_of_the_config(): void
    {
        DB::table('groups')->where('id', 1)->update(['config' => json_encode([
            'domain' => 'acme.freshdesk.com', 'freshdesk' => ['domain' => 'acme.freshdesk.com', 'api_key' => 'khoa-long-nhau-rat-bi-mat'],
        ])]);

        $this->putJson('/api/v1/cti-admin/tenant/freshdesk', ['freshdesk_domain' => 'acme.freshdesk.com', 'freshdesk_token' => self::NEW_KEY], $this->headers())->assertOk();

        $history = DB::table('data_history')->pluck('data_change')->implode(' ');
        $this->assertStringNotContainsString('khoa-long-nhau-rat-bi-mat', $history);
        $this->assertStringNotContainsString(self::NEW_KEY, $history);
        $this->assertStringNotContainsString('enc:v1:', $history);
        // Key lồng cũ của Mitek cũng được mã hóa trong cột config
        $this->assertStringNotContainsString('khoa-long-nhau-rat-bi-mat', $this->storedConfig());
    }

    #[Test]
    public function saves_webhook_and_reloads_micti(): void
    {
        $this->putJson('/api/v1/cti-admin/tenant/webhook', ['url' => 'https://hook.example.test/call', 'events' => ['ringing_in', 'hangup_in']], $this->headers())
            ->assertOk()->assertJsonPath('data.webhook.url', 'https://hook.example.test/call')->assertJsonPath('data.webhook.events', ['ringing_in', 'hangup_in']);

        $group = DB::table('groups')->where('id', 1)->first();
        $this->assertSame(['callcenter' => 'https://hook.example.test/call'], json_decode($group->webhook_url, true));
        $this->assertSame(['ringing_in', 'hangup_in'], json_decode($group->webhook_info, true)['call']);
        $this->assertSame(['created'], json_decode($group->webhook_info, true)['customer']);
        Http::assertSent(fn (ClientRequest $r): bool => $r->url() === 'http://micti.test:3002/restartWebhook?secret=tenant-secret-1');

        $this->putJson('/api/v1/cti-admin/tenant/webhook', ['url' => 'http://x/call', 'events' => ['nope']], $this->headers())->assertStatus(422);
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $role = 'cti_admin'): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => $role])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * Cột groups / group_hotline / data_history mà tab dùng (dùng chung với BootstrapAdminTest).
     */
    public static function createTenantTables(): void
    {
        Schema::table('groups', function (Blueprint $t): void {
            foreach (['groupName', 'did', 'voice_mail_context', 'contextout', 'recording_url', 'status', 'api_status'] as $col) {
                $t->string($col)->nullable();
            }
            foreach (['mifone_config', 'webrtc_config', 'config', 'webhook_url', 'webhook_type', 'webhook_info'] as $col) {
                $t->text($col)->nullable();
            }
            $t->integer('webhook_active')->default(0);
            $t->integer('updated_by')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });
        Schema::create('group_hotline', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            $t->text('extensions')->nullable();
            $t->string('queues')->nullable();
            $t->text('queue_config')->nullable();
            $t->text('fixed_number')->nullable();
            $t->string('fixed_provider')->nullable();
            $t->string('hotline_number')->nullable();
            $t->string('status')->default('publish');
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });
        Schema::create('data_history', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('action');
            $t->string('action_type');
            $t->integer('created_by')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->integer('groupId')->nullable();
            $t->text('data_change')->nullable();
            $t->text('text')->nullable();
        });
        DB::table('groups')->where('id', 1)->update([
            'groupName' => 'POC', 'connector_server' => 'voice_server_1',
            'config' => json_encode(['type' => 'freshdesk', 'domain' => 'acme.freshdesk.com', 'api_key' => self::OLD_KEY]),
            'webhook_info' => json_encode(['call' => ['ringing_in'], 'customer' => ['created']]),
        ]);
        DB::table('group_hotline')->insert(['groupId' => 1, 'extensions' => '2000,2001', 'queues' => '20000', 'fixed_number' => '["02873000593"]', 'status' => 'publish']);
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
        DB::connection('pbx_test')->table('incoming')->insert(['extension' => '02873000593', 'description' => 'FPT']);
        DB::connection('pbx_test')->table('outbound_routes')->insert(['outcid' => '02873000593']);
        DB::connection('pbx_test')->table('sip')->insert([
            ['id' => '2000', 'keyword' => 'context', 'data' => 'from-ccviettel'],
            ['id' => '2001', 'keyword' => 'context', 'data' => 'from-ccviettel'],
        ]);
    }
}
