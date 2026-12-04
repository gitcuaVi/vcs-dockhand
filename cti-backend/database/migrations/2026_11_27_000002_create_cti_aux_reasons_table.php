<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Danh mục lý do tạm nghỉ của tenant kèm tên hiển thị.
 * Thay cho reason_list (bảng Mitek) + cti_aux_reason_labels; chép dữ liệu làm ở bước chuyển dữ liệu riêng
 * (tài liệu 35 mục 7.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cti_aux_reasons')) {
            return;
        }

        Schema::create('cti_aux_reasons', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->comment('groups.id của Mitek');
            $table->string('reason_code', 64)->comment('Mã lý do viết hoa, gửi tổng đài khi tạm nghỉ');
            $table->string('display_name', 128)->nullable()->comment('Tên hiển thị; NULL = hiển thị nguyên mã');
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('updated_by', 200)->nullable()->comment('fd_userId cập nhật gần nhất');
            $table->timestamps();

            $table->unique(['tenant_id', 'reason_code'], 'uq_cti_aux_reasons_tenant_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cti_aux_reasons');
    }
};
