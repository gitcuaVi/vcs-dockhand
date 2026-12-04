<?php

namespace Tests\Unit;

use App\Services\AsteriskAmiService;
use PHPUnit\Framework\TestCase;

class AgentCallModesTest extends TestCase
{
    private function channel(string $channel, string $app = 'Dial', string $appData = '', string $connected = ''): array
    {
        return [
            'Event' => 'CoreShowChannel',
            'Channel' => $channel,
            'Application' => $app,
            'ApplicationData' => $appData,
            'ConnectedLineNum' => $connected,
        ];
    }

    public function test_two_agents_in_same_confbridge_room_are_conference(): void
    {
        $modes = AsteriskAmiService::resolveAgentCallModes([
            $this->channel('PJSIP/2001-00000a01', 'ConfBridge', 'conf_2001,conf_callcenter_bridge,conf_agent_user'),
            $this->channel('PJSIP/2002-00000a02', 'ConfBridge', 'conf_2001,conf_callcenter_bridge,conf_agent_user'),
            $this->channel('Local/2001@from-queue-00000a03;2', 'ConfBridge', 'conf_2001'),
            ['Event' => 'CoreShowChannelsComplete'],
        ]);

        $this->assertSame(['mode' => 'conference', 'peer' => ''], $modes['2001']);
        $this->assertSame(['mode' => 'conference', 'peer' => ''], $modes['2002']);
        $this->assertCount(2, $modes);
    }

    public function test_agent_left_alone_with_customer_in_room_is_not_conference(): void
    {
        $modes = AsteriskAmiService::resolveAgentCallModes([
            $this->channel('PJSIP/2001-00000a01', 'ConfBridge', 'conf_2001,conf_callcenter_bridge'),
            $this->channel('Local/2001@from-queue-00000a03;2', 'ConfBridge', 'conf_2001'),
        ]);

        $this->assertSame([], $modes);
    }

    public function test_agent_with_held_customer_and_internal_call_is_consult_both_sides(): void
    {
        $modes = AsteriskAmiService::resolveAgentCallModes([
            $this->channel('PJSIP/2001-00000b01', 'AppDial', '(Outgoing Line)', '0365000063'),
            $this->channel('PJSIP/2001-00000b02', 'Dial', 'PJSIP/2002', '2002'),
            $this->channel('PJSIP/2002-00000b03', 'AppDial', '(Outgoing Line)', '2001'),
            $this->channel('Local/2001@from-queue-00000b04;2', 'Dial', 'PJSIP/2001', '2001'),
        ]);

        $this->assertSame(['mode' => 'consult', 'peer' => '2002'], $modes['2001']);
        $this->assertSame(['mode' => 'consult', 'peer' => '2001'], $modes['2002']);
    }

    public function test_supervisor_with_two_chanspy_channels_is_monitoring_not_consult(): void
    {
        // Supervisor bấm giám sát 2 lần: 2 kênh ChanSpy vào 2002 -> không được coi là tham vấn
        $modes = AsteriskAmiService::resolveAgentCallModes([
            $this->channel('PJSIP/2002-00000d01', 'AppDial', '(Outgoing Line)', '0365000063'),
            $this->channel('PJSIP/2001-00000d02', 'ChanSpy', 'PJSIP/2002-,qBE', '2002'),
            $this->channel('PJSIP/2001-00000d03', 'ChanSpy', 'PJSIP/2002-,qwE', '2002'),
        ]);

        $this->assertSame(['mode' => 'monitoring', 'peer' => '2002'], $modes['2001']);
        $this->assertArrayNotHasKey('2002', $modes);
    }

    public function test_supervisor_joining_conference_room_is_monitoring_and_not_counted_as_agent(): void
    {
        $modes = AsteriskAmiService::resolveAgentCallModes([
            $this->channel('PJSIP/2002-00000e01', 'ConfBridge', 'conf_2002,conf_callcenter_bridge,conf_agent_user'),
            $this->channel('PJSIP/2001-00000e02', 'ConfBridge', 'conf_2002,conf_callcenter_bridge,conf_silent_user'),
            $this->channel('Local/2002@from-queue-00000e03;2', 'ConfBridge', 'conf_2002,conf_callcenter_bridge,conf_customer_user'),
        ]);

        // Chỉ còn 1 Agent + khách trong phòng: 2002 không phải hội nghị, Supervisor là giám sát
        $this->assertArrayNotHasKey('2002', $modes);
        $this->assertSame(['mode' => 'monitoring', 'peer' => '2002'], $modes['2001']);
    }

    public function test_single_normal_call_has_no_mode(): void
    {
        $modes = AsteriskAmiService::resolveAgentCallModes([
            $this->channel('PJSIP/2001-00000c01', 'AppDial', '(Outgoing Line)', '0365000063'),
            $this->channel('PJSIP/FPT_Trunk-00000c02', 'Dial', 'PJSIP/2001', '2001'),
        ]);

        $this->assertSame([], $modes);
    }
}
