<?php

namespace Tests\Unit;

use App\Services\CallFlowService;
use PHPUnit\Framework\TestCase;

/**
 * Ai nhận Wrap-up trong hội nghị: A (2000) nghe máy khách, mời B (2002); Supervisor không tính là Agent.
 */
class ConferenceLeaveGrantTest extends TestCase
{
    private function decide(string $granted, string $leaving, bool $hostLeftBefore, bool $customerPresent, int $remainingAgents, bool $amiOk = true): array
    {
        return CallFlowService::decideConferenceLeaveGrant($granted, $leaving, '2000', $hostLeftBefore, $amiOk, $customerPresent, $remainingAgents);
    }

    public function test_host_leaves_first_while_invited_agent_remains_nobody_gets_wrapup(): void
    {
        $d = $this->decide('', '2000', false, true, 1);

        $this->assertNull($d['grant_to']);
        $this->assertFalse($d['show_wrapup']);
        $this->assertFalse($d['close_room']);
    }

    public function test_invited_agent_leaving_last_gets_wrapup_and_room_closes_for_customer_and_supervisor(): void
    {
        // A đã rời; còn B + Supervisor + khách -> B rời: Supervisor không tính là Agent nên B là Agent cuối
        $d = $this->decide('', '2002', true, true, 0);

        $this->assertSame('2002', $d['grant_to']);
        $this->assertTrue($d['show_wrapup']);
        $this->assertTrue($d['close_room']);
    }

    public function test_invited_agent_leaves_first_then_host_last_gets_wrapup(): void
    {
        $first = $this->decide('', '2002', false, true, 1);
        $this->assertNull($first['grant_to']);

        $last = $this->decide('', '2000', false, true, 0);
        $this->assertSame('2000', $last['grant_to']);
        $this->assertTrue($last['show_wrapup']);
    }

    public function test_customer_hangs_up_host_gets_wrapup_even_if_invited_agent_reports_first(): void
    {
        $invitedFirst = $this->decide('', '2002', false, false, 0);
        $this->assertSame('2000', $invitedFirst['grant_to']);
        $this->assertFalse($invitedFirst['show_wrapup']);

        $hostAfter = $this->decide('2000', '2000', false, false, 0);
        $this->assertTrue($hostAfter['show_wrapup']);
        $this->assertNull($hostAfter['grant_to']);
    }

    public function test_customer_hangs_up_after_host_already_left_invited_agent_gets_wrapup(): void
    {
        $d = $this->decide('', '2002', true, false, 0);

        $this->assertSame('2002', $d['grant_to']);
        $this->assertTrue($d['show_wrapup']);
    }

    public function test_other_participant_after_grant_gets_no_wrapup(): void
    {
        $d = $this->decide('2002', '2000', true, false, 0);

        $this->assertFalse($d['show_wrapup']);
        $this->assertNull($d['grant_to']);
    }

    public function test_ami_unavailable_keeps_old_behaviour_leaving_agent_gets_wrapup(): void
    {
        $d = $this->decide('', '2000', false, false, 0, false);

        $this->assertSame('2000', $d['grant_to']);
        $this->assertTrue($d['show_wrapup']);
        $this->assertFalse($d['close_room']);
    }
}
