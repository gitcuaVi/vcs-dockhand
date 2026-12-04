<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cấu trúc gốc 8 bảng dữ liệu CTI của T-Plus (trước đây tạo bằng docs_vi_tran/patch_call_center_standalone.sql).
 * Lấy nguyên từ SHOW CREATE TABLE trên server ngày 01/12/2026, bỏ AUTO_INCREMENT=n.
 * CREATE TABLE IF NOT EXISTS: DB đã có bảng thì không đổi gì.
 * Chỉ chạy trên MariaDB/MySQL; test SQLite tự dựng bảng cần dùng.
 */
return new class extends Migration
{
    private const TABLES = [
        'cti_roles' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `cti_roles` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `role_code` varchar(50) NOT NULL,
              `role_name` varchar(100) NOT NULL,
              `description` varchar(255) DEFAULT NULL,
              `permissions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`permissions`)),
              `created_at` timestamp NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`id`),
              UNIQUE KEY `role_code` (`role_code`),
              KEY `idx_role_code` (`role_code`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'freshdesk_groups' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `freshdesk_groups` (
              `group_id` bigint(20) NOT NULL,
              `group_name` varchar(150) NOT NULL,
              `agent_ids` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`agent_ids`)),
              `status` enum('active','inactive') NOT NULL DEFAULT 'active',
              `created_at` timestamp NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`group_id`),
              KEY `idx_group_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'call_ticket_associations' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `call_ticket_associations` (
              `id` bigint(20) NOT NULL AUTO_INCREMENT,
              `call_uniqueid` varchar(64) NOT NULL COMMENT 'Asterisk Unique ID',
              `ticket_id` varchar(64) DEFAULT NULL COMMENT 'Mã Ticket Freshdesk',
              `previous_ticket_id` varchar(64) DEFAULT NULL,
              `ticket_subject` varchar(255) DEFAULT NULL,
              `contact_id` varchar(64) DEFAULT NULL,
              `contact_name` varchar(128) DEFAULT NULL,
              `customer_phone` varchar(32) NOT NULL,
              `direction` enum('inbound','outbound') DEFAULT 'inbound',
              `agent_extension` varchar(32) DEFAULT NULL,
              `agent_name` varchar(128) DEFAULT NULL,
              `duration_seconds` int(11) DEFAULT 0,
              `recording_url` text DEFAULT NULL,
              `is_missed_call` tinyint(1) DEFAULT 0,
              `missed_reason` varchar(64) DEFAULT NULL,
              `status` enum('unassigned','assigned','reassigned','unlinked') DEFAULT 'unassigned',
              `reassign_reason` varchar(255) DEFAULT NULL,
              `reassigned_by` varchar(128) DEFAULT NULL,
              `freshdesk_note_id` varchar(64) DEFAULT NULL COMMENT 'ID Private Note Freshdesk chống trùng',
              `created_at` timestamp NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_call` (`call_uniqueid`),
              KEY `idx_ticket` (`ticket_id`),
              KEY `idx_prev_ticket` (`previous_ticket_id`),
              KEY `idx_phone` (`customer_phone`),
              KEY `idx_contact` (`contact_id`),
              KEY `idx_agent` (`agent_extension`),
              KEY `idx_missed` (`is_missed_call`),
              KEY `idx_status` (`status`),
              KEY `idx_created` (`created_at`),
              KEY `idx_freshdesk_note` (`freshdesk_note_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'call_flow_sessions' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `call_flow_sessions` (
              `id` bigint(20) NOT NULL AUTO_INCREMENT,
              `tenant_id` bigint(20) NOT NULL DEFAULT 1 COMMENT 'Mã định danh tenant / doanh nghiệp (multi-tenant)',
              `root_call_id` varchar(64) NOT NULL COMMENT 'Mã định danh duy nhất xuyên suốt toàn bộ hành trình cuộc gọi của khách hàng (Asterisk LinkedID/UniqueID)',
              `canonical_call_uniqueid` varchar(64) DEFAULT NULL COMMENT 'Mã Asterisk UniqueID tương thích ngược',
              `customer_call_id` varchar(64) DEFAULT NULL COMMENT 'Mã định danh chặng cuộc gọi của khách hàng',
              `current_leg_id` varchar(64) DEFAULT NULL COMMENT 'Mã chặng cuộc gọi hiện tại của agent (SIP Channel/UniqueID)',
              `customer_phone` varchar(32) DEFAULT NULL COMMENT 'Số điện thoại khách hàng',
              `flow_type` enum('normal','internal','consultation','blind_transfer','attended_transfer','conference') NOT NULL DEFAULT 'normal' COMMENT 'Loại luồng xử lý: normal, internal, consultation, blind_transfer, attended_transfer, conference',
              `flow_status` enum('initiated','ringing','consulting','active','completed','cancelled','failed','ended') NOT NULL DEFAULT 'initiated' COMMENT 'Trạng thái phiên: initiated, ringing, consulting, active, completed, cancelled, failed, ended',
              `status` varchar(32) NOT NULL DEFAULT 'initiated' COMMENT 'Trạng thái phiên (tương thích ngược với flow_status)',
              `source_extension` varchar(32) DEFAULT NULL COMMENT 'Máy nhánh khởi tạo cuộc gọi / chuyển cuộc gọi (VD: 2000)',
              `from_extension` varchar(32) DEFAULT NULL COMMENT 'Máy nhánh khởi tạo (tương thích ngược)',
              `target_extension` varchar(32) DEFAULT NULL COMMENT 'Máy nhánh đích tiếp nhận hoặc được mời tham vấn (VD: 2001)',
              `to_extension` varchar(32) DEFAULT NULL COMMENT 'Máy nhánh đích (tương thích ngược)',
              `current_owner_extension` varchar(32) DEFAULT NULL COMMENT 'Máy nhánh chịu trách nhiệm chính hiện tại với khách hàng (quyết định quyền popup)',
              `ticket_id` varchar(64) DEFAULT NULL COMMENT 'Mã Ticket Freshdesk đã liên kết',
              `answered` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1: Cuộc gọi đã được trả lời, 0: Chưa trả lời',
              `customer_connected` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1: Khách hàng vẫn đang kết nối trên đường truyền, 0: Đã gác máy',
              `wrapup_processed` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1: Đã cấp quyền hoặc xử lý wrapup xong (chống lặp popup)',
              `room_id` varchar(64) DEFAULT NULL COMMENT 'Mã phòng ConfBridge (chỉ dùng cho conference, VD: conf_2000)',
              `left_agents` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'Mảng JSON lưu vết agent đã rời kèm mốc giờ: [{"extension":"2000","left_at":"..."}]' CHECK (json_valid(`left_agents`)),
              `ticket_granted_agent` varchar(32) DEFAULT NULL COMMENT 'Máy nhánh rời cuối cùng được cấp quyền mở popup Ticket',
              `ended_at` datetime DEFAULT NULL COMMENT 'Thời điểm kết thúc phiên xử lý',
              `created_at` timestamp NULL DEFAULT current_timestamp() COMMENT 'Thời điểm bắt đầu phiên',
              `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp() COMMENT 'Thời điểm cập nhật mới nhất',
              PRIMARY KEY (`id`),
              KEY `idx_flow_root_call` (`root_call_id`),
              KEY `idx_flow_canonical_call` (`canonical_call_uniqueid`),
              KEY `idx_flow_current_owner` (`current_owner_extension`),
              KEY `idx_flow_type` (`flow_type`),
              KEY `idx_flow_status` (`flow_status`),
              KEY `idx_flow_source_ext` (`source_extension`),
              KEY `idx_flow_target_ext` (`target_extension`),
              KEY `idx_flow_wrapup` (`wrapup_processed`),
              KEY `idx_flow_room` (`room_id`),
              KEY `idx_flow_created` (`created_at`),
              KEY `idx_flow_tenant_root` (`tenant_id`,`root_call_id`),
              KEY `idx_flow_tenant_leg` (`tenant_id`,`current_leg_id`),
              KEY `idx_flow_tenant_target_status` (`tenant_id`,`target_extension`,`flow_status`),
              KEY `idx_flow_current_leg` (`current_leg_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'agent_status_logs' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `agent_status_logs` (
              `id` bigint(20) NOT NULL AUTO_INCREMENT,
              `tenant_id` bigint(20) NOT NULL COMMENT 'Mã tenant (groups.id)',
              `fd_user_id` varchar(200) NOT NULL COMMENT 'Freshdesk Agent (freshdesk_config.fd_userId)',
              `agent_name` varchar(128) DEFAULT NULL COMMENT 'Tên Agent tại thời điểm ghi',
              `extension` varchar(32) NOT NULL COMMENT 'Máy nhánh tại thời điểm ghi',
              `hotdesk_session_key` varchar(64) NOT NULL COMMENT 'Mã phiên Hotdesk; sinh mới khi đăng nhập hoặc đổi máy nhánh',
              `status` varchar(32) NOT NULL COMMENT 'AVAILABLE, RINGING, IN_CALL, ON_HOLD, UNAVAILABLE, OFFLINE, DISCONNECTED',
              `reason_name` varchar(128) DEFAULT NULL COMMENT 'Mã lý do (reason_list.reason_name) khi UNAVAILABLE',
              `reason_note` varchar(255) DEFAULT NULL COMMENT 'Nội dung Agent nhập khi chọn OTHER',
              `call_id` varchar(64) DEFAULT NULL COMMENT 'call_flow_sessions.root_call_id khi trạng thái gắn với cuộc gọi',
              `started_at` datetime NOT NULL COMMENT 'Thời điểm bắt đầu trạng thái',
              `ended_at` datetime DEFAULT NULL COMMENT 'Thời điểm kết thúc trạng thái (NULL = trạng thái hiện tại)',
              `duration_seconds` int(11) DEFAULT NULL COMMENT 'Thời lượng trạng thái (giây), chốt khi ended_at có giá trị',
              PRIMARY KEY (`id`),
              KEY `idx_asl_tenant_agent_time` (`tenant_id`,`fd_user_id`,`started_at`),
              KEY `idx_asl_session` (`hotdesk_session_key`),
              KEY `idx_asl_status_time` (`status`,`started_at`),
              KEY `idx_asl_open` (`fd_user_id`,`ended_at`),
              KEY `idx_asl_tenant_open` (`tenant_id`,`fd_user_id`,`ended_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'callback_cases' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `callback_cases` (
              `id` bigint(20) NOT NULL AUTO_INCREMENT,
              `tenant_id` bigint(20) NOT NULL COMMENT 'Mã tenant (groups.id)',
              `case_id` varchar(64) NOT NULL COMMENT 'Mã trường hợp = linkedid cuộc gọi nhỡ đầu tiên',
              `phone_key` varchar(16) NOT NULL COMMENT '9 chữ số cuối số khách hàng (so khớp gọi lại)',
              `customer_phone` varchar(32) NOT NULL COMMENT 'Số khách hàng của cuộc nhỡ đầu tiên',
              `queue` varchar(64) DEFAULT NULL COMMENT 'Hàng đợi của cuộc nhỡ đầu tiên',
              `status` varchar(16) NOT NULL COMMENT 'NEW (Chưa xử lý), IN_PROGRESS (Đang xử lý), DONE (Hoàn tất)',
              `first_missed_at` datetime NOT NULL COMMENT 'Thời điểm nhỡ đầu tiên (ngày phát sinh trường hợp)',
              `last_missed_at` datetime NOT NULL COMMENT 'Thời điểm nhỡ gần nhất',
              `last_event_at` datetime NOT NULL COMMENT 'Thời điểm liên hệ gần nhất (gọi vào / gọi ra)',
              `missed_count` int(11) NOT NULL DEFAULT 0 COMMENT 'Số cuộc gọi vào bị nhỡ',
              `inbound_count` int(11) NOT NULL DEFAULT 0 COMMENT 'Số lần khách gọi đến',
              `callback_count` int(11) NOT NULL DEFAULT 0 COMMENT 'Số lần tổng đài gọi lại',
              `last_callback_at` datetime DEFAULT NULL COMMENT 'Lần tổng đài gọi lại gần nhất',
              `completed_at` datetime DEFAULT NULL COMMENT 'Thời điểm hoàn tất',
              `completed_by` varchar(128) DEFAULT NULL COMMENT 'Agent thực hiện / tiếp nhận lần liên hệ hoàn tất',
              `owner_fd_user_id` varchar(64) DEFAULT NULL COMMENT 'fd_user_id Agent phụ trách',
              `owner_name` varchar(128) DEFAULT NULL COMMENT 'Tên Agent phụ trách',
              `owner_extension` varchar(32) DEFAULT NULL COMMENT 'Máy nhánh Agent phụ trách',
              `resolution` varchar(32) DEFAULT NULL COMMENT 'callback (tổng đài gọi lại) | customer_called_back (khách gọi lại)',
              `ticket_id` varchar(32) DEFAULT NULL COMMENT 'Ticket Freshdesk của cuộc nhỡ (call_ticket_associations)',
              `missed_call_ids` text NOT NULL COMMENT 'JSON: linkedid các cuộc nhỡ của trường hợp',
              `history` mediumtext NOT NULL COMMENT 'JSON: lịch sử liên hệ (call_id, started_at, direction, queue, agent_name, result, talk_seconds)',
              `created_at` datetime NOT NULL,
              `updated_at` datetime NOT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_cbc_tenant_case` (`tenant_id`,`case_id`),
              KEY `idx_cbc_tenant_first` (`tenant_id`,`first_missed_at`),
              KEY `idx_cbc_tenant_phone` (`tenant_id`,`phone_key`,`last_event_at`),
              KEY `idx_cbc_tenant_status` (`tenant_id`,`status`),
              KEY `idx_cbc_tenant_owner` (`tenant_id`,`owner_fd_user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'callback_case_sync_state' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `callback_case_sync_state` (
              `tenant_id` bigint(20) NOT NULL COMMENT 'Mã tenant (groups.id)',
              `synced_until` datetime NOT NULL COMMENT 'Đã xử lý cuộc gọi bắt đầu tới thời điểm này',
              `updated_at` datetime NOT NULL COMMENT 'Lần chạy gần nhất',
              PRIMARY KEY (`tenant_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'cti_report_shifts' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `cti_report_shifts` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `tenant_id` bigint(20) NOT NULL COMMENT 'Mã tenant (groups.id)',
              `shift_order` tinyint(4) NOT NULL COMMENT 'Thứ tự ca (1, 2, 3...)',
              `shift_name` varchar(64) NOT NULL COMMENT 'Tên ca hiển thị trên báo cáo',
              `start_time` char(5) NOT NULL COMMENT 'Giờ bắt đầu HH:MM',
              `end_time` char(5) NOT NULL COMMENT 'Giờ kết thúc HH:MM (<= giờ bắt đầu là ca qua đêm)',
              `updated_by` varchar(200) DEFAULT NULL COMMENT 'Freshdesk Agent cập nhật gần nhất (fd_userId)',
              `created_at` timestamp NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_report_shift_tenant_order` (`tenant_id`,`shift_order`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
    ];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        foreach (self::TABLES as $sql) {
            DB::statement($sql);
        }
    }

    /**
     * Không xoá bảng khi rollback: đây là cấu trúc gốc chứa dữ liệu thật, rollback nhầm sẽ mất dữ liệu.
     */
    public function down(): void {}
};
