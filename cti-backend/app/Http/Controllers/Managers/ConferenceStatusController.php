<?php

declare(strict_types=1);

namespace App\Http\Controllers\Managers;

use App\Http\Controllers\Controller;
use App\Models\FreshdeskConfig;
use App\Services\AsteriskAmiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Máy nhánh Agent đang có mặt trong phòng hội nghị conf_{máy chủ phòng}.
 * Softphone của chủ phòng hỏi định kỳ để biết máy được mời đã vào / đã rời (gác máy) hội nghị.
 * Endpoint: POST /api/v1/calls/conference-status
 */
final class ConferenceStatusController extends Controller
{
    private const EXTENSION_PATTERN = '/^\d{3,6}$/';

    public function show(Request $request): JsonResponse
    {
        $agentExt = trim((string) $request->input('agent_ext', ''));
        $targetExt = trim((string) $request->input('target_ext', ''));

        // Số máy ghép vào tên phòng trong lệnh AMI: chỉ nhận chữ số (chặn chèn lệnh)
        if (preg_match(self::EXTENSION_PATTERN, $agentExt) !== 1 || preg_match(self::EXTENSION_PATTERN, $targetExt) !== 1) {
            return response()->json(['code' => 400, 'message' => 'Số máy nhánh không hợp lệ.'], 400);
        }

        // Chỉ xem phòng của Agent trong tenant của người gọi
        $isTenantAgent = FreshdeskConfig::where('groupId', (int) $request->input('groupId'))
            ->where('extension', $agentExt)->exists();
        if (! $isTenantAgent) {
            return response()->json(['code' => 403, 'message' => "Máy {$agentExt} không gán cho Agent nào trong hệ thống."], 403);
        }

        $roomId = 'conf_'.$agentExt;
        // Phòng không tồn tại (mọi người đã rời) vẫn là kết quả thành công, danh sách rỗng.
        // success = false chỉ khi không kết nối / đăng nhập được AMI: báo lỗi để Softphone không hiểu nhầm là máy được mời đã rời
        $room = AsteriskAmiService::getConfbridgeMembers($roomId);
        if (empty($room['success'])) {
            \Log::warning("[ConferenceStatus] Không đọc được phòng {$roomId}: ".($room['error'] ?? ''));

            return response()->json(['code' => 503, 'message' => 'Không kết nối được tổng đài để kiểm tra phòng hội nghị.'], 503);
        }

        $agentExts = array_values(array_unique(array_filter(array_map(
            static fn (array $m): string => (string) ($m['extension'] ?? ''),
            $room['agents'] ?? []
        ))));

        $targetInRoom = in_array($targetExt, $agentExts, true);

        return response()->json([
            'code' => 200,
            'data' => [
                'room_id' => $roomId,
                'agent_extensions' => $agentExts,
                'target_in_room' => $targetInRoom,
                'host_in_room' => in_array($agentExt, $agentExts, true),
                // Máy được mời chưa vào phòng: còn đổ chuông hay đã thôi (từ chối / hết giờ) để Softphone báo ngay
                'target_state' => $targetInRoom ? 'in_room' : $this->targetState($targetExt),
            ],
        ]);
    }

    /** Trạng thái máy được mời theo hint của tổng đài; không hỏi được thì 'unknown' (Softphone chờ hết giờ như cũ). */
    private function targetState(string $targetExt): string
    {
        $state = AsteriskAmiService::getExtensionState($targetExt);
        if (empty($state['success'])) {
            return 'unknown';
        }

        return AsteriskAmiService::extensionHintState((int) ($state['status_code'] ?? -1));
    }
}
