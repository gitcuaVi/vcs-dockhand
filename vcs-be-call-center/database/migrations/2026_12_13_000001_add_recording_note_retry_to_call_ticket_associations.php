<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finding T9 (review DH01 vòng 2): Private Note ghi âm lỗi (Freshdesk 429, timeout) trước đây chỉ được đánh dấu "pending"
 * trong phản hồi API mà không lưu ở đâu, nên không có gì ghi lại Note. Các cột này lưu trạng thái để lệnh
 * calls:retry-recording-notes thử lại tối đa 6 lần.
 *
 * Chỉ thêm cột nullable / có mặc định, không đụng dữ liệu cũ: dòng cũ không có trạng thái nên không bao giờ bị thử lại.
 * Chạy lại an toàn.
 */
return new class extends Migration
{
    private const TABLE = 'call_ticket_associations';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }
        Schema::table(self::TABLE, static function (Blueprint $table): void {
            if (! Schema::hasColumn(self::TABLE, 'recording_note_status')) {
                $table->string('recording_note_status', 16)->nullable()->index();
            }
            if (! Schema::hasColumn(self::TABLE, 'recording_note_attempts')) {
                $table->unsignedSmallInteger('recording_note_attempts')->default(0);
            }
            if (! Schema::hasColumn(self::TABLE, 'recording_note_next_at')) {
                $table->dateTime('recording_note_next_at')->nullable();
            }
            if (! Schema::hasColumn(self::TABLE, 'recording_note_payload')) {
                $table->text('recording_note_payload')->nullable();
            }
            if (! Schema::hasColumn(self::TABLE, 'recording_note_error')) {
                $table->string('recording_note_error', 255)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }
        $columns = array_values(array_filter(
            ['recording_note_status', 'recording_note_attempts', 'recording_note_next_at', 'recording_note_payload', 'recording_note_error'],
            static fn (string $column): bool => Schema::hasColumn(self::TABLE, $column)
        ));
        if ($columns === []) {
            return;
        }
        Schema::table(self::TABLE, static function (Blueprint $table) use ($columns): void {
            if (in_array('recording_note_status', $columns, true)) {
                $table->dropIndex(['recording_note_status']);
            }
            $table->dropColumn($columns);
        });
    }
};
