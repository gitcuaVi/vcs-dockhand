<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\WallboardOfflineAgents;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * QA 11/12/2026: Agent bấm "Rời hết" (không còn là thành viên hàng đợi nào) biến mất khỏi Wallboard thay vì hiện ở tab Ngoại tuyến.
 */
final class WallboardOfflineAgentsTest extends TestCase
{
    /**
     * @return array<string, array<string, mixed>>
     */
    private function members(): array
    {
        return [
            '2004' => ['extension' => '2004', 'name' => 'vi.tran', 'status' => 'available', 'pause_reason' => '', 'queues' => ['20000'], 'calls_taken' => 1],
            '2001' => ['extension' => '2001', 'name' => 'Y Nguyen', 'status' => 'in_call', 'pause_reason' => '', 'queues' => ['20000'], 'calls_taken' => 2],
        ];
    }

    #[Test]
    public function agent_who_left_every_queue_is_listed_as_offline_without_queues(): void
    {
        $result = WallboardOfflineAgents::withUnqueuedAgents($this->members(), ['2004' => 'vi.tran', '2001' => 'Y Nguyen', '2003' => 'Thịnh Nguyễn']);

        $this->assertCount(3, $result);
        $this->assertSame('unavailable', $result['2003']['status']);
        $this->assertSame('Thịnh Nguyễn', $result['2003']['name']);
        $this->assertSame([], $result['2003']['queues']);
        $this->assertSame(0, $result['2003']['calls_taken']);
        $this->assertSame('', $result['2003']['pause_reason']);
    }

    #[Test]
    public function queue_members_are_never_overwritten_or_changed(): void
    {
        $members = $this->members();
        $result = WallboardOfflineAgents::withUnqueuedAgents($members, ['2004' => 'vi.tran (tên khác)', '2001' => 'Y Nguyen']);

        $this->assertSame($members, $result);
    }

    #[Test]
    public function agent_without_a_name_gets_a_readable_label(): void
    {
        $result = WallboardOfflineAgents::withUnqueuedAgents([], ['2003' => '  ']);

        $this->assertSame('Máy nhánh 2003', $result['2003']['name']);
    }

    #[Test]
    public function no_configured_agents_changes_nothing(): void
    {
        $this->assertSame($this->members(), WallboardOfflineAgents::withUnqueuedAgents($this->members(), []));
    }
}
