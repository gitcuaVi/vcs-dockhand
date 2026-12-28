<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cuộc gọi của một Agent khi tài khoản chỉ được xem cuộc của mình (history.view_own).
 *
 * Một cuộc vào hàng đợi đổ chuông nhiều máy: máy không nghe vẫn có chặng CDR "NO ANSWER". Agent khác đã nghe thay thì lượt đổ chuông
 * đó không phải cuộc nhỡ của Agent này. Vẫn là của Agent: cuộc Agent đã nghe (kể cả sau đó chuyển máy), cuộc không ai nghe, và lượt
 * đổ chuông bắt đầu sau khi người kia nghe (được chuyển máy / mời hội nghị mà không nghe).
 */
final class OwnCallLegs
{
    private const QUERY_CHUNK = 500;

    /**
     * Bỏ các lượt đổ chuông mà Agent khác đã nghe thay
     *
     * @param  Collection<int, object>  $ownLegs  các chặng CDR ở máy nhánh Agent đang giữ vào lúc gọi
     * @param  string  $connection  kết nối và bảng CDR đã đọc ra $ownLegs
     * @return Collection<int, object>
     */
    public static function withoutTakenByOthers(Collection $ownLegs, string $connection, string $table): Collection
    {
        $answeredByOwner = $ownLegs->filter(self::isAnsweredByOwner(...))->map(self::callId(...))->flip();
        $unansweredCallIds = $ownLegs->map(self::callId(...))->unique()->reject(static fn (string $id): bool => isset($answeredByOwner[$id]))->values()->all();
        if ($unansweredCallIds === []) {
            return $ownLegs;
        }
        $answeredAt = self::lastAnsweredAt($unansweredCallIds, $connection, $table);

        return $ownLegs
            ->reject(static function (object $leg) use ($answeredAt): bool {
                $at = $answeredAt[self::callId($leg)] ?? null;

                return $at !== null && $at >= self::timestamp($leg->calldate);
            })
            ->values();
    }

    /**
     * Lần cuối có người nghe máy của từng cuộc. Cuộc đang nói chuyện chưa có chặng nghe trong CDR (chỉ ghi khi cúp máy) nên xem cả
     * queue_log; không đọc được queue_log thì chỉ dựa vào CDR.
     *
     * @param  string[]  $callIds
     * @return array<string, int> [linkedid => timestamp], không có trong kết quả là chưa ai nghe
     */
    private static function lastAnsweredAt(array $callIds, string $connection, string $table): array
    {
        $answeredAt = QueueCallEvidence::lastConnectAtOrEmpty($callIds);
        foreach (array_chunk($callIds, self::QUERY_CHUNK) as $chunk) {
            $legs = DB::connection($connection)->table($table)
                ->whereIn('linkedid', $chunk)
                ->where('disposition', 'ANSWERED')
                ->where('billsec', '>', 0)
                ->whereRaw('lower(lastapp) = ?', ['dial'])
                ->get(['linkedid', 'calldate', 'duration', 'billsec']);
            foreach ($legs as $leg) {
                $at = self::timestamp($leg->calldate) + (int) $leg->duration - (int) $leg->billsec;
                $answeredAt[$leg->linkedid] = max($answeredAt[$leg->linkedid] ?? 0, $at);
            }
        }

        return $answeredAt;
    }

    /** Máy của Agent đã nhấc máy, kể cả khách cúp ngay (billsec = 0). Chặng Queue ANSWERED chỉ là khách vào hàng đợi */
    private static function isAnsweredByOwner(object $leg): bool
    {
        return strtoupper(trim((string) ($leg->disposition ?? ''))) === 'ANSWERED' && ! QueueCallEvidence::isQueueLeg($leg);
    }

    private static function callId(object $leg): string
    {
        return (string) ($leg->linkedid ?: $leg->uniqueid);
    }

    private static function timestamp(mixed $dateTime): int
    {
        return (int) strtotime((string) $dateTime);
    }
}
