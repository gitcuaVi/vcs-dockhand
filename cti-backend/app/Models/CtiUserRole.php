<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\CtiAuth\CtiPermissions;

/**
 * Vai trò CTI của từng Agent Freshdesk theo tenant.
 * Thay cho cột `freshdesk_config.role_code` cũ để không ghi vào bảng Mitek.
 */
final class CtiUserRole extends BaseModel
{
    protected $table = 'cti_user_roles';

    protected $fillable = [
        'tenant_id',
        'fd_user_id',
        'role_code',
    ];

    public static function roleOf(int $tenantId, string $fdUserId): string
    {
        $role = self::query()
            ->where('tenant_id', $tenantId)
            ->where('fd_user_id', $fdUserId)
            ->value('role_code');

        return is_string($role) && $role !== '' ? $role : CtiPermissions::ROLE_AGENT;
    }
}
