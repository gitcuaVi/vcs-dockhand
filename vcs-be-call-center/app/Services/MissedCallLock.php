<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Khóa xử lý một cuộc nhỡ (finding N5): cùng tenant và cùng mã cuộc gọi thì chỉ một tiến trình được tạo Ticket.
 *
 * Khóa đặt ở MariaDB (GET_LOCK) vì cron (container cti-scheduler) và API (container cti-backend) dùng chung CSDL
 * nhưng mỗi container có cache file riêng, khóa bằng cache không chặn được nhau.
 * Tiến trình chết giữa chừng thì MariaDB tự nhả khóa khi mất kết nối.
 */
final class MissedCallLock
{
    private const PREFIX = 'cti_missed_call_';

    /** MariaDB giới hạn tên khóa 64 ký tự */
    private const HASH_LENGTH = 40;

    /** Lấy khóa, không chờ; false khi tiến trình khác đang xử lý cuộc này */
    public static function acquire(int $tenantId, string $callId): bool
    {
        $row = DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [self::name($tenantId, $callId)]);

        return (int) ($row->acquired ?? 0) === 1;
    }

    /** Nhả khóa. Không ném lỗi: mất kết nối CSDL thì khóa đã tự nhả, không được che kết quả tạo Ticket */
    public static function release(int $tenantId, string $callId): void
    {
        try {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [self::name($tenantId, $callId)]);
        } catch (Throwable $e) {
            Log::warning("[MissedCallLock] Không nhả được khóa của cuộc {$callId}: ".$e->getMessage());
        }
    }

    private static function name(int $tenantId, string $callId): string
    {
        return self::PREFIX.substr(hash('sha256', $tenantId.':'.trim($callId)), 0, self::HASH_LENGTH);
    }
}
