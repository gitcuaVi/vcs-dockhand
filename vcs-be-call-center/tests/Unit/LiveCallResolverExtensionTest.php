<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\LiveCallResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Giai đoạn mời hội nghị: lấy mã cuộc gọi thật (Linkedid) của Agent chủ trì từ kênh đang nói chuyện,
 * không dùng mã Softphone gửi lên (thử thật 06/12: Softphone gửi mã chặng đổ chuông của máy khác).
 */
final class LiveCallResolverExtensionTest extends TestCase
{
    /** @return array<string,string> */
    private function block(string $channel, string $linkedId, string $state = 'Up'): array
    {
        return ['Event' => 'CoreShowChannel', 'Channel' => $channel, 'ChannelStateDesc' => $state, 'Linkedid' => $linkedId, 'BridgeId' => 'b1'];
    }

    #[Test]
    public function resolves_linkedid_of_the_only_up_channel_of_the_extension(): void
    {
        $blocks = [
            $this->block('PJSIP/2002-00000a6d', '1796546423.5858'),
            $this->block('Local/2002@from-queue-000005fc;2', '1796546423.5858'),
            $this->block('PJSIP/2000-00000a6b', '1796546423.5858', 'Ringing'),
        ];

        $res = LiveCallResolver::pickChannelByExtension($blocks, '2002');

        $this->assertSame(LiveCallResolver::STATUS_RESOLVED, $res['status']);
        $this->assertSame('1796546423.5858', $res['linkedid']);
    }

    #[Test]
    public function ignores_other_extension_and_channels_not_up(): void
    {
        $blocks = [$this->block('PJSIP/2000-0000a', '1796546423.5858', 'Ringing'), $this->block('PJSIP/20021-0000b', '1796546423.9999')];

        $res = LiveCallResolver::pickChannelByExtension($blocks, '2000');

        $this->assertSame(LiveCallResolver::STATUS_NOT_FOUND, $res['status']);
    }

    #[Test]
    public function reports_ambiguous_when_extension_has_calls_with_different_linkedid(): void
    {
        $blocks = [$this->block('PJSIP/2000-0000a', '1796546423.5858'), $this->block('PJSIP/2000-0000b', '1796546500.5900')];

        $res = LiveCallResolver::pickChannelByExtension($blocks, '2000');

        $this->assertSame(LiveCallResolver::STATUS_AMBIGUOUS, $res['status']);
    }

    #[Test]
    public function two_channels_of_the_same_call_are_not_ambiguous(): void
    {
        $blocks = [$this->block('PJSIP/2000-0000a', '1796546423.5858'), $this->block('PJSIP/2000-0000b', '1796546423.5858')];

        $this->assertSame('1796546423.5858', LiveCallResolver::pickChannelByExtension($blocks, '2000')['linkedid']);
    }

    #[Test]
    public function rejects_invalid_linkedid(): void
    {
        $res = LiveCallResolver::pickChannelByExtension([$this->block('PJSIP/2000-0000a', 'abc')], '2000');

        $this->assertSame(LiveCallResolver::STATUS_NOT_FOUND, $res['status']);
    }
}
