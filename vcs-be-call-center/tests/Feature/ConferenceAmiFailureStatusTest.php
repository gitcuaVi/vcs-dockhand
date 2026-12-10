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
 * Finding T8 (review DH01 vòng 2): lỗi phía tổng đài (AMI) không được trả HTTP 401.
 * App coi mọi 401 là token hết hạn, làm mới token rồi gửi lại cùng yêu cầu (lệnh mời hội nghị bị gửi hai lần).
 */
final class ConferenceAmiFailureStatusTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    /** @var resource|false|null */
    private $amiProcess = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent();
        DB::table('freshdesk_config')->insert([
            'fd_userId' => '1002', 'fd_email' => 'b@example.test', 'fd_name' => 'Agent B', 'extension' => '2001',
            'groupId' => 1, 'status' => 'active', 'type' => 'hotdesk', 'device' => 'webrtc',
        ]);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->amiProcess)) {
            proc_terminate($this->amiProcess);
            proc_close($this->amiProcess);
        }
        parent::tearDown();
    }

    /** Máy chủ AMI giả: chào, rồi trả lỗi cho lệnh Login */
    private function startFakeAmi(): int
    {
        $script = tempnam(sys_get_temp_dir(), 'ami').'.php';
        file_put_contents($script, <<<'PHP'
            <?php
            $server = stream_socket_server('tcp://127.0.0.1:'.$argv[1]);
            $conn = stream_socket_accept($server, 10);
            fwrite($conn, "Asterisk Call Manager/9.0.0\r\n");
            while (($line = fgets($conn)) !== false) {
                if (trim($line) === '') {
                    fwrite($conn, "Response: Error\r\nMessage: Authentication failed\r\n\r\n");
                    break;
                }
            }
            sleep(1);
            PHP);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        $this->amiProcess = proc_open([PHP_BINARY, $script, (string) $port], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        for ($i = 0; $i < 50; $i++) {
            if ($conn = @fsockopen('127.0.0.1', $port)) {
                fclose($conn);
                // Kết nối thăm dò đã tiêu mất lượt accept: khởi động lại máy chủ giả cho yêu cầu thật
                proc_terminate($this->amiProcess);
                proc_close($this->amiProcess);
                usleep(100_000);
                $this->amiProcess = proc_open([PHP_BINARY, $script, (string) $port], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                usleep(300_000);

                return $port;
            }
            usleep(50_000);
        }
        $this->fail('Máy chủ AMI giả không khởi động được');
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_agent'])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }

    #[Test]
    public function ami_login_failure_is_503_not_401(): void
    {
        config(['ami.host' => '127.0.0.1', 'ami.port' => $this->startFakeAmi(), 'ami.username' => 'u', 'ami.secret' => 's']);

        $response = $this->postJson('/api/v1/calls/conference-start', ['agent_ext' => '2000', 'target_ext' => '2001'], $this->headers());

        $response->assertStatus(503);
        $this->assertSame(503, $response->json('code'));
    }

    #[Test]
    public function an_invalid_token_is_still_401_so_the_app_can_refresh_it(): void
    {
        $this->postJson('/api/v1/calls/conference-start', ['agent_ext' => '2000', 'target_ext' => '2001'])
            ->assertStatus(401);
    }
}
