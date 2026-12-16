<?php

namespace Tests\Unit;

use App\Http\Controllers\Managers\CallTicketController;
use App\Services\MissedTicketRetryTracker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

class MissedTicketRetryTrackerTest extends TestCase
{
    private const NOW = 1796030000;

    private array $call = [
        'call_uniqueid' => '1796024099.4548',
        'customer_phone' => '0365186563',
        'call_time' => '2026-11-30 14:34:59',
        'queue' => '20000',
    ];

    private $channel;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
        $this->channel = Mockery::mock();
        Log::shouldReceive('channel')->with(MissedTicketRetryTracker::LOG_CHANNEL)->andReturn($this->channel);
    }

    public function test_retry_due_only_after_interval_and_while_attempts_remain(): void
    {
        // Lần thử lại thứ 1 chờ 30 giây, thứ 2 chờ 60 giây... theo RetrySchedule
        $this->assertFalse(MissedTicketRetryTracker::isDue(1, self::NOW - 29, self::NOW));
        $this->assertTrue(MissedTicketRetryTracker::isDue(1, self::NOW - 30, self::NOW));
        $this->assertFalse(MissedTicketRetryTracker::isDue(2, self::NOW - 59, self::NOW));
        $this->assertTrue(MissedTicketRetryTracker::isDue(2, self::NOW - 60, self::NOW));
        $this->assertTrue(MissedTicketRetryTracker::isDue(6, self::NOW - 3600, self::NOW));
        $this->assertFalse(MissedTicketRetryTracker::isDue(7, self::NOW - 3600, self::NOW));
        $this->assertTrue(MissedTicketRetryTracker::isExhausted(7));
        $this->assertFalse(MissedTicketRetryTracker::isExhausted(6));
    }

    public function test_first_failure_logs_warning_and_counts_one_attempt(): void
    {
        $this->channel->shouldReceive('warning')->once()->with(Mockery::pattern('/lần 1\/7/'), Mockery::on(fn ($ctx) => $ctx['loi'] === 'Freshdesk quá hạn mức (429)' && $ctx['so_khach'] === '*******563'));

        (new MissedTicketRetryTracker)->recordFailure($this->call, 0, 'Freshdesk quá hạn mức (429)', self::NOW);

        $state = (new MissedTicketRetryTracker)->state($this->call['call_uniqueid'], 0);
        $this->assertSame(1, $state['attempts']);
        $this->assertSame(self::NOW, $state['last']);
        $this->assertFalse($state['alerted']);
    }

    public function test_last_failure_alerts_manual_ticket_once(): void
    {
        $this->channel->shouldReceive('error')->once()->with(Mockery::pattern('/CẦN TẠO TICKET THỦ CÔNG.*\*\*\*\*\*\*\*563.*7 lần/'), Mockery::any());
        $tracker = new MissedTicketRetryTracker;

        $tracker->recordFailure($this->call, 6, 'HTTP 500', self::NOW);
        // Lần quét sau gặp lại cuộc đã hết lượt: không cảnh báo lặp
        $tracker->markExhaustedAlert($this->call, 7, self::NOW);

        $this->assertTrue($tracker->state($this->call['call_uniqueid'], 0)['alerted']);
    }

    public function test_manual_alert_masks_the_phone_and_points_to_the_history_screen(): void
    {
        $this->channel->shouldReceive('error')->once()->with(
            Mockery::on(fn ($msg) => str_contains($msg, 'số *******563') && ! str_contains($msg, '0365186563') && str_contains($msg, 'Lịch sử')),
            Mockery::on(fn ($ctx) => $ctx['so_khach'] === '*******563' && ! str_contains(json_encode($ctx), '0365186563'))
        );

        (new MissedTicketRetryTracker)->recordFailure($this->call, 6, 'HTTP 500', self::NOW);
    }

    public function test_kill_switch_logs_the_full_phone_again(): void
    {
        config(['app.log_mask_phone' => false]);
        $this->channel->shouldReceive('error')->once()->with(
            Mockery::on(fn ($msg) => str_contains($msg, 'số 0365186563') && ! str_contains($msg, 'Lịch sử')),
            Mockery::on(fn ($ctx) => $ctx['so_khach'] === '0365186563')
        );

        (new MissedTicketRetryTracker)->recordFailure($this->call, 6, 'HTTP 500', self::NOW);
    }

    public function test_recovered_logs_ticket_and_clears_state(): void
    {
        $this->channel->shouldReceive('warning')->once();
        $this->channel->shouldReceive('info')->once()->with(Mockery::pattern('/Ticket #20168 ở lần thử thứ 2/'), Mockery::any());
        $tracker = new MissedTicketRetryTracker;
        $tracker->recordFailure($this->call, 0, 'HTTP 500', self::NOW);

        $tracker->recordRecovered($this->call, 1, '20168');

        // Trạng thái đã xóa: lần sau coi như mới lỗi 1 lần theo mốc truyền vào
        $this->assertSame(['attempts' => 1, 'last' => 123, 'alerted' => false], $tracker->state($this->call['call_uniqueid'], 123));
    }

    public function test_describe_freshdesk_failure(): void
    {
        $this->assertSame('Freshdesk quá hạn mức (429)', CallTicketController::describeFreshdeskFailure(['code' => 429, 'data' => null]));
        // Kết quả "đang chờ hết cờ 429" có sẵn khóa error, vẫn phải gọi đúng là quá hạn mức, không phải lỗi mạng
        $waiting = CallTicketController::describeFreshdeskFailure(['code' => 429, 'error' => 'Freshdesk đang giới hạn số lệnh gọi, thử lại sau 600 giây.', 'retry_after' => 600]);
        $this->assertStringStartsWith('Freshdesk quá hạn mức (429)', $waiting);
        $this->assertStringContainsString('thử lại sau 600 giây', $waiting);
        $this->assertSame(
            'HTTP 400: Validation failed email invalid_value',
            CallTicketController::describeFreshdeskFailure(['code' => 400, 'data' => ['description' => 'Validation failed', 'errors' => [['field' => 'email', 'message' => 'invalid_value']]]])
        );
        $this->assertSame('Không kết nối được Freshdesk: timeout', CallTicketController::describeFreshdeskFailure(['code' => 500, 'error' => 'timeout']));
        $this->assertSame('Không nhận được phản hồi từ Freshdesk', CallTicketController::describeFreshdeskFailure(null));
    }
}
