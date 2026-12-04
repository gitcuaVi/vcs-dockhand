<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\HistoryEndpointFixture;
use Tests\TestCase;

/**
 * Lịch sử cuộc gọi: cuộc vào hàng đợi mà không máy nào nghe là cuộc nhỡ của HÀNG ĐỢI, không gán cho máy nhánh nào
 * (dữ liệu mô phỏng cuộc thật 04/12/2026 11:17 từ 0967424722, hàng đợi đổ chuông 2000, 2001, 2002 đều NO ANSWER).
 * Tab Lịch sử gửi kèm danh sách máy nhánh nên chặng Queue (dst = số hàng đợi) bị bộ lọc loại, chỉ còn chặng Dial.
 */
final class HistoryQueueMissedAgentTest extends TestCase
{
    use HistoryEndpointFixture;
    use RefreshDatabase;

    private const QUEUE = '5000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHistoryFixture();
    }

    /** Chặng đổ chuông của hàng đợi tới 1 máy (Local/<máy>@from-queue ... -> PJSIP/<máy>) */
    private function queueRing(string $linkedId, string $uniqueId, string $ext, string $at, string $disposition, int $billsec = 0, string $src = '0967424722'): void
    {
        $this->cdr($linkedId, $uniqueId, $src, $ext, 'Dial', $disposition, $at, $billsec, "Local/{$ext}@from-queue-0000{$uniqueId};2", "PJSIP/{$ext}-0000a1");
    }

    /** Chặng Queue của khách (dst = số hàng đợi, billsec = thời gian chờ) */
    private function queueLeg(string $linkedId, string $at, int $waitSeconds, string $disposition = 'NO ANSWER', string $src = '0967424722'): void
    {
        $this->cdr($linkedId, $linkedId, $src, self::QUEUE, 'Queue', $disposition, $at, $waitSeconds, 'PJSIP/FPT_Trunk-0000a0', 'Local/2000@from-queue-1;1');
    }

    #[Test]
    public function all_agents_missing_the_queue_shows_queue_without_agent(): void
    {
        // Hai Agent trực (2000, 2001) cùng đổ chuông 2 vòng, không ai nghe
        foreach (['2026-12-04 11:17:48' => '1', '2026-12-04 11:18:08' => '2'] as $at => $round) {
            $this->queueRing('L1', "1{$round}01", '2001', $at, 'NO ANSWER');
            $this->queueRing('L1', "1{$round}02", '2000', $at, 'NO ANSWER');
        }
        $this->queueLeg('L1', '2026-12-04 11:17:48', 30);

        $data = $this->history(['2000', '2001']);

        $this->assertCount(1, $data['calls']);
        $call = $data['calls'][0];
        $this->assertTrue($call['is_missed']);
        $this->assertSame('', $call['agent_extension']);
        $this->assertSame('', $call['agent_name']);
        $this->assertSame(self::QUEUE, $call['queue_number']);
        $this->assertSame(1, $data['summary']['missed_calls']);
    }

    #[Test]
    public function only_one_agent_rung_because_the_other_is_busy_still_shows_queue_without_agent(): void
    {
        // 2001 đang nghe cuộc khác nên không được đổ chuông; chỉ 2000 đổ chuông và không nghe
        $this->queueRing('L2', '2101', '2000', '2026-12-04 11:17:48', 'NO ANSWER');
        $this->queueLeg('L2', '2026-12-04 11:17:48', 15);

        $call = $this->history(['2000', '2001'])['calls'][0];

        $this->assertTrue($call['is_missed']);
        $this->assertSame('', $call['agent_extension']);
        $this->assertSame(self::QUEUE, $call['queue_number']);
    }

    #[Test]
    public function answered_queue_call_keeps_the_agent_who_answered(): void
    {
        $this->queueRing('L3', '3101', '2000', '2026-12-04 11:17:48', 'NO ANSWER');
        $this->queueRing('L3', '3102', '2001', '2026-12-04 11:17:50', 'ANSWERED', 42);
        $this->queueLeg('L3', '2026-12-04 11:17:48', 50, 'ANSWERED');

        $call = $this->history(['2000', '2001'])['calls'][0];

        $this->assertFalse($call['is_missed']);
        $this->assertSame('2001', $call['agent_extension']);
    }

    #[Test]
    public function missed_call_dialed_straight_to_an_extension_keeps_that_extension(): void
    {
        // Gọi thẳng vào máy nhánh (không qua hàng đợi): máy đổ chuông vẫn là máy xử lý
        $this->cdr('L4', 'L4', '0912345678', '2001', 'Dial', 'NO ANSWER', '2026-12-04 11:30:00', 0, 'PJSIP/FPT_Trunk-0000b0', 'PJSIP/2001-0000b1');

        $call = $this->history(['2000', '2001'])['calls'][0];

        $this->assertTrue($call['is_missed']);
        $this->assertSame('2001', $call['agent_extension']);
        $this->assertSame('', $call['queue_number']);
    }

    #[Test]
    public function abandoned_call_that_never_rang_any_agent_is_listed_as_queue_missed(): void
    {
        // Cuộc 10:22 thật: khách vào hàng đợi, chờ 15 giây rồi tắt máy; không máy nào được đổ chuông, chặng Queue ghi ANSWERED
        $this->queueLeg('L7', '2026-12-04 10:22:37', 15, 'ANSWERED');

        $data = $this->history(['2000', '2001']);

        $this->assertCount(1, $data['calls']);
        $call = $data['calls'][0];
        $this->assertTrue($call['is_missed']);
        $this->assertSame('', $call['agent_extension']);
        $this->assertSame(self::QUEUE, $call['queue_number']);
        $this->assertSame(1, $data['summary']['missed_calls']);
        $this->assertSame(0, $data['summary']['connected_calls']);
    }

    #[Test]
    public function abandoned_call_that_never_rang_any_agent_is_hidden_from_agent_limited_to_own_extension(): void
    {
        $this->queueLeg('L7', '2026-12-04 10:22:37', 15, 'ANSWERED');

        $this->assertCount(0, $this->history(['2000'])['calls']);
    }

    #[Test]
    public function call_answered_by_a_queue_member_outside_the_requested_extensions_is_not_shown_as_missed(): void
    {
        // 2005 không nằm trong hotline/danh sách máy gửi lên nhưng đã nghe: chặng Dial của 2005 bị lọc, chỉ còn chặng Queue
        $this->queueRing('L9', '9101', '2005', '2026-12-04 11:00:00', 'ANSWERED', 60);
        $this->queueLeg('L9', '2026-12-04 11:00:00', 70, 'ANSWERED');

        $data = $this->history(['2000', '2001']);

        $this->assertCount(0, $data['calls']);
        $this->assertSame(0, $data['summary']['missed_calls']);
    }

    #[Test]
    public function queue_leg_marked_answered_without_any_agent_answering_is_not_connected_without_extension_filter(): void
    {
        $this->queueRing('L8', '8101', '2000', '2026-12-04 11:00:00', 'NO ANSWER');
        $this->queueLeg('L8', '2026-12-04 11:00:00', 20, 'ANSWERED');

        $data = $this->history([]);

        $this->assertSame(1, $data['summary']['missed_calls']);
        $this->assertSame(0, $data['summary']['connected_calls']);
        $this->assertSame('', $data['calls'][0]['agent_extension']);
    }

    #[Test]
    public function agent_limited_to_own_extension_sees_only_calls_rung_on_that_extension(): void
    {
        $this->queueRing('L5', '5101', '2000', '2026-12-04 11:17:48', 'NO ANSWER');
        $this->queueRing('L5', '5102', '2001', '2026-12-04 11:17:48', 'NO ANSWER');
        $this->queueLeg('L5', '2026-12-04 11:17:48', 15);
        // Cuộc khác chỉ đổ chuông 2001: Agent 2000 không được thấy
        $this->queueRing('L6', '6101', '2001', '2026-12-04 12:00:00', 'NO ANSWER', 0, '0988888888');
        $this->queueLeg('L6', '2026-12-04 12:00:00', 15, 'NO ANSWER', '0988888888');

        $calls = $this->history(['2000'])['calls'];

        $this->assertCount(1, $calls);
        $this->assertSame('0967424722', $calls[0]['customer_phone']);
        $this->assertSame('', $calls[0]['agent_extension']);
        $this->assertSame(self::QUEUE, $calls[0]['queue_number']);
    }
}
