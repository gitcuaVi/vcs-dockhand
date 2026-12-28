<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Bằng chứng một cuộc gọi vào đã tới hàng đợi và đã có người thật nghe máy hay chưa.
 *
 * CDR ghi ANSWERED ngay khi tổng đài tự nhấc máy (IVR, nhạc chờ của hàng đợi, bản ghi âm sau khi hết giờ chờ) nên ANSWERED không
 * đồng nghĩa với có Agent nghe. Khi không máy nào đổ chuông, CDR chỉ còn chặng cuối (vd. play-system-recording), mất dấu vết
 * hàng đợi; queue_log vẫn giữ đủ.
 */
final class QueueCallEvidence
{
    private const QUERY_CHUNK = 500;

    /**
     * Khách đã tới hàng đợi. FreePBX ghi DID ngay trước khi gọi Queue(), sau thông báo ghi âm: hàng đợi từ chối khách vì không còn
     * Agent (Join Empty) thì chỉ có DID, không có ENTERQUEUE.
     */
    private const REACHED_EVENTS = ['DID', 'ENTERQUEUE'];

    private const CONNECT_EVENT = 'CONNECT';

    /** Chặng ANSWERED có thời gian: có thể là người thật hoặc tổng đài tự nhấc máy */
    public static function isAnswered(object $leg): bool
    {
        return strtoupper(trim((string) ($leg->disposition ?? ''))) === 'ANSWERED' && (int) ($leg->billsec ?? 0) > 0;
    }

    /** Chặng Queue của khách trong CDR */
    public static function isQueueLeg(object $leg): bool
    {
        return self::lastApp($leg) === 'queue';
    }

    /**
     * Có người thật nghe máy ở chặng này: đã nối với một kênh khác. Chặng Queue của khách không tính (billsec là thời gian chờ),
     * chặng IVR / bản ghi âm không có kênh đích.
     */
    public static function isAnsweredByPerson(object $leg): bool
    {
        return self::isAnswered($leg) && ! self::isQueueLeg($leg)
            && (trim((string) ($leg->dstchannel ?? '')) !== '' || self::lastApp($leg) === 'dial');
    }

    /**
     * Cuộc gọi đã tới hàng đợi theo queue_log (callid = linkedid). Cuộc không có trong kết quả là chưa tới hàng đợi.
     *
     * @param  string[]  $callIds
     * @return array<string, array{queue: string, is_connected: bool}>
     */
    public static function fromQueueLog(array $callIds): array
    {
        $evidence = [];
        foreach (array_chunk(array_values(array_unique($callIds)), self::QUERY_CHUNK) as $chunk) {
            $rows = DB::connection('voice_server_1')->table('queue_log')
                ->whereIn('callid', $chunk)
                ->whereIn('event', [...self::REACHED_EVENTS, self::CONNECT_EVENT])
                ->orderBy('id')
                ->get(['callid', 'queuename', 'event']);
            foreach ($rows as $row) {
                $callId = (string) $row->callid;
                $known = $evidence[$callId] ?? ['queue' => trim((string) $row->queuename), 'is_connected' => false];
                $evidence[$callId] = ['queue' => $known['queue'], 'is_connected' => $known['is_connected'] || $row->event === self::CONNECT_EVENT];
            }
        }

        return $evidence;
    }

    /**
     * Như fromQueueLog nhưng không đọc được queue_log thì ghi cảnh báo và trả rỗng (nơi gọi chỉ còn dựa vào CDR)
     *
     * @param  string[]  $callIds
     * @return array<string, array{queue: string, is_connected: bool}>
     */
    public static function fromQueueLogOrEmpty(array $callIds): array
    {
        try {
            return self::fromQueueLog($callIds);
        } catch (\Exception $e) {
            Log::warning('[QueueCallEvidence] Không đọc được queue_log, chỉ dựa vào CDR: '.PhoneMask::scrub($e->getMessage()));

            return [];
        }
    }

    /**
     * Lần cuối có Agent nghe máy của từng cuộc theo queue_log; không đọc được queue_log thì ghi cảnh báo và trả rỗng
     *
     * @param  string[]  $callIds
     * @return array<string, int> [callid => timestamp]
     */
    public static function lastConnectAtOrEmpty(array $callIds): array
    {
        $connectedAt = [];
        try {
            foreach (array_chunk(array_values(array_unique($callIds)), self::QUERY_CHUNK) as $chunk) {
                $rows = DB::connection('voice_server_1')->table('queue_log')
                    ->whereIn('callid', $chunk)
                    ->where('event', self::CONNECT_EVENT)
                    ->get(['callid', 'time']);
                foreach ($rows as $row) {
                    $connectedAt[$row->callid] = max($connectedAt[$row->callid] ?? 0, (int) strtotime((string) $row->time));
                }
            }
        } catch (\Exception $e) {
            Log::warning('[QueueCallEvidence] Không đọc được queue_log, chỉ dựa vào CDR: '.PhoneMask::scrub($e->getMessage()));

            return [];
        }

        return $connectedAt;
    }

    public static function lastApp(object $leg): string
    {
        return strtolower(trim((string) ($leg->lastapp ?? '')));
    }
}
