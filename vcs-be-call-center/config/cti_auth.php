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

    // false = rollback khẩn (ngoài production): không chặn khi thiếu quyền / sai định dạng tham số, chỉ ghi log. API vẫn cần token mới biết tenant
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

    // Phút cache "tenant còn tồn tại" và ma trận quyền (tránh truy vấn DB ở mỗi request)
    'cache_minutes' => (int) env('CTI_AUTH_CACHE_MINUTES', 5),

    // Tên miền riêng (CNAME) của Freshdesk nếu không dùng *.freshdesk.com, phân tách bằng dấu phẩy
    'allowed_custom_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env('CTI_FRESHDESK_CUSTOM_DOMAINS', ''))))),

    // Host máy chủ ghi âm được phép tải qua /calls/download-recording (ngoài APP_URL và RECORDING_URL)
    'recording_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('CTI_RECORDING_HOSTS', ''))))),

    // Finding N1: host được phép tải ghi âm chỉ do người vận hành đặt (APP_URL, RECORDING_URL, CTI_RECORDING_HOSTS); ô "Máy chủ ghi âm"
    // trên màn Tenant chỉ hiển thị RECORDING_URL, không mở thêm host. true (rào chặn khẩn) = quay về hành vi cũ: host của
    // recording_url do Admin tenant nhập cũng được phép tải.
    'recording_tenant_host' => filter_var(env('CTI_RECORDING_TENANT_HOST', false), FILTER_VALIDATE_BOOLEAN),

    // Finding N2: connector server (tổng đài) mỗi tenant được chọn, dạng "<mã tenant>=<connector>[|<connector>...],<mã tenant>=..."
    // Tenant chưa khai báo chỉ có connector đang dùng. true ở CTI_CONNECTOR_TENANT_EDIT (rào chặn khẩn) = quay về danh sách đầy đủ.
    'tenant_connectors' => (string) env('CTI_TENANT_CONNECTORS', ''),
    'connector_tenant_edit' => filter_var(env('CTI_CONNECTOR_TENANT_EDIT', false), FILTER_VALIDATE_BOOLEAN),

    // Finding N2: URL webhook micti Admin tenant nhập phải là https và không trỏ vào địa chỉ nội bộ. CTI_WEBHOOK_HOSTS (phân tách bằng dấu phẩy)
    // là host người vận hành tin cậy, được miễn kiểm tra (ví dụ webhook cố ý trỏ vào máy nội bộ). CTI_WEBHOOK_STRICT=false = rào chặn khẩn,
    // chỉ kiểm http / https như trước.
    'webhook_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('CTI_WEBHOOK_HOSTS', ''))))),
    'webhook_strict' => filter_var(env('CTI_WEBHOOK_STRICT', true), FILTER_VALIDATE_BOOLEAN),

    // Finding N6: màn Tenant chỉ trả số gọi vào / ra của tenant và số chưa thuộc tenant nào, không trả số của tenant khác.
    // true (rào chặn khẩn) = trả toàn bộ danh mục tổng đài như trước.
    'pbx_catalog_all' => filter_var(env('CTI_PBX_CATALOG_ALL', false), FILTER_VALIDATE_BOOLEAN),

    // Finding A1/N3 (review DH01): bootstrap_always = false (mặc định) -> Admin mặc định chỉ được gán khi tenant CHƯA có Admin nào
    // (tự tắt khi đã có); true (rào chặn khẩn, CTI_BOOTSTRAP_ALWAYS) = gán lại mỗi lần đăng nhập. Cả hai đều không tạo Agent.
    'bootstrap_always' => filter_var(env('CTI_BOOTSTRAP_ALWAYS', false), FILTER_VALIDATE_BOOLEAN),

    // Email Freshdesk được gán Admin CTI khi đăng nhập nếu đã có trong danh sách Agent của tenant, phân tách bằng dấu phẩy.
    // Môi trường trống: dùng lệnh cti:create-admin. Xoá giá trị này sau khi đã có Admin
    'bootstrap_admin_emails' => array_values(array_filter(array_map(
        static fn (string $email): string => mb_strtolower(trim($email)),
        explode(',', (string) env('CTI_BOOTSTRAP_ADMIN_EMAILS', ''))
    ))),

    // Tên tenant lệnh cti:create-admin tạo khi hệ thống chưa có tenant (tài liệu 39 mục 3.2)
    'bootstrap_tenant_name' => trim((string) env('CTI_TENANT_NAME', '')),
];
