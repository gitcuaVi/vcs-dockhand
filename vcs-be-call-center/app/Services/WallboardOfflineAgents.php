<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Wallboard "Nhân viên đang trực": danh sách lấy từ thành viên hàng đợi trên tổng đài (AMI). Agent bấm "Rời hết"
 * (hoặc chưa vào hàng đợi nào) không còn là thành viên nên biến mất khỏi danh sách, tab "Ngoại tuyến" không tăng
 * (QA 11/12/2026). Hàm này thêm các Agent đã được gán máy nhánh nhưng không là thành viên hàng đợi nào vào danh sách
 * với trạng thái "unavailable" (hiển thị Ngoại tuyến), không thuộc hàng đợi nào.
 */
final class WallboardOfflineAgents
{
    /**
     * @param  array<string, array<string, mixed>>  $membersByExtension  thành viên hàng đợi theo máy nhánh (khóa = máy nhánh)
     * @param  array<string, string>  $configuredAgents  [máy nhánh => tên Agent] Agent của tenant đã gán máy nhánh
     * @return array<string, array<string, mixed>>
     */
    public static function withUnqueuedAgents(array $membersByExtension, array $configuredAgents): array
    {
        foreach ($configuredAgents as $extension => $name) {
            $extension = trim((string) $extension);
            if ($extension === '' || isset($membersByExtension[$extension])) {
                continue;
            }
            $name = trim($name);
            $membersByExtension[$extension] = [
                'extension' => $extension,
                'name' => $name !== '' ? $name : "Máy nhánh {$extension}",
                'status' => 'unavailable',
                'pause_reason' => '',
                'queues' => [],
                'calls_taken' => 0,
            ];
        }

        return $membersByExtension;
    }
}
