<?php

declare(strict_types=1);

namespace App\Services\CtiAuth;

/**
 * Kiểm tra định dạng các tham số đi vào route CTI (allowlist theo tên trường).
 * Mục đích: chặn chuỗi SQL injection đi vào các câu SQL nối chuỗi trong code Mitek,
 * và chặn domain giả mạo khiến backend gửi Freshdesk API key ra ngoài.
 */
final class CtiInputRules
{
    public const PATTERN_EXTENSION = '/^[0-9]{1,10}$/';

    public const PATTERN_PHONE = '/^\+?[0-9]{1,20}$/';

    public const PATTERN_QUEUE = '/^[A-Za-z0-9_-]{1,64}$/';

    public const PATTERN_UNIQUEID = '/^[0-9]{1,20}(\.[0-9]{1,10})?$/';

    public const PATTERN_FRESHDESK_DOMAIN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.freshdesk\.com$/i';

    public const FIELD_PATTERNS = [
        'extension' => self::PATTERN_EXTENSION,
        'ext' => self::PATTERN_EXTENSION,
        'agent_ext' => self::PATTERN_EXTENSION,
        'supervisor_ext' => self::PATTERN_EXTENSION,
        'phone' => self::PATTERN_PHONE,
        'mobile' => self::PATTERN_PHONE,
        'did' => self::PATTERN_PHONE,
        'queue' => self::PATTERN_QUEUE,
        'queue_id' => self::PATTERN_QUEUE,
        'queueId' => self::PATTERN_QUEUE,
        'call_uniqueid' => self::PATTERN_UNIQUEID,
        'uniqueid' => self::PATTERN_UNIQUEID,
        'linkedid' => self::PATTERN_UNIQUEID,
        'domain' => self::PATTERN_FRESHDESK_DOMAIN,
        'freshdesk_domain' => self::PATTERN_FRESHDESK_DOMAIN,
    ];

    /** Credential Freshdesk client không được tự gửi lên: backend chỉ dùng key lưu trong DB. */
    public const CLIENT_CREDENTIAL_KEYS = ['api_key', 'apiKey', 'freshdesk_api_key'];

    public const DOMAIN_FIELDS = ['domain', 'freshdesk_domain'];

    /**
     * @param  array<string, mixed>  $input
     * @param  array<int, string>  $allowedCustomDomains  tên miền riêng của Freshdesk (CNAME) được phép thêm
     * @return string|null tên trường đầu tiên sai định dạng, null nếu hợp lệ
     */
    public static function firstViolation(array $input, array $allowedCustomDomains = []): ?string
    {
        $customDomains = array_map('strtolower', $allowedCustomDomains);
        foreach (self::FIELD_PATTERNS as $field => $pattern) {
            if (! array_key_exists($field, $input)) {
                continue;
            }
            $value = $input[$field];
            $isAllowedCustomDomain = in_array($field, self::DOMAIN_FIELDS, true)
                && is_string($value) && in_array(strtolower($value), $customDomains, true);
            if (! $isAllowedCustomDomain && ! self::matches($value, $pattern)) {
                return $field;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function stripClientCredentials(array $input): array
    {
        return array_diff_key($input, array_flip(self::CLIENT_CREDENTIAL_KEYS));
    }

    private static function matches(mixed $value, string $pattern): bool
    {
        if ($value === null || $value === '') {
            return true;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_array($item) || ! self::matches($item, $pattern)) {
                    return false;
                }
            }

            return true;
        }
        if (! is_scalar($value)) {
            return false;
        }

        return preg_match($pattern, (string) $value) === 1;
    }
}
