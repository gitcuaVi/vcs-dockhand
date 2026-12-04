<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CallFlowSession;
use App\Services\Ami\AmiAction;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Giám sát (Supervisor) khi Agent đang trong phòng hội nghị ConfBridge.
 *
 * ChanSpy vào kênh của một Agent đang ở phòng hội nghị làm Softphone của Agent rời phòng và cuộc gọi tắt
 * (lỗi có từ khi còn chạy trên mibe). Khi đó Supervisor vào thẳng phòng qua context `custom-confbridge`
 * của tổng đài, với user profile ConfBridge riêng (biến CONF_USER_PROFILE):
 *  - Nghe ngầm: conf_supervisor_listen (startmuted, không báo tiếng, không đóng phòng)
 *  - Tham gia:  conf_silent_user       (không báo tiếng, không đóng phòng)
 *  - Nhắc thoại: ConfBridge không nói riêng được với một người -> không hỗ trợ
 */
class SupervisorConferenceResolver
{
    public const CONFERENCE_CONTEXT = 'custom-confbridge';

    /** Phiên hội nghị cũ hơn ngưỡng này không còn được xét (giờ). */
    private const SESSION_LOOKBACK_HOURS = 4;

    private const ENDED_STATUSES = [
        CallFlowSession::STATUS_COMPLETED,
        CallFlowSession::STATUS_CANCELLED,
        CallFlowSession::STATUS_FAILED,
        CallFlowSession::STATUS_ENDED,
    ];

    /**
     * Phòng hội nghị Agent đang thật sự có mặt (xác nhận qua AMI ConfbridgeList), null nếu không ở phòng nào
     * hoặc không xác định được (khi đó dùng ChanSpy như cũ).
     */
    public function findRoomOf(string $agentExt, ?string $connectorServer = null): ?string
    {
        $rooms = $this->candidateRooms($agentExt);
        if ($rooms === []) {
            return null;
        }

        try {
            $client = AsteriskAmiService::createClient($connectorServer);
            $client->open();
            try {
                foreach ($rooms as $room) {
                    $response = $client->send(AmiAction::make('ConfbridgeList', ['Conference' => $room]));
                    foreach ($response->getEvents() as $event) {
                        $channel = (string) $event->getKey('Channel');
                        // Chỉ kênh thiết bị của Agent (kênh Local/{máy}@from-queue là kênh khách)
                        if (AsteriskAmiService::isAgentDeviceChannel($channel, $agentExt)) {
                            return $room;
                        }
                    }
                }
            } finally {
                $client->close();
            }
        } catch (Throwable $e) {
            Log::warning("[SupervisorConferenceResolver] Không kiểm tra được phòng hội nghị của máy {$agentExt}: ".$e->getMessage());
        }

        return null;
    }

    /**
     * User profile ConfBridge cho Supervisor theo chế độ; null nếu chế độ không hỗ trợ trong hội nghị (nhắc thoại).
     */
    public function profileFor(string $actionType): ?string
    {
        return match ($actionType) {
            'spy' => (string) config('call_center.supervisor_listen_profile', 'conf_supervisor_listen'),
            'barge' => (string) config('call_center.supervisor_barge_profile', 'conf_silent_user'),
            default => null,
        };
    }

    /**
     * Phòng có thể chứa Agent: phòng của các phiên hội nghị đang mở có Agent tham gia, và phòng do chính Agent mở.
     *
     * @return array<int, string>
     */
    private function candidateRooms(string $agentExt): array
    {
        $rooms = CallFlowSession::query()
            ->where('flow_type', CallFlowSession::FLOW_CONFERENCE)
            ->whereNotNull('room_id')
            ->whereNull('ended_at')
            ->whereNotIn('flow_status', self::ENDED_STATUSES)
            ->where('updated_at', '>=', now()->subHours(self::SESSION_LOOKBACK_HOURS))
            ->where(function ($query) use ($agentExt): void {
                foreach (['source_extension', 'from_extension', 'target_extension', 'to_extension', 'current_owner_extension'] as $column) {
                    $query->orWhere($column, $agentExt);
                }
            })
            ->orderByDesc('id')
            ->pluck('room_id')
            ->all();
        $rooms[] = 'conf_'.$agentExt;

        return array_values(array_unique(array_filter(array_map('strval', $rooms))));
    }
}
