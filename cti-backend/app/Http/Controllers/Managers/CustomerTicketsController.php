<?php

declare(strict_types=1);

namespace App\Http\Controllers\Managers;

use App\Http\Controllers\Controller;
use App\Services\Freshdesk\CustomerTicketLookup;
use App\Services\Freshdesk\FreshdeskApi;
use App\Services\Freshdesk\FreshdeskLookupFailed;
use App\Services\Freshdesk\FreshdeskRateLimited;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Contact + Ticket đang mở của khách theo số điện thoại, đọc từ bản sao Freshdesk trong DB (CustomerTicketLookup, ADR-0020).
 * Endpoint: POST /api/v1/calls/customer-tickets  { phone, force? }
 */
final class CustomerTicketsController extends Controller
{
    public function __construct(private readonly CustomerTicketLookup $lookup) {}

    public function show(Request $request): JsonResponse
    {
        $phone = trim((string) $request->input('phone', ''));
        if (CustomerTicketLookup::phoneVariants($phone) === []) {
            return response()->json(['code' => 422, 'message' => 'Số điện thoại khách hàng không hợp lệ.'], 422);
        }

        $tenantId = (int) $request->input('groupId');
        $api = FreshdeskApi::forTenant($tenantId);
        if ($api === null) {
            return response()->json(['code' => 406, 'message' => \App\Services\PbxAdmin\TenantConfigService::FRESHDESK_MISSING], 406);
        }

        try {
            $result = $this->lookup->lookup($tenantId, $api, $phone, $request->boolean('force'));
        } catch (FreshdeskRateLimited $e) {
            return response()->json(['code' => 429, 'message' => $e->getMessage(), 'retry_after' => $e->retryAfter], 429)
                ->header('Retry-After', (string) $e->retryAfter);
        } catch (FreshdeskLookupFailed $e) {
            $status = $e->status >= 400 && $e->status < 600 ? $e->status : 502;

            return response()->json(['code' => $status, 'message' => $e->getMessage()], $status);
        }

        return response()->json(['code' => 200, 'data' => $result]);
    }
}
