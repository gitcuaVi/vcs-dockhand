<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finding A5 (review DH01 vòng 1): ma trận quyền theo tenant.
 * tenant_id = 0: ma trận mặc định của hệ thống (các dòng hiện có giữ nguyên ở đây).
 * Admin tenant sửa ma trận thì ghi dòng riêng của tenant đó (CtiRole::findForTenant ưu tiên dòng riêng).
 * Bỏ ràng buộc role_code duy nhất toàn hệ thống, thay bằng (tenant_id, role_code).
 */
return new class extends Migration
{
    private const TABLE = 'cti_roles';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || Schema::hasColumn(self::TABLE, 'tenant_id')) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->unsignedBigInteger('tenant_id')->default(0)->after('id')->comment('groups.id; 0 = mặc định hệ thống');
        });

        $uniqueOnRoleCode = collect(Schema::getIndexes(self::TABLE))
            ->filter(fn (array $index): bool => $index['unique'] && ! $index['primary'] && $index['columns'] === ['role_code'])
            ->pluck('name');

        Schema::table(self::TABLE, function (Blueprint $table) use ($uniqueOnRoleCode): void {
            foreach ($uniqueOnRoleCode as $name) {
                $table->dropUnique($name);
            }
            $table->unique(['tenant_id', 'role_code'], 'uq_cti_roles_tenant_code');
        });
    }

    /**
     * Không hoàn tác khi rollback: sau khi tenant đã có dòng riêng, khôi phục role_code duy nhất sẽ lỗi trùng.
     */
    public function down(): void {}
};
