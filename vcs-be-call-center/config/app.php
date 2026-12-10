<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    // Giống mibe: dữ liệu ngày giờ trong DB chung và CDR tổng đài lưu theo giờ Việt Nam
    'timezone' => env('APP_TIMEZONE', 'Asia/Ho_Chi_Minh'),

    // Máy chủ file ghi âm (giống RECORDING_URL của mibe)
    'recording_url' => env('RECORDING_URL'),

    // Khoá tạo mã kiểm tra trong tên file ghi âm OGG (link công khai không đoán được, finding A2).
    // Bắt buộc đặt riêng (tối thiểu 16 ký tự), không dùng chung APP_KEY. Đổi khoá: đặt khoá cũ vào RECORDING_LINK_SECRET_PREVIOUS
    // (không đặt thì khoá cũ là APP_KEY) rồi chạy `php artisan cti:recordings-secure-links --apply` để đổi tên file và sửa link.
    'recording_link_secret' => env('RECORDING_LINK_SECRET'),
    'recording_link_previous_secret' => env('RECORDING_LINK_SECRET_PREVIOUS'),
    // Rào chặn khẩn: false = thiếu RECORDING_LINK_SECRET thì quay về APP_KEY như trước (chỉ ghi cảnh báo)
    'recording_link_secret_required' => filter_var(env('RECORDING_LINK_SECRET_REQUIRED', true), FILTER_VALIDATE_BOOLEAN),

    // Cron cuộc nhỡ khi có từ 2 tenant dùng hàng đợi (finding N4): true = xác định tenant theo hàng đợi / hotline và tạo Ticket
    // đúng tenant; false (rào chặn khẩn) = không tự tạo Ticket khi có từ 2 tenant, chỉ cảnh báo. Có đúng 1 tenant thì không ảnh hưởng.
    'missed_call_multi_tenant' => filter_var(env('CTI_MISSED_CALL_MULTI_TENANT', true), FILTER_VALIDATE_BOOLEAN),

    // Cuộc nhỡ (finding N5): true = mỗi cuộc chỉ một tiến trình xử lý cùng lúc (khóa theo call_uniqueid) và khi thử lại
    // tìm Ticket đã tạo ở lần trước trước khi tạo mới; false = quay về cách chạy cũ (không khóa, không tìm lại).
    'missed_call_guard' => filter_var(env('CTI_MISSED_CALL_GUARD', true), FILTER_VALIDATE_BOOLEAN),

    // API key Freshdesk của tenant (groups.config) lưu mã hóa bằng APP_KEY (finding N12): true (mặc định) = lần lưu mới ghi dạng mã hóa
    // `enc:v1:...`; false = ghi dạng rõ như trước. Đọc luôn hiểu cả hai dạng. QUAY LUI về mã cũ: chạy `php artisan cti:freshdesk-keys decrypt --apply`
    // TRƯỚC, nếu không mã cũ đọc chuỗi mã hóa như một API key và Freshdesk trả 401.
    'encrypt_freshdesk_key' => filter_var(env('CTI_ENCRYPT_FRESHDESK_KEY', true), FILTER_VALIDATE_BOOLEAN),

    // Log che số điện thoại khách, chỉ giữ 3 số cuối (finding N11); false = quay về ghi nguyên số như trước.
    'log_mask_phone' => filter_var(env('CTI_LOG_MASK_PHONE', true), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache", "array"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
