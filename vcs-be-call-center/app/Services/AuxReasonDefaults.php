<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Danh mục lý do tạm nghỉ mặc định của tenant (Admin sửa / tắt trong tab Máy nhánh & Phân quyền).
 * Dùng cho db:seed và khi Admin mặc định tự tạo tenant ở môi trường mới (tài liệu 39 mục 3.2).
 */
final class AuxReasonDefaults
{
    /** reason_code => tên hiển thị, theo thứ tự hiển thị */
    public const REASONS = [
        'LUNCH' => 'Ăn trưa',
        'WC' => 'Đi vệ sinh',
        'MEETING' => 'Họp giao ban',
        'TRAINING' => 'Đào tạo nghiệp vụ',
        'ACW' => 'Xử lý sau cuộc gọi',
        'OTHER' => 'Lý do khác',
    ];

    /**
     * Khóa gộp lý do trong báo cáo: mã danh mục (LUNCH, wc...) quy về chữ hoa; lý do là chữ có dấu (vd. "Tạm dừng")
     * giữ nguyên, vì strtoupper chỉ đổi chữ không dấu và làm hỏng chữ hiển thị.
     */
    public static function reportKey(string $reasonName): string
    {
        $name = trim($reasonName);

        return mb_check_encoding($name, 'ASCII') ? strtoupper($name) : $name;
    }

    /**
     * Thêm danh mục mặc định nếu tenant chưa có lý do nào; tenant đã có danh mục thì giữ nguyên.
     */
    public static function ensureForTenant(int $tenantId): void
    {
        if (DB::table('cti_aux_reasons')->where('tenant_id', $tenantId)->exists()) {
            return;
        }
        $now = now();
        $order = 0;
        $rows = [];
        foreach (self::REASONS as $code => $name) {
            $rows[] = [
                'tenant_id' => $tenantId, 'reason_code' => $code, 'display_name' => $name,
                'enabled' => true, 'sort_order' => ++$order, 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        DB::table('cti_aux_reasons')->insert($rows);
    }
}
