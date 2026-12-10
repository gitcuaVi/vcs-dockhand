<?php

declare(strict_types=1);

namespace App\Services\Freshdesk;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * API key Freshdesk của tenant trong groups.config (finding N12 review DH01 vòng 2).
 *
 * Chỉ giá trị `api_key` được mã hóa (dạng `enc:v1:<chuỗi mã hóa bằng APP_KEY>`), cả cột `config` vẫn là JSON hợp lệ:
 * micti cũng đọc cột này và chạy JSON.parse trên nó. Mọi nơi trong cti-backend đọc key đều đi qua lớp này;
 * giá trị chưa mã hóa (dữ liệu cũ) vẫn đọc được, nên mã chạy được trước và sau khi mã hóa dữ liệu bằng lệnh cti:freshdesk-keys.
 * Công tắc quay lui CTI_ENCRYPT_FRESHDESK_KEY=false: lần lưu sau ghi key dạng rõ như trước.
 */
final class FreshdeskKey
{
    public const PREFIX = 'enc:v1:';

    /** Vị trí key trong groups.config (Mitek ghi nhiều kiểu); thứ tự là thứ tự ưu tiên khi đọc */
    private const PATHS = [['api_key'], ['freshdesk', 'api_key'], ['freshdesk', 'apiKey']];

    private const DECRYPT_ALERT_KEY = 'fd-key:decrypt-failed';

    private const DECRYPT_ALERT_SECONDS = 300;

    /** Lưu key mới ở dạng mã hóa (CTI_ENCRYPT_FRESHDESK_KEY, mặc định bật) */
    public static function encryptionEnabled(): bool
    {
        return (bool) config('app.encrypt_freshdesk_key', true);
    }

    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }

    /** Mã hóa một key; rỗng hoặc đã mã hóa thì giữ nguyên */
    public static function encrypt(string $plain): string
    {
        if ($plain === '' || self::isEncrypted($plain)) {
            return $plain;
        }

        return self::PREFIX.Crypt::encryptString($plain);
    }

    /** Giải mã; null nếu không giải mã được (APP_KEY đã đổi hoặc dữ liệu hỏng). Giá trị chưa mã hóa trả nguyên */
    public static function tryDecrypt(string $stored): ?string
    {
        if (! self::isEncrypted($stored)) {
            return $stored;
        }
        try {
            return Crypt::decryptString(substr($stored, strlen(self::PREFIX)));
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * Key để gọi Freshdesk (rỗng nếu chưa có hoặc không giải mã được; lỗi giải mã ghi log ERROR, 5 phút một lần)
     */
    public static function decrypt(string $stored): string
    {
        $plain = self::tryDecrypt($stored);
        if ($plain !== null) {
            return $plain;
        }
        if (Cache::add(self::DECRYPT_ALERT_KEY, 1, self::DECRYPT_ALERT_SECONDS)) {
            Log::error('[FreshdeskKey] Không giải mã được API key Freshdesk của tenant: APP_KEY có thể đã bị đổi. Nhập lại API key ở Cài đặt > Tenant & Kết nối.');
        }

        return '';
    }

    /**
     * API key (đã giải mã) trong groups.config đã decode, theo đúng thứ tự ưu tiên của mã cũ; rỗng nếu không có.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): string
    {
        foreach (self::PATHS as $path) {
            $value = self::get($config, $path);
            if (is_string($value) && $value !== '') {
                return self::decrypt($value);
            }
        }

        return '';
    }

    /**
     * Mã hóa hoặc giải mã MỌI vị trí có key trong config (các trường khác giữ nguyên).
     *
     * @param  array<string, mixed>  $config
     * @return array{config: array<string, mixed>, changed: int, failed: int}
     */
    public static function convert(array $config, bool $encrypt): array
    {
        $changed = 0;
        $failed = 0;
        foreach (self::PATHS as $path) {
            $value = self::get($config, $path);
            if (! is_string($value) || $value === '') {
                continue;
            }
            $new = $encrypt ? self::encrypt($value) : self::tryDecrypt($value);
            if ($new === null) {
                $failed++;

                continue;
            }
            if ($new !== $value) {
                $config = self::set($config, $path, $new);
                $changed++;
            }
        }

        return ['config' => $config, 'changed' => $changed, 'failed' => $failed];
    }

    /**
     * Thay mọi giá trị key bằng $mask (dùng cho nhật ký thay đổi và nơi hiển thị).
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function mask(array $config, string $mask): array
    {
        foreach (self::PATHS as $path) {
            if (self::get($config, $path) !== null) {
                $config = self::set($config, $path, $mask);
            }
        }

        return $config;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<int, string>  $path
     */
    private static function get(array $config, array $path): mixed
    {
        $node = $config;
        foreach ($path as $key) {
            if (! is_array($node) || ! array_key_exists($key, $node)) {
                return null;
            }
            $node = $node[$key];
        }

        return $node;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<int, string>  $path
     * @return array<string, mixed>
     */
    private static function set(array $config, array $path, string $value): array
    {
        $key = array_shift($path);
        if ($path === []) {
            $config[$key] = $value;

            return $config;
        }
        $config[$key] = self::set((array) $config[$key], $path, $value);

        return $config;
    }
}
