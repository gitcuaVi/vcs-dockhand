<?php

declare(strict_types=1);

use App\Services\CtiAuth\CurrentTenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Finding A4 (review DH01 vòng 1): liên kết Call ↔ Ticket theo tenant.
 * Dữ liệu cũ thuộc tenant đầu tiên trong bảng groups (hệ thống hiện có 1 tenant).
 * Chạy lại an toàn: đã có cột thì bỏ qua.
 */
return new class extends Migration
{
    private const TABLE = 'call_ticket_associations';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || Schema::hasColumn(self::TABLE, 'tenant_id')) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->unsignedBigInteger('tenant_id')->default(0)->after('id')->comment('groups.id của tenant');
        });

        $firstTenant = CurrentTenant::firstTenant();
        DB::table(self::TABLE)->where('tenant_id', 0)->update(['tenant_id' => $firstTenant]);

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->index(['tenant_id', 'ticket_id'], 'idx_cta_tenant_ticket');
            $table->index(['tenant_id', 'customer_phone'], 'idx_cta_tenant_phone');
        });
    }

    /**
     * Không xoá cột khi rollback: bản backend cũ không đọc cột này nên để nguyên vẫn chạy được.
     */
    public function down(): void {}
};
