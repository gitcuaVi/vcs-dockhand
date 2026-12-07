<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bảng tenant `groups` và `group_hotline` (cấu trúc Mitek), để DB riêng của cti-backend tự đủ, không cần đọc DB Mitek.
 * Khi còn chạy chế độ dùng chung (DB_SHARED_CONNECTION=mitek_shared) thì 2 bảng tạo ở đây không được dùng.
 * Lấy từ SHOW CREATE TABLE trên contact_popup_prod ngày 01/12/2026, bỏ AUTO_INCREMENT=n.
 */
return new class extends Migration
{
    private const TABLES = [
        'groups' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `groups` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `groupName` varchar(255) NOT NULL,
              `domain` varchar(255) DEFAULT 'app.mipbx.vn' COMMENT 'domain socket tich hop cti',
              `domain_chrome` varchar(255) DEFAULT 'https://webhook-chrome.mipbx.vn',
              `webhook_url` varchar(255) DEFAULT NULL,
              `status` enum('trash','active','pending','lock') DEFAULT NULL,
              `limitUser` int(11) DEFAULT NULL,
              `socket_url` varchar(255) DEFAULT NULL,
              `webhook_info` text DEFAULT NULL,
              `webhook_active` tinyint(1) DEFAULT 0,
              `connector_server` varchar(255) DEFAULT NULL,
              `recording_url` varchar(255) DEFAULT NULL COMMENT 'link ghi am hien tai',
              `recording_url_auth` varchar(255) DEFAULT NULL,
              `created_at` datetime DEFAULT NULL,
              `created_by` int(11) DEFAULT NULL,
              `trashed_at` datetime DEFAULT NULL,
              `trashed_by` int(11) DEFAULT NULL,
              `updated_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
              `updated_by` int(11) DEFAULT NULL,
              `did` text DEFAULT NULL,
              `contextin` varchar(100) DEFAULT NULL,
              `contextout` varchar(100) DEFAULT NULL,
              `secret` varchar(255) DEFAULT NULL,
              `api_status` enum('enable','disable') DEFAULT 'disable',
              `webhook_external` text DEFAULT NULL COMMENT 'webhook tuy chinh : getfly, other',
              `webhook_type` text DEFAULT NULL,
              `config` mediumtext DEFAULT NULL,
              `config_dashboard` mediumtext DEFAULT NULL,
              `sms_config` mediumtext DEFAULT NULL,
              `voice_mail_context` varchar(100) DEFAULT NULL,
              `event_call_config` text DEFAULT NULL,
              `zendesk_config` text DEFAULT NULL,
              `chrome_intergrate_type` enum('default','zendesk','haravan','freshdesk','hubspot','kiot_viet') DEFAULT 'default',
              `domain_integrate` varchar(100) DEFAULT NULL,
              `haravan_config` text DEFAULT NULL,
              `webhook_custom_var` text DEFAULT NULL,
              `pds_config` text DEFAULT NULL,
              `mifone_config` text DEFAULT NULL,
              `webrtc_config` text DEFAULT NULL,
              `is_click2call` tinyint(4) DEFAULT 1,
              `is_call_survey` tinyint(1) DEFAULT 0,
              `config_csat` text DEFAULT NULL,
              `is_midesk` varchar(255) DEFAULT NULL,
              `is_saleforce` tinyint(1) DEFAULT 0,
              `domain_login` varchar(255) DEFAULT 'contact-popup.mipbx.vn' COMMENT 'domain login cho tung khac hang',
              `recording_url_interval` varchar(255) DEFAULT NULL COMMENT 'link ghi am qua khu',
              `config_rabbitmq` text DEFAULT NULL,
              `proxy_server` varchar(50) DEFAULT NULL,
              `last_recording` varchar(11) DEFAULT '0',
              PRIMARY KEY (`id`),
              KEY `status` (`status`),
              KEY `secret` (`secret`),
              FULLTEXT KEY `groups_search` (`groupName`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
            SQL,
        'group_hotline' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS `group_hotline` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `fixed_number` text DEFAULT NULL,
              `fixed_provider` varchar(20) DEFAULT NULL,
              `hotline_number` varchar(255) DEFAULT NULL,
              `hotline_number_price` text DEFAULT NULL,
              `queues` varchar(255) DEFAULT NULL,
              `extensions` text DEFAULT NULL COMMENT 'DS extension',
              `discount` float DEFAULT 0 COMMENT 'Chiết khấu',
              `created_at` timestamp NULL DEFAULT NULL,
              `created_by` int(11) DEFAULT 0,
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_by` int(11) DEFAULT 0,
              `trashed_at` timestamp NULL DEFAULT NULL,
              `trashed_by` int(11) DEFAULT 0,
              `status` enum('trash','publish') DEFAULT 'publish',
              `groupId` int(11) DEFAULT 0,
              `queue_config` mediumtext DEFAULT NULL,
              PRIMARY KEY (`id`),
              KEY `groupId` (`groupId`)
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
     * Không xoá bảng khi rollback: bảng chứa cấu hình tenant (khoá Freshdesk, máy nhánh, hàng đợi).
     */
    public function down(): void {}
};
