<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Quy tắc gộp cuộc gọi nhỡ vào Ticket nhỡ đang có của cùng số (tác vụ tạo Ticket cuộc gọi nhỡ).
 *
 * Gộp khi cả 3 điều kiện đúng:
 * 1. Cùng ca trực (ca của tenant ở tab "Ca trực"; ca qua đêm thuộc ngày bắt đầu ca). Tenant chưa cấu hình ca thì cùng ngày.
 * 2. Ticket nhỡ đó vẫn đang mở trên Freshdesk (không Resolved / Closed, không bị xóa).
 * 3. Từ cuộc nhỡ đầu tiên của Ticket tới giờ chưa liên hệ được với khách (chưa có cuộc nào được nghe máy).
 *
 * Trước đây gộp theo 15 phút tính từ cuộc nhỡ đầu tiên, không xét Ticket đã xử lý chưa:
 * một khách gọi nhỡ rải rác trong buổi bị tạo nhiều Ticket (số 0385855407 ngày 23/11: 11 cuộc thành 5 Ticket).
 */
final class MissedTicketMergePolicy
{
    /** Mã trạng thái hệ thống của Freshdesk: 4 = Resolved, 5 = Closed */
    private const CLOSED_STATUSES = [4, 5];

    /**
     * Hai thời điểm thuộc cùng một ca trực (cùng ca và cùng ngày của ca)
     *
     * @param  array  $shifts  ReportShifts::load()
     */
    public static function inSameShift(array $shifts, int $tsA, int $tsB): bool
    {
        if ($shifts === []) {
            return date('Y-m-d', $tsA) === date('Y-m-d', $tsB);
        }
        $a = ReportShifts::locate($shifts, $tsA);
        $b = ReportShifts::locate($shifts, $tsB);
        if ($a === null || $b === null) {
            return date('Y-m-d', $tsA) === date('Y-m-d', $tsB);
        }

        return $a['order'] === $b['order'] && $a['date'] === $b['date'];
    }

    /**
     * Ticket còn mở trên Freshdesk; null = không hỏi được (coi như không gộp để không dồn cuộc nhỡ vào Ticket có thể đã đóng)
     */
    public static function isOpenStatus(?int $status): bool
    {
        return $status !== null && $status > 0 && ! in_array($status, self::CLOSED_STATUSES, true);
    }

    public static function shouldMerge(bool $sameShift, ?int $ticketStatus, bool $wasContacted): bool
    {
        return $sameShift && ! $wasContacted && self::isOpenStatus($ticketStatus);
    }
}
