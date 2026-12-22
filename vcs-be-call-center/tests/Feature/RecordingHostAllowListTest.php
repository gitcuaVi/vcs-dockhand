<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Finding N1 (review DH01 vòng 2): chống SSRF ở /calls/download-recording.
 * Host được phép tải chỉ do người vận hành đặt (APP_URL, RECORDING_URL, CTI_RECORDING_HOSTS). Ô "Máy chủ ghi âm" Admin tenant nhập
 * không mở thêm host; màn Tenant hiển thị RECORDING_URL. Công tắc CTI_RECORDING_TENANT_HOST=true quay về hành vi cũ.
 */
final class RecordingHostAllowListTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    /** Cổng 9 (discard) trên máy cục bộ: kết nối bị từ chối ngay, không ra mạng thật */
    private const ENV_HOST_URL = 'http://127.0.0.1:9';

    private const TENANT_HOST_URL = 'http://127.0.0.2:9';

    private const INTERNAL_URL = 'http://127.0.0.3:9';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_admin');
        TenantAdminTest::createTenantTables();
        config([
            'app.recording_url' => self::ENV_HOST_URL,
            'mibe.micti_host' => 'micti.test',
            'mibe.micti_cti_port' => 3002,
            'database.connections.pbx_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'mibe.pbx_connection' => 'pbx_test',
        ]);
        $this->createPbxTables();
        Http::fake(['http://micti.test:*' => Http::response('ok', 200)]);
        DB::table('groups')->where('id', 1)->update(['recording_url' => self::TENANT_HOST_URL.'/']);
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
    }

    private function download(string $url): TestResponse
    {
        return $this->getJson('/api/v1/calls/download-recording?url='.urlencode($url), $this->headers());
    }

    private function storedRecordingUrl(): ?string
    {
        $value = DB::table('groups')->where('id', 1)->value('recording_url');

        return $value === null ? null : (string) $value;
    }

    private function generalPayload(string $recordingUrl): array
    {
        return ['group_name' => 'POC', 'connector_server' => 'voice_server_1', 'fixed_number' => ['02873000593'], 'recording_url' => $recordingUrl];
    }

    // ---------- Tải ghi âm ----------

    #[Test]
    public function host_from_recording_url_env_is_allowed(): void
    {
        $this->download(self::ENV_HOST_URL.'/x.ogg')->assertStatus(404);
    }

    #[Test]
    public function host_typed_by_tenant_admin_is_not_allowed_by_default(): void
    {
        $this->download(self::TENANT_HOST_URL.'/x.ogg')->assertStatus(403);
    }

    #[Test]
    public function arbitrary_internal_host_is_refused(): void
    {
        $this->download(self::INTERNAL_URL.'/x.ogg')->assertStatus(403);
    }

    #[Test]
    public function host_listed_by_the_operator_is_allowed(): void
    {
        config(['cti_auth.recording_hosts' => ['127.0.0.3']]);

        $this->download(self::INTERNAL_URL.'/x.ogg')->assertStatus(404);
    }

    #[Test]
    public function recording_storage_host_is_allowed_only_when_its_public_link_is_enabled(): void
    {
        config(['filesystems.disks.recordings.driver' => 's3', 'filesystems.disks.recordings.endpoint' => self::INTERNAL_URL]);
        $this->download(self::INTERNAL_URL.'/vcs-callcenter/recordings/x.ogg')->assertStatus(403);

        config(['filesystems.disks.recordings.public_link' => true]);
        $this->download(self::INTERNAL_URL.'/vcs-callcenter/recordings/x.ogg')->assertStatus(404);
    }

    #[Test]
    public function kill_switch_restores_the_old_tenant_host_behaviour(): void
    {
        config(['cti_auth.recording_tenant_host' => true]);

        $this->download(self::TENANT_HOST_URL.'/x.ogg')->assertStatus(404);
    }

    // ---------- Màn Tenant ----------

    #[Test]
    public function tenant_screen_shows_recording_url_from_env_as_locked(): void
    {
        $this->getJson('/api/v1/cti-admin/tenant', $this->headers())->assertOk()
            ->assertJsonPath('data.general.recording_url', self::ENV_HOST_URL.'/')
            ->assertJsonPath('data.general.recording_url_locked', true);
    }

    #[Test]
    public function saving_general_ignores_the_recording_url_sent_by_the_client(): void
    {
        $this->putJson('/api/v1/cti-admin/tenant/general', $this->generalPayload('http://169.254.169.254/'), $this->headers())->assertOk();

        $this->assertSame(self::ENV_HOST_URL.'/', $this->storedRecordingUrl(), 'Cột được đồng bộ với RECORDING_URL, không nhận giá trị client');
    }

    #[Test]
    public function invalid_recording_url_from_the_client_does_not_block_saving_when_locked(): void
    {
        $this->putJson('/api/v1/cti-admin/tenant/general', $this->generalPayload('ftp://x'), $this->headers())->assertOk();
    }

    #[Test]
    public function empty_env_leaves_the_stored_recording_url_untouched_and_is_reported_missing(): void
    {
        config(['app.recording_url' => '']);

        $this->putJson('/api/v1/cti-admin/tenant/general', $this->generalPayload('http://169.254.169.254/'), $this->headers())->assertOk();

        $this->assertSame(self::TENANT_HOST_URL.'/', $this->storedRecordingUrl());
        $this->assertContains('Máy chủ ghi âm', $this->getJson('/api/v1/cti-admin/tenant', $this->headers())->json('data.missing'));
    }

    #[Test]
    public function kill_switch_lets_the_tenant_admin_edit_the_field_again(): void
    {
        config(['cti_auth.recording_tenant_host' => true]);

        $this->putJson('/api/v1/cti-admin/tenant/general', $this->generalPayload('https://rec.example.test'), $this->headers())->assertOk();

        $this->assertSame('https://rec.example.test/', $this->storedRecordingUrl());
        $this->getJson('/api/v1/cti-admin/tenant', $this->headers())
            ->assertJsonPath('data.general.recording_url', 'https://rec.example.test/')
            ->assertJsonPath('data.general.recording_url_locked', false);
    }
}
