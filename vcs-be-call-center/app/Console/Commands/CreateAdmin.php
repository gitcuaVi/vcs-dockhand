<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CtiUserRole;
use App\Models\FreshdeskConfig;
use App\Services\CtiAuth\AdminProvisioner;
use App\Services\CtiAuth\CtiPermissions;
use App\Services\MitekNative\SharedTables;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tạo Admin CTI đầu tiên, hoặc cấp lại Admin khi mất hết (finding N3 review DH01). Mặc định chỉ chạy thử.
 *
 * Hệ thống chưa có tenant: tạo luôn tenant tối thiểu tên CTI_TENANT_NAME. Có từ 2 tenant: phải chỉ định --tenant.
 *   php artisan cti:create-admin admin@example.vn 73012345678 --apply
 */
final class CreateAdmin extends Command
{
    protected $signature = 'cti:create-admin
        {email : Email Agent trên Freshdesk}
        {fd_userId : Mã Agent trên Freshdesk (dãy số)}
        {--tenant= : groups.id của tenant (bắt buộc khi có từ 2 tenant)}
        {--replace-id : Email đã có trong tenant với mã khác: đổi sang mã vừa nhập}
        {--apply : Thực hiện (không có thì chỉ chạy thử)}';

    protected $description = 'Tạo Admin CTI đầu tiên hoặc cấp lại quyền Admin cho một Agent Freshdesk';

    public function handle(): int
    {
        $email = trim((string) $this->argument('email'));
        $userId = trim((string) $this->argument('fd_userId'));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->reject('Email không hợp lệ.');
        }
        if (preg_match('/^[1-9]\d{0,19}$/', $userId) !== 1) {
            return $this->reject('fd_userId phải là dãy số (mã Agent trên Freshdesk).');
        }

        $tenantIds = SharedTables::table('groups')->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $tenantName = (string) config('cti_auth.bootstrap_tenant_name', '');
        $problem = $this->tenantProblem($tenantIds, $tenantName);
        if ($problem !== null) {
            return $this->reject($problem);
        }
        $tenantId = $tenantIds === [] ? null : (int) ($this->option('tenant') ?: $tenantIds[0]);

        $agent = $tenantId === null ? null : $this->findAgent($tenantId, $email, $userId);
        $problem = $agent === null ? null : $this->agentProblem($agent, $email, $userId);
        if ($problem !== null) {
            return $this->reject($problem);
        }

        return $this->provision($email, $userId, $tenantId, $tenantName, $agent);
    }

    private function provision(string $email, string $userId, ?int $tenantId, string $tenantName, ?object $agent): int
    {
        $sameId = $agent !== null && (string) $agent->fd_userId === $userId;
        if ($sameId && CtiUserRole::roleOf((int) $tenantId, $userId) === CtiPermissions::ROLE_ADMIN) {
            $this->info("{$email} đã là Admin của tenant {$tenantId}, không đổi gì.");

            return self::SUCCESS;
        }

        $this->line($tenantId === null ? "Tenant: tạo mới \"{$tenantName}\"" : "Tenant: {$tenantId}");
        $this->line('Agent: '.match (true) {
            $agent === null => "tạo mới {$email} (mã {$userId})",
            $sameId => "đã có {$email} (mã {$userId})",
            default => "{$email} đổi mã {$agent->fd_userId} -> {$userId}",
        });
        $this->line('Vai trò: Admin');
        if (! $this->option('apply')) {
            $this->warn('Chạy thử, chưa ghi. Kiểm tra lại email và mã Agent rồi thêm --apply để thực hiện.');

            return self::SUCCESS;
        }

        $tenantId = AdminProvisioner::provision($email, $userId, $tenantId, $tenantName, $agent === null ? null : (int) $agent->id);
        $this->info("Đã tạo Admin {$email} ở tenant {$tenantId}. Mở app Freshdesk bằng tài khoản này để đăng nhập (đang mở thì đăng nhập lại).");

        return self::SUCCESS;
    }

    /** @param  array<int, int>  $tenantIds */
    private function tenantProblem(array $tenantIds, string $tenantName): ?string
    {
        $requested = trim((string) $this->option('tenant'));
        if ($requested !== '') {
            return in_array((int) $requested, $tenantIds, true) ? null : "Không có tenant {$requested}.";
        }
        if ($tenantIds === []) {
            return $tenantName === '' ? 'Hệ thống chưa có tenant: đặt CTI_TENANT_NAME rồi chạy lại.' : null;
        }

        return count($tenantIds) > 1 ? 'Có nhiều tenant ('.implode(', ', $tenantIds).'): thêm --tenant=<mã tenant>.' : null;
    }

    /** Ưu tiên dòng trùng mã, sau đó mới tới dòng trùng email */
    private function findAgent(int $tenantId, string $email, string $userId): ?object
    {
        $inTenant = static fn () => DB::table('freshdesk_config')->where('groupId', $tenantId);

        return $inTenant()->where('fd_userId', $userId)->first()
            ?? $inTenant()->whereRaw('LOWER(fd_email) = ?', [mb_strtolower($email)])->first();
    }

    private function agentProblem(object $agent, string $email, string $userId): ?string
    {
        if (mb_strtolower((string) $agent->fd_email) !== mb_strtolower($email)) {
            return "Mã {$userId} đang thuộc Agent khác ({$agent->fd_email}).";
        }
        if ($agent->status === FreshdeskConfig::STATUS_DISABLED) {
            return 'Agent này đang bị khoá, mở khoá trước khi cấp Admin.';
        }
        if ((string) $agent->fd_userId !== $userId && ! $this->option('replace-id')) {
            return "Email này đã có với mã {$agent->fd_userId}. Nếu mã đó sai, chạy lại kèm --replace-id để đổi sang {$userId}.";
        }

        return null;
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
