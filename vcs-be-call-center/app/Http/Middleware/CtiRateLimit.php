<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Giới hạn số lần gọi một route theo tài khoản CTI: mỗi tài khoản của mỗi tenant (lấy từ token) có riêng một hạn mức mỗi phút.
 * Cách dùng: ->middleware('cti.ratelimit:<tên>,<số lần mỗi phút>'), khai báo SAU cti.auth và cti.perm để chỉ tính request đã xác thực
 * và đủ quyền (request bị 401/403 không ăn vào hạn mức).
 *
 * Không dùng middleware throttle của Laravel vì nó được xếp trước cti.auth theo danh sách ưu tiên, nên chưa biết tài khoản.
 * Quá giới hạn: 429 kèm Retry-After. Chỉ áp cho route khai báo, không đụng route khác.
 */
final class CtiRateLimit
{
    private const WINDOW_SECONDS = 60;

    public function handle(Request $request, Closure $next, string $name, string $maxPerMinute = '60'): Response
    {
        $max = max(1, (int) $maxPerMinute);
        $key = self::key($request, $name);

        if (RateLimiter::tooManyAttempts($key, $max)) {
            $wait = max(1, RateLimiter::availableIn($key));

            return response()->json([
                'code' => 429,
                'message' => "Gọi quá nhiều lần (tối đa {$max} lần mỗi phút), thử lại sau {$wait} giây.",
            ], 429, ['Retry-After' => (string) $wait, 'X-RateLimit-Limit' => (string) $max, 'X-RateLimit-Remaining' => '0']);
        }

        RateLimiter::hit($key, self::WINDOW_SECONDS);
        $response = $next($request);
        $response->headers->set('X-RateLimit-Limit', (string) $max);
        $response->headers->set('X-RateLimit-Remaining', (string) RateLimiter::remaining($key, $max));

        return $response;
    }

    /** Theo tenant và tài khoản trong token; không có token thì theo IP (không xảy ra khi đặt sau cti.auth) */
    private static function key(Request $request, string $name): string
    {
        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);
        $who = isset($claims['gid'])
            ? 'tenant:'.$claims['gid'].':user:'.($claims['sub'] ?? '0')
            : 'ip:'.$request->ip();

        return "cti-ratelimit:{$name}:{$who}";
    }
}
