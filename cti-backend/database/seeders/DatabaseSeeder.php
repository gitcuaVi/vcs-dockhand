<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Dữ liệu cấu hình mặc định cho môi trường mới: `php artisan db:seed --force`.
 * Chạy lại nhiều lần không tạo trùng và không ghi đè cấu hình đã chỉnh.
 * Ca trực báo cáo (cti_report_shifts) không seed: tenant chưa cấu hình ca thì gộp Ticket nhỡ theo ngày.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            CtiRoleSeeder::class,
            CtiAuxReasonSeeder::class,
        ]);
    }
}
