<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Controllers\Managers\CallTicketController;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "Đã nhận X cuộc gọi" phải theo bộ lọc thời gian của màn Giám sát (queue_log trong khoảng lọc),
 * không lấy bộ đếm CallsTaken của tổng đài (đếm từ lúc đăng nhập hàng đợi) dù số đó lớn hơn.
 */
final class AgentCallsTakenInRangeTest extends TestCase
{
    #[Test]
    public function uses_queue_log_count_of_selected_range_even_when_pbx_counter_is_larger(): void
    {
        // Lọc "Hôm nay": nhận 5 cuộc; tổng đài đếm 119 từ lúc đăng nhập 3 ngày trước
        $this->assertSame(5, CallTicketController::agentCallsTakenInRange(true, 5, 119));
        // Trong khoảng lọc chưa nhận cuộc nào thì là 0, không phải số của tổng đài
        $this->assertSame(0, CallTicketController::agentCallsTakenInRange(true, 0, 52));
    }

    #[Test]
    public function falls_back_to_pbx_counter_only_when_queue_log_cannot_be_read(): void
    {
        $this->assertSame(119, CallTicketController::agentCallsTakenInRange(false, 0, 119));
    }
}
