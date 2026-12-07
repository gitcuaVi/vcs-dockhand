<?php

namespace App\Models;

/**
 * Bảng `server_configs` của Mitek (máy chủ tổng đài theo connector_server). Backend này chỉ đọc.
 * Khai báo giống model gốc trong mibe.
 */
class ServerConfig extends BaseModel
{
    protected $primaryKey = 'id';

    protected $table = 'server_configs';

    public $timestamps = false;
}
