<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Đọc đuôi log cảnh báo thử lại (kênh missed_ticket_alerts, mỗi ngày một file) để xem qua API khi không vào được máy chủ.
 *
 * Log không có cột tenant nên chỉ giữ các dòng nhắc tới mã cuộc gọi của tenant đang xem; số điện thoại được che.
 */
final class MissedTicketAlertLog
{
    /** Chỉ đọc phần cuối mỗi file (byte), log một ngày có thể lớn */
    private const TAIL_BYTES = 524288;

    /** Số file (ngày) gần nhất tối đa được đọc */
    private const MAX_FILES = 3;

    /** Mã cuộc gọi Asterisk dạng 1796024099.4548 */
    private const CALL_ID_IN_TEXT = '/\d{6,}\.\d+/';

    /**
     * @param  array<int, string>  $callIds  mã cuộc gọi của tenant (từ RetryStatusReport::callIds)
     * @return array<int, string> tối đa $maxLines dòng mới nhất, theo thứ tự thời gian
     */
    public static function tail(array $callIds, int $maxLines): array
    {
        if ($callIds === [] || $maxLines < 1) {
            return [];
        }
        $wanted = array_flip($callIds);
        $newestFirst = [];

        foreach (self::files() as $file) {
            foreach (array_reverse(self::lastLines($file)) as $line) {
                if (self::mentionsAny($line, $wanted)) {
                    $newestFirst[] = PhoneMask::scrub($line, true);
                    if (count($newestFirst) >= $maxLines) {
                        break 2;
                    }
                }
            }
        }

        return array_reverse($newestFirst);
    }

    /**
     * File log của kênh, ngày mới nhất trước
     *
     * @return array<int, string>
     */
    private static function files(): array
    {
        $path = (string) config('logging.channels.'.MissedTicketRetryTracker::LOG_CHANNEL.'.path', '');
        if ($path === '') {
            return [];
        }
        $info = pathinfo($path);
        $files = glob($info['dirname'].DIRECTORY_SEPARATOR.$info['filename'].'-*.'.($info['extension'] ?? 'log')) ?: [];
        rsort($files);

        return array_slice($files, 0, self::MAX_FILES);
    }

    /**
     * @return array<int, string>
     */
    private static function lastLines(string $file): array
    {
        $size = @filesize($file);
        $handle = $size === false ? false : @fopen($file, 'rb');
        if ($handle === false) {
            return [];
        }
        $offset = max(0, $size - self::TAIL_BYTES);
        fseek($handle, $offset);
        $text = (string) stream_get_contents($handle);
        fclose($handle);

        $lines = preg_split('/\r?\n/', $text) ?: [];
        if ($offset > 0) {
            array_shift($lines); // dòng đầu có thể bị cắt giữa chừng
        }

        return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    /**
     * @param  array<string, int>  $wanted  mã cuộc gọi => chỉ số
     */
    private static function mentionsAny(string $line, array $wanted): bool
    {
        if (preg_match_all(self::CALL_ID_IN_TEXT, $line, $matches) < 1) {
            return false;
        }
        foreach ($matches[0] as $id) {
            if (isset($wanted[$id])) {
                return true;
            }
        }

        return false;
    }
}
