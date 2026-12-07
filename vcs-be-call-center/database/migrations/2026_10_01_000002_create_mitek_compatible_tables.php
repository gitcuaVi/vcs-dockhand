<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cấu trúc gốc 13 bảng mang cấu trúc Mitek mà cti-backend còn đọc/ghi (bộ cài Mitek tạo sẵn trong
 * contact_popup_prod). Giữ nguyên cột, kiểu, collation để dữ liệu chép sang và code cũ chạy y như trước.
 * Lấy từ SHOW CREATE TABLE ngày 01/12/2026, bỏ AUTO_INCREMENT=n và 2 khóa ngoại trỏ sang bảng không thuộc DB này
 * (user_module.groupId -> groups, users.typeId -> user_types); giữ index của cột.
 * `groups`, `group_hotline` không nằm ở đây: micti đọc chung nên ở lại DB Mitek (kết nối mitek_shared).
 * Trigger của user_cti_logs ở migration riêng (2026_10_01_000003) để gỡ ra được khi nhập dữ liệu cũ.
 * Chỉ chạy trên MariaDB (collation utf8mb4_unicode_ci cần MariaDB 10.10 trở lên).
 */
return new class extends Migration
{
    private const TABLES = [
        'freshdesk_config' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `freshdesk_config` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `fd_userId` varchar(200) NOT NULL,
              `fd_email` varchar(100) NOT NULL,
              `fd_name` varchar(100) NOT NULL,
              `fd_userType` varchar(50) DEFAULT NULL,
              `extension` varchar(10) DEFAULT NULL,
              `created_at` datetime DEFAULT NULL,
              `updated_at` datetime DEFAULT NULL,
              `groupId` int(11) NOT NULL,
              `status` enum('active','disabled') DEFAULT NULL,
              `type` enum('fixdesk','hotdesk') DEFAULT NULL,
              `device` enum('webrtc','softphone') DEFAULT NULL,
              KEY `fd_userId` (`fd_userId`),
              KEY `id` (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
            SQL,
        'user_cti_logs' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `user_cti_logs` (
              `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `extension` varchar(20) NOT NULL COMMENT 'Số máy nhánh',
              `fd_email` varchar(255) NOT NULL COMMENT 'Email agent',
              `type` enum('login','logout') NOT NULL COMMENT 'Loại sự kiện',
              `created_by` int(11) DEFAULT NULL COMMENT 'ID user thực hiện action (không bắt buộc)',
              `created_at` datetime NOT NULL DEFAULT current_timestamp() COMMENT 'Tự động điền bởi DB',
              PRIMARY KEY (`id`),
              KEY `idx_cti_logs_ext_email` (`extension`,`fd_email`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Raw CTI login/logout event log'
            SQL,
        'user_cti_logs_summary' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `user_cti_logs_summary` (
              `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `extension` varchar(20) NOT NULL COMMENT 'Số máy nhánh',
              `fd_email` varchar(255) NOT NULL COMMENT 'Email agent',
              `start_time` datetime NOT NULL COMMENT 'Thời điểm login',
              `end_time` datetime DEFAULT NULL COMMENT 'Thời điểm logout — NULL nếu đang online',
              `duration` int(10) unsigned DEFAULT NULL COMMENT 'Thời lượng session (giây) — NULL nếu chưa logout',
              PRIMARY KEY (`id`),
              KEY `idx_cti_summary_lookup` (`extension`,`fd_email`,`end_time`),
              KEY `idx_cti_summary_start_time` (`start_time`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='CTI session summary — auto-populated by trigger'
            SQL,
        'customer_blacklist' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `customer_blacklist` (
              `id` int(10) NOT NULL AUTO_INCREMENT,
              `groupId` int(11) NOT NULL,
              `did` varchar(50) DEFAULT NULL,
              `phone` varchar(12) NOT NULL,
              `calltype` varchar(50) NOT NULL,
              `is_blacklist` int(1) DEFAULT NULL,
              `voice_server` varchar(50) DEFAULT NULL,
              `reason` varchar(100) DEFAULT NULL,
              `created_at` datetime NOT NULL,
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `created_by` int(11) DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `groupId` (`phone`,`groupId`,`calltype`),
              KEY `calltype` (`calltype`),
              KEY `phone` (`phone`),
              KEY `groupId_2` (`groupId`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
            SQL,
        'data_history' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `data_history` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `action` enum('update','insert','delete','other','view','export','asterisk') NOT NULL DEFAULT 'other',
              `action_type` enum('customer','contact','lead','other','user','record','group','group_hotline','group_module','group_context','list_numbers') NOT NULL,
              `action_id` int(11) DEFAULT NULL,
              `created_by` int(11) DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `groupId` int(11) DEFAULT NULL,
              `data_change` text DEFAULT NULL COMMENT 'Change history',
              `text` text DEFAULT NULL,
              `updated_at` timestamp NULL DEFAULT NULL,
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'departments' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `departments` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `name` varchar(255) NOT NULL,
              `created_at` timestamp NULL DEFAULT '0000-00-00 00:00:00' ON UPDATE current_timestamp(),
              `updated_at` timestamp NULL DEFAULT '0000-00-00 00:00:00',
              `groupId` int(11) NOT NULL,
              `created_by` int(11) DEFAULT NULL,
              `updated_by` int(11) DEFAULT NULL,
              `status` enum('trash','publish') DEFAULT 'publish',
              `extensions` mediumtext DEFAULT NULL,
              `queues` text DEFAULT NULL,
              `contextout` varchar(50) DEFAULT NULL,
              `agents` text DEFAULT NULL,
              `leaders` text DEFAULT NULL,
              `did` text DEFAULT NULL,
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
            SQL,
        'extension_config' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `extension_config` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `extension` varchar(10) DEFAULT NULL,
              `agentName` varchar(255) DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
              `groupId` int(11) DEFAULT NULL,
              `connector_server` varchar(255) DEFAULT NULL,
              `config` text DEFAULT NULL,
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
            SQL,
        'group_config' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `group_config` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `groupId` int(11) NOT NULL,
              `email` varchar(255) DEFAULT NULL,
              `is_abandon` tinyint(1) DEFAULT 0 COMMENT 'neu la 1 thi enable gui email khi co cuoc goi nho',
              `is_voicemail` tinyint(1) DEFAULT 0 COMMENT 'neu la 1 thi enable gui email khi co cuoc goi voicemail',
              `is_forward` tinyint(1) DEFAULT 0,
              `status` tinyint(1) DEFAULT 0,
              `created_at` datetime DEFAULT NULL,
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              `smtp_out` int(11) DEFAULT 0,
              `time_auto_pause` int(11) DEFAULT NULL COMMENT 'thoi gian pause sau khi ket thuc cuoc goi, seconds',
              `is_remove_did` tinyint(1) DEFAULT 0 COMMENT 'enable/disable auto remove did',
              `is_swap_did` tinyint(1) DEFAULT 0 COMMENT 'enable/disable auto swap did',
              `min_alarm_did` int(10) DEFAULT -1 COMMENT 'so luong did con lai',
              `max_active_did` int(11) DEFAULT NULL,
              `is_notify_did` int(11) DEFAULT 0,
              `max_failures_did` int(11) DEFAULT 0,
              `min_did_left` int(11) DEFAULT -1,
              `updated_by` int(11) DEFAULT NULL,
              `created_by` int(11) DEFAULT NULL,
              `list_holidays` text DEFAULT NULL,
              `list_extension_webrtc` text DEFAULT NULL,
              `list_extension_softphone` text DEFAULT NULL,
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
            SQL,
        'group_context_did' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `group_context_did` (
              `id` bigint(20) NOT NULL AUTO_INCREMENT,
              `did` varchar(30) DEFAULT NULL,
              `contextId` int(11) DEFAULT NULL,
              `groupId` int(11) DEFAULT NULL,
              `created_at` datetime DEFAULT NULL,
              `created_by` int(11) DEFAULT NULL,
              `updated_at` datetime DEFAULT NULL,
              `updated_by` int(11) DEFAULT NULL,
              `status` enum('active','lock','disabled') DEFAULT 'active',
              `type` enum('inbound','outbound') DEFAULT NULL,
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
            SQL,
        'reason_list' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `reason_list` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `reason_name` varchar(255) DEFAULT NULL,
              `reason_enabled` tinyint(4) DEFAULT NULL,
              `created_at` datetime DEFAULT NULL,
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `groupId` int(11) DEFAULT NULL,
              `created_by` int(11) DEFAULT NULL,
              `updated_by` int(11) DEFAULT NULL,
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'server_configs' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `server_configs` (
              `id` int(10) NOT NULL AUTO_INCREMENT,
              `name` varchar(100) NOT NULL,
              `connector_server` varchar(50) DEFAULT NULL,
              `connector_alias` varchar(50) DEFAULT NULL,
              `ip_local` varchar(50) DEFAULT NULL,
              `ami_host` varchar(50) DEFAULT NULL,
              `ami_username` varchar(50) DEFAULT NULL,
              `ami_secret` varchar(100) DEFAULT NULL,
              `webhook_url` varchar(255) DEFAULT NULL,
              `webhook_url_local` varchar(255) DEFAULT NULL,
              `recording_url` varchar(255) DEFAULT NULL,
              `webhook_port` varchar(10) DEFAULT NULL,
              `created_at` datetime DEFAULT NULL,
              `updated_at` timestamp NULL DEFAULT NULL,
              `status` enum('active','lock') DEFAULT 'active',
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
            SQL,
        'user_module' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `user_module` (
              `id` int(10) NOT NULL AUTO_INCREMENT,
              `groupId` int(11) DEFAULT NULL,
              `module` varchar(50) NOT NULL,
              `action` varchar(255) NOT NULL COMMENT 'JSon',
              `order` int(3) NOT NULL DEFAULT 0,
              `sub_module` varchar(50) NOT NULL,
              `status` enum('trash','publish') DEFAULT 'publish',
              `created_at` timestamp NULL DEFAULT NULL,
              `created_by` int(11) DEFAULT NULL,
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_by` int(11) DEFAULT NULL,
              `trashed_at` timestamp NULL DEFAULT NULL,
              `trashed_by` int(11) DEFAULT NULL,
              PRIMARY KEY (`id`),
              KEY `groupId` (`groupId`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'users' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `users` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `userCode` varchar(50) DEFAULT NULL,
              `firstName` varchar(50) NOT NULL,
              `lastName` varchar(50) NOT NULL,
              `mobile` varchar(20) DEFAULT NULL,
              `phone` varchar(20) DEFAULT NULL,
              `avatar` varchar(150) DEFAULT NULL,
              `email` varchar(255) NOT NULL,
              `password` varchar(255) NOT NULL,
              `typeId` int(11) DEFAULT NULL,
              `groupId` int(11) DEFAULT NULL,
              `lastLogin` datetime DEFAULT NULL,
              `loginType` varchar(100) DEFAULT 'website',
              `status` enum('active','trash','pending','lock') DEFAULT 'pending',
              `address` varchar(255) DEFAULT NULL,
              `extension` varchar(255) DEFAULT NULL,
              `extensions_view` text DEFAULT NULL,
              `agents_view` text DEFAULT NULL,
              `queues` text DEFAULT NULL,
              `queues_config` text DEFAULT NULL,
              `note` varchar(255) DEFAULT NULL,
              `role` enum('superadmin','admin','agent') DEFAULT NULL,
              `isOnline` int(11) DEFAULT 0,
              `remember_token` varchar(255) DEFAULT NULL,
              `created_at` datetime NOT NULL,
              `created_by` int(11) DEFAULT NULL,
              `updated_at` timestamp NULL DEFAULT NULL,
              `updated_by` int(11) DEFAULT NULL,
              `trashed_at` datetime DEFAULT NULL,
              `trashed_by` int(11) DEFAULT NULL,
              `departmentId` int(11) DEFAULT NULL,
              `queueDynamic` int(11) DEFAULT 0,
              `config` text DEFAULT NULL,
              `time_auto_resume` int(11) DEFAULT 0,
              `groups_view` text DEFAULT NULL,
              `firstLogin` int(1) DEFAULT 0 COMMENT 'giá trị bằng 1 --> tài khoản vừa tạo, chưa login',
              `is_verify` tinyint(1) DEFAULT 0 COMMENT 'giá trị bằng 1 - email thật',
              `is_salesforce` enum('active','lock') DEFAULT NULL,
              `lock_time` varchar(50) DEFAULT NULL,
              `otherId` varchar(50) DEFAULT NULL COMMENT 'tisanmic userId',
              `otherEmail` varchar(255) DEFAULT NULL COMMENT 'tisanmic email',
              `google2fa_secret` varchar(255) DEFAULT NULL,
              `is_google2fa` enum('active','disabled') DEFAULT 'disabled',
              PRIMARY KEY (`id`),
              UNIQUE KEY `userCode` (`userCode`,`groupId`),
              KEY `typeId` (`typeId`),
              KEY `groupId` (`groupId`),
              FULLTEXT KEY `users_search` (`firstName`,`lastName`,`mobile`,`phone`,`email`,`extension`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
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
     * Không xoá bảng khi rollback: bảng chứa dữ liệu thật (cấu hình Agent, nhật ký đăng nhập...).
     */
    public function down(): void {}
};
