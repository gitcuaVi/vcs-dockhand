<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Báo cáo trạng thái thử lại của Ticket cuộc nhỡ và Private Note ghi âm (chỉ đọc).
 * Dùng chung cho lệnh calls:retry-status và API GET /api/v1/cti-admin/retry-status.
 * Không bao giờ trả số điện thoại khách.
 */
final class RetryStatusReport
{
    public const TYPES = ['ticket', 'note'];

    public const STATUS_FILTERS = ['open', 'pending', 'failed', 'created', 'all'];

    public const MAX_HOURS = 720;

    public const MAX_LIMIT = 500;

    private const TABLE = 'call_ticket_associations';

    private const STATUS_ORDER = ['pending', 'failed', 'created'];

    /** Số dòng tối đa khi gom mã cuộc gọi để lọc log */
    private const MAX_CALL_IDS = 2000;

    /**
     * Mỗi loại: nhãn, tiền tố cột, cách đếm số lần thử lại và cách biết đã có cột theo dõi chưa.
     * ticket: số lần đã thử tính cả lần tạo đầu nên thử lại = đã thử - 1; chỉ cuộc nhỡ chưa có Ticket mới còn chờ thử lại.
     * note: số lần đã đếm riêng số lần thử lại.
     *
     * @return array<string, array{label: string, prefix: string, countsFirstTry: bool, needsNoTicket: bool, exists: bool}>
     */
    private static function kinds(): array
    {
        return [
            'ticket' => ['label' => 'Ticket nhỡ', 'prefix' => 'missed_ticket', 'countsFirstTry' => true, 'needsNoTicket' => true, 'exists' => MissedTicketRetryTracker::columnsExist()],
            'note' => ['label' => 'Note ghi âm', 'prefix' => 'recording_note', 'countsFirstTry' => false, 'needsNoTicket' => false, 'exists' => RecordingNoteRetry::columnsExist()],
        ];
    }

    /**
     * @param  int|null  $tenantId  null = mọi tenant (lệnh dòng lệnh); có giá trị = chỉ tenant đó (API)
     * @return array<string, array{label: string, available: bool, totals: array<string, int>, rows: array<int, array<string, mixed>>}>
     */
    public static function collect(?int $tenantId, string $type, string $status, int $hours, int $limit): array
    {
        $since = date('Y-m-d H:i:s', time() - max(1, $hours) * 3600);
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $report = [];
        foreach (self::kinds() as $key => $kind) {
            if ($type !== 'all' && $type !== $key) {
                continue;
            }
            $report[$key] = ['label' => $kind['label'], 'available' => $kind['exists'], 'totals' => [], 'rows' => []];
            if (! $kind['exists']) {
                continue;
            }
            $statusColumn = $kind['prefix'].'_status';
            $window = self::window($kind, $tenantId, $since);

            $report[$key]['totals'] = self::orderedTotals(
                (clone $window)->selectRaw("{$statusColumn} as status, count(*) as total")->groupBy($statusColumn)->pluck('total', 'status')->all()
            );
            $rows = self::filterByStatus(clone $window, $statusColumn, $status)->orderByDesc('updated_at')->limit($limit)->get([
                'tenant_id', 'call_uniqueid', 'ticket_id', 'updated_at',
                "{$statusColumn} as status", "{$kind['prefix']}_attempts as attempts", "{$kind['prefix']}_next_at as next_at", "{$kind['prefix']}_error as error",
            ]);
            $report[$key]['rows'] = $rows->map(static fn (object $row): array => [
                'call_uniqueid' => (string) $row->call_uniqueid,
                'tenant_id' => (int) $row->tenant_id,
                'ticket_id' => $row->ticket_id ?: null,
                'status' => (string) $row->status,
                'retries_used' => self::retriesUsed((int) $row->attempts, $kind['countsFirstTry']),
                'max_retries' => RetrySchedule::MAX_RETRIES,
                'next_at' => $row->next_at ?: null,
                // Lỗi của Freshdesk đôi khi nhắc số điện thoại: luôn che, kể cả khi công tắc che số trong log đã tắt
                'error' => $row->error !== null && $row->error !== '' ? PhoneMask::scrub((string) $row->error, true) : null,
                'updated_at' => $row->updated_at,
            ])->all();
        }

        return $report;
    }

    /**
     * Mã cuộc gọi của mọi dòng (mọi trạng thái) trong cửa sổ thời gian, dùng để chọn đúng dòng log của tenant.
     *
     * @return array<int, string>
     */
    public static function callIds(?int $tenantId, int $hours): array
    {
        $since = date('Y-m-d H:i:s', time() - max(1, $hours) * 3600);
        $ids = [];
        foreach (self::kinds() as $kind) {
            if (! $kind['exists']) {
                continue;
            }
            foreach (self::window($kind, $tenantId, $since)->limit(self::MAX_CALL_IDS)->pluck('call_uniqueid') as $id) {
                $ids[(string) $id] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * @param  array{label: string, prefix: string, countsFirstTry: bool, needsNoTicket: bool, exists: bool}  $kind
     */
    private static function window(array $kind, ?int $tenantId, string $since): \Illuminate\Database\Query\Builder
    {
        $statusColumn = $kind['prefix'].'_status';
        $query = DB::table(self::TABLE)->whereNotNull($statusColumn)->where('updated_at', '>=', $since);
        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }
        if ($kind['needsNoTicket']) {
            // Dòng đã có Ticket (Agent gán tay sau khi tạo lỗi) chỉ còn đáng xem khi đã hoàn tất (created)
            $query->where(static function ($inner) use ($statusColumn): void {
                $inner->where($statusColumn, 'created')->orWhereNull('ticket_id')->orWhere('ticket_id', '');
            });
        }

        return $query;
    }

    private static function filterByStatus(\Illuminate\Database\Query\Builder $query, string $statusColumn, string $status): \Illuminate\Database\Query\Builder
    {
        if ($status === 'open') {
            return $query->whereIn($statusColumn, ['pending', 'failed']);
        }

        return $status === 'all' ? $query : $query->where($statusColumn, $status);
    }

    /**
     * @param  array<string, int|string>  $totals
     * @return array<string, int>
     */
    private static function orderedTotals(array $totals): array
    {
        $ordered = [];
        foreach (self::STATUS_ORDER as $status) {
            if (! empty($totals[$status])) {
                $ordered[$status] = (int) $totals[$status];
            }
        }

        return $ordered;
    }

    private static function retriesUsed(int $attempts, bool $countsFirstTry): int
    {
        return min(RetrySchedule::MAX_RETRIES, max(0, $countsFirstTry ? $attempts - 1 : $attempts));
    }
}
