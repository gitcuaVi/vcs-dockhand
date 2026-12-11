<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CtiRole;
use App\Services\CtiAuth\CtiPermissions;
use App\Services\CtiAuth\CurrentTenant;
use App\Services\MitekNative\SharedTables;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Xem, cấp hoặc thu hồi một mã quyền của vai trò CTI cho một tenant (finding T11 / T2).
 *
 * App chỉ có bảng quyền để xem, không có chỗ sửa; lệnh này làm đúng việc API cti/roles/update-permissions làm:
 * tạo dòng riêng của tenant từ quyền hiện hành (nếu chưa có) rồi thêm / bớt một mã quyền. Mặc định chỉ chạy thử.
 *
 * Ví dụ: cho Agent xem Lịch sử cuộc gọi của chính mình
 *   php artisan cti:role-permission grant cti_agent history.view_own --apply
 */
final class CtiRolePermission extends Command
{
    private const ACTIONS = ['list', 'grant', 'revoke'];

    private const ROLE_NAMES = ['cti_admin' => 'Admin', 'cti_supervisor' => 'Supervisor', 'cti_agent' => 'Agent'];

    protected $signature = 'cti:role-permission
        {action : list | grant | revoke}
        {role : cti_admin | cti_supervisor | cti_agent}
        {permission? : Mã quyền (vd history.view_own, blacklist.manage); không cần với list}
        {--tenant= : groups.id của tenant (mặc định: tenant đầu tiên)}
        {--apply : Thực hiện thay đổi (không có thì chỉ chạy thử)}';

    protected $description = 'Xem, cấp hoặc thu hồi một mã quyền CTI của vai trò theo tenant';

    public function handle(): int
    {
        $action = (string) $this->argument('action');
        $role = (string) $this->argument('role');
        $permission = trim((string) $this->argument('permission'));
        $tenantOption = $this->option('tenant');
        $tenantId = $tenantOption === null || $tenantOption === '' ? CurrentTenant::firstTenant() : (int) $tenantOption;

        if (! in_array($action, self::ACTIONS, true)) {
            return $this->reject('action phải là list, grant hoặc revoke.');
        }
        if (! CtiRole::isValidCode($role)) {
            return $this->reject('role phải là một trong: '.implode(', ', CtiRole::ROLE_CODES).'.');
        }
        if ($tenantId <= 0 || ! SharedTables::table('groups')->where('id', $tenantId)->exists()) {
            return $this->reject("Không có tenant {$tenantId}.");
        }

        $base = CtiRole::findForTenant($tenantId, $role);
        $current = CtiPermissions::resolve($role, $base?->permissions);
        $this->line("Tenant {$tenantId}, vai trò {$role}, quyền hiện hành: ".implode(', ', $current));
        if ($action === 'list') {
            return self::SUCCESS;
        }

        if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/', $permission) !== 1) {
            return $this->reject('permission phải có dạng nhóm.tên (vd history.view_own).');
        }
        $updated = $action === 'grant'
            ? array_values(array_unique([...$current, $permission]))
            : array_values(array_diff($current, [$permission]));
        if ($updated === $current) {
            $this->info($action === 'grant' ? "Vai trò đã có quyền {$permission}, không đổi gì." : "Vai trò không có quyền {$permission}, không đổi gì.");

            return self::SUCCESS;
        }
        $this->line('Quyền sau khi '.($action === 'grant' ? 'cấp' : 'thu hồi').': '.implode(', ', $updated));
        if (! $this->option('apply')) {
            $this->warn('Chạy thử, chưa ghi. Thêm --apply để thực hiện.');

            return self::SUCCESS;
        }

        $this->save($tenantId, $role, $base, $updated);
        $this->info('Đã lưu. Quyền có hiệu lực ngay với lượt gọi API kế tiếp (tài khoản đang đăng nhập không cần đăng nhập lại).');

        return self::SUCCESS;
    }

    /**
     * Ghi vào dòng riêng của tenant (tạo từ dòng hiện hành nếu chưa có), như updateCtiRolePermissions.
     *
     * @param  array<int, string>  $permissions
     */
    private function save(int $tenantId, string $role, ?CtiRole $base, array $permissions): void
    {
        $row = $base !== null && (int) $base->tenant_id === $tenantId
            ? $base
            : new CtiRole([
                'tenant_id' => $tenantId,
                'role_code' => $role,
                'role_name' => $base?->role_name ?: self::ROLE_NAMES[$role],
                'description' => $base?->description,
            ]);
        $row->permissions = $permissions;
        $row->save();
        Cache::forget(CtiRole::permissionsCacheKey($tenantId, $role));
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
