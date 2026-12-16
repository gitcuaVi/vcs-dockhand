<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\MissedTicketRetryTracker;
use App\Services\RecordingNoteRetry;
use App\Services\RetrySchedule;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Xem trạng thái thử lại của Ticket cuộc nhỡ và Private Note ghi âm từ dòng lệnh.
 *
 * Ví dụ trên UAT:
 *   docker exec -u www-data vcs-cti-backend php artisan calls:retry-status
 *   docker exec -u www-data vcs-cti-backend php artisan calls:retry-status --type=note --status=failed --hours=72
 *
 * Chỉ đọc, không sửa dữ liệu, không in số điện thoại khách (xem số đầy đủ ở màn Lịch sử theo mã cuộc gọi).
 */
final class RetryStatus extends Command
{
    protected $signature = 'calls:retry-status
        {--type=all : Loại cần xem: all, ticket (Ticket cuộc nhỡ), note (Private Note ghi âm)}
        {--status=open : open (pending + failed), pending, failed, created hoặc all}
        {--hours=24 : Chỉ xem mục cập nhật trong số giờ gần nhất}
        {--limit=50 : Số dòng tối đa mỗi loại}';

    protected $description = 'Xem trạng thái thử lại Ticket cuộc nhỡ và Private Note ghi âm (pending / failed / created)';

    private const TABLE = 'call_ticket_associations';

    private const MAX_LIMIT = 500;

    private const STATUS_ORDER = ['pending', 'failed', 'created'];

    /**
     * ticket: số lần đã thử tính cả lần tạo đầu nên số lần thử lại = đã thử - 1; note: đã đếm riêng số lần thử lại.
     * ticket: cron chỉ thử lại cuộc nhỡ chưa có Ticket (needsNoTicket), dòng đã được gán Ticket tay không còn chờ thử lại.
     *
     * @var array<string, array{label: string, prefix: string, countsFirstTry: bool, needsNoTicket: bool, exists: callable}>
     */
    private array $kinds;

    public function __construct()
    {
        parent::__construct();
        $this->kinds = [
            'ticket' => ['label' => 'Ticket nhỡ', 'prefix' => 'missed_ticket', 'countsFirstTry' => true, 'needsNoTicket' => true, 'exists' => MissedTicketRetryTracker::columnsExist(...)],
            'note' => ['label' => 'Note ghi âm', 'prefix' => 'recording_note', 'countsFirstTry' => false, 'needsNoTicket' => false, 'exists' => RecordingNoteRetry::columnsExist(...)],
        ];
    }

    public function handle(): int
    {
        $type = (string) $this->option('type');
        $status = (string) $this->option('status');
        if (! in_array($type, ['all', ...array_keys($this->kinds)], true)) {
            $this->error("--type không hợp lệ: {$type} (all, ticket hoặc note)");

            return self::FAILURE;
        }
        if (! in_array($status, ['open', 'all', ...self::STATUS_ORDER], true)) {
            $this->error("--status không hợp lệ: {$status} (open, pending, failed, created hoặc all)");

            return self::FAILURE;
        }

        $since = date('Y-m-d H:i:s', time() - max(1, (int) $this->option('hours')) * 3600);
        $limit = max(1, min(self::MAX_LIMIT, (int) $this->option('limit')));

        $shown = 0;
        foreach ($this->kinds as $key => $kind) {
            if ($type !== 'all' && $type !== $key) {
                continue;
            }
            if (! ($kind['exists'])()) {
                $this->warn("Chưa có cột theo dõi {$kind['label']} (chưa chạy migration). Chạy: php artisan migrate --force");

                continue;
            }
            $shown += $this->showKind($kind, $status, $since, $limit);
        }

        if ($shown === 0) {
            $this->info('Không có mục thử lại nào theo bộ lọc này.');
        }
        $this->line('Lịch thử lại (giây): '.implode(', ', RetrySchedule::DELAYS_SECONDS).'; lệnh chạy mỗi phút nên có thể trễ tối đa 1 phút.');

        return self::SUCCESS;
    }

    /**
     * @param  array{label: string, prefix: string, countsFirstTry: bool, needsNoTicket: bool, exists: callable}  $kind
     * @return int số dòng đã in
     */
    private function showKind(array $kind, string $status, string $since, int $limit): int
    {
        $prefix = $kind['prefix'];
        $statusColumn = "{$prefix}_status";
        $window = DB::table(self::TABLE)->whereNotNull($statusColumn)->where('updated_at', '>=', $since);
        if ($kind['needsNoTicket']) {
            // Dòng đã có Ticket (Agent gán tay sau khi tạo lỗi) chỉ còn đáng xem khi đã hoàn tất (created)
            $window->where(static function ($query) use ($statusColumn): void {
                $query->where($statusColumn, 'created')->orWhereNull('ticket_id')->orWhere('ticket_id', '');
            });
        }

        $totals = (clone $window)->selectRaw("{$statusColumn} as status, count(*) as total")->groupBy($statusColumn)->pluck('total', 'status');
        if ($totals->isEmpty()) {
            return 0;
        }
        $this->line($kind['label'].': '.$this->describeTotals($totals->all()));

        $query = clone $window;
        if ($status === 'open') {
            $query->whereIn($statusColumn, ['pending', 'failed']);
        } elseif ($status !== 'all') {
            $query->where($statusColumn, $status);
        }
        $rows = $query->orderByDesc('updated_at')->limit($limit)
            ->get(['tenant_id', 'call_uniqueid', 'ticket_id', "{$statusColumn} as status", "{$prefix}_attempts as attempts", "{$prefix}_next_at as next_at", "{$prefix}_error as error"]);
        if ($rows->isEmpty()) {
            return 0;
        }

        $this->table(
            ['Loại', 'Mã cuộc gọi', 'Tenant', 'Ticket', 'Trạng thái', 'Thử lại', 'Hẹn lúc', 'Lỗi gần nhất'],
            $rows->map(fn (object $row): array => [
                $kind['label'],
                $row->call_uniqueid,
                $row->tenant_id,
                $row->ticket_id ?: '-',
                $row->status,
                $this->retriesUsed((int) $row->attempts, $kind['countsFirstTry']).'/'.RetrySchedule::MAX_RETRIES,
                $row->next_at ? date('d/m H:i:s', (int) strtotime((string) $row->next_at)) : '-',
                mb_strimwidth((string) ($row->error ?? ''), 0, 60, '…'),
            ])->all()
        );

        return $rows->count();
    }

    /** Số lần thử lại đã dùng, không vượt tối đa */
    private function retriesUsed(int $attempts, bool $countsFirstTry): int
    {
        return min(RetrySchedule::MAX_RETRIES, max(0, $countsFirstTry ? $attempts - 1 : $attempts));
    }

    /**
     * @param  array<string, int|string>  $totals  trạng thái => số dòng
     */
    private function describeTotals(array $totals): string
    {
        $parts = [];
        foreach (self::STATUS_ORDER as $status) {
            if (! empty($totals[$status])) {
                $parts[] = "{$status} {$totals[$status]}";
            }
        }

        return implode(' · ', $parts);
    }
}
