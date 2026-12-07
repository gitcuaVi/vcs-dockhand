<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\AsteriskAmiService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Phòng hội nghị: kênh Local/{máy}@from-queue-...;2 là kênh khách, chỉ PJSIP/SIP mới là Agent.
 * (Chủ phòng 2001 rời trước từng đá nhầm kênh Local/2001@from-queue của khách -> cuộc gọi tắt cho 2002.)
 */
final class AgentChannelClassificationTest extends TestCase
{
    #[Test]
    public function pjsip_and_sip_device_channels_are_agents(): void
    {
        $this->assertTrue(AsteriskAmiService::isAgentDeviceChannel('PJSIP/2001-0000a1b2'));
        $this->assertTrue(AsteriskAmiService::isAgentDeviceChannel('SIP/2002-00000010', '2002'));
    }

    #[Test]
    public function local_queue_channel_carrying_agent_number_is_customer(): void
    {
        $this->assertFalse(AsteriskAmiService::isAgentDeviceChannel('Local/2001@from-queue-00000327;2'));
        $this->assertFalse(AsteriskAmiService::isAgentDeviceChannel('Local/2001@from-queue-00000327;2', '2001'));
    }

    #[Test]
    public function trunk_and_mismatched_extension_are_not_the_agent(): void
    {
        $this->assertFalse(AsteriskAmiService::isAgentDeviceChannel('PJSIP/viettel-trunk-00000001'));
        $this->assertFalse(AsteriskAmiService::isAgentDeviceChannel('PJSIP/0912-00000001'));
        $this->assertFalse(AsteriskAmiService::isAgentDeviceChannel('PJSIP/2002-00000011', '2001'));
    }
}
