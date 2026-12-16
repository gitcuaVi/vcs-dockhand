<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\RetrySchedule;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Lịch thử lại dùng chung cho Private Note ghi âm và Ticket cuộc nhỡ: 6 lần, giãn cách tăng dần, tổng khoảng 31 phút.
 */
final class RetryScheduleTest extends TestCase
{
    #[Test]
    public function there_are_six_retries_with_strictly_increasing_delays(): void
    {
        $this->assertSame(6, RetrySchedule::MAX_RETRIES);
        $this->assertCount(RetrySchedule::MAX_RETRIES, RetrySchedule::DELAYS_SECONDS);

        $previous = 0;
        foreach (RetrySchedule::DELAYS_SECONDS as $delay) {
            $this->assertGreaterThan($previous, $delay);
            $previous = $delay;
        }
    }

    #[Test]
    public function first_retry_waits_half_a_minute_and_the_whole_schedule_stays_near_half_an_hour(): void
    {
        $this->assertSame(30, RetrySchedule::delayAfter(0));
        $this->assertSame(31 * 60 + 30, array_sum(RetrySchedule::DELAYS_SECONDS));
    }

    #[Test]
    public function delay_follows_the_number_of_failed_attempts_and_stays_on_the_last_step_beyond_the_schedule(): void
    {
        $this->assertSame([30, 60, 120, 240, 480, 960], array_map(RetrySchedule::delayAfter(...), [0, 1, 2, 3, 4, 5]));
        $this->assertSame(960, RetrySchedule::delayAfter(6));
        $this->assertSame(960, RetrySchedule::delayAfter(99));
    }

    #[Test]
    public function next_at_is_a_database_datetime_after_the_delay(): void
    {
        $now = 1796030000;

        $this->assertSame(date('Y-m-d H:i:s', $now + 30), RetrySchedule::nextAt(0, $now));
        $this->assertSame(date('Y-m-d H:i:s', $now + 120), RetrySchedule::nextAt(2, $now));
    }

    #[Test]
    public function rate_limit_wait_is_capped_and_never_below_one_second(): void
    {
        $this->assertSame(1, RetrySchedule::rateLimitWait(0));
        $this->assertSame(45, RetrySchedule::rateLimitWait(45));
        $this->assertSame(RetrySchedule::MAX_RATE_LIMIT_WAIT_SECONDS, RetrySchedule::rateLimitWait(99999));
    }
}
