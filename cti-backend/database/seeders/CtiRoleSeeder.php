<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\CtiRole;
use App\Services\CtiAuth\CtiPermissions;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * 3 vai trò CTI với quyền mặc định (CtiPermissions::DEFAULTS), ghi ở ma trận mặc định của hệ thống (tenant_id = 0).
 * Chỉ thêm vai trò chưa có: không ghi đè ma trận quyền Admin đã chỉnh trong app.
 */
final class CtiRoleSeeder extends Seeder
{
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
        }
    }
}
