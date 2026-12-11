<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\CtiRole;
use App\Services\CtiAuth\CtiPermissions;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 3 vai trò CTI với quyền mặc định (CtiPermissions::DEFAULTS), ghi ở ma trận mặc định của hệ thống (tenant_id = 0).
 * Chỉ thêm vai trò chưa có: không ghi đè ma trận quyền Admin đã chỉnh trong app.
 *
 * Quyền mới thêm về sau (PERMISSIONS_ADDED) được bổ sung vào dòng mặc định tenant_id = 0 đã có từ trước, để môi trường đang chạy
 * chỉ cần `php artisan db:seed --force`. Chỉ thêm đúng các mã này nếu còn thiếu, không nạp lại cả bộ mặc định (quyền khác đã gỡ không
 * bị bật lại) và không đụng dòng riêng của tenant (tenant_id > 0, Admin tenant đó đã chỉnh).
 */
final class CtiRoleSeeder extends Seeder
{
    /** role_code => các mã quyền thêm vào quyền mặc định sau bản đầu tiên (finding T11 / T2) */
    private const PERMISSIONS_ADDED = [
        'cti_admin' => ['blacklist.manage'],
        'cti_supervisor' => ['blacklist.manage'],
        'cti_agent' => ['history.view_own'],
    ];

    /** role_code => [tên, mô tả] */
    private const ROLES = [
        'cti_admin' => ['Admin', 'Toàn quyền cấu hình máy nhánh, phân bổ vai trò, ma trận quyền và quản trị toàn bộ hệ thống tổng đài'],
        'cti_supervisor' => ['Supervisor', 'Theo dõi giám sát trực tiếp Wallboard, tra cứu lịch sử, xem báo cáo hiệu suất và xem cấu hình máy nhánh'],
        'cti_agent' => ['Agent', 'Tác nghiệp đàm thoại trên CTI Softphone WebRTC và màn hình chi tiết Ticket (Không truy cập Portal quản trị)'],
    ];

    public function run(): void
    {
        $now = now();
        foreach (self::ROLES as $code => [$name, $description]) {
            DB::table('cti_roles')->insertOrIgnore([
                'tenant_id' => CtiRole::DEFAULT_TENANT,
                'role_code' => $code,
                'role_name' => $name,
                'description' => $description,
                'permissions' => json_encode(CtiPermissions::DEFAULTS[$code]),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->addMissingPermissions($code, $now);
        }
    }

    /**
     * Bổ sung PERMISSIONS_ADDED còn thiếu vào dòng mặc định (tenant_id = 0) của vai trò, giữ nguyên các mã khác.
     */
    private function addMissingPermissions(string $code, \DateTimeInterface $now): void
    {
        $row = DB::table('cti_roles')->where('tenant_id', CtiRole::DEFAULT_TENANT)->where('role_code', $code)->first(['id', 'permissions']);
        $stored = $row === null ? null : json_decode((string) $row->permissions, true);
        if (! is_array($stored)) {
            return;
        }
        $merged = array_values(array_unique([...$stored, ...self::PERMISSIONS_ADDED[$code]]));
        if ($merged === array_values($stored)) {
            return;
        }
        DB::table('cti_roles')->where('id', $row->id)->update(['permissions' => json_encode($merged), 'updated_at' => $now]);
        // Quyền được lưu đệm theo (tenant, vai trò): xoá để có hiệu lực ngay
        foreach (DB::table('groups')->pluck('id') as $tenantId) {
            Cache::forget(CtiRole::permissionsCacheKey((int) $tenantId, $code));
        }
        Cache::forget(CtiRole::permissionsCacheKey(CtiRole::DEFAULT_TENANT, $code));
    }
}
