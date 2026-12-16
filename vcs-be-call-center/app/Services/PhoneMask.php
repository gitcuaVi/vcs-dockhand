<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Che số điện thoại của khách trong log (finding N11): chỉ giữ 3 số cuối, ví dụ 0901234567 -> *******567.
 * Công tắc quay lui CTI_LOG_MASK_PHONE=false: trả nguyên số như trước.
 */
final class PhoneMask
{
    private const VISIBLE_DIGITS = 3;

    private const MIN_DIGITS = 9;

    private const MAX_DIGITS = 15;

    /** Số điện thoại 9 đến 15 chữ số (có thể có + đầu), không dính vào dãy số khác hay mã cuộc gọi dạng 1733812345.123 */
    private const PHONE_IN_TEXT = '/(?<![0-9.])(\+?)([0-9]{9,15})(?![0-9]|\.[0-9])/';

    public static function enabled(): bool
    {
        return (bool) config('app.log_mask_phone', true);
    }

    /**
     * Che một số điện thoại; số quá ngắn (không đủ để nhận ra) che toàn bộ.
     * $force = true: che bất kể công tắc CTI_LOG_MASK_PHONE (dành cho API trả dữ liệu ra ngoài máy chủ).
     */
    public static function mask(?string $phone, bool $force = false): string
    {
        $phone = (string) $phone;
        if ($phone === '' || (! $force && ! self::enabled())) {
            return $phone;
        }
        $prefix = str_starts_with($phone, '+') ? '+' : '';
        $digits = ltrim($phone, '+');
        $length = strlen($digits);
        if ($length <= self::VISIBLE_DIGITS) {
            return $prefix.str_repeat('*', $length);
        }

        return $prefix.str_repeat('*', $length - self::VISIBLE_DIGITS).substr($digits, -self::VISIBLE_DIGITS);
    }

    /**
     * Che mọi số điện thoại nằm trong một đoạn văn bản (ví dụ JSON gửi / nhận Freshdesk đưa vào log).
     * $force = true: che bất kể công tắc CTI_LOG_MASK_PHONE.
     */
    public static function scrub(string $text, bool $force = false): string
    {
        if ($text === '' || (! $force && ! self::enabled())) {
            return $text;
        }

        return (string) preg_replace_callback(
            self::PHONE_IN_TEXT,
            static fn (array $m): string => self::mask($m[1].$m[2], true),
            $text
        );
    }
}
