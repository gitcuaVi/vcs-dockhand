<?php

declare(strict_types=1);

namespace App\Services\PbxAdmin;

use Illuminate\Support\Facades\Log;

/**
 * Finding N2 (review DH01 vòng 2): connector server (tổng đài) Admin tenant được chọn do người vận hành cấp trong env,
 * không còn là toàn bộ tổng đài của mọi tenant.
 *
 * CTI_TENANT_CONNECTORS=<mã tenant>=<connector>[|<connector>...][,<mã tenant>=...]
 *   ví dụ: 1=voice_server_1,2=voice_server_2|voice_server_3
 * - Tenant chưa khai báo: chỉ có connector đang dùng (cột groups.connector_server), Admin không chuyển sang tổng đài khác.
 * - Tên không phải connector có thật (voice_server_* trong cấu hình, server_configs) bị bỏ qua và ghi cảnh báo.
 * - CTI_CONNECTOR_TENANT_EDIT=true (rào chặn khẩn): quay về danh sách đầy đủ như trước.
 */
final class TenantConnectorPolicy
{
    private const ENTRY_PATTERN = '/^(\d+)=([A-Za-z0-9_.\-]+(?:\|[A-Za-z0-9_.\-]+)*)$/';

    /** @var array<string, true> cảnh báo đã ghi trong tiến trình (tránh lặp mỗi lần đọc màn Tenant) */
    private static array $warned = [];

    /**
     * @return array{0: array<int, array<int, string>>, 1: array<int, string>} [mã tenant => connector, các mục sai cú pháp]
     */
    public static function parse(string $raw): array
    {
        $byTenant = [];
        $errors = [];
        foreach (explode(',', $raw) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (preg_match(self::ENTRY_PATTERN, $entry, $m) !== 1) {
                $errors[] = $entry;

                continue;
            }
            $byTenant[(int) $m[1]] = array_values(array_unique([...($byTenant[(int) $m[1]] ?? []), ...explode('|', $m[2])]));
        }

        return [$byTenant, $errors];
    }

    /**
     * Mục sai cú pháp của CTI_TENANT_CONNECTORS (để ghi log lúc khởi động).
     *
     * @return array<int, string>
     */
    public static function configurationErrors(): array
    {
        return self::parse((string) config('cti_auth.tenant_connectors', ''))[1];
    }

    /**
     * Connector Admin của tenant được chọn.
     *
     * @param  array<int, string>  $known  connector có thật trong hệ thống
     * @return array<int, string>
     */
    public static function allowedFor(int $tenantId, array $known, string $current): array
    {
        if (config('cti_auth.connector_tenant_edit')) {
            return array_values(array_unique(array_filter([...$known, $current], static fn (string $name): bool => $name !== '')));
        }

        $configured = self::parse((string) config('cti_auth.tenant_connectors', ''))[0][$tenantId] ?? [];
        $allowed = array_values(array_intersect($configured, $known));
        foreach (array_diff($configured, $known) as $unknown) {
            self::warnOnce("Tenant {$tenantId}: connector '{$unknown}' trong CTI_TENANT_CONNECTORS không có thật, bỏ qua");
        }
        if ($current !== '') {
            $allowed[] = $current;
        }

        return array_values(array_unique($allowed));
    }

    private static function warnOnce(string $message): void
    {
        if (isset(self::$warned[$message])) {
            return;
        }
        self::$warned[$message] = true;
        Log::warning('[TenantConnectorPolicy] '.$message);
    }
}
