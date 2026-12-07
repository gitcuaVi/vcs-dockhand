<?php

namespace Tests\Unit;

use App\Http\Controllers\Managers\CallTicketController;
use PHPUnit\Framework\TestCase;

class CallNoteTimingAndHistoryOrderTest extends TestCase
{
    private function row(string $calldate, string $uid, string $lid, string $disp, int $dur, int $bill): array
    {
        return ['calldate' => $calldate, 'uniqueid' => $uid, 'linkedid' => $lid, 'disposition' => $disp, 'duration' => $dur, 'billsec' => $bill];
    }

    public function test_conference_call_uses_linkedid_first_leg_time_and_full_talk_time(): void
    {
        // Cuộc QA 14:23:08 ngày 30/11 (Ticket #20166): 2002 nghe 14:23:20, mời hội nghị 14:23:30, kết thúc 14:24:12, ghi âm 52 s
        $lid = '1796023388.4477';
        $rows = [
            $this->row('2026-11-30 14:23:08', $lid, $lid, 'NO ANSWER', 12, 12),
            $this->row('2026-11-30 14:23:08', '1796023388.4479', $lid, 'NO ANSWER', 12, 0),
            $this->row('2026-11-30 14:23:08', '1796023388.4483', $lid, 'ANSWERED', 21, 9),
            $this->row('2026-11-30 14:23:08', $lid, $lid, 'ANSWERED', 64, 64),
            $this->row('2026-11-30 14:23:30', '1796023388.4483', $lid, 'ANSWERED', 42, 42),
            $this->row('2026-11-30 14:23:30', '1796023388.4486', $lid, 'ANSWERED', 28, 28),
            $this->row('2026-11-30 14:23:30', '1796023388.4483', $lid, 'ANSWERED', 28, 28),
            $this->row('2026-11-30 14:24:13', '1796023388.4486', $lid, 'ANSWERED', 0, 0),
        ];

        $timing = CallTicketController::callNoteTiming($rows, '1796023388.4483');

        $this->assertSame($lid, $timing['call_id']);
        $this->assertSame('2026-11-30 14:23:08', $timing['started_at']);
        $this->assertSame(52, $timing['talk_seconds']);
    }

    public function test_outbound_call_moved_into_conference_counts_talk_after_bridge(): void
    {
        // Cuộc gọi ra QA 15:14:13 (Ticket #20168): khách nghe 15:14:20, vào phòng hội nghị 15:14:29, ghi âm 17 s
        $lid = '1796026453.4567';
        $rows = [
            $this->row('2026-11-30 15:14:13', $lid, $lid, 'ANSWERED', 16, 9),
            $this->row('2026-11-30 15:14:29', '1796026453.4568', $lid, 'ANSWERED', 9, 9),
            $this->row('2026-11-30 15:14:29', $lid, $lid, 'ANSWERED', 8, 8),
            $this->row('2026-11-30 15:14:38', '1796026453.4568', $lid, 'ANSWERED', 0, 0),
        ];

        $timing = CallTicketController::callNoteTiming($rows, $lid);

        $this->assertSame($lid, $timing['call_id']);
        $this->assertSame('2026-11-30 15:14:13', $timing['started_at']);
        $this->assertSame(17, $timing['talk_seconds']);
    }

    public function test_unanswered_leg_has_no_talk_time(): void
    {
        $rows = [$this->row('2026-11-30 14:35:00', '1796024100.4554', '1796024099.4548', 'NO ANSWER', 15, 0)];

        $timing = CallTicketController::callNoteTiming($rows, '1796024100.4554');

        $this->assertSame('1796024099.4548', $timing['call_id']);
        $this->assertNull($timing['talk_seconds']);
    }

    public function test_no_rows_falls_back_to_leg_uniqueid(): void
    {
        $timing = CallTicketController::callNoteTiming([], '123.4');

        $this->assertSame('123.4', $timing['call_id']);
        $this->assertNull($timing['started_at']);
        $this->assertNull($timing['talk_seconds']);
    }

    public function test_history_rows_sorted_by_display_time_newest_first(): void
    {
        // Cuộc có hội nghị kéo dài đứng đầu theo chặng mới nhất nhưng giờ hiển thị sớm hơn
        $calls = [
            ['call_id' => 'conf', 'calldate' => '2026-11-30 14:23:08'],
            ['call_id' => 'later', 'calldate' => '2026-11-30 14:23:40'],
            ['call_id' => 'same-a', 'calldate' => '2026-11-30 14:20:00'],
            ['call_id' => 'same-b', 'calldate' => '2026-11-30 14:20:00'],
            ['call_id' => 'newest', 'calldate' => '2026-11-30 14:30:00'],
        ];

        $sorted = CallTicketController::sortCallsByDisplayTimeDesc($calls);

        $this->assertSame(['newest', 'later', 'conf', 'same-a', 'same-b'], array_column($sorted, 'call_id'));
    }
}
