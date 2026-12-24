<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        // Kho file ghi âm OGG (App\Services\RecordingStorage).
        // local (mặc định): thư mục storage/app/private/recordings (volume recordings), nằm ngoài public/ (finding A2 vòng 3).
        // s3: AWS S3 / Viettel Cloud / MinIO... chỉ cần điền các biến RECORDING_S3_*, không sửa code.
        'recordings' => [
            'driver' => env('RECORDING_DISK_DRIVER', 'local'),
            'root' => env('RECORDING_DISK_DRIVER', 'local') === 'local'
                ? storage_path('app/private/recordings')
                : env('RECORDING_S3_PREFIX', 'recordings'),
            // Nơi sox chuyển đổi và nơi giữ file khi kho S3 chưa nhận được
            'work_dir' => storage_path('app/private/recordings'),
            'key' => env('RECORDING_S3_KEY'),
            'secret' => env('RECORDING_S3_SECRET'),
            'region' => env('RECORDING_S3_REGION', 'us-east-1'),
            'bucket' => env('RECORDING_S3_BUCKET'),
            'endpoint' => env('RECORDING_S3_ENDPOINT'),
            'use_path_style_endpoint' => filter_var(env('RECORDING_S3_PATH_STYLE', false), FILTER_VALIDATE_BOOLEAN),
            // Giây. Không đặt thì kho không trả lời sẽ treo nhiều phút, kéo theo cả lịch chạy nền
            'http' => ['connect_timeout' => 5, 'timeout' => 60],
            // true: lưu link thẳng của kho vào DB / Private Note (bucket phải cho đọc công khai từng file)
            'public_link' => filter_var(env('RECORDING_S3_PUBLIC_LINK', false), FILTER_VALIDATE_BOOLEAN),
            // Dùng s3: số ngày giữ bản OGG trên máy chủ app sau khi kho đã có file; 0 = xóa ngay khi dùng xong
            'local_keep_days' => (int) env('RECORDING_LOCAL_KEEP_DAYS', 0),
            // Dùng s3: thời hạn lưu ghi âm (ngày), đặt bằng RUSTFS_RETENTION_DAYS. Quá hạn thì không tạo lại OGG từ WAV; 0 = không giới hạn
            'retention_days' => (int) env('RECORDING_RETENTION_DAYS', 0),
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
