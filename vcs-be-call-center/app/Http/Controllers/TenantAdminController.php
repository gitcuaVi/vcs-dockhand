<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\CtiAuth;
use App\Services\Mibe\MictiClient;
use App\Services\PbxAdmin\TenantConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Tab "Tenant & Kết nối" (tài liệu 39): thông tin chung, SIP Softphone, Freshdesk, webhook micti của tenant.
 * Chỉ Admin (admin.manage_users); tenant luôn lấy từ token CTI.
 */
final class TenantAdminController extends Controller
{
    private const SECTIONS = ['general', 'sip', 'freshdesk', 'webhook'];

    public function __construct(private readonly TenantConfigService $tenants) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['code' => 200, 'data' => $this->tenants->read($this->tenantId($request))]);
    }

    public function update(Request $request, string $section): JsonResponse
    {
        if (! in_array($section, self::SECTIONS, true)) {
            return response()->json(['code' => 404, 'message' => 'Không có mục cấu hình này.'], 404);
        }
        $tenantId = $this->tenantId($request);
        $actor = $this->actor($request);
        $input = $request->all();

        $errors = match ($section) {
            'general' => $this->tenants->saveGeneral($tenantId, $input, $actor),
            'sip' => $this->tenants->saveSip($tenantId, $input, $actor),
            'freshdesk' => $this->tenants->saveFreshdesk($tenantId, $input, $actor),
            'webhook' => $this->tenants->saveWebhook($tenantId, $input, $actor),
        };
        if ($errors !== []) {
            return response()->json(['code' => 422, 'message' => implode(' ', $errors), 'errors' => $errors], 422);
        }

        $message = 'Đã lưu cấu hình.';
        if ($section === 'webhook' || $section === 'general') {
            // micti đọc groups lúc khởi động / restartWebhook: báo nạp lại như khi lưu cấu hình tổng đài
            $reloaded = MictiClient::fromConfig()->restartWebhook($this->tenants->secret($tenantId), 'TenantAdmin');
            if (! $reloaded) {
                $message = 'Đã lưu, nhưng chưa báo được micti nạp lại: thay đổi có hiệu lực với micti sau khi micti khởi động lại.';
            }
        }

        return response()->json(['code' => 200, 'message' => $message, 'data' => $this->tenants->read($tenantId)]);
    }

    private function actor(Request $request): string
    {
        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);

        return (string) DB::table('freshdesk_config')->where('id', (int) ($claims['sub'] ?? 0))->value('fd_name');
    }

    private function tenantId(Request $request): int
    {
        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);

        return (int) ($claims['gid'] ?? 0);
    }
}
