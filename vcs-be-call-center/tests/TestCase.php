<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Chốt an toàn: test dùng RefreshDatabase (xóa và tạo lại bảng). Nếu biến môi trường của container
     * (ví dụ chạy trên server) đè cấu hình phpunit.xml và trỏ DB thật, dừng ngay khi vừa dựng ứng dụng,
     * TRƯỚC khi RefreshDatabase kịp chạy.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $default = (string) $app['config']->get('database.default');
        $database = (string) $app['config']->get("database.connections.{$default}.database");
        if ($default !== 'sqlite' || $database !== ':memory:') {
            throw new RuntimeException(
                "Từ chối chạy test: DB đang là [{$default}] {$database}, chỉ cho phép SQLite :memory:. "
                .'Không chạy test trong container có biến môi trường DB của hệ thống thật.'
            );
        }

        return $app;
    }
}
