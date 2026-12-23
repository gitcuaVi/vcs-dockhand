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

    /** Xem Lịch sử cuộc gọi của mọi Agent trong tenant (finding T11) */
    public const HISTORY_VIEW_ALL = 'history.view_all';

    /** Gán / tạo / gỡ Ticket trên cuộc gọi của Agent khác; cuộc gọi của chính mình không cần quyền này (finding T11) */
    public const HISTORY_MANAGE_TICKET = 'history.manage_ticket';

    /**
     * Quyền cha gồm sẵn quyền con, giống cách app tính (tab.history gồm mọi quyền history.*): vai trò đã lưu từ trước chỉ có
     * tab.history không phải cấp lại. Muốn vai trò chỉ xem thì gỡ tab.history và cấp history.view_all.
     */
    private const INCLUDED = [
        'tab.history' => [self::HISTORY_VIEW_ALL, self::HISTORY_MANAGE_TICKET],
    ];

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

        return count(array_intersect($required, self::withIncluded($granted))) > 0;
    }

    /**
     * @param  array<int, string>  $granted
     * @return array<int, string>
     */
    private static function withIncluded(array $granted): array
    {
        $effective = $granted;
        foreach (self::INCLUDED as $parent => $children) {
            if (in_array($parent, $granted, true)) {
                $effective = [...$effective, ...$children];
            }
        }

        return $effective;
    }
}
