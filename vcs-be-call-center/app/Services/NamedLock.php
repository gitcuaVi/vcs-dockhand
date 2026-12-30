<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Khóa theo tên (GET_LOCK của MariaDB) để các yêu cầu ghi cùng một đối tượng (một Agent, một cuộc gọi) chạy lần lượt.
 *
 * Kết nối của CTI chạy READ COMMITTED nên không còn khóa khoảng trống giữa các đối tượng khác nhau; đổi lại, hai yêu cầu
 * của CÙNG đối tượng có thể cùng không thấy dòng của nhau rồi ghi thành hai dòng. Khóa này chặn trường hợp đó.
 * Bọc bên ngoài DB::transaction: khóa chỉ được nhả sau khi giao dịch đã ghi xong.
 */
final class NamedLock
{
    private const WAIT_SECONDS = 5;

    /** MariaDB giới hạn tên khóa 64 ký tự */
    private const HASH_LENGTH = 40;

    /**
     * Chạy $work khi đang giữ khóa. Chờ quá lâu vẫn chạy (có ghi cảnh báo): mất một lần ghi nặng hơn rủi ro ghi trùng.
     *
     * @template T
     *
     * @param  string  $prefix  Loại đối tượng, tối đa 24 ký tự
     * @param  string  $key  Đối tượng cần khóa, gồm cả mã tenant
     * @param  Closure(): T  $work
     * @return T
     */
    public static function run(string $prefix, string $key, Closure $work): mixed
    {
        $name = $prefix.substr(hash('sha256', $key), 0, self::HASH_LENGTH);
        $isAcquired = self::acquire($name);
        try {
            return $work();
        } finally {
            if ($isAcquired) {
                self::release($name);
            }
        }
    }

    private static function acquire(string $name): bool
    {
        try {
            $row = DB::selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$name, self::WAIT_SECONDS]);
            if ((int) ($row->acquired ?? 0) === 1) {
                return true;
            }
            Log::warning("[NamedLock] Chờ khóa {$name} quá ".self::WAIT_SECONDS.' giây, vẫn ghi tiếp');
        } catch (Throwable $e) {
            Log::warning("[NamedLock] Không lấy được khóa {$name}, vẫn ghi tiếp: ".$e->getMessage());
        }

        return false;
    }

    /** Không ném lỗi: mất kết nối CSDL thì khóa đã tự nhả, không được che kết quả ghi */
    private static function release(string $name): void
    {
        try {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
        } catch (Throwable $e) {
            Log::warning("[NamedLock] Không nhả được khóa {$name}: ".$e->getMessage());
        }
    }
}
