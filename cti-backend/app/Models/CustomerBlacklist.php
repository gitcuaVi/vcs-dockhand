<?php

namespace App\Models;

/**
 * Bảng `customer_blacklist` của Mitek. Backend này chỉ đọc.
 * Khai báo giống model gốc trong mibe.
 */
class CustomerBlacklist extends BaseModel
{
    protected $primaryKey = 'id';

    protected $table = 'customer_blacklist';

    public $timestamps = true;
}
