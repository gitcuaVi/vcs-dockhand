<?php

declare(strict_types=1);

namespace App\Services\Ami;

use RuntimeException;

/**
 * Client Asterisk AMI tối giản qua TCP socket, thay cho PAMI\Client\Impl\ClientImpl
 * (thư viện PAMI không còn bảo trì và không chạy trên PHP 8.5).
 *
 * Hỗ trợ Action trả 1 khối Response và Action trả danh sách sự kiện (EventList: start ... Complete).
 * Đăng nhập với "Events: off" nên chỉ nhận phản hồi của chính các Action đã gửi.
 */
class AmiClient
{
    private const LINE_MAX_BYTES = 8192;

    /** @var resource|null */
    private $socket = null;

    private int $sequence = 0;

    /**
     * @param  array{host: string, port: int, username: string, secret: string, connect_timeout?: int, read_timeout?: int}  $options
     *                                                                                                                                read_timeout tính bằng mili giây (giống PAMI)
     */
    public function __construct(private readonly array $options) {}

    public function open(): void
    {
        $host = (string) $this->options['host'];
        $port = (int) $this->options['port'];
        $connectTimeout = (int) ($this->options['connect_timeout'] ?? 3);

        // Lỗi kết nối được báo bằng exception bên dưới, không để PHP phát warning
        set_error_handler(static fn (): bool => true);
        try {
            $socket = fsockopen($host, $port, $errno, $errstr, $connectTimeout);
        } finally {
            restore_error_handler();
        }
        if ($socket === false) {
            throw new RuntimeException("Không thể kết nối AMI {$host}:{$port} - {$errstr} ({$errno})");
        }
        $this->socket = $socket;
        $this->applyReadTimeout();

        // Dòng chào: "Asterisk Call Manager/x.y.z"
        $this->readLine();

        $login = $this->send(AmiAction::make('Login', [
            'Username' => (string) $this->options['username'],
            'Secret' => (string) $this->options['secret'],
            'Events' => 'off',
        ]));
        if (! $login->isSuccess()) {
            $this->close();
            throw new RuntimeException('Xác thực AMI thất bại: '.$login->getMessage());
        }
    }

    public function send(AmiAction $action): AmiMessage
    {
        if ($this->socket === null) {
            throw new RuntimeException('Chưa mở kết nối AMI.');
        }

        $actionId = $action->actionId() ?? ('cti_'.getmypid().'_'.(++$this->sequence).'_'.bin2hex(random_bytes(4)));
        $action = $action->withActionId($actionId);
        $this->write($action->serialize());

        $response = $this->readResponseFor($actionId);
        if (strcasecmp((string) $response->getKey('EventList'), 'start') !== 0) {
            return $response;
        }

        return $response->withEvents($this->readEventListFor($actionId));
    }

    public function close(): void
    {
        if ($this->socket === null) {
            return;
        }
        try {
            @fwrite($this->socket, AmiAction::make('Logoff')->serialize());
        } finally {
            @fclose($this->socket);
            $this->socket = null;
        }
    }

    private function readResponseFor(string $actionId): AmiMessage
    {
        while (true) {
            $block = $this->readBlock();
            if (isset($block['response']) && ($block['actionid'] ?? $actionId) === $actionId) {
                return new AmiMessage($block);
            }
        }
    }

    /**
     * @return array<int, AmiMessage>
     */
    private function readEventListFor(string $actionId): array
    {
        $events = [];
        while (true) {
            $block = $this->readBlock();
            if (($block['actionid'] ?? null) !== $actionId) {
                continue;
            }
            $message = new AmiMessage($block);
            if (strcasecmp((string) $message->getKey('EventList'), 'Complete') === 0
                || str_ends_with(strtolower($message->getName()), 'complete')) {
                return $events;
            }
            $events[] = $message;
        }
    }

    /**
     * Đọc một khối "Key: Value" kết thúc bằng dòng trống. Khóa trả về viết thường.
     *
     * @return array<string, string>
     */
    private function readBlock(): array
    {
        $block = [];
        while (true) {
            $line = $this->readLine();
            $trimmed = trim($line);
            if ($trimmed === '') {
                if ($block !== []) {
                    return $block;
                }

                continue;
            }
            $parts = explode(':', $trimmed, 2);
            if (count($parts) === 2) {
                $block[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }
    }

    private function readLine(): string
    {
        $line = fgets($this->socket, self::LINE_MAX_BYTES);
        if ($line === false) {
            $meta = stream_get_meta_data($this->socket);
            $reason = ! empty($meta['timed_out']) ? 'hết thời gian chờ' : 'kết nối bị đóng';
            throw new RuntimeException("Không đọc được phản hồi AMI ({$reason}).");
        }

        return $line;
    }

    private function write(string $payload): void
    {
        if (@fwrite($this->socket, $payload) === false) {
            throw new RuntimeException('Không gửi được lệnh tới AMI.');
        }
    }

    private function applyReadTimeout(): void
    {
        $readTimeoutMs = max(1, (int) ($this->options['read_timeout'] ?? 4000));
        stream_set_timeout($this->socket, intdiv($readTimeoutMs, 1000), ($readTimeoutMs % 1000) * 1000);
    }
}
