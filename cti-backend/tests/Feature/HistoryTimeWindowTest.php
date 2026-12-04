<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\HistoryEndpointFixture;
use Tests\TestCase;

/**
 * Lịch sử cuộc gọi: khung giờ (time_from, time_to) lặp lại mỗi ngày trong kỳ, cùng quy tắc với Báo cáo hiệu suất
 * (ReportTimeWindow): [time_from, time_to), time_to <= time_from là khung qua đêm thuộc ngày bắt đầu.
 */
final class HistoryTimeWindowTest extends TestCase
{
    use HistoryEndpointFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHistoryFixture();
    }

    /** Cuộc gọi thẳng vào máy 2001, không nghe (nhỡ), mã cuộc = $id */
    private function missedAt(string $id, string $at): void
    {
        $this->cdr($id, $id, '0912345678', '2001', 'Dial', 'NO ANSWER', $at, 0, 'PJSIP/FPT_Trunk-0000b0', 'PJSIP/2001-0000b1');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function callIds(array $data): array
    {
        $ids = array_column($data['calls'], 'call_id');
        sort($ids);

        return $ids;
    }

    #[Test]
    public function daytime_window_keeps_only_calls_started_inside_it(): void
    {
        $this->missedAt('before', '2026-12-04 07:59:59');
        $this->missedAt('start', '2026-12-04 08:00:00');
        $this->missedAt('inside', '2026-12-04 11:59:59');
        $this->missedAt('end', '2026-12-04 12:00:00');

        $data = $this->history(['2000', '2001'], ['time_from' => '08:00', 'time_to' => '12:00']);

        $this->assertSame(['inside', 'start'], $this->callIds($data));
        $this->assertSame(2, $data['summary']['missed_calls']);
        $this->assertSame(2, $data['pagination']['total_records']);
    }

    #[Test]
    public function overnight_window_belongs_to_the_start_day_and_reaches_into_the_next_morning(): void
    {
        $this->missedAt('prev-shift-tail', '2026-12-03 02:00:00');
        $this->missedAt('noon', '2026-12-03 12:00:00');
        $this->missedAt('night', '2026-12-03 23:30:00');
        $this->missedAt('next-morning', '2026-12-04 02:00:00');
        $this->missedAt('after', '2026-12-04 06:00:00');

        $data = $this->history(['2000', '2001'], ['time_from' => '22:00', 'time_to' => '06:00'], '2026-12-03', '2026-12-03');

        $this->assertSame(['next-morning', 'night'], $this->callIds($data));
        $this->assertSame(2, $data['summary']['missed_calls']);
    }

    #[Test]
    public function without_a_window_every_call_of_the_day_is_returned(): void
    {
        $this->missedAt('a', '2026-12-04 00:00:01');
        $this->missedAt('b', '2026-12-04 12:00:00');
        $this->missedAt('c', '2026-12-04 23:59:58');

        $this->assertSame(['a', 'b', 'c'], $this->callIds($this->history(['2000', '2001'])));
        $this->assertSame(['a', 'b', 'c'], $this->callIds($this->history(['2000', '2001'], ['time_from' => '', 'time_to' => ''])));
    }

    #[Test]
    public function incomplete_or_equal_window_is_rejected_with_a_readable_message(): void
    {
        $this->missedAt('a', '2026-12-04 09:00:00');

        $this->callHistory(['2000', '2001'], ['time_from' => '08:00'])->assertStatus(400)
            ->assertJsonPath('message', 'Khung giờ không hợp lệ: cần nhập đủ giờ bắt đầu và giờ kết thúc');
        $this->callHistory(['2000', '2001'], ['time_from' => '08:00', 'time_to' => '08:00'])->assertStatus(400)
            ->assertJsonPath('message', 'Khung giờ không hợp lệ: giờ bắt đầu trùng giờ kết thúc');
        $this->callHistory(['2000', '2001'], ['time_from' => '8h', 'time_to' => '12:00'])->assertStatus(400)
            ->assertJsonPath('message', 'Khung giờ không hợp lệ: giờ phải có dạng HH:MM');
    }
}
