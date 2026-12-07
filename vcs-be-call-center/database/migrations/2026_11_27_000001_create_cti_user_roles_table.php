<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vai trò CTI của Agent, tách khỏi cột freshdesk_config.role_code (bảng Mitek).
 * Chép dữ liệu từ cột cũ sang làm ở bước chuyển dữ liệu riêng (tài liệu 35 mục 7.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cti_user_roles')) {
            return;
        }

        Schema::create('cti_user_roles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('tenant_id')->comment('groups.id của Mitek');
            $table->string('fd_user_id', 200)->comment('freshdesk_config.fd_userId');
            $table->string('role_code', 50)->default('cti_agent')->comment('cti_roles.role_code');
            $table->timestamps();

            $table->unique(['tenant_id', 'fd_user_id'], 'uq_cti_user_roles_tenant_user');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cti_user_roles');
    }
};
