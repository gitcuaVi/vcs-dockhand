<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Đóng trạng thái cuộc gọi (Đổ chuông / Đàm thoại / Giữ máy) bị kẹt trong agent_status_logs:
 * phiên Softphone ghi dòng đó đã ngừng hoạt động quá ngưỡng (mất mạng, tắt máy, đóng trình duyệt giữa cuộc gọi).
 * Đóng tại lần cuối phiên còn hoạt động (cache cti_softphone_seen do CallTicketController ghi khi Softphone báo định kỳ);
 * không có dữ liệu hoạt động thì không suy diễn, đóng tại thời điểm bắt đầu.
 * Lịch chạy: mỗi phút (app/Console/Kernel.php). Chỉ đọc cache, không ghi cache.
 */
class CloseStaleCallStatuses extends Command
{
    const CALL_STATUSES = ['RINGING', 'IN_CALL', 'ON_HOLD'];

    protected $signature = 'agent-status:close-stale-calls
        {--minutes=5 : Số phút phiên Softphone không hoạt động thì coi trạng thái cuộc gọi là bị kẹt (tối thiểu 2)}
        {--dry-run : Chỉ liệt kê, không cập nhật}';

    protected $description = 'Đóng trạng thái cuộc gọi bị kẹt khi phiên Softphone đã ngừng hoạt động';

    public function handle()
    {
        $minutes = max(2, (int) $this->option('minutes'));
        $isDryRun = (bool) $this->option('dry-run');
        $staleBefore = Carbon::now()->subMinutes($minutes);

        $candidates = DB::table('agent_status_logs')
            ->whereNull('ended_at')
            ->whereIn('status', self::CALL_STATUSES)
            ->where('started_at', '<=', $staleBefore->format('Y-m-d H:i:s'))
            ->orderBy('id')
            ->pluck('id');

        $hasError = false;
        foreach ($candidates as $id) {
            try {
                $closed = DB::transaction(function () use ($id, $staleBefore, $isDryRun) {
                    $row = DB::table('agent_status_logs')->where('id', $id)->whereNull('ended_at')->lockForUpdate()->first();
                    if (! $row || ! in_array($row->status, self::CALL_STATUSES, true)) {
                        return null;
                    }
                    $startedAt = Carbon::parse($row->started_at);
                    $lastSeen = $this->resolveSessionLastSeen($row);
                    // Phiên còn báo hoạt động trong ngưỡng -> cuộc gọi đang diễn ra thật, không đóng
                    if ($lastSeen && $lastSeen->gt($staleBefore)) {
                        return null;
                    }
                    $endedAt = $lastSeen && $lastSeen->gt($startedAt) ? $lastSeen : $startedAt->copy();
                    if (! $isDryRun) {
                        DB::table('agent_status_logs')->where('id', $row->id)->update([
                            'ended_at' => $endedAt->format('Y-m-d H:i:s'),
                            'duration_seconds' => (int) $endedAt->diffInSeconds($startedAt, true),
                        ]);
                    }

                    return ['row' => $row, 'ended_at' => $endedAt, 'has_seen' => (bool) $lastSeen];
                });
            } catch (\Throwable $e) {
                $hasError = true;
                $this->error("[CloseStaleCallStatuses] Dòng {$id}: ".$e->getMessage());
                \Log::error("[CloseStaleCallStatuses] Dòng {$id}: ".$e->getMessage());

                continue;
            }
            if (! $closed) {
                continue;
            }

            $row = $closed['row'];
            $message = sprintf(
                '%sĐóng dòng %d (%s, tenant %s, agent %s, phiên %s) bắt đầu %s, kết thúc %s%s',
                $isDryRun ? '[dry-run] ' : '',
                $row->id,
                $row->status,
                $row->tenant_id,
                $row->fd_user_id,
                $row->hotdesk_session_key,
                $row->started_at,
                $closed['ended_at']->format('Y-m-d H:i:s'),
                $closed['has_seen'] ? '' : ' (không có dữ liệu hoạt động của phiên)'
            );
            $this->info('[CloseStaleCallStatuses] '.$message);
            if (! $isDryRun) {
                \Log::info('[CloseStaleCallStatuses] '.$message);
            }
        }

        return $hasError ? 1 : 0;
    }

    /**
     * Lần cuối phiên Softphone còn hoạt động (cùng khóa cache với CallTicketController::softphoneSeenCacheKey)
     *
     * @return Carbon|null
     */
    private function resolveSessionLastSeen($row)
    {
        $seenAt = \Cache::get('cti_softphone_seen:'.$row->tenant_id.':'.$row->fd_user_id.':'.substr(hash('sha256', (string) $row->hotdesk_session_key), 0, 32));
        if (empty($seenAt)) {
            return null;
        }

        return Carbon::createFromTimestamp((int) $seenAt)->setTimezone(config('app.timezone'));
    }
}
