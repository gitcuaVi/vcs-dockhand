<?php

declare(strict_types=1);

namespace App\Services\CtiAuth;

/**
 * Đọc cấu hình config/cti_auth.php và dựng các đối tượng đã kiểm tra độ mạnh secret.
 * Thiếu cấu hình -> CtiAuthException(503): hệ thống từ chối thay vì chạy ở chế độ mở.
 */
final class CtiAuthConfig
{
    /**
     * CTI_AUTH_ENFORCE=false (rollback khẩn cấp) chỉ có hiệu lực ngoài production.
     * Trên production luôn bắt buộc xác thực, tránh cấu hình nhầm làm hệ thống chạy ở chế độ mở.
     */
    public static function isEnforced(): bool
    {
        if (app()->isProduction()) {
            return true;
        }

        return (bool) config('cti_auth.enforce', true);
    }

    public static function tokenService(): CtiTokenService
    {
        $secret = config('cti_auth.jwt_secret');
        CtiTokenService::assertStrongSecret($secret, [config('cti_auth.app_key')]);

        return new CtiTokenService(
            (string) $secret,
            (int) config('cti_auth.access_ttl', 1800),
            (int) config('cti_auth.refresh_ttl', 43200),
        );
    }

    public static function appKey(): string
    {
        $key = config('cti_auth.app_key');
        CtiTokenService::assertStrongSecret($key, [config('cti_auth.jwt_secret')]);

        return (string) $key;
    }

    public static function cacheSeconds(): int
    {
        return max(1, (int) config('cti_auth.cache_minutes', 5)) * 60;
    }
}
