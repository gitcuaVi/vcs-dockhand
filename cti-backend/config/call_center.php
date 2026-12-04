<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Call Center CTI & Flow Management Configuration
    |--------------------------------------------------------------------------
    */

    // Khoảng thời gian (phút) tìm kiếm ngữ cảnh cuộc gọi / chuyển máy gần nhất
    'context_resolve_window_minutes' => (int) env('CALL_CONTEXT_RESOLVE_WINDOW_MINUTES', 30),

    // Khoảng thời gian (phút) phiên chuyển máy đã 'completed' còn được dùng để phân giải ngữ cảnh
    'context_completed_window_minutes' => (int) env('CALL_CONTEXT_COMPLETED_WINDOW_MINUTES', 3),

    // ConfBridge user profile gán cho kênh khách hàng khi vào hội nghị (marked=yes trên PBX):
    // khách rời phòng -> các agent dùng profile end_marked tự rời theo
    'conference_customer_profile' => env('CALL_CONF_CUSTOMER_PROFILE', 'conf_customer_user'),

    // ConfBridge user profile cho Supervisor giám sát Agent đang trong hội nghị (confbridge_custom.conf trên PBX):
    // Nghe ngầm = vào phòng tắt mic; Tham gia = vào phòng bình thường. Cả hai không đóng phòng khi ra vào.
    'supervisor_listen_profile' => env('CALL_CONF_SUPERVISOR_LISTEN_PROFILE', 'conf_supervisor_listen'),
    'supervisor_barge_profile' => env('CALL_CONF_SUPERVISOR_BARGE_PROFILE', 'conf_silent_user'),

    // Số lần thử lại (retry) khi kiểm tra wrapup hoặc khi CDR chưa kịp ghi nhận
    'wrapup_retry_count' => (int) env('CALL_WRAPUP_RETRY_COUNT', 2),

    // Thời gian chờ giữa các lần retry (miligiây)
    'wrapup_retry_delay_ms' => (int) env('CALL_WRAPUP_RETRY_DELAY_MS', 500),

];
