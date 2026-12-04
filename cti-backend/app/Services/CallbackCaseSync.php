<?php

namespace App\Services;

use App\Models\Group;
use Illuminate\Support\Facades\DB;

/**
 * Báo cáo #6 - Cập nhật bảng callback_cases từ cdr cho một tenant (lệnh calls:sync-callback-cases chạy mỗi phút)
 * - Lần đầu: nạp toàn bộ dữ liệu cdr theo từng đợt BACKFILL_CHUNK_SECONDS
 * - Các lần sau: áp dụng lại cuộc gọi từ (mốc đã xử lý - LATE_WINDOW_SECONDS) tới hiện tại,
 *   vì cdr chỉ ghi dòng khi cuộc gọi kết thúc (calldate là thời điểm bắt đầu)
 * - Mỗi lần áp dụng lại: trường hợp bị ảnh hưởng được cắt về trước mốc rồi áp dụng lại cuộc gọi, nên chạy lặp vẫn cho cùng kết quả
 */
class CallbackCaseSync
{
    const LATE_WINDOW_SECONDS = 7200;

    const BACKFILL_CHUNK_SECONDS = 604800;

    const LOCK_PREFIX = 'callback_case_sync_';

    private $tenantId;

    private $service;

    /**
     * @param  Group  $tenant
     */
    public function __construct($tenant)
    {
        $this->tenantId = (int) $tenant->id;
        $this->service = new CallReportService($tenant);
    }

    /**
     * @param  bool  $isRebuild  Xóa toàn bộ trường hợp của tenant và nạp lại từ đầu
     * @param  callable|null  $log  function(string $message)
     * @return bool false khi tenant đang được tiến trình khác cập nhật
     */
    public function run($isRebuild, ?callable $log = null)
    {
        $log = $log ?: function ($message) {};
        $lockName = self::LOCK_PREFIX.$this->tenantId;
        $lock = DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName]);
        if ((int) $lock->acquired !== 1) {
            $log("Tenant {$this->tenantId}: đang có tiến trình khác cập nhật, bỏ qua lượt này");

            return false;
        }

        try {
            if ($isRebuild) {
                CallbackCaseStore::clearTenant($this->tenantId);
                $log("Tenant {$this->tenantId}: đã xóa dữ liệu cũ để dựng lại");
            }
            $nowTs = time();
            $state = CallbackCaseStore::getState($this->tenantId);
            if ($state === null) {
                $this->backfill($nowTs, $log);

                return true;
            }
            $fromTs = strtotime($state->synced_until) - self::LATE_WINDOW_SECONDS;
            $count = $this->syncWindow($fromTs, $nowTs);
            CallbackCaseStore::saveState($this->tenantId, $nowTs);
            $log("Tenant {$this->tenantId}: cập nhật ".date('Y-m-d H:i:s', $fromTs).' -> '.date('Y-m-d H:i:s', $nowTs).", {$count} trường hợp");

            return true;
        } finally {
            DB::select('SELECT RELEASE_LOCK(?)', [$lockName]);
        }
    }

    /**
     * Nạp lần đầu từ cuộc gọi cũ nhất trong cdr; ghi mốc sau mỗi đợt để lần chạy sau nối tiếp nếu bị dừng giữa chừng
     */
    private function backfill($nowTs, callable $log)
    {
        $earliest = DB::connection('asteriskcdrdb')->table('cdr')->min('calldate');
        if ($earliest === null) {
            CallbackCaseStore::saveState($this->tenantId, $nowTs);
            $log("Tenant {$this->tenantId}: cdr chưa có cuộc gọi");

            return;
        }
        for ($fromTs = strtotime($earliest); $fromTs < $nowTs; $fromTs += self::BACKFILL_CHUNK_SECONDS) {
            $toTs = min($fromTs + self::BACKFILL_CHUNK_SECONDS, $nowTs);
            $count = $this->syncWindow($fromTs, $toTs);
            CallbackCaseStore::saveState($this->tenantId, $toTs);
            $log("Tenant {$this->tenantId}: nạp ".date('Y-m-d H:i:s', $fromTs).' -> '.date('Y-m-d H:i:s', $toTs).", {$count} trường hợp");
        }
    }

    /**
     * Áp dụng lại các cuộc gọi bắt đầu trong [$fromTs, $toTs]
     *
     * @return int Số trường hợp được ghi
     */
    private function syncWindow($fromTs, $toTs)
    {
        // Không dùng cache (lệnh chạy bằng root qua cron)
        $calls = $this->service->fetchCalls(date('Y-m-d H:i:s', $fromTs), date('Y-m-d H:i:s', $toTs));
        $phoneKeys = [];
        foreach ($calls as $call) {
            $key = CallReportService::phoneKey($call['customer_phone']);
            if ($key !== '') {
                $phoneKeys[$key] = true;
            }
        }
        if (empty($phoneKeys)) {
            return 0;
        }
        // Agent phụ trách của các lần liên hệ (gọi ra, hoặc khách gọi vào được trả lời) theo quy tắc chuyển máy / hội nghị
        foreach ($calls as $idx => $call) {
            if ($call['direction'] === 'outbound' || CallReportAggregator::isAnswered($call)) {
                $calls[$idx]['handler'] = $this->service->resolveHandler($call);
            }
        }

        $affected = CallbackCaseStore::loadAffected($this->tenantId, array_keys($phoneKeys), $fromTs);
        $result = CallbackTracker::applyWindow($affected, $calls, $fromTs);
        CallbackCaseStore::replaceCases($this->tenantId, $result['remove_ids'], $result['cases']);

        return count($result['cases']);
    }
}
