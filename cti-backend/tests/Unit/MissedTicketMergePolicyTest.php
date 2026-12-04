<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\MissedTicketMergePolicy;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Gộp cuộc gọi nhỡ vào Ticket nhỡ đang có: cùng ca trực, Ticket còn mở, chưa liên hệ được khách.
 * Ca của tenant 1 trên production: Ca 1 07:00–15:00, Ca 2 15:00–23:00, Ca 3 23:00–07:00 (qua đêm, thuộc ngày bắt đầu ca).
 */
final class MissedTicketMergePolicyTest extends TestCase
{
    /** @return array<int, array<string, mixed>> */
    private function shifts(): array
    {
        $make = static fn (int $order, string $start, string $end): array => [
            'order' => $order, 'name' => "Ca {$order}", 'start' => $start, 'end' => $end,
            'start_sec' => (int) substr($start, 0, 2) * 3600 + (int) substr($start, 3, 2) * 60,
            'end_sec' => (int) substr($end, 0, 2) * 3600 + (int) substr($end, 3, 2) * 60,
        ];

        return [$make(1, '07:00', '15:00'), $make(2, '15:00', '23:00'), $make(3, '23:00', '07:00')];
    }

    #[Test]
    public function calls_hours_apart_in_the_same_shift_are_merged(): void
    {
        // Ngày 23/11 số 0385855407 nhỡ 12:22 ... 14:41 (cũ tách 4 Ticket vì quá 15 phút): cùng Ca 1
        $this->assertTrue(MissedTicketMergePolicy::inSameShift($this->shifts(), strtotime('2026-11-23 12:22:35'), strtotime('2026-11-23 14:41:25')));
    }

    #[Test]
    public function calls_in_different_shifts_are_not_merged(): void
    {
        // 14:41 thuộc Ca 1, 15:54 thuộc Ca 2
        $this->assertFalse(MissedTicketMergePolicy::inSameShift($this->shifts(), strtotime('2026-11-23 14:41:25'), strtotime('2026-11-23 15:54:01')));
    }

    #[Test]
    public function overnight_shift_spans_midnight(): void
    {
        // 23:30 ngày 22 và 06:00 ngày 23 cùng Ca 3 của ngày 22; 06:00 và 07:10 khác ca
        $this->assertTrue(MissedTicketMergePolicy::inSameShift($this->shifts(), strtotime('2026-11-22 23:30:00'), strtotime('2026-11-23 06:00:00')));
        $this->assertFalse(MissedTicketMergePolicy::inSameShift($this->shifts(), strtotime('2026-11-23 06:00:00'), strtotime('2026-11-23 07:10:00')));
        // Cùng giờ Ca 1 nhưng khác ngày
        $this->assertFalse(MissedTicketMergePolicy::inSameShift($this->shifts(), strtotime('2026-11-22 08:00:00'), strtotime('2026-11-23 08:00:00')));
    }

    #[Test]
    public function without_configured_shifts_falls_back_to_same_day(): void
    {
        $this->assertTrue(MissedTicketMergePolicy::inSameShift([], strtotime('2026-11-23 08:00:00'), strtotime('2026-11-23 22:00:00')));
        $this->assertFalse(MissedTicketMergePolicy::inSameShift([], strtotime('2026-11-23 23:50:00'), strtotime('2026-11-24 00:10:00')));
    }

    #[Test]
    public function merges_only_when_ticket_is_still_open_and_customer_not_contacted(): void
    {
        $this->assertTrue(MissedTicketMergePolicy::shouldMerge(true, 2, false));   // Open
        $this->assertTrue(MissedTicketMergePolicy::shouldMerge(true, 3, false));   // Pending
        $this->assertFalse(MissedTicketMergePolicy::shouldMerge(true, 4, false));  // Resolved: việc mới
        $this->assertFalse(MissedTicketMergePolicy::shouldMerge(true, 5, false));  // Closed
        $this->assertFalse(MissedTicketMergePolicy::shouldMerge(true, 0, false));  // Đã xóa / không tìm thấy
        $this->assertFalse(MissedTicketMergePolicy::shouldMerge(true, null, false)); // Không hỏi được Freshdesk
        $this->assertFalse(MissedTicketMergePolicy::shouldMerge(true, 2, true));   // Đã liên hệ được khách
        $this->assertFalse(MissedTicketMergePolicy::shouldMerge(false, 2, false)); // Khác ca
    }
}
