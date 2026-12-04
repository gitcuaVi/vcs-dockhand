<?php

declare(strict_types=1);

namespace Tests\Unit\Ami;

use App\Services\Ami\AmiAction;
use App\Services\Ami\AmiClient;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Chạy client AMI với một tổng đài giả qua TCP thật (tests/Support/fake_ami_server.php).
 */
final class AmiClientTest extends TestCase
{
    /** @var resource|null */
    private $process = null;

    private string $logFile = '';

    private int $port = 0;

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        if ($this->logFile !== '' && is_file($this->logFile)) {
            unlink($this->logFile);
        }
        parent::tearDown();
    }

    private function startServer(bool $loginOk = true): AmiClient
    {
        $this->port = random_int(20000, 40000);
        $this->logFile = tempnam(sys_get_temp_dir(), 'ami');
        $cmd = [PHP_BINARY, __DIR__.'/../../Support/fake_ami_server.php', (string) $this->port, $this->logFile, $loginOk ? '1' : '0'];
        $this->process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertSame("ready\n", fgets($pipes[1]), 'Tổng đài giả không khởi động được');

        return new AmiClient(['host' => '127.0.0.1', 'port' => $this->port, 'username' => 'u', 'secret' => 's', 'read_timeout' => 3000]);
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function sentActions(): array
    {
        usleep(100_000);

        return array_map(static fn (string $line): array => json_decode($line, true), array_filter(explode("\n", (string) file_get_contents($this->logFile))));
    }

    #[Test]
    public function event_list_action_collects_only_its_own_events_until_complete(): void
    {
        $client = $this->startServer();
        $client->open();
        $response = $client->send(AmiAction::make('QueueStatus', ['Queue' => null]));
        $client->close();

        $this->assertTrue($response->isSuccess());
        $names = array_map(static fn ($e): string => $e->getName(), $response->getEvents());
        $this->assertSame(['QueueParams', 'QueueMember', 'QueueEntry'], $names);
        $member = $response->getEvents()[1];
        $this->assertSame('Local/2000@from-queue/n', $member->getKey('Location'));
        $this->assertSame('LUNCH', $member->getKey('pausedreason'), 'Tra khóa không phân biệt hoa thường');
        $this->assertNull($member->getKey('KhongCo'));
    }

    #[Test]
    public function login_uses_events_off_and_actions_are_serialized_like_pami(): void
    {
        $client = $this->startServer();
        $client->open();
        $response = $client->send(AmiAction::make('QueuePause', ['Interface' => 'Local/2000@from-queue/n', 'Paused' => 'false', 'Queue' => '20000', 'Reason' => null]));
        $client->close();

        $this->assertTrue($response->isSuccess());
        $this->assertSame('OK QueuePause', $response->getMessage());

        [$login, $pause, $logoff] = $this->sentActions();
        $this->assertSame(['Action' => 'Login', 'Username' => 'u', 'Secret' => 's', 'Events' => 'off'], array_diff_key($login, ['ActionID' => 1]));
        $this->assertSame('false', $pause['Paused']);
        $this->assertArrayNotHasKey('Reason', $pause, 'Trường null không được gửi');
        $this->assertSame('Logoff', $logoff['Action']);
    }

    #[Test]
    public function explicit_action_id_is_kept(): void
    {
        $client = $this->startServer();
        $client->open();
        $client->send(AmiAction::make('Originate', ['Channel' => 'PJSIP/2001', 'ActionID' => 'spy_abc', 'Async' => 'true']));
        $client->close();

        $this->assertSame('spy_abc', $this->sentActions()[1]['ActionID']);
    }

    #[Test]
    public function failed_login_throws(): void
    {
        $client = $this->startServer(false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Xác thực AMI thất bại');
        $client->open();
    }

    #[Test]
    public function unreachable_host_throws(): void
    {
        $client = new AmiClient(['host' => '127.0.0.1', 'port' => 1, 'username' => 'u', 'secret' => 's', 'connect_timeout' => 1]);

        $this->expectException(RuntimeException::class);
        $client->open();
    }

    #[Test]
    public function line_breaks_in_values_cannot_inject_extra_fields(): void
    {
        $payload = AmiAction::make('QueuePause', ['Reason' => "LUNCH\r\nAction: Originate"])->serialize();

        $this->assertStringNotContainsString("\r\nAction: Originate", $payload);
    }
}
