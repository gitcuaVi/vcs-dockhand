<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bảng gốc của Mitek để phone VARCHAR(12), reason VARCHAR(100), trong khi app cho chặn số tới 15 chữ số và lý do tới 255 ký tự.
 * Kết nối tắt strict nên phần thừa bị cắt im lặng: số quốc tế dài lưu bị cụt, gỡ chặn gửi số cụt nên tổng đài vẫn chặn số thật.
 * Chỉ nới, không thu hẹp cột đã rộng hơn; chạy lại an toàn. Dòng đã bị cắt từ trước không tự khôi phục được.
 */
return new class extends Migration
{
    private const TABLE = 'customer_blacklist';

    private const PHONE_LENGTH = 20;

    private const REASON_LENGTH = 255;

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }
        if ($this->isNarrowerThan('phone', self::PHONE_LENGTH)) {
            Schema::table(self::TABLE, static function (Blueprint $table): void {
                $table->string('phone', self::PHONE_LENGTH)->change();
            });
        }
        if ($this->isNarrowerThan('reason', self::REASON_LENGTH)) {
            Schema::table(self::TABLE, static function (Blueprint $table): void {
                $table->string('reason', self::REASON_LENGTH)->nullable()->change();
            });
        }
    }

    /**
     * Không thu hẹp lại khi rollback: số và lý do dài đã lưu sẽ bị cắt.
     */
    public function down(): void {}

    private function isNarrowerThan(string $name, int $length): bool
    {
        foreach (Schema::getColumns(self::TABLE) as $column) {
            if ($column['name'] === $name) {
                return preg_match('/^varchar\((\d+)\)$/i', (string) $column['type'], $match) === 1 && (int) $match[1] < $length;
            }
        }

        return false;
    }
};
