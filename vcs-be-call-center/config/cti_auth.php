<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Xác thực API CTI (login qua Freshdesk invokeTemplate + JWT riêng)
    |--------------------------------------------------------------------------
    | Bắt buộc đặt trong .env (không có giá trị mặc định):
    |   CTI_APP_KEY     - khoá route login, cùng giá trị với iparam `cti_app_key` trên Freshdesk
    |   CTI_JWT_SECRET  - ký token CTI, phải khác CTI_APP_KEY
    | Sinh giá trị: openssl rand -hex 32
    */

    // false = rollback khẩn: không chặn, chỉ ghi log
    'enforce' => filter_var(env('CTI_AUTH_ENFORCE', true), FILTER_VALIDATE_BOOLEAN),

    'app_key' => env('CTI_APP_KEY'),
    // Tenant của CTI_APP_KEY (finding A1): để trống = tenant đầu tiên. Tenant khác dùng key riêng (lệnh cti:tenant-app-key)
    'app_key_tenant' => (int) env('CTI_APP_KEY_TENANT', 0),
    'jwt_secret' => env('CTI_JWT_SECRET'),

    // Giây. Access token ngắn hạn; refresh token có hạn tuyệt đối theo phiên làm việc
    'access_ttl' => (int) env('CTI_ACCESS_TTL', 1800),
    'refresh_ttl' => (int) env('CTI_REFRESH_TTL', 43200),

    // Số lần login tối đa / phút / tài khoản (không theo IP vì mọi request đi qua cùng một proxy)
    'login_max_attempts' => (int) env('CTI_LOGIN_MAX_ATTEMPTS', 10),

    // Phút cache secret tenant và ma trận quyền (tránh truy vấn DB ở mỗi request)
    'cache_minutes' => (int) env('CTI_AUTH_CACHE_MINUTES', 5),

    // Tên miền riêng (CNAME) của Freshdesk nếu không dùng *.freshdesk.com, phân tách bằng dấu phẩy
    'allowed_custom_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env('CTI_FRESHDESK_CUSTOM_DOMAINS', ''))))),

    // Host máy chủ ghi âm được phép tải qua /calls/download-recording (ngoài APP_URL và RECORDING_URL)
    'recording_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('CTI_RECORDING_HOSTS', ''))))),

    // Finding N1: host được phép tải ghi âm chỉ do người vận hành đặt (APP_URL, RECORDING_URL, CTI_RECORDING_HOSTS); ô "Máy chủ ghi âm"
    // trên màn Tenant chỉ hiển thị RECORDING_URL, không mở thêm host. true (rào chặn khẩn) = quay về hành vi cũ: host của
    // recording_url do Admin tenant nhập cũng được phép tải.
    'recording_tenant_host' => filter_var(env('CTI_RECORDING_TENANT_HOST', false), FILTER_VALIDATE_BOOLEAN),

    // Email Freshdesk luôn là Admin CTI (khởi tạo môi trường mới, cứu khi mất hết Admin), phân tách bằng dấu phẩy
    'bootstrap_admin_emails' => array_values(array_filter(array_map(
        static fn (string $email): string => mb_strtolower(trim($email)),
        explode(',', (string) env('CTI_BOOTSTRAP_ADMIN_EMAILS', ''))
    ))),

    // Tên tenant tự tạo khi Admin mặc định đăng nhập lần đầu mà hệ thống chưa có tenant (tài liệu 39 mục 3.2).
    // Để trống thì không tự tạo tenant
    'bootstrap_tenant_name' => trim((string) env('CTI_TENANT_NAME', '')),
];
