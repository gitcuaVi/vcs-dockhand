<?php

declare(strict_types=1);

namespace App\Services\PbxAdmin;

use App\Services\CtiAuth\CtiInputRules;

/**
 * Kiểm tra dữ liệu tab "Tenant & Kết nối" (tài liệu 39 mục 4.2). Mỗi hàm trả [dữ liệu đã chuẩn hoá, danh sách lỗi].
 * Tên trường tránh `api_key` / `domain` vì CtiInputGuard gỡ / ép định dạng 2 tên này cho mọi request.
 */
final class TenantInputRules
{
    public const NUMBER_PATTERN = '/^[0-9]{3,15}$/';

    public const CONTEXT_PATTERN = '/^[A-Za-z0-9_.-]{1,100}$/';

    public const HOST_PATTERN = '/^(?=.{1,253}$)([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)*[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/';

    public const SIP_TRANSPORTS = ['udp', 'tcp', 'tls'];

    public const SIP_WSS_TRANSPORTS = ['ws', 'wss'];

    private const NAME_MAX_LENGTH = 255;

    /**
     * @param  array<string, mixed>  $in
     * @param  array<int, string>  $connectors  giá trị connector_server hợp lệ
     * @return array{0: array<string, mixed>, 1: array<int, string>}
     */
    public static function general(array $in, array $connectors): array
    {
        $errors = [];
        $name = trim(strip_tags((string) ($in['group_name'] ?? '')));
        if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            $errors[] = 'Tên tenant bắt buộc, tối đa '.self::NAME_MAX_LENGTH.' ký tự.';
        }
        [$fixed, $fixedError] = self::numberList($in['fixed_number'] ?? [], 'Số gọi vào');
        $errors = array_merge($errors, array_filter([$fixedError]));

        $voiceMail = trim((string) ($in['voice_mail_context'] ?? ''));
        if ($voiceMail !== '' && preg_match(self::CONTEXT_PATTERN, $voiceMail) !== 1) {
            $errors[] = 'Voice mail context chỉ gồm chữ, số, dấu _ . - (tối đa 100 ký tự).';
        }
        $connector = trim((string) ($in['connector_server'] ?? ''));
        if (! in_array($connector, $connectors, true)) {
            $errors[] = 'Connector server phải là một trong: '.implode(', ', $connectors).'.';
        }
        $recording = trim((string) ($in['recording_url'] ?? ''));
        if ($recording !== '' && ! self::isHttpUrl($recording)) {
            $errors[] = 'Địa chỉ máy chủ ghi âm phải là URL http / https.';
        }

        return [[
            'groupName' => $name,
            'fixed_number' => $fixed,
            'voice_mail_context' => $voiceMail,
            'connector_server' => $connector,
            'recording_url' => $recording === '' ? '' : rtrim($recording, '/').'/',
        ], $errors];
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array{0: array<string, string>, 1: array<int, string>}
     */
    public static function sip(array $in): array
    {
        $sip = [
            'domain' => strtolower(trim((string) ($in['sip_domain'] ?? ''))),
            'port' => trim((string) ($in['port'] ?? '')),
            'proxy' => strtolower(trim((string) ($in['proxy'] ?? ''))),
            'transports' => strtolower(trim((string) ($in['transports'] ?? ''))),
            'port_wss' => trim((string) ($in['port_wss'] ?? '')),
            'transports_wss' => strtolower(trim((string) ($in['transports_wss'] ?? ''))),
        ];
        $errors = [];
        foreach (['domain' => 'Domain SIP', 'proxy' => 'Proxy SIP'] as $key => $label) {
            if (preg_match(self::HOST_PATTERN, $sip[$key]) !== 1) {
                $errors[] = "{$label} không hợp lệ (tên miền hoặc IP).";
            }
        }
        foreach (['port' => 'Port', 'port_wss' => 'Port WSS'] as $key => $label) {
            if (! ctype_digit($sip[$key]) || (int) $sip[$key] < 1 || (int) $sip[$key] > 65535) {
                $errors[] = "{$label} phải là số từ 1 đến 65535.";
            }
        }
        if (! in_array($sip['transports'], self::SIP_TRANSPORTS, true)) {
            $errors[] = 'Transports phải là '.implode(' / ', self::SIP_TRANSPORTS).'.';
        }
        if (! in_array($sip['transports_wss'], self::SIP_WSS_TRANSPORTS, true)) {
            $errors[] = 'Transports WSS phải là '.implode(' / ', self::SIP_WSS_TRANSPORTS).'.';
        }

        return [$sip, $errors];
    }

    /**
     * @param  array<string, mixed>  $in
     * @param  array<int, string>  $customDomains  tên miền riêng Freshdesk được phép (CTI_FRESHDESK_CUSTOM_DOMAINS)
     * @return array{0: array{domain: string, token: string}, 1: array<int, string>}
     */
    public static function freshdesk(array $in, array $customDomains): array
    {
        $domain = strtolower((string) preg_replace('#^https?://#i', '', rtrim(trim((string) ($in['freshdesk_domain'] ?? '')), '/')));
        $token = trim((string) ($in['freshdesk_token'] ?? ''));
        $errors = [];
        $allowed = preg_match(CtiInputRules::PATTERN_FRESHDESK_DOMAIN, $domain) === 1
            || in_array($domain, array_map('strtolower', $customDomains), true);
        if (! $allowed) {
            $errors[] = 'Domain Freshdesk phải có dạng <tên>.freshdesk.com (hoặc tên miền riêng đã đăng ký với quản trị hệ thống).';
        }
        if ($token !== '' && preg_match('/^[A-Za-z0-9]{10,64}$/', $token) !== 1) {
            $errors[] = 'API key Freshdesk không đúng định dạng.';
        }

        return [['domain' => $domain, 'token' => $token], $errors];
    }

    /**
     * @param  array<string, mixed>  $in
     * @param  array<int, string>  $knownEvents
     * @param  array<int, string>  $trustedHosts  host người vận hành cho phép (CTI_WEBHOOK_HOSTS), được miễn kiểm tra https và địa chỉ nội bộ
     * @param  bool  $strict  false (CTI_WEBHOOK_STRICT=false, rào chặn khẩn) = chỉ kiểm http / https như trước
     * @return array{0: array{url: string, events: array<int, string>}, 1: array<int, string>}
     */
    public static function webhook(array $in, array $knownEvents, array $trustedHosts = [], bool $strict = true): array
    {
        $url = trim((string) ($in['url'] ?? ''));
        $events = is_array($in['events'] ?? null) ? array_values(array_unique(array_map('strval', $in['events']))) : [];
        $errors = [];
        if ($url !== '' && ! self::isHttpUrl($url)) {
            $errors[] = 'URL webhook phải là http / https.';
        } elseif ($url !== '' && $strict && ($urlError = self::webhookUrlError($url, $trustedHosts)) !== null) {
            $errors[] = $urlError;
        }
        if ($unknown = array_diff($events, $knownEvents)) {
            $errors[] = 'Sự kiện không hợp lệ: '.implode(', ', $unknown).'.';
        }
        if ($url !== '' && $events === []) {
            $errors[] = 'Cần chọn ít nhất 1 sự kiện cuộc gọi.';
        }

        return [['url' => $url, 'events' => array_values(array_intersect($knownEvents, $events))], $errors];
    }

    public static function isHttpUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $url) === 1;
    }

    /**
     * Finding N2: micti gọi URL webhook từ trong mạng nội bộ, nên URL do Admin tenant nhập không được trỏ vào máy nội bộ (SSRF).
     * Phải là https, tên miền hoặc địa chỉ IP công cộng; không chứa tài khoản (user@host), không localhost / tên máy nội bộ (không có dấu chấm,
     * đuôi .local / .internal), không IP loopback / mạng riêng / link-local, không dạng IP viết lạ (số thập phân, hệ 16). Host trong
     * $trustedHosts do người vận hành đặt thì được miễn. Chưa phân giải DNS: tên miền công cộng trỏ về IP nội bộ vẫn lọt.
     *
     * @param  array<int, string>  $trustedHosts
     * @return string|null thông báo lỗi, null nếu hợp lệ
     */
    public static function webhookUrlError(string $url, array $trustedHosts = []): ?string
    {
        $parts = parse_url($url);
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return 'URL webhook không hợp lệ (không dùng tài khoản trong URL).';
        }
        if (in_array($host, array_map('strtolower', $trustedHosts), true)) {
            return null;
        }
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return 'URL webhook phải dùng https.';
        }

        return self::isPublicHost($host) ? null : 'URL webhook không được trỏ tới địa chỉ nội bộ.';
    }

    private static function isPublicHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        $internalSuffix = preg_match('/\.(local|localhost|internal|lan|home|localdomain|intranet)$/', $host) === 1;
        $isName = preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $host) === 1;
        // Nhãn cuối phải có chữ cái: loại 2130706433, 0x7f.1, 0177.0.0.1... (cách viết lạ của IP)
        $lastLabel = $isName ? substr($host, (int) strrpos($host, '.') + 1) : '';

        return $isName && ! $internalSuffix && preg_match('/[a-z]/', $lastLabel) === 1;
    }

    /**
     * @return array{0: array<int, string>, 1: string|null}
     */
    private static function numberList(mixed $raw, string $label): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[\s,;]+/', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [[], "{$label} phải là danh sách số."];
        }
        $values = array_values(array_unique(array_filter(array_map(static fn ($v): string => trim((string) $v), $raw), 'strlen')));
        foreach ($values as $v) {
            if (preg_match(self::NUMBER_PATTERN, $v) !== 1) {
                return [[], "{$label} '{$v}' không hợp lệ (3–15 chữ số)."];
            }
        }

        return [$values, null];
    }
}
