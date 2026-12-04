<?php

namespace App\Services\MitekNative;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Bảng Mitek dùng chung với micti: `groups`, `group_hotline`.
 * micti đọc thẳng 2 bảng này nên khi cti-backend chạy trên DB riêng, chúng vẫn nằm ở DB cũ
 * (kết nối `database.shared_connection`). Không cấu hình thì dùng kết nối mặc định như trước.
 */
final class SharedTables
{
    public static function connectionName(): ?string
    {
        $name = config('database.shared_connection');

        return is_string($name) && $name !== '' ? $name : null;
    }

    public static function table(string $table): Builder
    {
        return DB::connection(self::connectionName())->table($table);
    }

    /**
     * Transaction bao cả bảng dùng chung lẫn bảng của cti-backend.
     * Khi tách DB: mở transaction ở kết nối dùng chung bên ngoài, kết nối mặc định bên trong;
     * lỗi ở bất kỳ bước nào thì cả hai cùng rollback.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function transaction(callable $callback): mixed
    {
        $shared = self::connectionName();
        if ($shared === null || $shared === DB::getDefaultConnection()) {
            return DB::transaction($callback);
        }

        return DB::connection($shared)->transaction(static fn () => DB::transaction($callback));
    }
}
