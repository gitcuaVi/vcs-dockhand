<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsMissedCallFixture;
use Tests\TestCase;

/**
 * Finding N11: lỗi tạo Ticket cuộc nhỡ vẫn ghi log để chẩn đoán nhưng không kèm số khách đầy đủ
 * (trước đây ghi cả payload gửi Freshdesk, có số khách ở nhiều trường).
 */
final class MissedCallLogPhoneMaskTest extends TestCase
{
    use BuildsMissedCallFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMissedCallFixture();
        $this->controller->failTicketCreate = true;
    }

    #[Test]
    public function the_failure_log_does_not_contain_the_full_phone(): void
    {
        $captured = [];
        Log::spy();

        $this->missed('9999000030.1');

        Log::shouldHaveReceived('warning')->withArgs(function (string $message) use (&$captured): bool {
            $captured[] = $message;

            return true;
        });
        $failureLogs = array_values(array_filter($captured, static fn (string $m): bool => str_contains($m, 'Tạo vé Freshdesk thất bại')));
        $this->assertNotEmpty($failureLogs, 'Vẫn ghi log lỗi để chẩn đoán');
        foreach ($captured as $message) {
            $this->assertStringNotContainsString(self::PHONE, $message);
        }
        $this->assertStringContainsString('*******567', $failureLogs[0]);
        $this->assertStringContainsString('Payload', $failureLogs[0]);
    }

    #[Test]
    public function the_kill_switch_restores_the_full_phone_in_the_failure_log(): void
    {
        config(['app.log_mask_phone' => false]);
        $captured = [];
        Log::spy();

        $this->missed('9999000030.1');

        Log::shouldHaveReceived('warning')->withArgs(function (string $message) use (&$captured): bool {
            $captured[] = $message;

            return true;
        });
        $this->assertStringContainsString(self::PHONE, implode("\n", $captured));
    }

    #[Test]
    public function the_phone_is_still_stored_in_the_association_so_staff_can_look_it_up(): void
    {
        $this->missed('9999000030.1');

        $this->assertSame(
            self::PHONE,
            \Illuminate\Support\Facades\DB::table('call_ticket_associations')->where('call_uniqueid', '9999000030.1')->value('customer_phone')
        );
    }
}
