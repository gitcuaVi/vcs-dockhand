<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Kết nối nội bộ tới micti và tổng đài (thay cho phần mibe từng làm)
    |--------------------------------------------------------------------------
    | Gọi qua mạng Docker nội bộ, không qua domain công khai. cti-backend không còn gọi mibe.
    */

    // micti: nạp lại cấu hình sau khi đổi máy nhánh (giống CTI_IMAGE / SOCKET_FRESHDESK_PORT của mibe)
    'micti_host' => env('MICTI_HOST', 'micti'),
    'micti_port' => (int) env('MICTI_PORT', 3001),
    'micti_scheme' => env('MICTI_SCHEME', 'http'),

    // micti: webhook blacklist (giống SOCKET_CTI_PORT của mibe)
    'micti_cti_port' => (int) env('MICTI_CTI_PORT', 3002),

    // micti: mã nội bộ gửi kèm mọi request, giống API_KEY_INTERNAL của micti
    'micti_internal_key' => env('MICTI_API_KEY_INTERNAL', ''),

    // Kết nối DB tổng đài chứa bảng `sip` (mật khẩu máy nhánh WebRTC), giống PBX_ALIAS của mibe
    'pbx_connection' => env('PBX_ALIAS', 'pbx01'),

    // Cấu hình SIP WebRTC trả cho Softphone khi đăng nhập (bản gốc mibe ghi cứng trong code).
    // Softphone giải mã bằng cùng khóa nên giá trị phải giống hệt mibe.
    'sip_turn_url' => env('MITEK_TURN_URL', ''),
    'sip_turn_username' => env('MITEK_TURN_USERNAME', ''),
    'sip_turn_password' => env('MITEK_TURN_PASSWORD', ''),
    'sip_config_key' => env('MITEK_SIP_CONFIG_KEY', ''),
];
