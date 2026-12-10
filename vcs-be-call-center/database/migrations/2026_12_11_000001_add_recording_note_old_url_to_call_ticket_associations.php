<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finding N8 (review DH01 vòng 2): lệnh cti:recordings-secure-links đổi tên file và link trong CSDL trước, sửa Private Note sau.
 * Note lỗi (429, timeout) thì lần chạy sau không còn thấy file cần đổi nên link trong Note chết mãi.
 * Cột này lưu link CŨ còn nằm trong Note cho tới khi Note được sửa xong; lệnh thử lại các liên kết có giá trị ở đây.
 * Chỉ thêm cột nullable, không đụng dữ liệu cũ; chạy lại an toàn.
 */
return new class extends Migration
{
    private const TABLE = 'call_ticket_associations';

    private const COLUMN = 'recording_note_old_url';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }
        Schema::table(self::TABLE, static function (Blueprint $table): void {
            $table->string(self::COLUMN, 500)->nullable();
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
