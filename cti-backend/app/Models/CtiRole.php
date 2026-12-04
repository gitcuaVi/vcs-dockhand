<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Support\Collection;

/**
 * Danh mục vai trò CTI và ma trận quyền (bảng của đội mình), theo tenant (finding A5 review DH01):
 * - tenant_id = DEFAULT_TENANT (0): ma trận mặc định của hệ thống.
 * - tenant_id = groups.id: ma trận riêng của tenant, tạo khi Admin tenant đó sửa quyền.
 * Đọc quyền: ưu tiên dòng riêng của tenant, không có thì dùng dòng mặc định.
 */
final class CtiRole extends BaseModel
{
    public const DEFAULT_TENANT = 0;

    /** Chỉ 3 vai trò này được gán / sửa quyền */
    public const ROLE_CODES = ['cti_admin', 'cti_supervisor', 'cti_agent'];

    protected $table = 'cti_roles';

    protected $fillable = [
        'tenant_id',
        'role_code',
        'role_name',
        'description',
        'permissions',
    ];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
        ];
    }

    public static function isValidCode(string $roleCode): bool
    {
        return in_array($roleCode, self::ROLE_CODES, true);
    }

    public static function findForTenant(int $tenantId, string $roleCode): ?self
    {
        return self::query()
            ->where('role_code', $roleCode)
            ->whereIn('tenant_id', [$tenantId, self::DEFAULT_TENANT])
            ->orderByDesc('tenant_id')
            ->first();
    }

    /**
     * Mỗi vai trò một dòng (dòng riêng của tenant nếu có), theo thứ tự dòng mặc định
     *
     * @return Collection<int, self>
     */
    public static function listForTenant(int $tenantId): Collection
    {
        return self::query()
            ->whereIn('tenant_id', [$tenantId, self::DEFAULT_TENANT])
            ->orderBy('id')
            ->get()
            ->groupBy('role_code')
            ->map(fn (Collection $rows): self => $rows->sortByDesc('tenant_id')->first())
            ->values();
    }

    public static function permissionsCacheKey(int $tenantId, string $roleCode): string
    {
        return "cti_auth:role_perms:{$tenantId}:{$roleCode}";
    }
}
