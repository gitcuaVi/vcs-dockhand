<?php

namespace App\Models;

/**
 * Bảng `user_cti_logs` của Mitek (log đăng nhập / đăng xuất máy nhánh).
 * Backend này chỉ được INSERT (tài liệu 35 mục 7.3). Khai báo giống model gốc trong mibe.
 */
class UserCtiLog extends BaseModel
{
    protected $table = 'user_cti_logs';

    protected $primaryKey = 'id';

    // created_at tự fill bởi DB (DEFAULT CURRENT_TIMESTAMP), không có updated_at
    public $timestamps = false;

    protected $fillable = [
        'extension',
        'fd_email',
        'type',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime:Y-m-d H:i:s',
        ];
    }
}
