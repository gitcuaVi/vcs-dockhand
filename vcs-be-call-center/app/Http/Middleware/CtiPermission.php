<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\RespondsWithCtiError;
use App\Models\CtiRole;
use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\CtiAuth\CtiPermissions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phân quyền theo ma trận quyền CTI (bảng cti_roles), dùng sau cti.auth.
 * Cách dùng: ->middleware('cti.perm:reports.view|tab.history') (chỉ cần 1 trong các quyền).
 */
final class CtiPermission
{
    use RespondsWithCtiError;

    public function handle(Request $request, Closure $next, string $requirement = ''): Response
    {
        $claims = $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE);
        if (! is_array($claims)) {
            return $this->rejectOrPass($request, $next, 401, 'Chưa xác thực CTI.');
        }

        $granted = $this->permissionsFor((int) ($claims['gid'] ?? 0), (string) $claims['role']);
        if (! CtiPermissions::allows($granted, $requirement)) {
            return $this->rejectOrPass($request, $next, 403, 'Tài khoản không có quyền thực hiện thao tác này.');
        }

        return $next($request);
    }

    /**
     * @return array<int, string>
     */
    private function permissionsFor(int $tenantId, string $roleCode): array
    {
        // Ma trận quyền theo tenant (finding A5); sửa quyền thì xoá khoá cache này (updateCtiRolePermissions)
        return Cache::remember(
            CtiRole::permissionsCacheKey($tenantId, $roleCode),
            CtiAuthConfig::cacheSeconds(),
            static function () use ($tenantId, $roleCode): array {
                $role = CtiRole::findForTenant($tenantId, $roleCode);

                return CtiPermissions::resolve($roleCode, $role?->permissions);
            },
        );
    }
}
