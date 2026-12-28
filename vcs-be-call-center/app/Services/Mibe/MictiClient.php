<?php

declare(strict_types=1);

namespace App\Services\Mibe;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gọi micti (socket CTI của Mitek) qua mạng nội bộ.
 */
class MictiClient
{
    /** micti trả 401 cho mọi request thiếu mã nội bộ */
    public const INTERNAL_KEY_HEADER = 'X-Internal-Key';

    private const RELOAD_TIMEOUT_SECONDS = 10;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
    ) {}

    public static function fromConfig(): self
    {
        return new self((string) config('mibe.micti_host'), (int) config('mibe.micti_port'));
    }

    /**
     * Request tới micti, kèm mã nội bộ.
     */
    public static function request(int $timeoutSeconds): PendingRequest
    {
        return Http::timeout($timeoutSeconds)->withHeaders([self::INTERNAL_KEY_HEADER => (string) config('mibe.micti_internal_key')]);
    }

    /**
     * Yêu cầu micti nạp lại cấu hình máy nhánh sau khi freshdesk_config thay đổi.
     * Giống mibe: lỗi không chặn thao tác (máy nhánh đã lưu), chỉ ghi log.
     */
    public function reloadConfig(string $context): void
    {
        $this->get("http://{$this->host}:{$this->port}/reload-config", [], $context, 'reload-config');
    }

    /**
     * Yêu cầu micti nạp lại groups + group_hotline (máy nhánh / hàng đợi của tenant) sau khi đổi cấu hình,
     * giống mibe gốc khi lưu hotline. Trả false nếu micti không xác nhận.
     */
    public function restartWebhook(string $secret, string $context): bool
    {
        $port = (int) config('mibe.micti_cti_port');

        return $this->get("http://{$this->host}:{$port}/restartWebhook", ['secret' => $secret], $context, 'restartWebhook');
    }

    /**
     * @param  array<string, string>  $query
     */
    private function get(string $url, array $query, string $context, string $action): bool
    {
        try {
            $response = self::request(self::RELOAD_TIMEOUT_SECONDS)->accept('*/*')->get($url, $query);
            if ($response->successful()) {
                return true;
            }
            Log::warning("[{$context}] micti {$action} trả HTTP {$response->status()}");
        } catch (Throwable $e) {
            Log::warning("[{$context}] Không gọi được micti {$action}: ".$e->getMessage());
        }

        return false;
    }
}
