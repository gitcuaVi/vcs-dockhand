<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Asterisk AMI mặc định (dùng khi bảng server_configs không có cấu hình theo connector_server)
    |--------------------------------------------------------------------------
    | Cùng tên biến môi trường với mibe.
    */
    'host' => env('AMI_HOST'),
    'port' => (int) env('AMI_PORT', 5038),
    'username' => env('AMI_USER'),
    'secret' => env('AMI_PASS'),
];
