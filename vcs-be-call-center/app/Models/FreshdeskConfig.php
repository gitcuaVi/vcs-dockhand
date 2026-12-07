<?php

namespace App\Models;

/**
 * Bảng `freshdesk_config` của Mitek: ánh xạ Agent Freshdesk với máy nhánh.
 * Backend này chỉ được ghi các cột extension, device, status, type, updated_at (tài liệu 35 mục 7.3).
 * Khai báo giống model gốc trong mibe.
 */
class FreshdeskConfig extends BaseModel
{
    public const STATUS_DISABLED = 'disabled';

    protected $primaryKey = 'id';

    protected $table = 'freshdesk_config';
}
