<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\CtiAuth;
use App\Services\RecordingNoteRetry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Kích hoạt lại Private Note ghi âm đã hết 6 lần thử lại (failed) của một Ticket.
 * Chỉ Admin (admin.manage_users), chỉ dòng của tenant trong token. Route chỉ đặt lại trạng thái chờ,
 * cron calls:retry-recording-notes mới gọi Freshdesk ở lượt kế tiếp (không gọi Freshdesk trong request này).
 */
final class RetryNoteRearmController extends Controller
{
    /** Tên bộ đếm của middleware cti.ratelimit (routes/api.php), chỉ áp cho route này */
    public const RATE_LIMITER = 'cti-retry-rearm';

    /** Số lần gọi tối đa mỗi phút cho mỗi tài khoản Admin của một tenant */
    public const MAX_PER_MINUTE = 10;

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->only(['ticket_id', 'call_uniqueid']), [
            'ticket_id' => ['required', 'string', 'regex:/^[0-9]{1,20}$/'],
            'call_uniqueid' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9]{1,20}(\.[0-9]{1,10})?$/'],
        ]);
        if ($validator->fails()) {
            return response()->json(['code' => 422, 'message' => 'Tham số không hợp lệ: ticket_id là số của Ticket Freshdesk, call_uniqueid (nếu có) dạng 1796024099.4548.'], 422);
        }

        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);
        $tenantId = (int) ($claims['gid'] ?? 0);
        $ticketId = (string) $request->input('ticket_id');
        $callId = $request->filled('call_uniqueid') ? (string) $request->input('call_uniqueid') : null;

        $result = RecordingNoteRetry::rearmFailed($tenantId, $ticketId, $callId);

        if (! $result['available']) {
            return response()->json(['code' => 409, 'message' => 'Chưa có cột theo dõi Private Note (chưa chạy migration).'], 409);
        }
        if ($result['too_many']) {
            return response()->json([
                'code' => 422,
                'message' => 'Có hơn '.RecordingNoteRetry::REARM_LIMIT.' Note của Ticket này đang chờ hoặc đã hết lượt, hãy thêm call_uniqueid để chọn đúng cuộc gọi.',
            ], 422);
        }
        if ($result['rearmed'] === [] && $result['already_pending'] === []) {
            return response()->json(['code' => 404, 'message' => 'Không có Private Note nào của Ticket này đang ở trạng thái failed hoặc pending.'], 404);
        }

        if ($result['rearmed'] !== []) {
            Log::info('[RetryNoteRearm] Kích hoạt lại Private Note ghi âm', [
                'tenant_id' => $tenantId,
                'admin_id' => $claims['sub'] ?? null,
                'ticket_id' => $ticketId,
                'calls' => $result['rearmed'],
            ]);
        }

        return response()->json(['code' => 200, 'data' => [
            'ticket_id' => $ticketId,
            'rearmed' => $result['rearmed'],
            'already_pending' => $result['already_pending'],
            'message' => $result['rearmed'] === []
                ? 'Không có Note nào ở trạng thái failed, các Note đang chờ sẽ được cron thử lại theo lịch.'
                : 'Đã đặt lại để thử lại. Cron chạy mỗi phút nên Note được tạo trong khoảng 1 đến 2 phút nếu Freshdesk nhận.',
        ]]);
    }
}
