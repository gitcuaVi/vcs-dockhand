<?php

declare(strict_types=1);

namespace App\Services\CtiAuth;

use Illuminate\Support\Facades\DB;

/**
 * App key theo tenant (finding A1 phần 1 review DH01).
 * - Key trong bảng cti_tenant_app_keys (lưu SHA-256): key riêng của tenant đó.
 * - Key trong .env (CTI_APP_KEY): key của tenant CTI_APP_KEY_TENANT, để trống = tenant đầu tiên trong groups
 *   (giữ nguyên cấu hình app đang chạy).
 */
final class TenantAppKeys
{
    public const TABLE = 'cti_tenant_app_keys';

    /** Kết quả resolve(): key trong .env, tenant xác định sau (CTI_APP_KEY_TENANT hoặc tenant đầu tiên) */
    public const ENV_KEY = 0;

    private const KEY_BYTES = 32;

    /**
     * Tenant của key gửi lên: > 0 = tenant có key riêng, ENV_KEY = key trong .env, null = key không hợp lệ.
     *
     * @throws CtiAuthException khi key gửi lên không có trong bảng và key .env chưa cấu hình đúng
     */
    public static function resolve(string $provided): ?int
    {
        if ($provided === '') {
            return null;
        }
        $tenantId = DB::table(self::TABLE)->where('key_hash', hash('sha256', $provided))->value('tenant_id');
        if ($tenantId !== null) {
            return (int) $tenantId;
        }

        return hash_equals(CtiAuthConfig::appKey(), $provided) ? self::ENV_KEY : null;
    }

    /** Tenant thật của kết quả resolve() (key .env: CTI_APP_KEY_TENANT, không đặt thì tenant đầu tiên) */
    public static function tenantOf(int $resolved): int
    {
        if ($resolved !== self::ENV_KEY) {
            return $resolved;
        }
        $configured = (int) config('cti_auth.app_key_tenant', 0);

        return $configured > 0 ? $configured : CurrentTenant::firstTenant();
    }

    /** Cấp key mới cho tenant (thay key cũ nếu có). Trả key gốc: chỉ hiện một lần, không lưu lại */
    public static function issue(int $tenantId): string
    {
        $key = bin2hex(random_bytes(self::KEY_BYTES));
        $now = now();
        DB::table(self::TABLE)->updateOrInsert(
            ['tenant_id' => $tenantId],
            ['key_hash' => hash('sha256', $key), 'created_at' => $now, 'updated_at' => $now],
        );

        return $key;
    }
}
