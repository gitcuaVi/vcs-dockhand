<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * QA 11/12/2026: Agent tắt trình duyệt mà không bấm Offline thì dòng trạng thái được đóng tại "lần cuối phiên còn hoạt động".
 * Mốc này trước đây chỉ nằm trong cache (file trong container) nên tạo lại container là mất, dòng bị đóng với 0 giây.
 * Cột này lưu mốc đó ngay trên dòng trạng thái đang mở (Softphone báo định kỳ, ghi tối đa mỗi phút một lần).
 * Chỉ thêm cột nullable, không đụng dữ liệu cũ; chạy lại an toàn.
 */
return new class extends Migration
{
    private const TABLE = 'agent_status_logs';

    private const COLUMN = 'last_seen_at';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }
        Schema::table(self::TABLE, static function (Blueprint $table): void {
            $table->dateTime(self::COLUMN)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }
        Schema::table(self::TABLE, static function (Blueprint $table): void {
            $table->dropColumn(self::COLUMN);
        });
    }
};
