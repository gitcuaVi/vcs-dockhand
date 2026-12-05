<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Trigger ghi phiên đăng nhập / đăng xuất CTI vào user_cti_logs_summary (giống trigger Mitek đang chạy).
 *
 * Tách riêng để nhập dữ liệu cũ đúng: khi chép user_cti_logs và user_cti_logs_summary từ DB khác,
 * trigger còn bật sẽ sinh thêm dòng summary và làm trùng khóa. Quy trình nhập:
 *   php artisan migrate:reset --path=database/migrations/2026_10_01_000003_create_cti_logs_summary_trigger.php --force
 *   (nhập dữ liệu)
 *   php artisan migrate --force
 */
return new class extends Migration
{
    private const TRIGGER = <<<'SQL'
        CREATE TRIGGER `trg_cti_logs_after_insert`
        AFTER INSERT ON `user_cti_logs`
        FOR EACH ROW
        BEGIN
            IF NEW.type = 'login' THEN
                INSERT INTO `user_cti_logs_summary` (`extension`, `fd_email`, `start_time`, `end_time`, `duration`)
                VALUES (NEW.extension, NEW.fd_email, NEW.created_at, NULL, NULL);
            ELSEIF NEW.type = 'logout' THEN
                UPDATE `user_cti_logs_summary`
                SET `end_time` = NEW.created_at,
                    `duration` = TIMESTAMPDIFF(SECOND, `start_time`, NEW.created_at)
                WHERE `extension` = NEW.extension
                  AND `fd_email` = NEW.fd_email
                  AND `end_time` IS NULL
                ORDER BY `id` DESC
                LIMIT 1;
            END IF;
        END
        SQL;

    public function up(): void
    {
        if ($this->supportsTriggers()) {
            // MySQL không có CREATE TRIGGER IF NOT EXISTS: gỡ trước rồi tạo lại cho chạy lặp được trên cả hai
            DB::unprepared('DROP TRIGGER IF EXISTS `trg_cti_logs_after_insert`');
            DB::unprepared(self::TRIGGER);
        }
    }

    /**
     * Chỉ gỡ trigger, không đụng dữ liệu.
     */
    public function down(): void
    {
        if ($this->supportsTriggers()) {
            DB::unprepared('DROP TRIGGER IF EXISTS `trg_cti_logs_after_insert`');
        }
    }

    private function supportsTriggers(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
