<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\FreshdeskConfig;
use App\Services\Freshdesk\FreshdeskApi;
use App\Services\Freshdesk\FreshdeskSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Giữ bản sao Freshdesk trong DB khớp với Freshdesk (ADR-0020). Lịch: mỗi phút (routes/console.php).
 * - Mỗi phút: Ticket thay đổi (thường 1 lệnh), rồi nạp tiếp các khách đang nạp dở trong ngân sách còn lại.
 * - Mỗi FULL_SYNC_EVERY_MINUTES phút: Ticket bị xóa / spam và Contact thay đổi.
 * Mọi lệnh dùng ngân sách tác vụ nền của FreshdeskApi (tối đa 15 lệnh/phút, chừa 20 lệnh cho Agent).
 */
final class SyncFreshdeskMirror extends Command
{
    private const FULL_SYNC_EVERY_MINUTES = 5;

    protected $signature = 'cti:fd-sync {--all : Chạy cả đồng bộ Ticket xóa / spam và Contact ngay lần này}';

    protected $description = 'Đồng bộ bản sao Ticket đang mở và số điện thoại Contact từ Freshdesk';

    public function handle(): int
    {
        $runAll = $this->option('all') || ((int) date('i')) % self::FULL_SYNC_EVERY_MINUTES === 0;
        $tenantIds = FreshdeskConfig::query()->distinct()->pluck('groupId')->filter()->map(fn ($id) => (int) $id)->values()->all();

        foreach ($tenantIds as $tenantId) {
            $api = FreshdeskApi::forTenant($tenantId);
            if ($api === null) {
                continue;
            }
            $sync = new FreshdeskSync($tenantId, $api);
            $steps = ['tickets' => fn () => $sync->syncTicketChanges()];
            if ($runAll) {
                $steps['deleted'] = fn () => $sync->syncTicketChanges('deleted');
                $steps['spam'] = fn () => $sync->syncTicketChanges('spam');
                $steps['contacts'] = fn () => $sync->syncContactChanges();
            }
            $steps['backfill'] = fn () => $sync->continueBackfills();

            foreach ($steps as $name => $step) {
                try {
                    $count = $step();
                    if ($count > 0) {
                        $this->info("[cti:fd-sync] Tenant {$tenantId} {$name}: {$count}");
                    }
                } catch (Throwable $e) {
                    // Một bước lỗi (Freshdesk lỗi / mất kết nối) không chặn các bước sau; mốc của bước đó giữ nguyên, phút sau chạy lại
                    Log::warning("[cti:fd-sync] Tenant {$tenantId} bước {$name} lỗi: ".$e->getMessage());
                }
            }
        }

        return self::SUCCESS;
    }
}
