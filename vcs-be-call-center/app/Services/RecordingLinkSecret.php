<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Khoá tạo mã kiểm tra trong tên file ghi âm (finding A2 review DH01).
 *
 * Link ghi âm nằm trong Private Note nên công khai; mã kiểm tra (HMAC theo khoá này) làm link không đoán được từ mã cuộc gọi.
 * - Khoá riêng RECORDING_LINK_SECRET là bắt buộc (tối thiểu MIN_LENGTH ký tự), không dùng chung APP_KEY.
 * - Công tắc RECORDING_LINK_SECRET_REQUIRED=false (rào chặn khẩn): thiếu khoá thì quay về APP_KEY như trước và ghi cảnh báo.
 * - Đổi khoá: mã kiểm tra của file cũ được kiểm bằng khoá cũ (RECORDING_LINK_SECRET_PREVIOUS, không đặt thì APP_KEY, là khoá
 *   mọi bản trước đây đang dùng) để lệnh cti:recordings-secure-links đổi tên file sang mã mới.
 */
final class RecordingLinkSecret
{
    public const MIN_LENGTH = 16;

    private static bool $fallbackWarned = false;

    public static function isConfigured(): bool
    {
        return strlen((string) config('app.recording_link_secret')) >= self::MIN_LENGTH;
    }

    public static function isRequired(): bool
    {
        return (bool) config('app.recording_link_secret_required', true);
    }

    /**
     * Khoá đang dùng để tạo tên file mới.
     *
     * @throws RuntimeException khi bắt buộc mà chưa đặt khoá (hoặc khoá quá ngắn)
     */
    public static function current(): string
    {
        if (self::isConfigured()) {
            return (string) config('app.recording_link_secret');
        }
        if (self::isRequired()) {
            throw new RuntimeException('Chưa đặt RECORDING_LINK_SECRET (tối thiểu '.self::MIN_LENGTH.' ký tự): không tạo được link ghi âm an toàn');
        }
        if (! self::$fallbackWarned) {
            self::$fallbackWarned = true;
            Log::warning('[RecordingLinkSecret] RECORDING_LINK_SECRET chưa đặt, đang dùng APP_KEY (RECORDING_LINK_SECRET_REQUIRED=false)');
        }

        return (string) config('app.key');
    }

    /**
     * Các khoá cũ có thể đã tạo mã kiểm tra của file hiện có (khác khoá hiện tại).
     *
     * @return array<int, string>
     */
    public static function previous(): array
    {
        $candidates = array_filter([
            (string) config('app.recording_link_previous_secret'),
            (string) config('app.key'),
        ], static fn (string $secret): bool => $secret !== '');

        $current = self::isConfigured() ? (string) config('app.recording_link_secret') : (string) config('app.key');

        return array_values(array_unique(array_filter($candidates, static fn (string $secret): bool => $secret !== $current)));
    }

    public static function tag(string $safeCallId, string $secret): string
    {
        return substr(hash_hmac('sha256', 'recording:'.$safeCallId, $secret), 0, RecordingConverter::LINK_TAG_LENGTH);
    }

    /** Cho test: đặt lại cờ cảnh báo một lần */
    public static function resetWarning(): void
    {
        self::$fallbackWarned = false;
    }
}
