<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DB riêng của cti-backend được chép từ contact_popup_prod nên mang theo 2 khóa ngoại trỏ sang bảng
 * chỉ có ở DB Mitek (user_module -> groups, users -> user_types). Ở DB riêng, bảng đích không tồn tại
 * nên bỏ khóa ngoại. Ở DB Mitek (bảng đích còn) thì không đổi gì.
 */
return new class extends Migration
{
    /** bảng => [tên khóa ngoại, bảng được tham chiếu] */
    private const FOREIGN_KEYS = [
        'user_module' => ['user_module_ibfk_1', 'groups'],
        'users' => ['users_ibfk_1', 'user_types'],
    ];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        foreach (self::FOREIGN_KEYS as $table => [$constraint, $referenced]) {
            if (! Schema::hasTable($table) || Schema::hasTable($referenced) || ! $this->hasForeignKey($table, $constraint)) {
                continue;
            }
            DB::statement("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$constraint}`");
        }
    }

    public function down(): void {}

    private function hasForeignKey(string $table, string $constraint): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $constraint)
            ->where('CONSTRAINT_TYPE', 'FOREIGN KEY')
            ->exists();
    }
};
