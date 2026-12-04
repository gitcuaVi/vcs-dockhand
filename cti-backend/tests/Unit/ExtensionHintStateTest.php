<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\AsteriskAmiService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Mã Status của AMI ExtensionState là mã bit của hint (8 = đổ chuông), khác mã Device State (6 = đổ chuông).
 * Softphone dựa vào trạng thái này để báo ngay khi máy được mời hội nghị từ chối, không chờ 40 giây.
 */
final class ExtensionHintStateTest extends TestCase
{
    #[Test]
    public function ringing_bit_wins_even_when_combined_with_in_use(): void
    {
        $this->assertSame('ringing', AsteriskAmiService::extensionHintState(8));
        $this->assertSame('ringing', AsteriskAmiService::extensionHintState(9));
    }

    #[Test]
    public function in_use_busy_and_hold_are_in_use(): void
    {
        $this->assertSame('in_use', AsteriskAmiService::extensionHintState(1));
        $this->assertSame('in_use', AsteriskAmiService::extensionHintState(2));
        $this->assertSame('in_use', AsteriskAmiService::extensionHintState(16));
        $this->assertSame('in_use', AsteriskAmiService::extensionHintState(17));
    }

    #[Test]
    public function idle_unavailable_and_missing_hint(): void
    {
        $this->assertSame('idle', AsteriskAmiService::extensionHintState(0));
        $this->assertSame('unavailable', AsteriskAmiService::extensionHintState(4));
        $this->assertSame('unknown', AsteriskAmiService::extensionHintState(-1));
    }
}
