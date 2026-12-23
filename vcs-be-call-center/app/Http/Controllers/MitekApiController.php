<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\CtiAuth;
use App\Models\CtiUserRole;
use App\Services\CtiAuth\CtiPermissions;
use App\Services\CtiAuth\CurrentTenant;
use App\Services\MitekNative\BlacklistService;
use App\Services\MitekNative\TenantDirectory;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API Mitek mà app còn dùng (tài liệu 37), giữ nguyên đường dẫn và định dạng phản hồi của mibe v1.0.4.
 * Chạy sau middleware `cti` (+ `cti.perm` nếu có): token đã xác minh, tenant lấy từ token; secret trong đường dẫn hay tham số
 * (tên route cũ của mibe) và api_key client gửi đã bị gỡ. Tự xử lý hoàn toàn, không gọi mibe.
 */
final class MitekApiController extends Controller
{
    /** Route default chứa đường dẫn Mitek, ví dụ "getQueueBySecret/{secret?}". */
    public const PATH_DEFAULT = 'mitek_path';

    private const LIST_USERS = 'integration/freshdesk/getListUsers';

    public function __construct(
        private readonly TenantDirectory $directory,
        private readonly BlacklistService $blacklist,
    ) {}

    public function handle(Request $request): Response
    {
        $name = $this->routeName((string) $request->route()->defaults[self::PATH_DEFAULT]);
        $tenantId = CurrentTenant::fromToken() ?? 0; // 0 = không có token (chỉ khi tắt xác thực ngoài production): không khớp tenant nào

        [$status, $body] = match ($name) {
            'call/getextensions' => $this->directory->extensions($tenantId),
            'getQueueBySecret' => [200, $this->directory->queues($tenantId)],
            'getExtensionNameBySecret' => [200, $this->directory->extensionNames($tenantId)],
            self::LIST_USERS => [200, $this->directory->freshdeskUsers($tenantId)],
            'groupBySecret' => $this->directory->groupInfo($tenantId, $this->ctiAccessToken($request)),
            'call/getBlacklist' => [200, $this->blacklist->list($tenantId)],
            'call/addBlacklist' => [200, $this->blacklist->add($tenantId, (string) $request->input('phone', ''), (string) $request->input('reason', ''))],
            'call/removeBlacklist' => [200, $this->blacklist->remove($tenantId, (string) $request->input('phone', ''), (string) $request->input('reason', ''))],
        };

        $json = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($name === self::LIST_USERS) {
            $json = $this->withRolesFromOwnTable($json, $request);
        }

        return response($json, $status)->header('Content-Type', 'application/json');
    }

    /** Tên route Mitek không kèm tham số đường dẫn, ví dụ "getQueueBySecret/{secret?}" -> "getQueueBySecret". */
    private function routeName(string $template): string
    {
        return trim((string) preg_replace('#/?\{\w+\??\}#', '', $template), '/');
    }

    private function ctiAccessToken(Request $request): string
    {
        $header = (string) ($request->header(CtiAuth::CTI_TOKEN_HEADER) ?: $request->header('Authorization', ''));

        return (string) preg_replace('/^Bearer\s+/i', '', trim($header));
    }

    /**
     * getListUsers của Mitek trả role_code từ cột freshdesk_config.role_code (cột cũ, sẽ bỏ).
     * Vai trò CTI lưu ở bảng riêng cti_user_roles: ghi đè role_code của từng dòng theo bảng này.
     */
    private function withRolesFromOwnTable(string $body, Request $request): string
    {
        $json = json_decode($body, true);
        if (! is_array($json) || ! isset($json['data']) || ! is_array($json['data'])) {
            return $body;
        }
        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);
        $tenantId = (int) ($claims['gid'] ?? $request->input('groupId'));
        $roles = CtiUserRole::query()->where('tenant_id', $tenantId)->pluck('role_code', 'fd_user_id')->all();

        foreach ($json['data'] as $i => $row) {
            if (is_array($row) && isset($row['fd_userId'])) {
                $json['data'][$i]['role_code'] = $roles[(string) $row['fd_userId']] ?? CtiPermissions::ROLE_AGENT;
            }
        }

        return (string) json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
