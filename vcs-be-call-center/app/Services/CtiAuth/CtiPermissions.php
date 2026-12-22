<?php

declare(strict_types=1);

namespace App\Services\CtiAuth;

/**
 * Quy đổi role_code -> danh sách quyền. Quyền lưu trong bảng cti_roles được ưu tiên;
 * mặc định dùng khi bảng chưa có dữ liệu.
 */
final class CtiPermissions
{
    public const ROLE_AGENT = 'cti_agent';

    public const ROLE_ADMIN = 'cti_admin';

    public const DEFAULTS = [
        'cti_admin' => ['app.cti_softphone', 'app.ticket_top_nav', 'tab.monitoring', 'tab.history', 'tab.reports', 'tab.settings', 'tab.settings_view', 'monitoring.view', 'reports.view', 'admin.manage_users', 'blacklist.manage'],
        'cti_supervisor' => ['app.cti_softphone', 'app.ticket_top_nav', 'tab.monitoring', 'tab.history', 'tab.reports', 'tab.settings_view', 'monitoring.view', 'reports.view', 'blacklist.manage'],
        // history.view_own: Agent xem Lịch sử cuộc gọi của chính mình (OwnCallScope); môi trường mới nạp bằng db:seed có sẵn quyền này
        'cti_agent' => ['app.cti_softphone', 'app.ticket_top_nav', 'history.view_own'],
    ];

    /**
     * @param  array<int, string>|null  $storedPermissions  quyền đọc từ bảng cti_roles (null/rỗng nếu chưa cấu hình)
     * @return array<int, string>
     */
    public static function resolve(string $roleCode, ?array $storedPermissions): array
    {
        if (is_array($storedPermissions) && count($storedPermissions) > 0) {
            return array_values($storedPermissions);
        }
        $role = isset(self::DEFAULTS[$roleCode]) ? $roleCode : self::ROLE_AGENT;

        return self::DEFAULTS[$role];
    }

    /**
     * @param  array<int, string>  $granted
     * @param  string  $requirementSpec  các quyền phân tách bằng '|', chỉ cần có 1 quyền
     */
    public static function allows(array $granted, string $requirementSpec): bool
    {
        $required = array_filter(explode('|', $requirementSpec), 'strlen');
        if (count($required) === 0) {
            return false;
        }

        return count(array_intersect($required, $granted)) > 0;
    }
}
