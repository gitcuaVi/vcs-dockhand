<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Đóng các dòng trạng thái bị kẹt trong agent_status_logs khi phiên Softphone ghi dòng đó đã ngừng hoạt động
 * (mất mạng, tắt máy, đóng trình duyệt):
 * - Trạng thái cuộc gọi (Đổ chuông / Đàm thoại / Giữ máy): ngưỡng ngắn (--minutes, mặc định 5 phút).
 * - Trạng thái trực (Sẵn sàng / Tạm nghỉ): ngưỡng dài hơn (--presence-minutes, mặc định 15 phút). Trước đây các dòng này
 *   không bao giờ được đóng nên Agent tắt trình duyệt mà không bấm Offline vẫn bị tính "trực" đến hết ngày
 *   (báo cáo Thời gian làm việc ra 23:59:59, QA 11/12/2026).
 * Đóng tại lần cuối phiên còn hoạt động: lấy mốc muộn hơn giữa cache cti_softphone_seen (CallTicketController ghi khi
 * Softphone báo định kỳ, 30 giây một lần) và cột agent_status_logs.last_seen_at (cùng nguồn, ghi tối đa mỗi phút; cột này còn
 * nguyên khi cache mất do tạo lại container). Không có dữ liệu hoạt động nào (dòng từ trước khi có cột, chưa báo lần nào) thì không
 * suy diễn: trạng thái cuộc gọi đóng tại thời điểm bắt đầu; trạng thái trực chỉ đóng khi đã mở quá --presence-no-data-hours giờ.
 * Lịch chạy: mỗi phút (routes/console.php). Chỉ đọc cache, không ghi cache.
 */
class CloseStaleCallStatuses extends Command
{
    const CALL_STATUSES = ['RINGING', 'IN_CALL', 'ON_HOLD'];

    const PRESENCE_STATUSES = ['AVAILABLE', 'UNAVAILABLE'];

    protected $signature = 'agent-status:close-stale-calls
        {--minutes=5 : Số phút phiên Softphone không hoạt động thì coi trạng thái cuộc gọi là bị kẹt (tối thiểu 2)}
        {--presence-minutes=15 : Số phút phiên Softphone không hoạt động thì coi trạng thái Sẵn sàng / Tạm nghỉ là đã kết thúc (tối thiểu 5)}
        {--presence-no-data-hours=24 : Trạng thái Sẵn sàng / Tạm nghỉ không có dữ liệu hoạt động của phiên chỉ bị đóng khi đã mở quá số giờ này}
        {--dry-run : Chỉ liệt kê, không cập nhật}';

    protected $description = 'Đóng trạng thái cuộc gọi và trạng thái trực bị kẹt khi phiên Softphone đã ngừng hoạt động';

    public function handle()
    {
        $minutes = max(2, (int) $this->option('minutes'));
        $presenceMinutes = max(5, (int) $this->option('presence-minutes'));
        $noDataHours = max(1, (int) $this->option('presence-no-data-hours'));
        $isDryRun = (bool) $this->option('dry-run');
        $now = Carbon::now();
        $callStaleBefore = $now->copy()->subMinutes($minutes);
        $presenceStaleBefore = $now->copy()->subMinutes($presenceMinutes);
        $presenceNoDataBefore = $now->copy()->subHours($noDataHours);

        $candidates = DB::table('agent_status_logs')
            ->whereNull('ended_at')
            ->where(function ($query) use ($callStaleBefore, $presenceStaleBefore) {
                $query->where(function ($q) use ($callStaleBefore) {
                    $q->whereIn('status', self::CALL_STATUSES)->where('started_at', '<=', $callStaleBefore->format('Y-m-d H:i:s'));
                })->orWhere(function ($q) use ($presenceStaleBefore) {
                    $q->whereIn('status', self::PRESENCE_STATUSES)->where('started_at', '<=', $presenceStaleBefore->format('Y-m-d H:i:s'));
                });
            })
            ->orderBy('id')
            ->pluck('id');

        $hasError = false;
        foreach ($candidates as $id) {
            try {
                $closed = DB::transaction(function () use ($id, $callStaleBefore, $presenceStaleBefore, $presenceNoDataBefore, $isDryRun) {
                    $row = DB::table('agent_status_logs')->where('id', $id)->whereNull('ended_at')->lockForUpdate()->first();
                    $isCallStatus = $row && in_array($row->status, self::CALL_STATUSES, true);
                    $isPresenceStatus = $row && in_array($row->status, self::PRESENCE_STATUSES, true);
                    if (! $isCallStatus && ! $isPresenceStatus) {
                        return null;
                    }
                    $staleBefore = $isCallStatus ? $callStaleBefore : $presenceStaleBefore;
                    $startedAt = Carbon::parse($row->started_at);
                    $lastSeen = $this->resolveSessionLastSeen($row);
                    // Phiên còn báo hoạt động trong ngưỡng -> đang diễn ra thật, không đóng
                    if ($lastSeen && $lastSeen->gt($staleBefore)) {
                        return null;
                    }
                    // Trạng thái trực không có dữ liệu hoạt động: không đóng sớm (có thể chỉ vì cache vừa bị xóa)
                    if ($isPresenceStatus && ! $lastSeen && $startedAt->gt($presenceNoDataBefore)) {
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
        $fromCache = empty($seenAt) ? null : Carbon::createFromTimestamp((int) $seenAt)->setTimezone(config('app.timezone'));
        // Mốc lưu trên chính dòng trạng thái: còn nguyên khi cache mất (tạo lại container)
        $fromRow = empty($row->last_seen_at) ? null : Carbon::parse($row->last_seen_at);
        if ($fromCache && $fromRow) {
            return $fromCache->gt($fromRow) ? $fromCache : $fromRow;
        }

        return $fromCache ?? $fromRow;
    }
}
