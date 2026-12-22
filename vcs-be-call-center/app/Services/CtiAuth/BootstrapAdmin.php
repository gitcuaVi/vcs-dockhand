<?php

declare(strict_types=1);

namespace App\Services\CtiAuth;

use App\Models\CtiUserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Admin mặc định theo cấu hình (CTI_BOOTSTRAP_ADMIN_EMAILS): email trong danh sách được gán cti_admin khi đăng nhập
 * nếu tenant của app key chưa có Admin nào (CTI_BOOTSTRAP_ALWAYS=true: gán lại mỗi lần đăng nhập).
 * Finding N3: chỉ gán cho Agent ĐÃ CÓ trong đúng tenant đó. Đăng nhập không tạo Agent / tenant vì fd_userId do client khai;
 * môi trường trống tạo Admin đầu tiên bằng lệnh cti:create-admin (AdminProvisioner).
 */
final class BootstrapAdmin
{
    public static function isBootstrapEmail(?string $email): bool
    {
        $email = mb_strtolower(trim((string) $email));

        return $email !== '' && in_array($email, (array) config('cti_auth.bootstrap_admin_emails', []), true);
    }

    /**
     * Gọi trước khi dựng dữ liệu đăng nhập. Email không nằm trong danh sách thì không làm gì.
     * $tenantId: tenant của app key đang dùng (key riêng hoặc key .env).
     */
    public static function ensure(string $email, string $userId, int $tenantId): void
    {
        if (! self::isBootstrapEmail($email) || $userId === '') {
            return;
        }
        if (! config('cti_auth.bootstrap_always') && self::tenantHasAdmin($tenantId)) {
            return;
        }
        $agentExists = DB::table('freshdesk_config')->where('groupId', $tenantId)
            ->where('fd_email', $email)->where('fd_userId', $userId)->exists();
        if (! $agentExists) {
            Log::warning('[CtiAuth] Admin mặc định chưa có trong danh sách Agent của tenant: đồng bộ Agent hoặc chạy cti:create-admin', [
                'fd_email' => $email, 'tenant_id' => $tenantId,
            ]);

            return;
        }
        if (CtiUserRole::roleOf($tenantId, $userId) === CtiPermissions::ROLE_ADMIN) {
            return;
        }
        CtiUserRole::query()->updateOrCreate(['tenant_id' => $tenantId, 'fd_user_id' => $userId], ['role_code' => CtiPermissions::ROLE_ADMIN]);
        Log::info('[CtiAuth] Gán cti_admin cho Admin mặc định', ['fd_email' => $email, 'tenant_id' => $tenantId]);
    }

    private static function tenantHasAdmin(int $tenantId): bool
    {
        return CtiUserRole::query()->where('tenant_id', $tenantId)->where('role_code', CtiPermissions::ROLE_ADMIN)->exists();
    }
}
