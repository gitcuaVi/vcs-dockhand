<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\CallReportAggregator;
use App\Services\CallReportService;
use App\Services\ReportTimeWindow;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Báo cáo #3 Hiệu suất Agent: Trả lời / Nhỡ / Khách ngắt / Máy khác đã nghe loại trừ nhau theo KẾT QUẢ CỦA CUỘC GỌI,
 * nên cộng bốn cột đúng bằng Phân phối:
 * - Nhỡ = Agent được đổ chuông, cuộc kết thúc mà không ai nghe và khách không ngắt (hết thời gian chờ...)
 * - Khách ngắt = Agent được đổ chuông, cuộc kết thúc vì khách ngắt
 * - Máy khác đã nghe = Agent được đổ chuông (kể cả không nghe một vòng) nhưng Agent khác đã nghe cuộc gọi
 * Dữ liệu mô phỏng các cuộc thật 03-04/12/2026 của máy 2001 (Y Nguyen).
 */
final class AgentOutcomeColumnsTest extends TestCase
{
    private const Y = 'y-153039309393';

    private const Z = 'z-153032421510';

    private const W = 'w-153049239162';

    /**
     * @param  array<int, array{0: string, 1: string}>  $attempts  [fd_user_id, event]
     * @return array<string, mixed>
     */
    private function call(string $id, string $result, array $attempts, string $owner = ''): array
    {
        return [
            'call_id' => $id, 'direction' => 'inbound', 'result' => $result, 'queue' => '20000', 'fd_user_id' => $owner,
            'agent_name' => $owner, 'started_at' => '2026-12-04 10:00:00', 'start_ts' => strtotime('2026-12-04 10:00:00'),
            'talk_seconds' => 0, 'hold_seconds' => 0, 'transfers' => [],
            'attempts' => array_map(fn (array $a): array => ['fd_user_id' => $a[0], 'agent_name' => $a[0], 'event' => $a[1], 'ring_seconds' => 15, 'ts' => 0], $attempts),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function calls(): array
    {
        $ring = 'RINGNOANSWER';
        $cancel = 'RINGCANCELED';

        return [
            // 11:17 hết thời gian chờ: 3 vòng không ai nghe
            $this->call('timeout', 'TIMEOUT', [[self::Y, $ring], [self::Y, $ring], [self::Y, $ring], [self::Z, $ring]]),
            // 08:48 vòng 1 không nghe, vòng 2 khách ngắt (có ghi RINGCANCELED)
            $this->call('abandon-logged', 'ABANDONED', [[self::Y, $ring], [self::Y, $cancel], [self::Z, $ring], [self::Z, $cancel]]),
            // 10:10 vòng 1 không nghe, khách ngắt nhưng không ghi RINGCANCELED
            $this->call('abandon-unlogged', 'ABANDONED', [[self::Y, $ring]]),
            // khách ngắt khi máy mới đổ chuông
            $this->call('abandon-ringing', 'ABANDONED', [[self::Y, $cancel]]),
            // 18:41 Y không nghe vòng 1, Z nghe vòng 2; W chỉ bị hủy chuông vì Z đã nghe
            $this->call('answered-by-other', 'ANSWERED', [[self::Y, $ring], [self::Z, 'CONNECT'], [self::W, CallReportService::EVENT_RING_OTHER_ANSWERED]], self::Z),
            // Y không nghe vòng 1 rồi nghe vòng 2
            $this->call('answered-round-2', 'ANSWERED', [[self::Y, $ring], [self::Y, 'CONNECT']], self::Y),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function rowsByAgent(): array
    {
        $window = ReportTimeWindow::parse('2026-12-04', '2026-12-04', '', '');
        $rows = CallReportAggregator::agentSummary($this->calls(), [], $window, null, []);

        return array_column($rows, null, 'fd_user_id');
    }

    /**
     * @return array<int, string>
     */
    private function drillIds(string $agent, string $metric): array
    {
        $window = ReportTimeWindow::parse('2026-12-04', '2026-12-04', '', '');
        $filter = [
            'queue' => '', 'direction' => '', 'result_group' => '', 'result' => '', 'date' => '', 'hour' => null, 'agent_ids' => null,
            'fd_user_id' => $agent, 'agent_metric' => $metric, 'window' => $window,
        ];
        $ids = array_column(CallReportAggregator::filterCalls($this->calls(), $filter), 'call_id');
        sort($ids);

        return $ids;
    }

    #[Test]
    public function missed_is_only_for_calls_nobody_answered_and_the_customer_did_not_hang_up(): void
    {
        $y = $this->rowsByAgent()[self::Y];

        $this->assertSame(6, $y['offered']);
        $this->assertSame(1, $y['answered']);
        $this->assertSame(1, $y['missed']);
        $this->assertSame(3, $y['canceled']);
        $this->assertSame(1, $y['other_answered']);
    }

    #[Test]
    public function call_answered_by_another_agent_is_not_missed_even_if_this_agent_let_a_round_ring(): void
    {
        $rows = $this->rowsByAgent();

        $this->assertSame(['timeout'], $this->drillIds(self::Y, 'missed'));
        $this->assertSame(['answered-by-other'], $this->drillIds(self::Y, 'other_answered'));
        $this->assertSame(['answered-by-other'], $this->drillIds(self::W, 'other_answered'));
        $this->assertSame(1, $rows[self::W]['other_answered']);
        $this->assertSame(0, $rows[self::W]['missed']);
        $this->assertSame(0, $rows[self::W]['canceled']);
    }

    #[Test]
    public function each_call_lands_in_exactly_one_column_per_agent(): void
    {
        foreach ($this->rowsByAgent() as $row) {
            $this->assertSame($row['offered'], $row['answered'] + $row['missed'] + $row['canceled'] + $row['other_answered'], 'Agent '.$row['fd_user_id']);
        }
    }

    #[Test]
    public function drill_down_lists_match_the_counts_and_never_overlap(): void
    {
        foreach ([self::Y, self::Z, self::W] as $agent) {
            $row = $this->rowsByAgent()[$agent];
            $all = [];
            foreach (['answered', 'missed', 'canceled', 'other_answered'] as $metric) {
                $ids = $this->drillIds($agent, $metric);
                $this->assertCount($row[$metric], $ids, "{$agent} {$metric}");
                $all = array_merge($all, $ids);
            }
            $this->assertSame($row['offered'], count(array_unique($all)), "{$agent} partition");
            $this->assertSame(count($all), count(array_unique($all)), "{$agent} overlap");
        }
        $this->assertSame(['abandon-logged', 'abandon-ringing', 'abandon-unlogged'], $this->drillIds(self::Y, 'canceled'));
    }

    /**
     * Cuộc vào hàng đợi: Z nghe, rồi chuyển cho Y; Y đã được đổ chuông (không nghe) ở vòng đầu, W bị hủy chuông.
     *
     * @return array<int, array<string, mixed>>
     */
    private function transferredCalls(): array
    {
        $call = $this->call('transferred-in', 'ANSWERED', [[self::Y, 'RINGNOANSWER'], [self::Z, 'CONNECT'], [self::W, CallReportService::EVENT_RING_OTHER_ANSWERED]], self::Z);
        $call['transfers'] = [['fd_user_id' => self::Y, 'agent_name' => self::Y, 'talk_seconds' => 40, 'hold_seconds' => 0]];

        return [$call];
    }

    #[Test]
    public function agent_who_was_rung_and_then_received_the_transfer_counts_it_once_as_answered(): void
    {
        $window = ReportTimeWindow::parse('2026-12-04', '2026-12-04', '', '');
        $rows = array_column(CallReportAggregator::agentSummary($this->transferredCalls(), [], $window, null, []), null, 'fd_user_id');

        $y = $rows[self::Y];
        $this->assertSame(1, $y['offered']);
        $this->assertSame(1, $y['answered']);
        $this->assertSame(0, $y['other_answered'], 'đã nhận cuộc chuyển thì không còn là "máy khác đã nghe"');
        $this->assertSame(0, $y['missed']);
        $this->assertSame(0, $y['canceled']);
        foreach ($rows as $row) {
            $this->assertSame($row['offered'], $row['answered'] + $row['missed'] + $row['canceled'] + $row['other_answered'], 'Agent '.$row['fd_user_id']);
        }
    }

    #[Test]
    public function drill_down_of_a_transfer_receiver_matches_the_counts(): void
    {
        $window = ReportTimeWindow::parse('2026-12-04', '2026-12-04', '', '');
        $filter = static fn (string $metric): array => [
            'queue' => '', 'direction' => '', 'result_group' => '', 'result' => '', 'date' => '', 'hour' => null, 'agent_ids' => null,
            'fd_user_id' => self::Y, 'agent_metric' => $metric, 'window' => $window,
        ];
        $ids = fn (string $metric): array => array_column(CallReportAggregator::filterCalls($this->transferredCalls(), $filter($metric)), 'call_id');

        $this->assertSame(['transferred-in'], $ids('answered'));
        $this->assertSame([], $ids('other_answered'));
        $this->assertSame([], $ids('missed'));
        $this->assertSame([], $ids('canceled'));
    }

    #[Test]
    public function summary_row_adds_up_to_offered_calls(): void
    {
        $total = CallReportAggregator::sumAgentRows(array_values($this->rowsByAgent()), 'Tổng cộng');

        $this->assertSame($total['offered'], $total['answered'] + $total['missed'] + $total['canceled'] + $total['other_answered']);
        $this->assertSame(10, $total['offered']);
    }
}
