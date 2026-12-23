<?php

declare(strict_types=1);

namespace App\Services\CtiAuth;

use App\Http\Middleware\CtiAuth;
use App\Models\Group;
use App\Services\MitekNative\SharedTables;

/**
 * Tenant của request hiện tại, dùng để khoá dữ liệu theo tenant (finding A4, A5 review DH01).
 * - fromToken(): tenant trong access token CTI (claims gid); null khi không có token
 *   (lệnh chạy nền, hoặc tắt xác thực để rollback ngoài production) -> không lọc, giữ hành vi cũ.
 * - group(): bản ghi tenant của token, null thì nơi gọi phải từ chối (finding N4). Đây là cách duy nhất để biết tenant của
 *   request: khoá tenant (groups.secret) client gửi lên không được nhận ở route nào (finding S1).
 * - forWrite(): tenant gán cho bản ghi mới; không có token thì lấy tenant đầu tiên trong bảng groups.
 *   Cron cuộc nhỡ không dùng cách này: luôn ghi tenant tường minh (MissedCallTenantResolver, finding N4).
 */
final class CurrentTenant
{
    public static function fromToken(): ?int
    {
        if (! app()->bound('request')) {
            return null;
        }
        $claims = request()->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE);
        $tenantId = is_array($claims) ? (int) ($claims['gid'] ?? 0) : 0;

        return $tenantId > 0 ? $tenantId : null;
    }

    public static function group(): ?Group
    {
        $tenantId = self::fromToken();

        return $tenantId === null ? null : Group::find($tenantId);
    }

    /**
     * Giá trị trả cho app ở trường `secret` cũ: app chỉ cần khác rỗng rồi gửi kèm lại. Không phải khoá, backend bỏ qua giá trị này.
     */
    public static function publicReference(int $tenantId): string
    {
        return 'tenant-'.$tenantId;
    }

    public static function forWrite(): int
    {
        return self::fromToken() ?? self::firstTenant();
    }

    public static function firstTenant(): int
    {
        return (int) (SharedTables::table('groups')->orderBy('id')->value('id') ?? 1);
    }
}
