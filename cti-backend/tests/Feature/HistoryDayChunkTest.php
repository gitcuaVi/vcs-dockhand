<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\HistoryEndpointFixture;
use Tests\TestCase;

/**
 * Lịch sử cuộc gọi: xuất file theo từng ngày (complete_edges=1). Mỗi cuộc gọi phải xuất hiện đúng một lần
 * trong chuỗi các ngày liên tiếp, kể cả cuộc vắt qua nửa đêm (cùng linkedid có chặng ở hai ngày).
 */
final class HistoryDayChunkTest extends TestCase
{
    use HistoryEndpointFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHistoryFixture();
    }

    private function legAt(string $linkedId, string $uniqueId, string $dst, string $at): void
    {
        $this->cdr($linkedId, $uniqueId, '0912345678', $dst, 'Dial', 'NO ANSWER', $at, 0, 'PJSIP/FPT_Trunk-0000b0', "PJSIP/{$dst}-0000b1");
    }

    /**
     * Mã cuộc (linkedid) của từng dòng Lịch sử, đã sắp xếp; mỗi cuộc lặp lại sẽ xuất hiện nhiều lần
     *
     * @param  array<int, array<string, mixed>>  $calls
     * @return array<int, string>
     */
    private function callIds(array $calls): array
    {
        $ids = array_map(fn (array $c): string => (string) ($c['linkedid'] ?? $c['call_id']), $calls);
        sort($ids);

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<int, string>
     */
    private function dayCallIds(string $day, array $extra = []): array
    {
        $data = $this->history(['2000', '2001'], array_merge(['export' => 1, 'complete_edges' => 1], $extra), $day, $day);
        return $this->callIds($data['calls']);
    }

    #[Test]
    public function call_crossing_midnight_is_exported_once_in_the_day_it_started(): void
    {
        $this->legAt('span', 'span-1', '2001', '2026-12-03 23:59:50');
        $this->legAt('span', 'span-2', '2000', '2026-12-04 00:00:10');
        $this->legAt('plain', 'plain', '2001', '2026-12-04 09:00:00');

        $this->assertSame(['span'], $this->dayCallIds('2026-12-03'));
        $this->assertSame(['plain'], $this->dayCallIds('2026-12-04'));
    }

    #[Test]
    public function without_the_flag_a_crossing_call_is_split_in_two_days(): void
    {
        $this->legAt('span', 'span-1', '2001', '2026-12-03 23:59:50');
        $this->legAt('span', 'span-2', '2000', '2026-12-04 00:00:10');

        $second = $this->history(['2000', '2001'], ['export' => 1], '2026-12-04', '2026-12-04');

        $this->assertSame(['span'], $this->callIds($second['calls']));
    }

    #[Test]
    public function day_by_day_union_equals_one_wide_request(): void
    {
        $this->legAt('a', 'a', '2001', '2026-12-02 10:00:00');
        $this->legAt('b', 'b-1', '2001', '2026-12-02 23:59:55');
        $this->legAt('b', 'b-2', '2000', '2026-12-03 00:00:05');
        $this->legAt('c', 'c', '2000', '2026-12-03 12:00:00');
        $this->legAt('d', 'd-1', '2001', '2026-12-03 23:59:58');
        $this->legAt('d', 'd-2', '2000', '2026-12-04 00:00:20');
        $this->legAt('e', 'e', '2001', '2026-12-04 08:00:00');

        $chunked = array_merge($this->dayCallIds('2026-12-02'), $this->dayCallIds('2026-12-03'), $this->dayCallIds('2026-12-04'));
        sort($chunked);
        $wide = $this->history(['2000', '2001'], ['export' => 1], '2026-12-02', '2026-12-04');
        $wideIds = $this->callIds($wide['calls']);

        $this->assertSame($wideIds, $chunked);
        $this->assertSame(['a', 'b', 'c', 'd', 'e'], $chunked);
    }

    #[Test]
    public function overnight_window_keeps_each_call_in_a_single_day(): void
    {
        $this->legAt('night', 'night', '2001', '2026-12-03 23:30:00');
        $this->legAt('next-morning', 'next-morning', '2001', '2026-12-04 02:00:00');
        $this->legAt('noon', 'noon', '2001', '2026-12-04 12:00:00');
        $window = ['time_from' => '22:00', 'time_to' => '06:00'];

        $this->assertSame(['next-morning', 'night'], $this->dayCallIds('2026-12-03', $window));
        $this->assertSame([], $this->dayCallIds('2026-12-04', $window));
    }

    #[Test]
    public function call_started_before_the_day_is_not_exported_again_even_with_a_window(): void
    {
        $this->legAt('span', 'span-1', '2001', '2026-12-02 23:59:50');
        $this->legAt('span', 'span-2', '2000', '2026-12-03 00:00:10');

        $this->assertSame([], $this->dayCallIds('2026-12-03', ['time_from' => '00:00', 'time_to' => '12:00']));
        $this->assertSame([], $this->dayCallIds('2026-12-03'));
    }
}
