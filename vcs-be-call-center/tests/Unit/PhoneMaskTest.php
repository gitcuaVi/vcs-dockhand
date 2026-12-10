<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\PhoneMask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Finding N11 (review DH01 vòng 2): log không chứa số điện thoại khách đầy đủ.
 */
final class PhoneMaskTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function phones(): array
    {
        return [
            'số di động' => ['0901234567', '*******567'],
            'số quốc tế có +' => ['+84901234567', '+********567'],
            'số bàn' => ['02873000593', '********593'],
            'ngắn hơn 3 số' => ['12', '**'],
            'đúng 3 số' => ['123', '***'],
            'rỗng' => ['', ''],
        ];
    }

    #[Test]
    #[DataProvider('phones')]
    public function mask_keeps_only_the_last_three_digits(string $phone, string $expected): void
    {
        $this->assertSame($expected, PhoneMask::mask($phone));
    }

    #[Test]
    public function mask_of_null_is_empty(): void
    {
        $this->assertSame('', PhoneMask::mask(null));
    }

    #[Test]
    public function kill_switch_returns_the_phone_unchanged(): void
    {
        config(['app.log_mask_phone' => false]);

        $this->assertSame('0901234567', PhoneMask::mask('0901234567'));
        $this->assertSame('so 0901234567', PhoneMask::scrub('so 0901234567'));
    }

    #[Test]
    public function scrub_masks_every_phone_in_a_text(): void
    {
        $json = '{"name":"0901234567","phone":"+84901234567","email":"0901234567@guest.callcenter.vn","description":"Cuộc gọi nhỡ từ số <b>0901234567</b> lúc 12:30"}';

        $scrubbed = PhoneMask::scrub($json);

        $this->assertStringNotContainsString('0901234567', $scrubbed);
        $this->assertStringNotContainsString('84901234567', $scrubbed);
        $this->assertStringContainsString('"name":"*******567"', $scrubbed);
        $this->assertStringContainsString('"phone":"+********567"', $scrubbed);
        $this->assertStringContainsString('<b>*******567</b> lúc 12:30', $scrubbed);
    }

    #[Test]
    public function scrub_leaves_call_ids_and_short_numbers_alone(): void
    {
        $text = 'cuộc 1796304446.5451 (linkedid 1796304446.5451), Ticket #20261, máy 2000, hàng đợi 20000, lúc 2026-12-01 12:30:00';

        $this->assertSame($text, PhoneMask::scrub($text));
    }

    #[Test]
    public function scrub_does_not_touch_a_digit_run_longer_than_a_phone(): void
    {
        $this->assertSame('mã 12345678901234567890', PhoneMask::scrub('mã 12345678901234567890'));
    }

    #[Test]
    public function scrub_handles_a_phone_at_the_end_of_a_sentence(): void
    {
        $this->assertSame('Gọi lại số *******567.', PhoneMask::scrub('Gọi lại số 0901234567.'));
    }

    #[Test]
    public function scrub_of_empty_text_is_empty(): void
    {
        $this->assertSame('', PhoneMask::scrub(''));
    }
}
