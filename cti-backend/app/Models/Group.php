<?php

namespace App\Models;

use App\Services\MitekNative\SharedTables;

/**
 * Bảng `groups` của Mitek (tenant). Backend này chỉ đọc.
 * Khai báo giống model gốc trong mibe. Dùng chung với micti nên đi qua kết nối SharedTables.
 */
class Group extends BaseModel
{
    protected $primaryKey = 'id';

    protected $table = 'groups';

    public function getConnectionName()
    {
        return SharedTables::connectionName() ?? parent::getConnectionName();
    }
}
