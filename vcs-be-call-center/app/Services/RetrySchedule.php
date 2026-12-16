<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Lịch thử lại dùng chung cho Private Note ghi âm (RecordingNoteRetry) và Ticket cuộc nhỡ (MissedTicketRetryTracker).
 *
 * 6 lần thử lại sau lần đầu lỗi, giãn cách tăng dần (gần nhân đôi mỗi lần), tổng khoảng 31 phút 30 giây.
 * Lệnh cron chạy mỗi phút nên lần thử thực tế có thể trễ tối đa 1 phút so với mốc hẹn.
 */
final class RetrySchedule
{
    /** Số lần thử lại sau lần đầu lỗi */
    public const MAX_RETRIES = 6;

    /** Chờ trước lần thử lại thứ 1..6 (giây); số lần đã lỗi vượt mảng thì dùng phần tử cuối */
    public const DELAYS_SECONDS = [30, 60, 120, 240, 480, 960];

    /** Trần thời gian chờ khi Freshdesk giới hạn (429), cùng trần của FreshdeskApi */
    public const MAX_RATE_LIMIT_WAIT_SECONDS = 600;

    /** Giây phải chờ trước lần thử lại kế tiếp, khi đã có $failedAttempts lần lỗi (0 = ngay sau lần đầu lỗi) */
    public static function delayAfter(int $failedAttempts): int
    {
        $delays = self::DELAYS_SECONDS;

        return $delays[max(0, min($failedAttempts, count($delays) - 1))];
    }

    /** Giờ hẹn thử lại dạng datetime của cơ sở dữ liệu */
    public static function nextAt(int $failedAttempts, int $now): string
    {
        return date('Y-m-d H:i:s', $now + self::delayAfter($failedAttempts));
    }

    /** Thời gian hoãn khi Freshdesk giới hạn: theo Retry-After, tối thiểu 1 giây, tối đa MAX_RATE_LIMIT_WAIT_SECONDS */
    public static function rateLimitWait(int $retryAfterSeconds): int
    {
        return max(1, min($retryAfterSeconds, self::MAX_RATE_LIMIT_WAIT_SECONDS));
    }
}
