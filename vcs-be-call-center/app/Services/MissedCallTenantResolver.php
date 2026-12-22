<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\MitekNative\SharedTables;

/**
 * Xác định tenant của cuộc nhỡ cho lệnh chạy nền (finding N4). CDR của tổng đài không có tenant, nên tenant được suy ra từ
 * cấu hình: hàng đợi (group_hotline.queues) hoặc số hotline (group_hotline.hotline_number) của từng tenant.
 *
 * - Chỉ có 1 tenant dùng hàng đợi: dùng tenant đó (không cần so khớp).
 * - Từ 2 tenant: số hàng đợi / hotline phải khớp đúng 1 tenant, khớp 0 hoặc nhiều tenant thì không xác định (null).
 * - Chưa tenant nào publish hàng đợi: chỉ xác định được khi cả hệ thống có đúng 1 tenant, không lấy tạm tenant đầu tiên.
 */
final class MissedCallTenantResolver
{
    /**
     * Tenant đang dùng hàng đợi: có dòng group_hotline đã publish và có số hàng đợi (nhóm thử nghiệm bỏ quên không tính)
     *
     * @return int[]
     */
    public static function publishedTenantIds(): array
    {
        return SharedTables::table('group_hotline')
            ->where('status', 'publish')
            ->whereNotNull('queues')
            ->where('queues', '<>', '')
            ->distinct()
            ->pluck('groupId')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Tenant của một cuộc nhỡ theo số hàng đợi (dst trong CDR); null nếu không xác định được đúng 1 tenant
     */
    public static function resolve(string $queue): ?int
    {
        $queue = trim($queue);
        $tenantIds = self::publishedTenantIds();
        if (count($tenantIds) === 1) {
            return $tenantIds[0];
        }
        if ($tenantIds === []) {
            return self::onlyTenant();
        }
        if ($queue === '') {
            return null;
        }

        $matched = [];
        foreach (SharedTables::table('group_hotline')->where('status', 'publish')->get(['groupId', 'queues', 'hotline_number']) as $row) {
            $numbers = [...self::numbersFromColumn($row->queues ?? null), ...self::numbersFromColumn($row->hotline_number ?? null)];
            if (in_array($queue, $numbers, true)) {
                $matched[(int) $row->groupId] = true;
            }
        }

        return count($matched) === 1 ? array_key_first($matched) : null;
    }

    /** Tenant duy nhất của hệ thống; null khi chưa có tenant hoặc có từ 2 tenant */
    public static function onlyTenant(): ?int
    {
        $ids = SharedTables::table('groups')->limit(2)->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    /**
     * Danh sách số trong một cột của tenant: JSON (["0281234"]) hoặc chuỗi cách nhau bằng dấu phẩy / khoảng trắng.
     *
     * @return array<int, string>
     */
    public static function numbersFromColumn(mixed $raw): array
    {
        $text = trim((string) $raw);
        if ($text === '') {
            return [];
        }
        $decoded = json_decode($text, true);
        $items = is_array($decoded) ? $decoded : (preg_split('/[\s,;]+/', $text) ?: []);

        return array_values(array_filter(array_map(static fn ($value): string => trim((string) $value), $items), static fn (string $value): bool => $value !== ''));
    }
}
