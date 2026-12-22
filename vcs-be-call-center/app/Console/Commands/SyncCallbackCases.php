<?php

namespace App\Console\Commands;

use App\Models\FreshdeskConfig;
use App\Models\Group;
use App\Services\CallbackCaseSync;
use App\Services\PhoneMask;
use Illuminate\Console\Command;

/**
 * Báo cáo #6 - Cập nhật trường hợp cuộc gọi nhỡ (bảng callback_cases) cho các tenant đang dùng Call Center
 * Lịch chạy: mỗi phút (app/Console/Kernel.php); lần chạy đầu tự nạp toàn bộ dữ liệu cdr
 */
class SyncCallbackCases extends Command
{
    protected $signature = 'calls:sync-callback-cases {--rebuild : Xóa và dựng lại toàn bộ trường hợp từ dữ liệu cdr}';

    protected $description = 'Cập nhật trường hợp cuộc gọi nhỡ và lịch sử liên hệ cho báo cáo Theo dõi xử lý cuộc gọi nhỡ';

    public function handle()
    {
        $tenantIds = FreshdeskConfig::query()->distinct()->pluck('groupId')->filter()->values()->all();
        $tenants = Group::whereIn('id', $tenantIds)->get();
        if ($tenants->isEmpty()) {
            $this->error('[SyncCallbackCases] Không có tenant nào trong freshdesk_config');

            return 1;
        }

        $isRebuild = (bool) $this->option('rebuild');
        $hasError = false;
        foreach ($tenants as $tenant) {
            try {
                (new CallbackCaseSync($tenant))->run($isRebuild, function ($message) {
                    $this->info('[SyncCallbackCases] '.$message);
                });
            } catch (\Throwable $e) {
                $hasError = true;
                // Câu SQL lỗi có thể kèm số khách của callback_cases (finding N11)
                $error = PhoneMask::scrub($e->getMessage());
                $this->error("[SyncCallbackCases] Tenant {$tenant->id}: ".$error);
                \Log::error("[SyncCallbackCases] Tenant {$tenant->id}: ".$error, ['trace' => PhoneMask::scrub($e->getTraceAsString())]);
            }
        }

        return $hasError ? 1 : 0;
    }
}
