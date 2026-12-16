<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\CtiAuth;
use App\Services\MissedTicketAlertLog;
use App\Services\RetrySchedule;
use App\Services\RetryStatusReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Xem trạng thái thử lại Ticket cuộc nhỡ / Private Note ghi âm và log cảnh báo của cron qua API (chỉ đọc).
 * Chỉ Admin (admin.manage_users); tenant luôn lấy từ token CTI; không trả số điện thoại khách.
 */
final class RetryStatusController extends Controller
{
    /** Tên bộ đếm của middleware cti.ratelimit (routes/api.php), chỉ áp cho route này */
    public const RATE_LIMITER = 'cti-retry-status';

    /** Số lần gọi tối đa mỗi phút cho mỗi tài khoản Admin của một tenant */
    public const MAX_PER_MINUTE = 60;

    private const MAX_LOG_LINES = 200;

    public function show(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'type' => ['sometimes', Rule::in(['all', ...RetryStatusReport::TYPES])],
            'status' => ['sometimes', Rule::in(RetryStatusReport::STATUS_FILTERS)],
            'hours' => ['sometimes', 'integer', 'between:1,'.RetryStatusReport::MAX_HOURS],
            'limit' => ['sometimes', 'integer', 'between:1,'.RetryStatusReport::MAX_LIMIT],
            'log_lines' => ['sometimes', 'integer', 'between:0,'.self::MAX_LOG_LINES],
        ]);
        if ($validator->fails()) {
            return response()->json(['code' => 422, 'message' => 'Tham số không hợp lệ: '.$validator->errors()->first()], 422);
        }

        $tenantId = $this->tenantId($request);
        $type = (string) $request->query('type', 'all');
        $status = (string) $request->query('status', 'open');
        $hours = (int) $request->query('hours', '24');
        $logLines = (int) $request->query('log_lines', '0');

        $data = [
            'generated_at' => date('Y-m-d H:i:s'),
            'max_retries' => RetrySchedule::MAX_RETRIES,
            'schedule_seconds' => RetrySchedule::DELAYS_SECONDS,
            'items' => $this->withObjectTotals(RetryStatusReport::collect($tenantId, $type, $status, $hours, (int) $request->query('limit', '50'))),
        ];
        if ($logLines > 0) {
            $data['log'] = ['lines' => MissedTicketAlertLog::tail(RetryStatusReport::callIds($tenantId, $hours), $logLines)];
        }

        return response()->json(['code' => 200, 'data' => $data]);
    }

    /**
     * "totals" luôn là đối tượng JSON: mảng PHP rỗng sẽ thành [] còn có dữ liệu thành {...}, client đọc totals.pending dễ lỗi.
     *
     * @param  array<string, array<string, mixed>>  $items
     * @return array<string, array<string, mixed>>
     */
    private function withObjectTotals(array $items): array
    {
        foreach ($items as $key => $item) {
            $items[$key]['totals'] = (object) $item['totals'];
        }

        return $items;
    }

    private function tenantId(Request $request): int
    {
        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);

        return (int) ($claims['gid'] ?? 0);
    }
}
