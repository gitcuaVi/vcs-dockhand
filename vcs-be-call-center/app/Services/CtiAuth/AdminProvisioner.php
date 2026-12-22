<?php

declare(strict_types=1);

namespace App\Services\CtiAuth;

use App\Models\CtiUserRole;
use App\Services\AuxReasonDefaults;
use App\Services\MitekNative\SharedTables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Tạo Admin CTI từ máy chủ (lệnh cti:create-admin, finding N3): tenant tối thiểu khi hệ thống trống, Agent hotdesk WebRTC
 * (chọn máy nhánh khi đăng nhập) và vai trò cti_admin. Không gọi từ API: thông tin do người vận hành nhập, không phải client khai.
 */
final class AdminProvisioner
{
    /**
     * @param  int|null  $tenantId  null = hệ thống chưa có tenant, tạo tenant tên $tenantName
     * @param  int|null  $agentRowId  freshdesk_config.id đã có; null = tạo Agent mới
     * @return int tenant của Admin
     */
    public static function provision(string $email, string $userId, ?int $tenantId, string $tenantName, ?int $agentRowId): int
    {
        $tenantId = SharedTables::transaction(static function () use ($email, $userId, $tenantId, $tenantName, $agentRowId): int {
            $tenantId ??= self::createMinimalTenant($tenantName, $email);
            if ($agentRowId === null) {
                self::createAgent($tenantId, $email, $userId);
            } else {
                self::alignAgentId($tenantId, $agentRowId, $userId);
            }
            CtiUserRole::query()->updateOrCreate(['tenant_id' => $tenantId, 'fd_user_id' => $userId], ['role_code' => CtiPermissions::ROLE_ADMIN]);

            return $tenantId;
        });
        Log::info('[CtiAuth] Tạo Admin bằng lệnh cti:create-admin', ['fd_email' => $email, 'fd_userId' => $userId, 'tenant_id' => $tenantId]);

        return $tenantId;
    }

    private static function createAgent(int $tenantId, string $email, string $userId): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $row = [
            'fd_userId' => $userId,
            'fd_email' => $email,
            'fd_name' => strstr($email, '@', true) ?: $email,
            'groupId' => $tenantId,
            'status' => 'active',
            'type' => 'hotdesk',
            'device' => 'webrtc',
            'updated_at' => $now,
        ];
        if (Schema::hasColumn('freshdesk_config', 'created_at')) {
            $row['created_at'] = $now;
        }
        DB::table('freshdesk_config')->insert($row);
    }

    /** Agent đã có nhưng mã Freshdesk nhập sai lần trước: đổi sang mã đúng và bỏ vai trò của mã sai */
    private static function alignAgentId(int $tenantId, int $agentRowId, string $userId): void
    {
        $currentId = (string) DB::table('freshdesk_config')->where('id', $agentRowId)->value('fd_userId');
        if ($currentId === $userId) {
            return;
        }
        DB::table('freshdesk_config')->where('id', $agentRowId)->update(['fd_userId' => $userId, 'updated_at' => now()->format('Y-m-d H:i:s')]);
        CtiUserRole::query()->where('tenant_id', $tenantId)->where('fd_user_id', $currentId)->delete();
    }

    /** Tenant tối thiểu (secret ngẫu nhiên): Admin vào app rồi nhập cấu hình còn lại ở tab "Tenant & Kết nối" */
    private static function createMinimalTenant(string $name, string $email): int
    {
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

        return $tenantId;
    }
}
