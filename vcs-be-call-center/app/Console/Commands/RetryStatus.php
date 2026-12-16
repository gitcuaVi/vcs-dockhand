<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\RetrySchedule;
use App\Services\RetryStatusReport;
use Illuminate\Console\Command;

/**
 * Xem trạng thái thử lại của Ticket cuộc nhỡ và Private Note ghi âm từ dòng lệnh.
 *
 * Ví dụ trên UAT:
 *   docker exec -u www-data vcs-cti-backend php artisan calls:retry-status
 *   docker exec -u www-data vcs-cti-backend php artisan calls:retry-status --type=note --status=failed --hours=72
 *
 * Chỉ đọc, không sửa dữ liệu, không in số điện thoại khách (xem số đầy đủ ở màn Lịch sử theo mã cuộc gọi).
 * Cùng dữ liệu với API GET /api/v1/cti-admin/retry-status (RetryStatusReport).
 */
final class RetryStatus extends Command
{
    protected $signature = 'calls:retry-status
        {--type=all : Loại cần xem: all, ticket (Ticket cuộc nhỡ), note (Private Note ghi âm)}
        {--status=open : open (pending + failed), pending, failed, created hoặc all}
        {--hours=24 : Chỉ xem mục cập nhật trong số giờ gần nhất}
        {--limit=50 : Số dòng tối đa mỗi loại}';

    protected $description = 'Xem trạng thái thử lại Ticket cuộc nhỡ và Private Note ghi âm (pending / failed / created)';

    public function handle(): int
    {
        $type = (string) $this->option('type');
        $status = (string) $this->option('status');
        if (! in_array($type, ['all', ...RetryStatusReport::TYPES], true)) {
            $this->error("--type không hợp lệ: {$type} (all, ticket hoặc note)");

            return self::FAILURE;
        }
        if (! in_array($status, RetryStatusReport::STATUS_FILTERS, true)) {
            $this->error("--status không hợp lệ: {$status} (open, pending, failed, created hoặc all)");

            return self::FAILURE;
        }

        $hours = max(1, (int) $this->option('hours'));
        $limit = max(1, (int) $this->option('limit'));

        $shown = 0;
        foreach (RetryStatusReport::collect(null, $type, $status, $hours, $limit) as $kind) {
            if (! $kind['available']) {
                $this->warn("Chưa có cột theo dõi {$kind['label']} (chưa chạy migration). Chạy: php artisan migrate --force");

                continue;
            }
            if ($kind['totals'] === []) {
                continue;
            }
            $this->line($kind['label'].': '.$this->describeTotals($kind['totals']));
            if ($kind['rows'] === []) {
                continue;
            }
            $this->table(
                ['Loại', 'Mã cuộc gọi', 'Tenant', 'Ticket', 'Trạng thái', 'Thử lại', 'Hẹn lúc', 'Lỗi gần nhất'],
                array_map(fn (array $row): array => [
                    $kind['label'],
                    $row['call_uniqueid'],
                    $row['tenant_id'],
                    $row['ticket_id'] ?? '-',
                    $row['status'],
                    $row['retries_used'].'/'.$row['max_retries'],
                    $row['next_at'] ? date('d/m H:i:s', (int) strtotime((string) $row['next_at'])) : '-',
                    mb_strimwidth((string) ($row['error'] ?? ''), 0, 60, '…'),
                ], $kind['rows'])
            );
            $shown += count($kind['rows']);
        }

        if ($shown === 0) {
            $this->info('Không có mục thử lại nào theo bộ lọc này.');
        }
        $this->line('Lịch thử lại (giây): '.implode(', ', RetrySchedule::DELAYS_SECONDS).'; lệnh chạy mỗi phút nên có thể trễ tối đa 1 phút.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $totals  trạng thái => số dòng
     */
    private function describeTotals(array $totals): string
    {
        $parts = [];
        foreach ($totals as $status => $count) {
            $parts[] = "{$status} {$count}";
        }

        return implode(' · ', $parts);
    }
}
