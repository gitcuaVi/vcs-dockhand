<?php

declare(strict_types=1);

namespace App\Services\CtiAuth;

use App\Models\CtiRole;
use App\Models\FreshdeskConfig;

/**
 * Phạm vi "chỉ cuộc gọi của mình" của tab Lịch sử (quyền history.view_own, finding T11).
 *
 * Tài khoản có quyền xem đầy đủ (history.view_all, tab.history đã gồm quyền này; hoặc reports.view với báo cáo) thấy mọi cuộc gọi
 * của tenant.
 * Tài khoản chỉ có history.view_own bị ép về máy nhánh đang gán cho chính họ: máy nhánh lấy từ token (sub, gid),
 * không lấy từ tham số client gửi. Không có token (xác thực tắt, rollback) thì không giới hạn như trước.
 */
final class OwnCallScope
{
    /** Xem Lịch sử cuộc gọi của chính mình (không gồm cuộc của Agent khác, không chặn số) */
    public const PERM_VIEW_OWN = 'history.view_own';

    /** Chặn / gỡ chặn số điện thoại (finding T2); vai trò có tab.history vẫn làm được như trước */
    public const PERM_BLACKLIST = 'blacklist.manage';

    /** Yêu cầu quyền cho các route Lịch sử: người xem đầy đủ hoặc người chỉ xem cuộc của mình */
    public const HISTORY_ROUTE_SPEC = CtiPermissions::HISTORY_VIEW_ALL.'|'.self::PERM_VIEW_OWN;

    /** Quyền xem đầy đủ cuộc gọi và ghi âm của tenant */
    public const FULL_RECORDING_SPEC = CtiPermissions::HISTORY_VIEW_ALL.'|reports.view';

    /**
     * @param  array<string, mixed>  $claims
     * @return array<int, string>
     */
    public static function granted(array $claims): array
    {
        $role = (string) ($claims['role'] ?? '');
        $stored = CtiRole::findForTenant((int) ($claims['gid'] ?? 0), $role)?->permissions;

        return CtiPermissions::resolve($role, $stored);
    }

    /**
     * Tài khoản này chỉ được xem cuộc gọi của mình: có token nhưng không có quyền xem đầy đủ trong $fullAccessSpec.
     *
     * @param  array<string, mixed>  $claims
     */
    public static function isOwnOnly(array $claims, string $fullAccessSpec = CtiPermissions::HISTORY_VIEW_ALL): bool
    {
        if (! isset($claims['sub'])) {
            return false;
        }

        return ! CtiPermissions::allows(self::granted($claims), $fullAccessSpec);
    }

    /**
     * Máy nhánh đang gán cho tài khoản trong token (rỗng nếu chưa gán).
     *
     * @param  array<string, mixed>  $claims
     */
    public static function ownExtension(array $claims): string
    {
        return self::identity($claims)['extension'];
    }

    /**
     * Agent của token: fd_user_id (khoá nhận diện theo phiên Hotdesk) và máy nhánh đang gán. Cả hai rỗng nếu không tra được.
     * Cuộc gọi của Agent tính theo Agent chứ không theo máy nhánh: một Agent có thể dùng nhiều máy nhánh (Hotdesk) và một máy
     * nhánh có thể do nhiều Agent dùng ở các thời điểm khác nhau.
     *
     * @param  array<string, mixed>  $claims
     * @return array{fd_user_id: string, extension: string}
     */
    public static function identity(array $claims): array
    {
        $none = ['fd_user_id' => '', 'extension' => ''];
        if (! isset($claims['sub'])) {
            return $none;
        }
        $config = FreshdeskConfig::where('id', (int) $claims['sub'])->where('groupId', (int) ($claims['gid'] ?? 0))->first(['fd_userId', 'extension']);
        if ($config === null) {
            return $none;
        }

        return ['fd_user_id' => trim((string) $config->fd_userId), 'extension' => trim((string) $config->extension)];
    }
}
