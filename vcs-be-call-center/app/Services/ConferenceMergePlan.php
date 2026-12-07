<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Gộp hội nghị khi máy được mời (B) đã nghe máy: chủ trì (A) có 2 đường trên tổng đài:
 *  - đường 1: kênh A cùng bridge với khách (khách đang được giữ máy),
 *  - đường 2: kênh A cùng bridge với kênh B (cuộc gọi mời).
 * Tìm 3 kênh cần đưa vào phòng: đường 1 của A, khách, B. Chỉ đọc danh sách kênh, không gọi tổng đài.
 */
final class ConferenceMergePlan
{
    public const REASON_OK = 'ok';

    public const REASON_TARGET_NOT_CONNECTED = 'target_not_connected';

    public const REASON_CUSTOMER_NOT_FOUND = 'customer_not_found';

    public const REASON_AMBIGUOUS = 'ambiguous';

    /**
     * @param  array<int, array{channel: string, bridge_id: string}>  $channels  Kết quả AsteriskAmiService::listActiveChannels
     * @return array{ok: bool, reason: string, host_channel: ?string, customer_channel: ?string, target_channel: ?string}
     */
    public static function fromChannels(array $channels, string $hostExt, string $targetExt): array
    {
        $byBridge = [];
        foreach ($channels as $c) {
            if (($c['bridge_id'] ?? '') !== '') {
                $byBridge[$c['bridge_id']][] = (string) $c['channel'];
            }
        }
        $isHost = fn (string $ch): bool => str_starts_with($ch, 'PJSIP/'.trim($hostExt).'-');
        $isTarget = fn (string $ch): bool => str_starts_with($ch, 'PJSIP/'.trim($targetExt).'-');

        $inviteBridges = [];
        $customerBridges = [];
        foreach ($byBridge as $bridgeId => $members) {
            $hosts = array_values(array_filter($members, $isHost));
            if (count($hosts) !== 1 || count($members) !== 2) {
                continue;
            }
            $other = array_values(array_filter($members, fn ($ch) => ! $isHost($ch)))[0];
            $pair = ['host' => $hosts[0], 'other' => $other];
            if ($isTarget($other)) {
                $inviteBridges[$bridgeId] = $pair;
            } else {
                $customerBridges[$bridgeId] = $pair;
            }
        }

        $reason = match (true) {
            count($inviteBridges) === 0 => self::REASON_TARGET_NOT_CONNECTED,
            count($customerBridges) === 0 => self::REASON_CUSTOMER_NOT_FOUND,
            count($inviteBridges) > 1 || count($customerBridges) > 1 => self::REASON_AMBIGUOUS,
            default => self::REASON_OK,
        };
        $invite = $reason === self::REASON_OK ? reset($inviteBridges) : null;
        $customer = $reason === self::REASON_OK ? reset($customerBridges) : null;

        return [
            'ok' => $reason === self::REASON_OK,
            'reason' => $reason,
            'host_channel' => $customer['host'] ?? null,
            'customer_channel' => $customer['other'] ?? null,
            'target_channel' => $invite['other'] ?? null,
        ];
    }
}
