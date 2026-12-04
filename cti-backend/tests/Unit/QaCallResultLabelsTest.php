<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Controllers\Managers\CallTicketController;
use App\Services\CallReportService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * QA 30/11/2026: cuộc nhỡ do khách ngắt máy — nhãn lượt phân phối, cột Ghi âm, tên Agent trên Private Note
 */
class QaCallResultLabelsTest extends TestCase
{
    public function test_unlogged_ring_is_ring_canceled_only_when_customer_hung_up(): void
    {
        $this->assertSame(CallReportService::EVENT_RING_OTHER_ANSWERED, CallReportService::unloggedRingEvent('ANSWERED'));
        $this->assertSame('RINGCANCELED', CallReportService::unloggedRingEvent('ABANDONED'));
        $this->assertSame('RINGNOANSWER', CallReportService::unloggedRingEvent('TIMEOUT'));
        $this->assertSame('RINGNOANSWER', CallReportService::unloggedRingEvent('NO_AGENT'));
    }

    public function test_ring_legs_without_talk_time_do_not_count_as_recording(): void
    {
        // Cuộc 13:22:21 (linkedid 1796019741.4422): 2 chặng đổ chuông có tên file nhưng billsec = 0
        $call = $this->baseCall([
            self::leg('1796019741.4422', 7, 7, ''),
            self::leg('1796019742.4424', 7, 0, '20261130-132222-1796019742.4424-external-2000-0365186563.WAV'),
            self::leg('1796019742.4426', 7, 0, '20261130-132222-1796019742.4426-external-2002-0365186563.WAV'),
        ]);

        $this->assertSame('', $call['recording_uid']);
    }

    public function test_answered_leg_with_recording_is_chosen(): void
    {
        $call = $this->baseCall([
            self::leg('1.1', 10, 0, 'ring.wav'),
            self::leg('1.2', 40, 32, 'talk.wav'),
        ]);

        $this->assertSame('1.2', $call['recording_uid']);
    }

    public function test_extension_number_is_not_an_agent_name(): void
    {
        $this->assertTrue(CallTicketController::isMissingAgentName('2002', '2002'));
        $this->assertTrue(CallTicketController::isMissingAgentName('', '2002'));
        $this->assertTrue(CallTicketController::isMissingAgentName('2000', ''));
        $this->assertTrue(CallTicketController::isMissingAgentName('Máy nhánh 2002', '2002'));
        $this->assertFalse(CallTicketController::isMissingAgentName('Thịnh Nguyễn', '2002'));
    }

    private function baseCall(array $legs): array
    {
        $service = (new ReflectionClass(CallReportService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(CallReportService::class, 'baseCall');

        return $method->invoke($service, 'lid', $legs);
    }

    private static function leg(string $uid, int $duration, int $billsec, string $file): object
    {
        return (object) [
            'calldate' => '2026-11-30 13:22:21',
            'uniqueid' => $uid,
            'duration' => $duration,
            'billsec' => $billsec,
            'recordingfile' => $file,
        ];
    }
}
