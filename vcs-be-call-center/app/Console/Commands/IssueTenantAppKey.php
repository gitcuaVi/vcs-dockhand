<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\CtiAuth\TenantAppKeys;
use App\Services\MitekNative\SharedTables;
use Illuminate\Console\Command;

/**
 * Cấp / đổi app key riêng cho một tenant (finding A1 phần 1 review DH01).
 * Key in ra một lần: Admin tenant dán vào iparam "CTI App Key" của app Freshdesk. Chạy lại = đổi key, key cũ hết hiệu lực.
 */
final class IssueTenantAppKey extends Command
{
    protected $signature = 'cti:tenant-app-key {tenant : groups.id của tenant}';

    protected $description = 'Cấp hoặc đổi app key đăng nhập CTI riêng cho một tenant (in key một lần)';

    public function handle(): int
    {
        $tenantId = (int) $this->argument('tenant');
        if ($tenantId <= 0 || ! SharedTables::table('groups')->where('id', $tenantId)->exists()) {
            $this->error("Không có tenant {$tenantId}.");

            return self::FAILURE;
        }

        $key = TenantAppKeys::issue($tenantId);
        $this->info("App key mới của tenant {$tenantId} (chỉ hiện lần này, dán vào iparam \"CTI App Key\" của app Freshdesk tenant đó):");
        $this->line($key);
        $this->warn('Key cũ của tenant này (nếu có) đã hết hiệu lực.');

        return self::SUCCESS;
    }
}
