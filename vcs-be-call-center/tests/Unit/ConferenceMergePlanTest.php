<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ConferenceMergePlan;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Máy được mời (2002) nghe cuộc gọi mời của chủ trì (2000): tìm đúng 3 kênh cần đưa vào phòng hội nghị.
 */
final class ConferenceMergePlanTest extends TestCase
{
    private const CUSTOMER_BRIDGE = [
        ['channel' => 'PJSIP/2000-00000910', 'bridge_id' => 'b-customer'],
        ['channel' => 'PJSIP/FPT_Trunk-00000911', 'bridge_id' => 'b-customer'],
    ];

    private const INVITE_BRIDGE = [
        ['channel' => 'PJSIP/2000-00000915', 'bridge_id' => 'b-invite'],
        ['channel' => 'PJSIP/2002-00000916', 'bridge_id' => 'b-invite'],
    ];

    #[Test]
    public function finds_host_line_one_customer_and_invited_agent(): void
    {
        $channels = [...self::CUSTOMER_BRIDGE, ...self::INVITE_BRIDGE, ['channel' => 'PJSIP/2001-00000920', 'bridge_id' => '']];

        $plan = ConferenceMergePlan::fromChannels($channels, '2000', '2002');

        $this->assertTrue($plan['ok']);
        $this->assertSame('PJSIP/2000-00000910', $plan['host_channel'], 'Đường 1 của chủ trì, không phải đường mời');
        $this->assertSame('PJSIP/FPT_Trunk-00000911', $plan['customer_channel']);
        $this->assertSame('PJSIP/2002-00000916', $plan['target_channel']);
    }

    #[Test]
    public function queue_customer_on_local_channel_is_found(): void
    {
        $channels = [
            ['channel' => 'PJSIP/2000-00000910', 'bridge_id' => 'b-customer'],
            ['channel' => 'Local/2000@from-queue-00000123;2', 'bridge_id' => 'b-customer'],
            ...self::INVITE_BRIDGE,
        ];

        $plan = ConferenceMergePlan::fromChannels($channels, '2000', '2002');

        $this->assertTrue($plan['ok']);
        $this->assertSame('Local/2000@from-queue-00000123;2', $plan['customer_channel']);
    }

    #[Test]
    public function invited_agent_not_connected_or_customer_missing_is_rejected(): void
    {
        $noInvite = ConferenceMergePlan::fromChannels(self::CUSTOMER_BRIDGE, '2000', '2002');
        $noCustomer = ConferenceMergePlan::fromChannels(self::INVITE_BRIDGE, '2000', '2002');

        $this->assertSame(ConferenceMergePlan::REASON_TARGET_NOT_CONNECTED, $noInvite['reason']);
        $this->assertSame(ConferenceMergePlan::REASON_CUSTOMER_NOT_FOUND, $noCustomer['reason']);
    }

    #[Test]
    public function two_customer_calls_on_host_is_ambiguous(): void
    {
        $channels = [
            ...self::CUSTOMER_BRIDGE,
            ['channel' => 'PJSIP/2000-00000930', 'bridge_id' => 'b-other'],
            ['channel' => 'PJSIP/FPT_Trunk-00000931', 'bridge_id' => 'b-other'],
            ...self::INVITE_BRIDGE,
        ];

        $plan = ConferenceMergePlan::fromChannels($channels, '2000', '2002');

        $this->assertFalse($plan['ok']);
        $this->assertSame(ConferenceMergePlan::REASON_AMBIGUOUS, $plan['reason']);
    }
}
