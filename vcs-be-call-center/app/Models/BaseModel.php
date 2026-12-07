<?php

declare(strict_types=1);

namespace App\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Model gốc của backend CTI.
 *
 * Laravel 7+ xuất ngày giờ trong JSON dạng ISO-8601 theo UTC ("2026-10-27T07:52:47.000000Z");
 * mibe (Laravel 5.5) và app Freshdesk dùng dạng "Y-m-d H:i:s" theo giờ ứng dụng.
 * Giữ định dạng cũ để phản hồi API không đổi khi chuyển từ mibe sang.
 */
abstract class BaseModel extends Model
{
    protected function serializeDate(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }
}
