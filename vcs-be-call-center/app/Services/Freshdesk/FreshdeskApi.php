<?php

declare(strict_types=1);

namespace App\Services\Freshdesk;

use App\Services\PhoneMask;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gọi Freshdesk API cho một tenant, giữ hạn mức API chung của cả tài khoản (đo trên UAT: 50 lệnh/phút).
 * - Freshdesk trả 429: mọi lệnh của domain đó chờ hết Retry-After.
 * - Lệnh của tác vụ nền (đồng bộ, nạp dần) có ngân sách riêng: tối đa BACKGROUND_CALLS_PER_MINUTE lệnh/phút
 *   và dừng khi Freshdesk báo còn dưới BACKGROUND_RESERVE lệnh, để luôn chừa hạn mức cho Agent.
 */
final class FreshdeskApi
{
    public const BACKGROUND_CALLS_PER_MINUTE = 15;

    public const BACKGROUND_RESERVE = 20;

    private const HTTP_TIMEOUT_SECONDS = 15;

    public const DEFAULT_RETRY_AFTER_SECONDS = 60;

    /** Trần thời gian chờ ghi nhận (Retry-After bất thường quá lớn không được chặn Freshdesk lâu) */
    private const MAX_RETRY_AFTER_SECONDS = 600;

    private const REMAINING_TTL_SECONDS = 60;

    public function __construct(private readonly string $domain, private readonly string $apiKey) {}

    /** Domain / API key Freshdesk lưu ở groups.config của tenant; null nếu tenant chưa cấu hình */
    public static function forTenant(int $tenantId): ?self
    {
        $config = json_decode((string) \App\Services\MitekNative\SharedTables::table('groups')->where('id', $tenantId)->value('config'), true);
        $config = is_array($config) ? $config : [];
        $domain = (string) ($config['domain'] ?? ($config['freshdesk']['domain'] ?? ''));
        $apiKey = FreshdeskKey::fromConfig($config);
        if ($domain === '' || $apiKey === '') {
            return null;
        }

        return new self((string) preg_replace('#^https?://#', '', rtrim($domain, '/')), trim($apiKey));
    }

    public function domain(): string
    {
        return strtolower($this->domain);
    }

    /**
     * @param  array<string, scalar>  $query
     *
     * @throws FreshdeskRateLimited
     * @throws FreshdeskBudgetExhausted chỉ với $background = true
     * @throws FreshdeskLookupFailed
     */
    public function get(string $path, array $query = [], bool $background = false): Response
    {
        $this->ensureNotRateLimited();
        if ($background) {
            $this->reserveBackgroundCall();
        }

        try {
            $response = Http::timeout(self::HTTP_TIMEOUT_SECONDS)->withBasicAuth($this->apiKey, 'X')->acceptJson()
                ->get("https://{$this->domain}{$path}", $query);
        } catch (Throwable $e) {
            // Chi tiết lỗi (máy chủ, proxy, chứng chỉ) chỉ ghi log, không trả cho người dùng
            Log::warning("[FreshdeskApi] Không kết nối được {$this->domain}{$path}: ".PhoneMask::scrub($e->getMessage()));
            throw new FreshdeskLookupFailed(504, 'Không kết nối được Freshdesk. Vui lòng thử lại sau.');
        }

        return $this->check($response, $path);
    }

    /**
     * Ghi (PUT) lên Freshdesk, cùng cơ chế hạn mức / lỗi với get()
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws FreshdeskRateLimited
     * @throws FreshdeskLookupFailed
     */
    public function put(string $path, array $payload): Response
    {
        $this->ensureNotRateLimited();

        try {
            $response = Http::timeout(self::HTTP_TIMEOUT_SECONDS)->withBasicAuth($this->apiKey, 'X')->acceptJson()
                ->put("https://{$this->domain}{$path}", $payload);
        } catch (Throwable $e) {
            Log::warning("[FreshdeskApi] Không kết nối được {$this->domain}{$path}: ".PhoneMask::scrub($e->getMessage()));
            throw new FreshdeskLookupFailed(504, 'Không kết nối được Freshdesk. Vui lòng thử lại sau.');
        }

        return $this->check($response, $path);
    }

    private function cacheKey(string $name): string
    {
        return "fd:{$name}:".$this->domain();
    }

    private static function rateLimitKey(string $domain): string
    {
        return 'fd:rate-limited-until:'.strtolower($domain);
    }

    /**
     * Số giây còn phải chờ trước khi gọi lại domain này (0 = gọi được). Dùng chung cho mọi đường gọi Freshdesk
     * (FreshdeskApi và các lệnh cURL trong CallTicketController), để một lần 429 làm tất cả cùng dừng.
     */
    public static function rateLimitedFor(string $domain): int
    {
        return max(0, (int) Cache::get(self::rateLimitKey($domain), 0) - time());
    }

    /** Ghi nhận Freshdesk trả 429: mọi lệnh tới domain này chờ hết $seconds giây */
    public static function markRateLimited(string $domain, int $seconds): void
    {
        $seconds = max(1, min($seconds, self::MAX_RETRY_AFTER_SECONDS));
        Cache::put(self::rateLimitKey($domain), time() + $seconds, $seconds);
    }

    private function ensureNotRateLimited(): void
    {
        $wait = self::rateLimitedFor($this->domain);
        if ($wait > 0) {
            throw new FreshdeskRateLimited($wait);
        }
    }

    /** Ngân sách lệnh của tác vụ nền trong phút hiện tại */
    private function reserveBackgroundCall(): void
    {
        $remaining = Cache::get($this->cacheKey('ratelimit-remaining'));
        if (is_int($remaining) && $remaining < self::BACKGROUND_RESERVE) {
            throw new FreshdeskBudgetExhausted("Hạn mức Freshdesk còn {$remaining} lệnh, chừa cho Agent");
        }
        $minuteKey = $this->cacheKey('background-calls').':'.date('YmdHi');
        Cache::add($minuteKey, 0, 120);
        if ((int) Cache::increment($minuteKey) > self::BACKGROUND_CALLS_PER_MINUTE) {
            throw new FreshdeskBudgetExhausted('Tác vụ nền đã dùng hết '.self::BACKGROUND_CALLS_PER_MINUTE.' lệnh của phút này');
        }
    }

    private function check(Response $response, string $path): Response
    {
        $remaining = $response->header('X-Ratelimit-Remaining');
        if ($remaining !== '') {
            Cache::put($this->cacheKey('ratelimit-remaining'), (int) $remaining, self::REMAINING_TTL_SECONDS);
        }

        if ($response->status() === 429) {
            $wait = (int) $response->header('Retry-After') ?: self::DEFAULT_RETRY_AFTER_SECONDS;
            self::markRateLimited($this->domain, $wait);
            Log::warning("[FreshdeskApi] Freshdesk 429 ({$path}), tạm dừng gọi {$wait}s cho {$this->domain}");
            throw new FreshdeskRateLimited($wait);
        }
        if (! $response->successful()) {
            $cause = $response->json('description') ?? $response->json('message') ?? $response->json('errors.0.message') ?? 'Freshdesk không trả nguyên nhân';
            Log::warning("[FreshdeskApi] HTTP {$response->status()} ({$path}): ".PhoneMask::scrub(mb_substr((string) $cause, 0, 200)));
            throw new FreshdeskLookupFailed($response->status(), "Freshdesk trả lỗi HTTP {$response->status()}.");
        }
        if ($remaining !== '' && (int) $remaining < 5) {
            Log::info("[FreshdeskApi] Hạn mức Freshdesk còn {$remaining}/".$response->header('X-Ratelimit-Total')." lệnh trong phút này ({$this->domain})");
        }

        return $response;
    }
}
