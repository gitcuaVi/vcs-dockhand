<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Pdo\Sqlite;

/**
 * GET_LOCK / RELEASE_LOCK của MariaDB cho test chạy bằng SQLite (SQLite không có hai hàm này).
 * Mỗi lượt lấy khóa được coi là của một phiên khác nhau: khóa đang giữ thì lượt sau không lấy được,
 * đúng như hai tiến trình (cron và API) cùng xử lý một cuộc gọi.
 */
trait FakesDatabaseLocks
{
    /** @var array<string, true> tên các khóa đang giữ */
    protected array $heldDatabaseLocks = [];

    /** true: mọi khóa đang bị một tiến trình khác giữ */
    protected bool $databaseLocksBusy = false;

    protected function registerDatabaseLocks(): void
    {
        $acquire = function (string $name): int {
            if ($this->databaseLocksBusy || isset($this->heldDatabaseLocks[$name])) {
                return 0;
            }
            $this->heldDatabaseLocks[$name] = true;

            return 1;
        };
        $release = function (string $name): int {
            unset($this->heldDatabaseLocks[$name]);

            return 1;
        };

        $pdo = DB::connection()->getPdo();
        $register = $pdo instanceof Sqlite ? $pdo->createFunction(...) : $pdo->sqliteCreateFunction(...);
        $register('GET_LOCK', $acquire, 2);
        $register('RELEASE_LOCK', $release, 1);
    }
}
