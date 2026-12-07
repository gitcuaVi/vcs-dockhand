<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\WorkforceCallSessionAggregator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Gộp chặng CDR thành phiên cho biểu đồ Nhân sự: chiều gọi và cuộc nhỡ.
 * Dữ liệu mẫu theo dạng CDR thật trên tổng đài (28/11/2026), số điện thoại là số giả.
 */
final class WorkforceCallSessionAggregatorTest extends TestCase
{
    private const AGENTS = ['2000', '2001', '2002'];

    #[Test]
    public function outbound_call_showing_hotline_number_is_not_missed(): void
    {
        // Agent 2001 gọi ra, số hiện là hotline 0287..., khách bận
        $sessions = $this->aggregate([
            $this->leg('1001.1', '0287000000', '0912000000', 'PJSIP/2001-0000000a', 'PJSIP/FPT_Trunk-0000000b', 'Dial', 'from-ccviettel', 'BUSY', 0),
        ]);

        $this->assertCount(1, $sessions);
        $this->assertSame('outbound', $sessions[0]['direction']);
        $this->assertFalse($sessions[0]['is_missed']);
    }

    #[Test]
    public function outbound_call_transferred_to_agent_who_does_not_answer_is_not_missed(): void
    {
        // Agent 2000 gọi ra cho khách rồi chuyển cho 2001, 2001 không nghe (dạng CDR thật 31/10/2026).
        // Chặng chuyển mang số khách ở src nên trước đây cả phiên bị hiểu là cuộc gọi vào và thành cuộc nhỡ
        $sessions = $this->aggregate([
            $this->leg('1005.1', '0287000000', '0912000000', 'PJSIP/2000-0000010a', 'PJSIP/FPT_Trunk-0000010b', 'Dial', 'from-ccviettel', 'ANSWERED', 20),
            $this->leg('1005.1', '0912000000', '2001', 'Local/2001@from-internal-xfer-0000a1;2', 'PJSIP/2001-0000010c', 'Dial', 'ext-local', 'NO ANSWER', 0),
            $this->leg('1005.1', '0912000000', '2001', 'PJSIP/FPT_Trunk-0000010b', 'Local/2001@from-internal-xfer-0000a1;1', 'Dial', 'from-internal-xfer-dest', 'NO ANSWER', 0),
        ]);

        $this->assertCount(1, $sessions);
        $this->assertSame('outbound', $sessions[0]['direction']);
        $this->assertFalse($sessions[0]['is_missed']);
        $this->assertTrue($sessions[0]['is_answered']);
    }

    #[Test]
    public function inbound_call_with_agent_consulting_external_number_stays_inbound(): void
    {
        // Khách gọi vào, Agent tham vấn ra một số ngoài khác: chặng gọi ra mang số khác nên tách phiên, cuộc của khách vẫn là gọi vào
        $sessions = $this->aggregate([
            $this->leg('1006.1', '0385000000', '2002', 'Local/2002@from-queue-000003;2', 'PJSIP/2002-000000f2', 'Dial', 'from-queue', 'ANSWERED', 60),
            $this->leg('1006.1', '0287000000', '0977000000', 'PJSIP/2002-000000f5', 'PJSIP/FPT_Trunk-000000f6', 'Dial', 'from-ccviettel', 'ANSWERED', 15),
        ]);

        $byDirection = array_column($sessions, 'direction');
        sort($byDirection);
        $this->assertSame(['inbound', 'outbound'], $byDirection);
    }

    #[Test]
    public function call_blocked_by_blacklist_is_not_missed(): void
    {
        $sessions = $this->aggregate([
            $this->leg('1002.1', '0385000000', 'hangup', 'PJSIP/FPT_Trunk-000000c4', '', 'Hangup', 'app-blackhole', 'ANSWERED', 0),
        ]);

        $this->assertCount(1, $sessions);
        $this->assertFalse($sessions[0]['is_missed']);
        $this->assertFalse($sessions[0]['is_answered']);
    }

    #[Test]
    public function queue_call_nobody_answered_is_missed(): void
    {
        $sessions = $this->aggregate([
            $this->leg('1003.1', '0385000000', '20000', 'PJSIP/FPT_Trunk-000000d1', '', 'Queue', 'ext-queues', 'NO ANSWER', 0),
            $this->leg('1003.1', '0385000000', '2001', 'Local/2001@from-queue-000001;2', 'PJSIP/2001-000000d2', 'Dial', 'from-queue', 'NO ANSWER', 0),
        ]);

        $this->assertCount(1, $sessions);
        $this->assertSame('inbound', $sessions[0]['direction']);
        $this->assertTrue($sessions[0]['is_missed']);
    }

    #[Test]
    public function queue_call_answered_by_agent_is_answered(): void
    {
        $sessions = $this->aggregate([
            $this->leg('1004.1', '0385000000', '2002', 'Local/2002@from-queue-000002;2', 'PJSIP/2002-000000e2', 'Dial', 'from-queue', 'ANSWERED', 42),
        ]);

        $this->assertTrue($sessions[0]['is_answered']);
        $this->assertFalse($sessions[0]['is_missed']);
        $this->assertContains('2002', $sessions[0]['agents']);
    }

    /**
     * @param  list<object>  $legs
     * @return list<array<string, mixed>>
     */
    private function aggregate(array $legs): array
    {
        return (new WorkforceCallSessionAggregator)->aggregate($legs, self::AGENTS);
    }

    private function leg(
        string $linkedId,
        string $src,
        string $dst,
        string $channel,
        string $dstChannel,
        string $lastApp,
        string $context,
        string $disposition,
        int $billsec,
    ): object {
        return (object) [
            'src' => $src,
            'dst' => $dst,
            'channel' => $channel,
            'dstchannel' => $dstChannel,
            'disposition' => $disposition,
            'billsec' => $billsec,
            'duration' => $billsec + 5,
            'calldate' => '2026-11-28 09:00:00',
            'uniqueid' => $linkedId,
            'linkedid' => $linkedId,
            'lastapp' => $lastApp,
            'dcontext' => $context,
        ];
    }
}
