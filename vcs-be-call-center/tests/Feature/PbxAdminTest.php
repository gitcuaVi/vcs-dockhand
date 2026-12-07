<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\MitekNative\SharedTables;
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
 * Quản trị cấu hình tổng đài trong app (tài liệu 38).
 */
class PbxAdminTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_admin');
        $this->createConfigTables();
        config([
            'mibe.micti_host' => 'micti.test',
            'mibe.micti_port' => 3001,
            'mibe.micti_cti_port' => 3002,
            'database.connections.pbx_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'mibe.pbx_connection' => 'pbx_test',
        ]);
        $this->createPbxTables();
    }

    #[Test]
    public function agent_role_cannot_use_admin_api(): void
    {
        $this->getJson('/api/v1/cti-admin/pbx-config', $this->headers('cti_agent'))->assertStatus(403);
    }

    #[Test]
    public function reads_tenant_config_with_pbx_catalog(): void
    {
        $data = $this->getJson('/api/v1/cti-admin/pbx-config', $this->headers())->assertOk()->json('data');

        $this->assertSame(['2000', '2001'], $data['tenant']['extensions']);
        $this->assertSame(['20000'], $data['tenant']['queues']);
        $this->assertSame(['2000'], $data['tenant']['webrtc']);
        $this->assertSame(['19001234'], $data['tenant']['hotlines']);
        $byExt = collect($data['extensions'])->keyBy('extension');
        $this->assertSame(['2000', '2001', '2002', '9000'], array_column($data['extensions'], 'extension'));
        $this->assertSame(['Agent A'], $byExt['2000']['agents']);
        $this->assertSame('Quầy 1', $byExt['2000']['name']);
        $this->assertTrue($byExt['9000']['other_tenant']);
        $this->assertSame([['queue' => '20000', 'name' => 'TEST'], ['queue' => '20001', 'name' => 'CC']], $data['queues']);
    }

    #[Test]
    public function saves_config_in_mife_format_and_reloads_micti(): void
    {
        Http::fake(['http://micti.test:*' => Http::response(['code' => 200], 200)]);

        // WebRTC được chứa máy ngoài danh sách tenant (giống dữ liệu mife thật), miễn có trên tổng đài
        DB::connection('pbx_test')->table('users')->insert(['extension' => '2003', 'name' => '2003']);
        $this->putJson('/api/v1/cti-admin/pbx-config', [
            'extensions' => ['2002', '2000', '2001'], 'queues' => ['20001', '20000'],
            'webrtc' => ['2000', '2002', '2003'], 'softphone' => ['2001'],
            'names' => ['2000' => 'Lễ tân', '2002' => 'Kho', '2001' => ''],
        ], $this->headers())->assertOk()->assertJsonPath('micti_reloaded', true);

        $hotline = SharedTables::table('group_hotline')->where('groupId', 1)->first();
        $this->assertSame('2000,2001,2002', $hotline->extensions);
        $this->assertSame('20000,20001', $hotline->queues);
        $config = DB::table('group_config')->where('groupId', 1)->first();
        $this->assertSame('["2000","2002","2003"]', $config->list_extension_webrtc);
        $this->assertSame('["2001"]', $config->list_extension_softphone);
        $this->assertSame('Lễ tân', DB::table('extension_config')->where('extension', '2000')->value('agentName'));
        $this->assertSame('Kho', DB::table('extension_config')->where('extension', '2002')->value('agentName'));
        // Nhật ký giống mife: chỉ ghi trường thay đổi (extensions, queues), giá trị cũ dạng chuỗi, mới dạng mảng
        $history = DB::table('data_history')->get();
        $this->assertCount(1, $history);
        $this->assertSame('group_hotline', $history[0]->action_type);
        $this->assertSame('update', $history[0]->action);
        $this->assertSame(0, (int) $history[0]->created_by);
        $this->assertSame([['old' => [['extensions' => '2000,2001'], ['queues' => '20000']], 'new' => [['extensions' => ['2000', '2001', '2002']], ['queues' => ['20000', '20001']]]]], json_decode($history[0]->data_change, true));
        $this->assertSame('<b>Agent A </b> đã cập nhật <i>extensions,queues</i> cho nhóm: <b>1</b>', $history[0]->text);
        $this->assertSame(0, (int) SharedTables::table('group_hotline')->where('groupId', 1)->value('updated_by'));
        Http::assertSent(fn (ClientRequest $r): bool => $r->url() === 'http://micti.test:3002/restartWebhook?secret=tenant-secret-1');
        Http::assertSent(fn (ClientRequest $r): bool => $r->url() === 'http://micti.test:3001/reload-config');
    }

    #[Test]
    public function rejects_removing_extension_in_use_and_other_tenant_or_unknown_numbers(): void
    {
        Http::fake();

        $this->putJson('/api/v1/cti-admin/pbx-config', ['extensions' => ['2001'], 'queues' => []], $this->headers())
            ->assertStatus(422)->assertJsonPath('errors.0', 'Máy nhánh 2000 đang gán cho Agent A: gỡ ở tab Nhân viên trước.');
        $this->putJson('/api/v1/cti-admin/pbx-config', ['extensions' => ['2000', '9000', '7777'], 'queues' => ['99999']], $this->headers())
            ->assertStatus(422)
            ->assertJsonFragment(['Máy nhánh không có trên tổng đài: 7777'])
            ->assertJsonFragment(['Hàng đợi không có trên tổng đài: 99999'])
            ->assertJsonFragment(['Máy nhánh đang thuộc tenant khác: 9000']);
        $this->putJson('/api/v1/cti-admin/pbx-config', ['extensions' => ['2000', '2001'], 'webrtc' => ['9000']], $this->headers())
            ->assertStatus(422)->assertJsonFragment(['Máy nhánh đang thuộc tenant khác: 9000']);

        $this->assertSame('2000,2001', SharedTables::table('group_hotline')->where('groupId', 1)->value('extensions'));
        $this->assertSame(0, DB::table('data_history')->count());
        Http::assertNothingSent();
    }

    #[Test]
    public function sync_agents_reads_all_pages_keeps_status_and_adds_new(): void
    {
        SharedTables::table('groups')->where('id', 1)->update(['config' => json_encode(['domain' => 'acme.freshdesk.com', 'api_key' => 'k'])]);
        DB::table('freshdesk_config')->where('fd_userId', '1001')->update(['status' => 'disabled']);
        $page1 = [['id' => 1001, 'type' => 'support_agent', 'contact' => ['name' => 'Agent A mới', 'email' => 'agent@example.test']]];
        for ($i = 0; $i < 99; $i++) {
            $page1[] = ['id' => 5000 + $i, 'type' => 'support_agent', 'contact' => ['name' => "N{$i}", 'email' => "n{$i}@example.test"]];
        }
        Http::fake([
            'https://acme.freshdesk.com/api/v2/agents?per_page=100&page=1' => Http::response($page1, 200),
            'https://acme.freshdesk.com/api/v2/agents?per_page=100&page=2' => Http::response([
                ['id' => 6000, 'type' => 'collaborator', 'contact' => ['name' => '', 'email' => 'nameless@example.test']],
            ], 200),
        ]);

        $this->postJson('/api/v1/cti-admin/agents/sync-freshdesk', [], $this->headers())->assertOk()
            ->assertJsonPath('data.added', 100)->assertJsonPath('data.updated', 1)->assertJsonPath('data.total_freshdesk', 101);

        $a = DB::table('freshdesk_config')->where('fd_userId', '1001')->first();
        $this->assertSame('Agent A mới', $a->fd_name);
        $this->assertSame('disabled', $a->status);
        $this->assertSame('2000', $a->extension);
        $n = DB::table('freshdesk_config')->where('fd_userId', '6000')->first();
        $this->assertSame('nameless', $n->fd_name);
        $this->assertSame('active', $n->status);
        $this->assertNull($n->extension);
    }

    #[Test]
    public function sync_agents_reports_freshdesk_error(): void
    {
        SharedTables::table('groups')->where('id', 1)->update(['config' => json_encode(['domain' => 'acme.freshdesk.com', 'api_key' => 'k'])]);
        Http::fake(['https://acme.freshdesk.com/*' => Http::response(['message' => 'denied'], 401)]);

        $this->postJson('/api/v1/cti-admin/agents/sync-freshdesk', [], $this->headers())->assertStatus(502)
            ->assertJsonPath('message', 'Freshdesk trả lỗi HTTP 401 khi lấy danh sách Agent.');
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

    private function createConfigTables(): void
    {
        Schema::table('groups', function (Blueprint $t): void {
            $t->text('config')->nullable();
        });
        Schema::table('freshdesk_config', function (Blueprint $t): void {
            $t->string('fd_userType')->nullable();
            $t->dateTime('created_at')->nullable();
        });
        Schema::create('group_hotline', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            $t->text('extensions')->nullable();
            $t->string('queues')->nullable();
            $t->text('fixed_number')->nullable();
            $t->string('hotline_number')->nullable();
            $t->string('status')->default('publish');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->integer('created_by')->default(0);
            $t->integer('updated_by')->default(0);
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
        Schema::create('group_config', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            $t->text('list_extension_webrtc')->nullable();
            $t->text('list_extension_softphone')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->integer('updated_by')->nullable();
        });
        Schema::create('extension_config', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('extension');
            $t->string('agentName')->nullable();
            $t->unsignedInteger('groupId');
            $t->string('connector_server')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        DB::table('group_hotline')->insert([
            ['groupId' => 1, 'extensions' => '2000,2001', 'queues' => '20000', 'fixed_number' => '["19001234"]', 'status' => 'publish'],
            ['groupId' => 2, 'extensions' => '9000', 'queues' => '', 'fixed_number' => '[]', 'status' => 'publish'],
        ]);
        DB::table('group_config')->insert(['groupId' => 1, 'list_extension_webrtc' => '["2000"]', 'list_extension_softphone' => '[]']);
        DB::table('extension_config')->insert(['groupId' => 1, 'extension' => '2000', 'agentName' => 'Quầy 1']);
    }

    private function createPbxTables(): void
    {
        $pbx = Schema::connection('pbx_test');
        $pbx->create('users', function (Blueprint $t): void {
            $t->string('extension');
            $t->string('name')->nullable();
        });
        $pbx->create('queues_config', function (Blueprint $t): void {
            $t->string('extension');
            $t->string('descr');
        });
        DB::connection('pbx_test')->table('users')->insert([
            ['extension' => '9000', 'name' => '9000'], ['extension' => '2001', 'name' => '2001'],
            ['extension' => '2000', 'name' => '2000'], ['extension' => '2002', 'name' => '2002'],
        ]);
        DB::connection('pbx_test')->table('queues_config')->insert([['extension' => '20001', 'descr' => 'CC'], ['extension' => '20000', 'descr' => 'TEST']]);
    }
}
