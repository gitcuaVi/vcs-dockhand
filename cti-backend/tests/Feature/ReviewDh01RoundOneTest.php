<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AsteriskAmiService;
use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\Freshdesk\FreshdeskApi;
use App\Services\Freshdesk\FreshdeskLookupFailed;
use App\Services\RecordingConverter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Finding review DH01 vòng 1 (VCC2_DH01_review_dev_r1_02122026.xlsx): B1, B2, B3, B4, B5.
 * Người gọi trong các test: Agent 1001, máy nhánh 2000, tenant 1.
 */
final class ReviewDh01RoundOneTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    /** @var array<int, resource> */
    private array $processes = [];

    /** @var array<int, string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_agent');
        // Admin cùng tenant: máy nhánh 2003
        DB::table('freshdesk_config')->insert([
            'fd_userId' => '1003', 'fd_email' => 'admin@example.test', 'fd_name' => 'Admin', 'extension' => '2003',
            'groupId' => 1, 'status' => 'active', 'type' => 'hotdesk', 'device' => 'webrtc',
        ]);
        DB::table('cti_user_roles')->insert(['tenant_id' => 1, 'fd_user_id' => '1003', 'role_code' => 'cti_admin']);
        Schema::create('call_flow_sessions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->string('root_call_id', 64)->nullable();
            foreach (['flow_type', 'flow_status', 'status', 'source_extension', 'from_extension', 'target_extension', 'to_extension', 'current_owner_extension', 'room_id', 'metadata'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('ended_at')->nullable();
            $t->timestamps();
        });
        // Không có tổng đài thật: lệnh AMI thất bại ngay thay vì chờ timeout
        config(['ami.host' => '', 'ami.username' => '', 'ami.secret' => '']);
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /**
     * @return array<string, string>
     */
    private function agentHeaders(): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_agent'])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }

    // ---------- B1: my-permissions lấy user theo token ----------

    #[Test]
    public function b1_my_permissions_ignores_identity_in_body(): void
    {
        $this->postJson('/api/v1/cti/my-permissions', ['email' => 'admin@example.test', 'userId' => '1003'], $this->agentHeaders())
            ->assertOk()
            ->assertJsonPath('data.role_code', 'cti_agent')
            ->assertJsonPath('data.extension', '2000');
    }

    // ---------- B2: hội nghị chỉ thao tác trên máy nhánh của chính mình ----------

    #[Test]
    public function b2_cannot_start_conference_from_another_agents_extension(): void
    {
        $this->postJson('/api/v1/calls/conference-start', ['agent_ext' => '2003', 'target_ext' => '2000'], $this->agentHeaders())
            ->assertStatus(403);
    }

    #[Test]
    public function b2_cannot_stop_conference_of_another_agent(): void
    {
        $this->postJson('/api/v1/calls/conference-end', ['action' => 'stop_conference', 'agent_ext' => '2003', 'target_ext' => '2000'], $this->agentHeaders())
            ->assertStatus(403);
    }

    #[Test]
    public function b2_cannot_make_another_extension_leave_conference(): void
    {
        $this->postJson('/api/v1/calls/conference-leave', ['room_id' => 'conf_2003', 'leaving_ext' => '2003'], $this->agentHeaders())
            ->assertStatus(403);
        $this->postJson('/api/v1/calls/conference-end', ['action' => 'leave', 'room_id' => 'conf_2003', 'leaving_ext' => '2003'], $this->agentHeaders())
            ->assertStatus(403);
    }

    #[Test]
    public function b2_own_extension_can_leave_conference(): void
    {
        $this->postJson('/api/v1/calls/conference-leave', ['room_id' => 'conf_2000', 'leaving_ext' => '2000'], $this->agentHeaders())
            ->assertOk();
    }

    // ---------- B3: không lộ lỗi nội bộ, không tắt xác thực trên production ----------

    #[Test]
    public function b3_auth_cannot_be_disabled_in_production(): void
    {
        config(['cti_auth.enforce' => false]);
        $this->assertFalse(CtiAuthConfig::isEnforced(), 'Môi trường test vẫn cho tắt để rollback khẩn cấp');

        $this->app['env'] = 'production';
        $this->assertTrue(CtiAuthConfig::isEnforced());
    }

    #[Test]
    public function b3_env_example_defaults_to_debug_off(): void
    {
        $this->assertMatchesRegularExpression('/^APP_DEBUG=false$/m', (string) file_get_contents(base_path('.env.example')));
    }

    #[Test]
    public function b3_freshdesk_connection_error_does_not_expose_details(): void
    {
        Http::fake(static fn () => throw new ConnectionException('cURL error 6: Could not resolve host internal-proxy.local'));

        $message = $this->freshdeskFailureMessage();

        $this->assertStringNotContainsString('internal-proxy.local', $message);
        $this->assertSame('Không kết nối được Freshdesk. Vui lòng thử lại sau.', $message);
    }

    #[Test]
    public function b3_freshdesk_http_error_does_not_echo_response_body(): void
    {
        Http::fake(['*' => Http::response(['description' => 'Validation failed at db-node-7'], 400)]);

        $message = $this->freshdeskFailureMessage();

        $this->assertStringNotContainsString('db-node-7', $message);
        $this->assertSame('Freshdesk trả lỗi HTTP 400.', $message);
    }

    #[Test]
    public function b3_ami_connection_error_does_not_expose_host(): void
    {
        config(['ami.host' => '127.0.0.1', 'ami.port' => $this->unusedPort(), 'ami.username' => 'u', 'ami.secret' => 's']);

        $res = AsteriskAmiService::getConfbridgeMembers('conf_2000');

        $this->assertFalse($res['success']);
        $this->assertStringNotContainsString('127.0.0.1', (string) $res['error']);
    }

    private function freshdeskFailureMessage(): string
    {
        try {
            (new FreshdeskApi('demo.freshdesk.com', 'key'))->get('/api/v2/contacts');
        } catch (FreshdeskLookupFailed $e) {
            return $e->getMessage();
        }
        $this->fail('Phải ném FreshdeskLookupFailed');
    }

    // ---------- B4: tải ghi âm không đi theo chuyển hướng ----------

    #[Test]
    public function b4_recording_download_does_not_follow_redirects(): void
    {
        $port = $this->startHttpServer(<<<'PHP'
            <?php
            if ($_SERVER['REQUEST_URI'] === '/internal.wav') { echo 'NOI-DUNG-MAY-NOI-BO'; return; }
            header('Location: /internal.wav', true, 302);
            PHP);
        $dest = $this->tempFile();

        $ok = (new RecordingConverter)->downloadRecording("http://127.0.0.1:{$port}/redirect.wav", $dest);

        $this->assertFalse($ok);
        $this->assertFileDoesNotExist($dest);
    }

    // ---------- B5: lệnh AMI không chèn được dòng lệnh mới ----------

    #[Test]
    public function b5_ami_command_fields_cannot_inject_extra_actions(): void
    {
        $log = $this->startFakeAmi();

        AsteriskAmiService::kickConfbridgeChannel('conf_2000', "PJSIP/2000-1\r\n\r\nAction: Originate\r\nChannel: PJSIP/9999");

        usleep(200_000);
        $actions = array_map(static fn (string $l): array => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($log))));
        $names = array_map(static fn (array $a): string => strtolower($a['Action'] ?? ''), $actions);
        $this->assertNotContains('originate', $names);
        $this->assertContains('confbridgekick', $names);
    }

    // ---------- tiện ích ----------

    private function unusedPort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($sock, false), strrpos((string) stream_socket_get_name($sock, false), ':') + 1);
        fclose($sock);

        return $port;
    }

    private function tempFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'rv1');
        @unlink($file);
        $this->tempFiles[] = $file;

        return $file;
    }

    private function startHttpServer(string $router): int
    {
        $script = tempnam(sys_get_temp_dir(), 'rtr').'.php';
        file_put_contents($script, $router);
        $this->tempFiles[] = $script;
        $port = $this->unusedPort();
        $this->processes[] = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        for ($i = 0; $i < 50; $i++) {
            $conn = @fsockopen('127.0.0.1', $port);
            if ($conn) {
                fclose($conn);

                return $port;
            }
            usleep(50_000);
        }
        $this->fail('Máy chủ HTTP giả không khởi động được');
    }

    private function startFakeAmi(): string
    {
        $port = $this->unusedPort();
        $log = tempnam(sys_get_temp_dir(), 'ami');
        $this->tempFiles[] = $log;
        $this->processes[] = proc_open(
            [PHP_BINARY, base_path('tests/Support/fake_ami_server.php'), (string) $port, $log, '1', 'loop'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertSame("ready\n", fgets($pipes[1]), 'Tổng đài giả không khởi động được');
        config(['ami.host' => '127.0.0.1', 'ami.port' => $port, 'ami.username' => 'u', 'ami.secret' => 's']);

        return $log;
    }
}
