<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chép dữ liệu CTI đang nằm trong bảng Mitek sang bảng riêng (tài liệu 35 mục 7.1):
 *  - freshdesk_config.role_code              -> cti_user_roles
 *  - reason_list + cti_aux_reason_labels      -> cti_aux_reasons
 * Chỉ ĐỌC bảng Mitek, chỉ GHI bảng riêng. Chạy lại nhiều lần không nhân đôi dữ liệu:
 * dòng đã có trong bảng riêng được giữ nguyên (không ghi đè chỉnh sửa làm sau khi chuyển).
 * Việc xóa cột role_code và 6 dòng reason_list làm riêng, sau cùng (tài liệu 35 mục 10 bước 7).
 */
final class MigrateLegacyCtiData extends Command
{
    protected $signature = 'cti:migrate-legacy-data {--dry-run : Chỉ báo cáo, không ghi}';

    protected $description = 'Chép vai trò CTI và danh mục lý do tạm nghỉ từ bảng Mitek sang bảng riêng của backend CTI';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        foreach (['cti_user_roles', 'cti_aux_reasons'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("Chưa có bảng {$table}. Chạy php artisan migrate trước.");

                return self::FAILURE;
            }
        }

        $roles = $this->copyRoles($dryRun);
        $reasons = $this->copyReasons($dryRun);

        $this->table(['Bảng đích', 'Nguồn', 'Thêm mới', 'Đã có (giữ nguyên)'], [
            ['cti_user_roles', 'freshdesk_config.role_code', $roles['inserted'], $roles['kept']],
            ['cti_aux_reasons', 'reason_list + cti_aux_reason_labels', $reasons['inserted'], $reasons['kept']],
        ]);
        $this->info($dryRun ? 'Chạy thử: chưa ghi gì.' : 'Đã chép xong.');

        return self::SUCCESS;
    }

    /**
     * @return array{inserted: int, kept: int}
     */
    private function copyRoles(bool $dryRun): array
    {
        $result = ['inserted' => 0, 'kept' => 0];
        if (! Schema::hasColumn('freshdesk_config', 'role_code')) {
            $this->warn('freshdesk_config không còn cột role_code: bỏ qua vai trò.');

            return $result;
        }

        $rows = DB::table('freshdesk_config')
            ->whereNotNull('role_code')->where('role_code', '<>', '')
            ->get(['groupId', 'fd_userId', 'role_code']);
        $now = now()->format('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $key = ['tenant_id' => (int) $row->groupId, 'fd_user_id' => (string) $row->fd_userId];
            if (DB::table('cti_user_roles')->where($key)->exists()) {
                $result['kept']++;

                continue;
            }
            if (! $dryRun) {
                DB::table('cti_user_roles')->insert([...$key, 'role_code' => (string) $row->role_code, 'created_at' => $now, 'updated_at' => $now]);
            }
            $result['inserted']++;
        }

        return $result;
    }

    /**
     * @return array{inserted: int, kept: int}
     */
    private function copyReasons(bool $dryRun): array
    {
        $result = ['inserted' => 0, 'kept' => 0];
        $tenantIds = DB::table('freshdesk_config')->distinct()->pluck('groupId')->map(fn ($id): int => (int) $id)->all();
        $hasLabels = Schema::hasTable('cti_aux_reason_labels');
        $now = now()->format('Y-m-d H:i:s');

        foreach ($tenantIds as $tenantId) {
            $labels = $hasLabels
                ? DB::table('cti_aux_reason_labels')->where('tenant_id', $tenantId)->pluck('display_name', 'reason_code')->all()
                : [];
            $rows = DB::table('reason_list')->where('groupId', $tenantId)->orderBy('id')->get(['reason_name', 'reason_enabled']);
            $order = 0;
            $seen = [];
            foreach ($rows as $row) {
                // Cùng quy tắc với code cũ: mã = UPPER(reason_name), trùng mã lấy dòng đầu
                $code = strtoupper(trim((string) $row->reason_name));
                if ($code === '' || isset($seen[$code])) {
                    continue;
                }
                $seen[$code] = true;
                $order++;
                $key = ['tenant_id' => $tenantId, 'reason_code' => $code];
                if (DB::table('cti_aux_reasons')->where($key)->exists()) {
                    $result['kept']++;

                    continue;
                }
                if (! $dryRun) {
                    $name = isset($labels[$code]) && trim((string) $labels[$code]) !== '' ? (string) $labels[$code] : null;
                    DB::table('cti_aux_reasons')->insert([
                        ...$key,
                        'display_name' => $name,
                        'enabled' => (int) $row->reason_enabled === 1,
                        'sort_order' => $order,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
                $result['inserted']++;
            }
        }

        return $result;
    }
}
