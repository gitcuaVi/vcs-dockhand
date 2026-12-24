<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Đọc tên file ghi âm của tổng đài, ví dụ 20261224-101500-1795000001.11-in-2999-0901234567.wav
 * (FreePBX đời cũ để ngày giờ và mã cuộc gọi ở cuối: external-2000-0901234567-20261224-101500-1795000001.11.wav).
 */
final class RecordingName
{
    /**
     * Mã cuộc gọi trong tên file (hoặc URL), null nếu tên không có mã.
     * Bản OGG được đặt tên theo mã này: Lịch sử, Báo cáo, Private Note và lệnh cti:recordings-archive cùng trỏ tới một file.
     */
    public static function callId(string $recording): ?string
    {
        return preg_match('/\d{9,12}\.\d+/', basename($recording), $m) === 1 ? $m[0] : null;
    }

    /** Thư mục ngày "YYYY/MM/DD/" mà tổng đài cất file, null nếu tên không có ngày giờ */
    public static function dateFolder(string $recording): ?string
    {
        $pattern = '/(?:^|-)(20\d{2})(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])-\d{6}-/';

        return preg_match($pattern, basename($recording), $m) === 1 ? "{$m[1]}/{$m[2]}/{$m[3]}/" : null;
    }
}
