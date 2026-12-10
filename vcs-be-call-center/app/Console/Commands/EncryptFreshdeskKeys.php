<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Freshdesk\FreshdeskKey;
use App\Services\MitekNative\SharedTables;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Finding N12 (review DH01 vòng 2): mã hóa / giải mã API key Freshdesk của mọi tenant trong groups.config.
 *
 * - `cti:freshdesk-keys encrypt --apply`: key dạng rõ -> `enc:v1:...` (bằng APP_KEY). Chạy lại an toàn: key đã mã hóa bỏ qua.
 * - `cti:freshdesk-keys decrypt --apply`: ngược lại. PHẢI chạy trước khi quay về bản mã cũ (mã cũ không hiểu `enc:v1:`).
 * Không có --apply thì chỉ in ra việc sẽ làm. Chỉ giá trị api_key bị đổi, cột config vẫn là JSON hợp lệ (micti đọc cột này).
 * SAO LƯU bảng groups và APP_KEY trước khi chạy thật: mất APP_KEY thì không giải mã được key.
 */
final class EncryptFreshdeskKeys extends Command
{
    protected $signature = 'cti:freshdesk-keys
        {action : encrypt = mã hóa key dạng rõ; decrypt = giải mã ngược (trước khi quay về bản mã cũ)}
        {--apply : Thực hiện thay đổi (không có thì chỉ chạy thử)}';

    protected $description = 'Mã hóa / giải mã API key Freshdesk của tenant trong groups.config (finding N12)';

    public function handle(): int
    {
        $action = (string) $this->argument('action');
        if (! in_array($action, ['encrypt', 'decrypt'], true)) {
            $this->error('action phải là encrypt hoặc decrypt.');

            return self::FAILURE;
        }
        if ((string) config('app.key') === '') {
            $this->error('Chưa có APP_KEY: không thể mã hóa hoặc giải mã.');

            return self::FAILURE;
        }
        $encrypt = $action === 'encrypt';
        $apply = (bool) $this->option('apply');
        $this->info($apply ? '== CHẠY THẬT ('.$action.') ==' : '== CHẠY THỬ ('.$action.'; không thay đổi gì, thêm --apply để thực hiện) ==');

        $stats = ['tenants' => 0, 'changed' => 0, 'skipped' => 0, 'invalid' => 0, 'failed' => 0];
        $rows = SharedTables::table('groups')->select('id', 'config')->whereNotNull('config')->where('config', '<>', '')->orderBy('id')->get();
        foreach ($rows as $row) {
            $stats['tenants']++;
            $this->processTenant((int) $row->id, (string) $row->config, $encrypt, $apply, $stats);
        }

        $this->table(['Tenant', 'Đã đổi', 'Không cần đổi', 'config không phải JSON', 'Lỗi'], [[
            $stats['tenants'], $stats['changed'], $stats['skipped'], $stats['invalid'], $stats['failed'],
        ]]);
        if ($apply) {
            Log::info('[FreshdeskKey] Lệnh cti:freshdesk-keys '.$action, $stats);
        }

        return $stats['invalid'] + $stats['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $stats
     */
    private function processTenant(int $tenantId, string $raw, bool $encrypt, bool $apply, array &$stats): void
    {
        $config = json_decode($raw, true);
        if (! is_array($config)) {
            $this->warn("Tenant {$tenantId}: config không phải JSON, bỏ qua");
            $stats['invalid']++;

            return;
        }
        $result = FreshdeskKey::convert($config, $encrypt);
        if ($result['failed'] > 0) {
            $this->error("Tenant {$tenantId}: không giải mã được key (APP_KEY đã đổi?), không thay đổi gì");
            $stats['failed']++;

            return;
        }
        if ($result['changed'] === 0) {
            $this->line("Tenant {$tenantId}: không có key cần ".($encrypt ? 'mã hóa' : 'giải mã'));
            $stats['skipped']++;

            return;
        }
        // Đường vòng: key đọc ra từ bản mới phải đúng bằng key hiện tại, nếu không thì không ghi
        if (FreshdeskKey::fromConfig($result['config']) !== FreshdeskKey::fromConfig($config)) {
            $this->error("Tenant {$tenantId}: kiểm tra đường vòng thất bại, không ghi");
            $stats['failed']++;

            return;
        }
        $this->line("Tenant {$tenantId}: ".($apply ? '' : 'sẽ ').($encrypt ? 'mã hóa' : 'giải mã').' '.$result['changed'].' key');
        if ($apply) {
            SharedTables::table('groups')->where('id', $tenantId)
                ->update(['config' => json_encode($result['config'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
        }
        $stats['changed']++;
    }
}
