<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finding A1 (phần 1) review DH01: app key riêng của từng tenant (header X-CTI-App-Key khi đăng nhập).
 * Chỉ lưu SHA-256 của key; key gốc chỉ in ra một lần lúc cấp (lệnh cti:tenant-app-key).
 * Key trong .env (CTI_APP_KEY) không nằm ở bảng này: là key của tenant đầu tiên / CTI_APP_KEY_TENANT.
 */
return new class extends Migration
{
    private const TABLE = 'cti_tenant_app_keys';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }
        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->unique()->comment('groups.id');
            $table->char('key_hash', 64)->unique()->comment('SHA-256 của app key');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
