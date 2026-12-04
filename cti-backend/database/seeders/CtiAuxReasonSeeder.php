<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Services\AuxReasonDefaults;
use App\Services\MitekNative\SharedTables;
use Illuminate\Database\Seeder;

/**
 * Danh mục lý do tạm nghỉ mặc định cho tenant chưa có lý do nào (AuxReasonDefaults).
 * Tenant đã có danh mục thì giữ nguyên.
 */
final class CtiAuxReasonSeeder extends Seeder
{
    public function run(): void
    {
        foreach (SharedTables::table('groups')->pluck('id') as $tenantId) {
            AuxReasonDefaults::ensureForTenant((int) $tenantId);
        }
    }
}
