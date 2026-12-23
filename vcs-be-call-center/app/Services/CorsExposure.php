<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Finding N14: CORS_ALLOWED_ORIGINS để trống thì API cho mọi website gọi từ trình duyệt. Không tự chặn được (app Freshdesk chạy
 * trong iframe ở domain riêng, chặn nhầm là app ngừng hoạt động) nên nhắc người vận hành trong log.
 */
final class CorsExposure
{
    private const REMINDER_KEY = 'cors:open_to_all_warned';

    public static function isOpenToAll(): bool
    {
        return in_array('*', (array) config('cors.allowed_origins'), true);
    }

    /** Gọi ở mọi request web (AppServiceProvider::boot): mỗi ngày chỉ nhắc một lần, tính từ lúc container khởi động */
    public static function remindOncePerDay(): void
    {
        try {
            $isFirstToday = Cache::add(self::REMINDER_KEY, true, now()->addDay());
        } catch (Throwable) {
            return; // bộ nhớ đệm hỏng đã có lỗi riêng ở middleware xác thực, lời nhắc không được làm hỏng request
        }
        if ($isFirstToday) {
            Log::warning('[CORS] CORS_ALLOWED_ORIGINS chưa khai báo: mọi website đều gọi được API từ trình duyệt. Khai domain của iframe app Freshdesk (F12 > Network > Origin), phân tách bằng dấu phẩy.');
        }
    }
}
