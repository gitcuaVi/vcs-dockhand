<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Tab Lịch sử: các chặng khách nghe máy của tổng đài (IVR, thông báo ghi âm, bản ghi âm sau khi hết giờ chờ) mà không nối với ai.
 * - Cuộc đã tới hàng đợi: đổi thành chặng Queue của đúng hàng đợi để hiện là cuộc nhỡ của hàng đợi
 * - Cuộc chưa tới hàng đợi (khách cúp trong IVR, DEV-02): bỏ khỏi danh sách
 */
final class HistoryQueueLegs
{
    /** Chặng Queue và Dial đã có cách xử lý riêng; phòng hội nghị và giám sát không phải tổng đài tự nhấc máy */
    private const IGNORED_APPS = ['queue', 'dial', 'confbridge', 'meetme', 'chanspy', 'extenspy'];

    /** Cuộc bị chặn bởi Blacklist của tổng đài: Lịch sử có cách hiển thị riêng */
    private const BLOCKED_CONTEXT = 'app-blackhole';

    /**
     * Áp quy tắc trên cho các chặng CDR đã đọc; không đọc được queue_log thì giữ nguyên
     *
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object>
     */
    public static function relabel(Collection $rows): Collection
    {
        $answered = [];
        foreach ($rows as $leg) {
            if (QueueCallEvidence::isAnsweredByPerson($leg)) {
                $answered[self::callId($leg)] = true;
            }
        }
        $isUnclear = static fn (object $leg): bool => self::isSystemAnsweredLeg($leg) && ! isset($answered[self::callId($leg)]);
        $callIds = $rows->filter($isUnclear)->map(static fn (object $leg): string => self::callId($leg))->unique()->values()->all();
        if ($callIds === []) {
            return $rows;
        }

        try {
            $evidence = QueueCallEvidence::fromQueueLog($callIds);
        } catch (\Exception $e) {
            Log::warning('[HistoryQueueLegs] Không đọc được queue_log: '.PhoneMask::scrub($e->getMessage()));

            return $rows;
        }

        return $rows
            ->map(static function (object $leg) use ($isUnclear, $evidence): ?object {
                if (! $isUnclear($leg)) {
                    return $leg;
                }
                $found = $evidence[self::callId($leg)] ?? null;
                if ($found === null) {
                    return null;
                }

                return $found['is_connected'] ? $leg : self::asQueueLeg($leg, $found['queue']);
            })
            ->filter()
            ->values();
    }

    /**
     * Cuộc nhỡ của các hàng đợi $queueNumbers mà CDR không còn chặng Queue, trả về dưới dạng chặng Queue
     *
     * @param  array<int, int|string>  $queueNumbers  CallReportService::getScopeQueues trả về số nguyên
     * @return Collection<int, object>
     */
    public static function missedWithoutQueueLeg(string $connection, string $table, string $startDate, string $endDate, array $queueNumbers, int $limit): Collection
    {
        $legs = DB::connection($connection)->table($table)
            ->whereBetween('calldate', [$startDate, $endDate])
            ->whereColumn('uniqueid', 'linkedid')
            ->where('disposition', 'ANSWERED')
            ->where(fn ($q) => $q->whereNull('dstchannel')->orWhere('dstchannel', ''))
            ->whereRaw('length(src) > 4')
            ->orderBy('calldate', 'DESC')
            ->limit($limit)
            ->get()
            ->filter(static fn (object $leg): bool => self::isSystemAnsweredLeg($leg));
        if ($legs->isEmpty()) {
            return collect();
        }

        $queueNumbers = array_map('strval', $queueNumbers);
        $evidence = QueueCallEvidence::fromQueueLogOrEmpty($legs->map(static fn (object $leg): string => self::callId($leg))->all());

        return $legs
            ->filter(static function (object $leg) use ($evidence, $queueNumbers): bool {
                $found = $evidence[self::callId($leg)] ?? null;

                return $found !== null && ! $found['is_connected'] && in_array($found['queue'], $queueNumbers, true);
            })
            ->map(static fn (object $leg): object => self::asQueueLeg($leg, $evidence[self::callId($leg)]['queue']))
            ->values();
    }

    /** Chặng của chính khách gọi vào, được tổng đài nhấc máy và không nối với kênh nào */
    private static function isSystemAnsweredLeg(object $leg): bool
    {
        return strtoupper(trim((string) ($leg->disposition ?? ''))) === 'ANSWERED'
            && trim((string) ($leg->dstchannel ?? '')) === ''
            && (string) $leg->uniqueid === self::callId($leg)
            && ! in_array(QueueCallEvidence::lastApp($leg), self::IGNORED_APPS, true)
            && strtolower(trim((string) ($leg->dcontext ?? ''))) !== self::BLOCKED_CONTEXT
            && CallReportService::extractChannelExt((string) ($leg->channel ?? '')) === ''
            && CallReportService::isExternalNumber($leg->src ?? '');
    }

    private static function asQueueLeg(object $leg, string $queue): object
    {
        return (object) array_merge((array) $leg, ['lastapp' => 'Queue', 'dst' => $queue]);
    }

    private static function callId(object $leg): string
    {
        return trim((string) ($leg->linkedid ?: $leg->uniqueid));
    }
}
