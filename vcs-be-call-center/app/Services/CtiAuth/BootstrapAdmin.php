<?php

declare(strict_types=1);

namespace App\Services\CtiAuth;

use App\Models\CtiUserRole;
use App\Services\AuxReasonDefaults;
use App\Services\MitekNative\SharedTables;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Admin mặc định theo cấu hình (CTI_BOOTSTRAP_ADMIN_EMAILS).
 * Môi trường mới chưa có ai là Admin (Agent đồng bộ từ Freshdesk mặc định là cti_agent) nên không vào được
 * màn quản trị: email trong danh sách được gán cti_admin khi đăng nhập. Dùng cả khi mất hết Admin.
 * Tự tắt (finding A1/N3): tenant đã có Admin thì không gán lại và không tạo Agent (CTI_BOOTSTRAP_ALWAYS=true để quay về cũ).
 */
final class BootstrapAdmin
{
    private const TENANT_LOCK_SECONDS = 10;

    public static function isBootstrapEmail(?string $email): bool
    {
        $email = mb_strtolower(trim((string) $email));

        return $email !== '' && in_array($email, (array) config('cti_auth.bootstrap_admin_emails', []), true);
    }

    /**
     * Gọi trước khi dựng dữ liệu đăng nhập. Email không nằm trong danh sách thì không làm gì.
     * $tenantId: tenant của app key riêng (finding A1) - chỉ xét tài khoản trong tenant đó; null = key .env.
     */
    public static function ensure(string $email, string $userId, ?int $tenantId = null): void
    {
        if (! self::isBootstrapEmail($email) || $userId === '') {
            return;
        }
        // Finding A1/N3: chỉ dùng cho môi trường chưa có Admin. Tenant đã có Admin thì không gán lại quyền, không tạo Agent
        // theo thông tin client khai (CTI_BOOTSTRAP_ALWAYS=true quay về hành vi cũ).
        if (! config('cti_auth.bootstrap_always') && self::tenantHasAdmin($tenantId ?? TenantAppKeys::tenantOf(TenantAppKeys::ENV_KEY))) {
            return;
        }

        $config = DB::table('freshdesk_config')->where('fd_email', $email)->where('fd_userId', $userId)
            ->when($tenantId !== null, fn ($q) => $q->where('groupId', $tenantId))
            ->first();
        if ($config === null) {
            $config = $tenantId === null ? self::createAgent($email, $userId) : null;
            if ($config === null) {
                return;
            }
        }

        $tenantId = (int) $config->groupId;
        if (CtiUserRole::roleOf($tenantId, $userId) === 'cti_admin') {
            return;
        }
        CtiUserRole::query()->updateOrCreate(['tenant_id' => $tenantId, 'fd_user_id' => $userId], ['role_code' => 'cti_admin']);
        Log::info('[CtiAuth] Gán cti_admin cho Admin mặc định', ['fd_email' => $email, 'tenant_id' => $tenantId]);
    }

    private static function tenantHasAdmin(int $tenantId): bool
    {
        return CtiUserRole::query()->where('tenant_id', $tenantId)->where('role_code', 'cti_admin')->exists();
    }

    /**
     * Môi trường mới chưa đồng bộ Agent: tạo dòng Agent hotdesk WebRTC (chọn máy nhánh khi đăng nhập).
     * Chỉ tạo khi hệ thống có đúng 1 tenant, nhiều tenant thì không đoán. Chưa có tenant thì tạo tenant tối thiểu.
     */
    private static function createAgent(string $email, string $userId): ?object
    {
        $tenantIds = SharedTables::table('groups')->limit(2)->pluck('id');
        if ($tenantIds->isEmpty() && self::createMinimalTenant($email) !== null) {
            $tenantIds = SharedTables::table('groups')->limit(2)->pluck('id');
        }
        if ($tenantIds->count() !== 1) {
            Log::warning('[CtiAuth] Admin mặc định chưa có trong freshdesk_config và không xác định được tenant (cần đúng 1 tenant)', [
                'fd_email' => $email, 'so_tenant' => $tenantIds->count(),
            ]);

            return null;
        }

        $now = now()->format('Y-m-d H:i:s');
        $row = [
            'fd_userId' => $userId,
            'fd_email' => $email,
            'fd_name' => strstr($email, '@', true) ?: $email,
            'groupId' => (int) $tenantIds->first(),
            'status' => 'active',
            'type' => 'hotdesk',
            'device' => 'webrtc',
            'updated_at' => $now,
        ];
        if (Schema::hasColumn('freshdesk_config', 'created_at')) {
            $row['created_at'] = $now;
        }
        DB::table('freshdesk_config')->insert($row);
        Log::info('[CtiAuth] Tạo Agent cho Admin mặc định', ['fd_email' => $email, 'tenant_id' => $row['groupId']]);

        return (object) $row;
    }

    /**
     * Hệ thống chưa có tenant nào: tạo tenant tối thiểu (tên từ CTI_TENANT_NAME, secret ngẫu nhiên) để Admin mặc định
     * vào được app rồi nhập cấu hình còn lại ở tab "Tenant & Kết nối". Khóa để 2 Admin đăng nhập cùng lúc không tạo 2 tenant.
     */
    private static function createMinimalTenant(string $email): ?int
    {
        $name = (string) config('cti_auth.bootstrap_tenant_name', '');
        if ($name === '') {
            Log::warning('[CtiAuth] Chưa có tenant và chưa đặt CTI_TENANT_NAME: không tự tạo tenant', ['fd_email' => $email]);

            return null;
        }

        return Cache::lock('cti:bootstrap-tenant', self::TENANT_LOCK_SECONDS)->block(self::TENANT_LOCK_SECONDS, static function () use ($name, $email): int {
            $existing = SharedTables::table('groups')->value('id');
            if ($existing !== null) {
                return (int) $existing;
            }

            return SharedTables::transaction(static function () use ($name, $email): int {
                $now = now()->format('Y-m-d H:i:s');
                $tenantId = (int) SharedTables::table('groups')->insertGetId([
                    'groupName' => mb_substr($name, 0, 255),
                    'secret' => bin2hex(random_bytes(16)),
                    'status' => 'active',
                    'api_status' => 'enable',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                SharedTables::table('group_hotline')->insert([
                    'groupId' => $tenantId, 'extensions' => '', 'queues' => '', 'status' => 'publish',
                    'fixed_number' => '[]', 'hotline_number' => '[]', 'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('data_history')->insert([
                    'action' => 'insert', 'action_type' => 'group', 'created_by' => 0, 'groupId' => $tenantId,
                    'text' => '<b>'.e($email).'</b> (Admin mặc định) đã khởi tạo nhóm: <b>'.e($name).'</b>',
                ]);
                // db:seed chạy lúc chưa có tenant nên tenant tự tạo chưa có lý do tạm nghỉ
                AuxReasonDefaults::ensureForTenant($tenantId);
                Log::info('[CtiAuth] Tự tạo tenant tối thiểu cho Admin mặc định', ['fd_email' => $email, 'tenant_id' => $tenantId]);

                return $tenantId;
            });
        });
    }
}
