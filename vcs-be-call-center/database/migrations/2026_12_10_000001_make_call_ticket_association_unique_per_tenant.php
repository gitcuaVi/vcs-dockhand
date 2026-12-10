<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Finding A4 (review DH01 vòng 2): ràng buộc duy nhất của liên kết Call ↔ Ticket theo tenant.
 * Trước: UNIQUE (call_uniqueid) toàn cục, tenant này chiếm được mã cuộc gọi làm tenant khác không liên kết được.
 * Sau: UNIQUE (tenant_id, call_uniqueid).
 *
 * Thêm ràng buộc mới trước rồi mới bỏ ràng buộc cũ (luôn có ít nhất một ràng buộc). Tìm ràng buộc cũ theo cột chứ không theo tên
 * (uniq_call trên MariaDB, tên do Laravel sinh trên bản dựng khác). Chạy lại an toàn. SAO LƯU bảng trước khi chạy trên môi trường thật.
 */
return new class extends Migration
{
    private const TABLE = 'call_ticket_associations';

    private const TENANT_UNIQUE = 'uniq_tenant_call';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'tenant_id')) {
            return;
        }

        if (! $this->hasUnique(['tenant_id', 'call_uniqueid'])) {
            $duplicates = DB::table(self::TABLE)->select('tenant_id', 'call_uniqueid')->groupBy('tenant_id', 'call_uniqueid')->havingRaw('COUNT(*) > 1')->get()->count();
            if ($duplicates > 0) {
                throw new RuntimeException("call_ticket_associations có {$duplicates} cặp (tenant_id, call_uniqueid) trùng: xử lý trước khi chạy migration này.");
            }
            Schema::table(self::TABLE, static function (Blueprint $table): void {
                $table->unique(['tenant_id', 'call_uniqueid'], self::TENANT_UNIQUE);
            });
        }

        foreach ($this->uniqueIndexNames(['call_uniqueid']) as $name) {
            Schema::table(self::TABLE, static function (Blueprint $table) use ($name): void {
                $table->dropIndex($name);
            });
        }
    }

    /**
     * Khôi phục UNIQUE (call_uniqueid) chỉ khi không có mã cuộc gọi trùng giữa các tenant; có trùng thì giữ ràng buộc theo tenant
     * (không làm hỏng rollback) và ghi cảnh báo.
     */
    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || $this->hasUnique(['call_uniqueid'])) {
            return;
        }
        $duplicates = DB::table(self::TABLE)->select('call_uniqueid')->groupBy('call_uniqueid')->havingRaw('COUNT(*) > 1')->get()->count();
        if ($duplicates > 0) {
            Log::warning("[A4] Không khôi phục UNIQUE (call_uniqueid): có {$duplicates} mã cuộc gọi trùng giữa các tenant, giữ UNIQUE (tenant_id, call_uniqueid)");

            return;
        }
        Schema::table(self::TABLE, static function (Blueprint $table): void {
            $table->unique('call_uniqueid', 'uniq_call');
        });
        foreach ($this->uniqueIndexNames(['tenant_id', 'call_uniqueid']) as $name) {
            Schema::table(self::TABLE, static function (Blueprint $table) use ($name): void {
                $table->dropIndex($name);
            });
        }
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function hasUnique(array $columns): bool
    {
        return $this->uniqueIndexNames($columns) !== [];
    }

    /**
     * @param  array<int, string>  $columns
     * @return array<int, string>
     */
    private function uniqueIndexNames(array $columns): array
    {
        $names = [];
        foreach (Schema::getIndexes(self::TABLE) as $index) {
            if ($index['unique'] && ! $index['primary'] && $index['columns'] === $columns) {
                $names[] = (string) $index['name'];
            }
        }

        return $names;
    }
};
