<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Thống nhất lịch thử lại với Private Note ghi âm: trạng thái thử lại tạo Ticket cuộc nhỡ trước đây chỉ nằm trong cache
 * (mất khi tạo lại container, không xem được). Các cột này lưu trạng thái trong DB để lệnh calls:sync-missed-tickets
 * thử lại theo RetrySchedule và lệnh calls:retry-status xem được.
 *
 * Chỉ thêm cột nullable / có mặc định, không đụng dữ liệu cũ: dòng cũ chưa có trạng thái được tính như đã thử 1 lần.
 * Chạy lại an toàn.
 */
return new class extends Migration
{
    private const TABLE = 'call_ticket_associations';

    private const COLUMNS = ['missed_ticket_status', 'missed_ticket_attempts', 'missed_ticket_next_at', 'missed_ticket_error'];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }
        Schema::table(self::TABLE, static function (Blueprint $table): void {
            if (! Schema::hasColumn(self::TABLE, 'missed_ticket_status')) {
                $table->string('missed_ticket_status', 16)->nullable()->index();
            }
            if (! Schema::hasColumn(self::TABLE, 'missed_ticket_attempts')) {
                $table->unsignedSmallInteger('missed_ticket_attempts')->default(0);
            }
            if (! Schema::hasColumn(self::TABLE, 'missed_ticket_next_at')) {
                $table->dateTime('missed_ticket_next_at')->nullable();
            }
            if (! Schema::hasColumn(self::TABLE, 'missed_ticket_error')) {
                $table->string('missed_ticket_error', 255)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }
        $columns = array_values(array_filter(
            self::COLUMNS,
            static fn (string $column): bool => Schema::hasColumn(self::TABLE, $column)
        ));
        if ($columns === []) {
            return;
        }
        Schema::table(self::TABLE, static function (Blueprint $table) use ($columns): void {
            if (in_array('missed_ticket_status', $columns, true)) {
                $table->dropIndex(['missed_ticket_status']);
            }
            $table->dropColumn($columns);
        });
    }
};
