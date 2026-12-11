<?php

namespace App\Services;

/**
 * Tổng hợp số liệu báo cáo từ danh sách cuộc gọi của CallReportService
 * - #1 Tổng quan cuộc gọi theo kỳ, #2 bảng chiều gọi x kết quả, #3 Hiệu suất Agent, #5 Hàng đợi & khung giờ
 * - Cuộc gọi phân phối tới Agent (đếm mỗi cuộc 1 lần, mỗi cuộc đúng 1 kết quả, xem agentOutcomeInCall):
 *   trả lời (CONNECT), máy khác đã nghe, khách ngắt (cuộc kết thúc vì khách ngắt), nhỡ (cuộc kết thúc mà không ai nghe, khách không ngắt)
 * - AHT = (đàm thoại + ACW) / số cuộc đã xử lý (vào đã trả lời + ra đã nghe máy); thời gian đàm thoại đã gồm thời gian giữ máy
 */
class CallReportAggregator
{
    // Lý do tạm nghỉ "Xử lý sau cuộc gọi" trong reason_list (patch Phần 5.2)
    const AUX_REASON_ACW = 'ACW';

    const DAY_SECONDS = 86400;

    public static function isAnswered(array $call)
    {
        return $call['result'] === 'ANSWERED';
    }

    private static function percent($part, $total)
    {
        return $total > 0 ? round($part * 100 / $total, 1) : 0.0;
    }

    private static function average($sum, $count)
    {
        return $count > 0 ? (int) round($sum / $count) : 0;
    }

    /**
     * @param  array  $filter  queue, direction, result_group (answered|missed), result, date (Y-m-d, ngày của ca), hour (int|null),
     *                         agent_ids ([fd_user_id => true] | null), fd_user_id, agent_metric, window (ReportTimeWindow)
     * @return array
     */
    public static function filterCalls(array $calls, array $filter)
    {
        return array_values(array_filter($calls, function ($call) use ($filter) {
            return self::matchesFilter($call, $filter);
        }));
    }

    private static function matchesFilter(array $call, array $f)
    {
        if (! $f['window']->contains($call['start_ts'])) {
            return false;
        }
        if ($f['queue'] !== '' && $call['queue'] !== $f['queue']) {
            return false;
        }
        if ($f['direction'] !== '' && $call['direction'] !== $f['direction']) {
            return false;
        }
        if ($f['result_group'] !== '' && self::isAnswered($call) !== ($f['result_group'] === 'answered')) {
            return false;
        }
        if ($f['result'] !== '' && $call['result'] !== $f['result']) {
            return false;
        }
        $shift = isset($f['shift']) ? $f['shift'] : null;
        if ($shift !== null) {
            // Ô (ngày, ca) của báo cáo #5: ngày là ngày bắt đầu ca
            $located = ReportShifts::locate([$shift], $call['start_ts']);
            if ($located === null || ($f['date'] !== '' && $located['date'] !== $f['date'])) {
                return false;
            }
        } elseif ($f['date'] !== '' && $f['window']->shiftDate($call['start_ts']) !== $f['date']) {
            return false;
        }
        if ($f['hour'] !== null && (int) substr($call['started_at'], 11, 2) !== $f['hour']) {
            return false;
        }
        if (is_array($f['agent_ids']) && ! self::involvesAgents($call, $f['agent_ids'])) {
            return false;
        }
        $agentId = isset($f['agent_id']) ? $f['agent_id'] : '';
        $agentExt = isset($f['agent_ext']) ? $f['agent_ext'] : '';
        if (($agentId !== '' || $agentExt !== '') && ! self::involvesAgentMatch($call, $agentId, $agentExt)) {
            return false;
        }

        return $f['fd_user_id'] === '' || self::matchesAgentMetric($call, $f['fd_user_id'], $f['agent_metric']);
    }

    /**
     * Một chặng (xử lý chính / lượt đổ chuông / chuyển máy) khớp bộ lọc Agent (fd_user_id) / Máy nhánh (đúng số)
     *
     * @param  string  $agentId  fd_user_id được chọn
     * @param  string  $agentExt
     * @return bool
     */
    private static function legMatchesAgent(array $leg, $agentId, $agentExt)
    {
        if ($agentExt !== '' && (string) (isset($leg['extension']) ? $leg['extension'] : '') !== $agentExt) {
            return false;
        }

        return $agentId === '' || (string) (isset($leg['fd_user_id']) ? $leg['fd_user_id'] : '') === $agentId;
    }

    /**
     * Cuộc gọi do Agent / Máy nhánh được chọn xử lý: nghe máy (hoặc gọi ra), nhận chuyển hay vào hội nghị.
     * Lượt chỉ đổ chuông không tính (VCS C4: mỗi cuộc gọi một Agent; B19: khớp cột Trả lời / Gọi ra của Agent ở #3);
     * lượt đổ chuông của Agent xem ở #3 theo G6.
     */
    private static function involvesAgentMatch(array $call, $agentId, $agentExt)
    {
        foreach (array_merge([$call], self::transfersOf($call)) as $leg) {
            if (self::legMatchesAgent($leg, $agentId, $agentExt)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Các Agent (fd_user_id) có chặng khớp bộ lọc Agent / Máy nhánh trong danh sách cuộc gọi (báo cáo #3)
     *
     * @return array [fd_user_id => true]
     */
    public static function matchingAgentIds(array $calls, $agentId, $agentExt)
    {
        $ids = [];
        foreach ($calls as $call) {
            foreach (array_merge([$call], $call['attempts'], self::transfersOf($call)) as $leg) {
                $fdUserId = (string) (isset($leg['fd_user_id']) ? $leg['fd_user_id'] : '');
                if ($fdUserId !== '' && strpos($fdUserId, 'ext:') !== 0 && self::legMatchesAgent($leg, $agentId, $agentExt)) {
                    $ids[$fdUserId] = true;
                }
            }
        }

        return $ids;
    }

    private static function involvesAgents(array $call, array $agentIds)
    {
        if (isset($agentIds[$call['fd_user_id']])) {
            return true;
        }
        foreach (array_merge($call['attempts'], self::transfersOf($call)) as $leg) {
            if (isset($agentIds[$leg['fd_user_id']])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Chặng chuyển máy đã nghe của cuộc gọi (dữ liệu cache cũ có thể chưa có khóa transfers)
     */
    private static function transfersOf(array $call)
    {
        return isset($call['transfers']) ? $call['transfers'] : [];
    }

    /**
     * Agent nhận cuộc gọi chuyển (khác Agent xử lý chính)
     */
    private static function isTransferReceiver(array $call, $fdUserId)
    {
        if ($fdUserId === '' || $fdUserId === $call['fd_user_id']) {
            return false;
        }
        foreach (self::transfersOf($call) as $transfer) {
            if ($transfer['fd_user_id'] === $fdUserId) {
                return true;
            }
        }

        return false;
    }

    private static function hasAttempt(array $call, $fdUserId, $event)
    {
        foreach ($call['attempts'] as $attempt) {
            if ($attempt['fd_user_id'] === $fdUserId && ($event === '' || $attempt['event'] === $event)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Kết quả của Agent trong một cuộc gọi vào, để Trả lời / Nhỡ / Khách ngắt / Máy khác đã nghe loại trừ nhau (mỗi cuộc một cột)
     * và cộng bốn cột đúng bằng số lượt phân phối:
     * - Agent đã nghe máy (CONNECT)                                           -> answered
     * - Agent khác đã nghe cuộc gọi (kể cả khi Agent này không nghe một vòng) -> other_answered
     * - cuộc kết thúc vì khách ngắt (ABANDONED hoặc có RINGCANCELED)          -> canceled
     * - cuộc kết thúc theo cách khác mà không ai nghe (hết thời gian chờ...)  -> missed
     *
     * @return string answered|other_answered|canceled|missed
     */
    private static function agentOutcomeInCall(array $call, $fdUserId)
    {
        $hasCustomerHangup = false;
        foreach ($call['attempts'] as $attempt) {
            if ($attempt['fd_user_id'] !== $fdUserId) {
                continue;
            }
            if ($attempt['event'] === 'CONNECT') {
                return 'answered';
            }
            $hasCustomerHangup = $hasCustomerHangup || $attempt['event'] === 'RINGCANCELED';
        }
        if (self::isAnswered($call)) {
            return 'other_answered';
        }

        return ($hasCustomerHangup || $call['result'] === 'ABANDONED') ? 'canceled' : 'missed';
    }

    /**
     * Cuộc gọi tạo nên một số liệu của Agent ở báo cáo #3 (drill-down)
     */
    private static function matchesAgentMetric(array $call, $fdUserId, $metric)
    {
        $isOwnOutbound = $call['direction'] === 'outbound' && $call['fd_user_id'] === $fdUserId;
        switch ($metric) {
            case 'outbound':
                return $isOwnOutbound;
            case 'outbound_answered':
                return $isOwnOutbound && self::isAnswered($call);
            case 'answered':
                return ($call['direction'] === 'inbound' && self::hasAttempt($call, $fdUserId, 'CONNECT')) || self::isTransferReceiver($call, $fdUserId);
            case 'missed':
            case 'canceled':
            case 'other_answered':
                // Agent nhận cuộc chuyển của chính cuộc này thì kết quả là Trả lời (xem addTransferStats), không nằm ở ba cột này
                return $call['direction'] === 'inbound' && self::hasAttempt($call, $fdUserId, '') && ! self::isTransferReceiver($call, $fdUserId)
                    && self::agentOutcomeInCall($call, $fdUserId) === $metric;
            case 'offered':
                return self::hasAttempt($call, $fdUserId, '') || self::isTransferReceiver($call, $fdUserId);
            default:
                return $isOwnOutbound || self::hasAttempt($call, $fdUserId, '') || self::isTransferReceiver($call, $fdUserId);
        }
    }

    private static function emptyAgentStats($fdUserId, $agentName)
    {
        return [
            'fd_user_id' => $fdUserId,
            'agent_name' => $agentName,
            'offered' => 0,
            'answered' => 0,
            'missed' => 0,
            'canceled' => 0,
            'other_answered' => 0,
            'outbound' => 0,
            'outbound_answered' => 0,
            'talk_seconds' => 0,
            'hold_seconds' => 0,
            'acw_seconds' => 0,
        ];
    }

    /**
     * Số liệu cuộc gọi theo Agent (chưa gồm ACW và tỷ lệ)
     *
     * @return array [fd_user_id => stats]
     */
    private static function collectAgentCallStats(array $calls)
    {
        $stats = [];
        $touch = function ($fdUserId, $agentName) use (&$stats) {
            if (! isset($stats[$fdUserId])) {
                $stats[$fdUserId] = self::emptyAgentStats($fdUserId, $agentName);
            }
        };
        foreach ($calls as $call) {
            $owner = $call['fd_user_id'];
            // Đếm theo cuộc gọi (khớp danh sách drill-down): mỗi Agent trong 1 cuộc tính 1 lượt phân phối và đúng 1 kết quả
            // (Trả lời / Nhỡ / Khách ngắt, xem agentOutcomeInCall); lượt "máy khác đã nghe" chỉ tính phân phối
            $counted = [];
            if ($call['direction'] === 'inbound') {
                foreach ($call['attempts'] as $attempt) {
                    $fdUserId = $attempt['fd_user_id'];
                    if ($fdUserId === '' || isset($counted[$fdUserId.'|offered'])) {
                        continue;
                    }
                    $touch($fdUserId, $attempt['agent_name']);
                    $counted[$fdUserId.'|offered'] = true;
                    $stats[$fdUserId]['offered']++;
                    $outcome = self::agentOutcomeInCall($call, $fdUserId);
                    if ($outcome !== '') {
                        $counted[$fdUserId.'|'.$outcome] = true;
                        $stats[$fdUserId][$outcome]++;
                    }
                }
            } elseif ($owner !== '') {
                $touch($owner, $call['agent_name']);
                $stats[$owner]['outbound']++;
                if (self::isAnswered($call)) {
                    $stats[$owner]['outbound_answered']++;
                }
            }
            if ($owner !== '' && self::isAnswered($call)) {
                $touch($owner, $call['agent_name']);
                $stats[$owner]['talk_seconds'] += isset($call['handler_talk_seconds']) ? $call['handler_talk_seconds'] : $call['talk_seconds'];
                $stats[$owner]['hold_seconds'] += $call['hold_seconds'];
            }
            self::addTransferStats($stats, $counted, $touch, $call);
        }

        return $stats;
    }

    /**
     * Agent nhận cuộc gọi chuyển: tính 1 lượt được phân phối + trả lời, cộng thời gian đàm thoại / giữ máy sau khi chuyển
     */
    private static function addTransferStats(array &$stats, array &$counted, callable $touch, array $call)
    {
        foreach (self::transfersOf($call) as $transfer) {
            $fdUserId = $transfer['fd_user_id'];
            if (! self::isTransferReceiver($call, $fdUserId)) {
                continue;
            }
            $touch($fdUserId, $transfer['agent_name']);
            // Agent đã được đổ chuông ở cuộc này (kết quả "Nhỡ" / "Khách ngắt" / "Máy khác đã nghe" đã ghi ở trên) rồi lại nhận
            // cuộc chuyển: kết quả của Agent là Trả lời. Bỏ kết quả cũ để mỗi cuộc chỉ nằm ở một cột và bốn cột vẫn cộng bằng Phân phối
            // (QA 11/12/2026: dòng Thịnh Nguyễn 9 phân phối nhưng 3 + 0 + 6 + 2 = 11).
            foreach (['missed', 'canceled', 'other_answered'] as $outcome) {
                if (isset($counted[$fdUserId.'|'.$outcome])) {
                    unset($counted[$fdUserId.'|'.$outcome]);
                    $stats[$fdUserId][$outcome]--;
                }
            }
            foreach (['offered', 'answered'] as $metric) {
                if (! isset($counted[$fdUserId.'|'.$metric])) {
                    $counted[$fdUserId.'|'.$metric] = true;
                    $stats[$fdUserId][$metric]++;
                }
            }
            $stats[$fdUserId]['talk_seconds'] += $transfer['talk_seconds'];
            $stats[$fdUserId]['hold_seconds'] += $transfer['hold_seconds'];
        }
    }

    /**
     * Bổ sung tỷ lệ trả lời / nhỡ và AHT
     */
    public static function finishAgentStats(array $stats)
    {
        $handled = $stats['answered'] + $stats['outbound_answered'];
        $stats['answer_rate'] = self::percent($stats['answered'], $stats['offered']);
        $stats['missed_rate'] = self::percent($stats['missed'], $stats['offered']);
        $stats['handled'] = $handled;
        $stats['aht_seconds'] = self::average($stats['talk_seconds'] + $stats['acw_seconds'], $handled);

        return $stats;
    }

    /**
     * Số giây ACW (Tạm nghỉ lý do ACW) theo Agent, chỉ tính phần nằm trong kỳ / khung giờ
     *
     * @param  string|null  $date  Y-m-d: chỉ tính trong khung của ngày này
     * @return array [fd_user_id => seconds]
     */
    private static function acwByAgent(array $statusRows, ReportTimeWindow $window, $date = null)
    {
        $seconds = [];
        foreach ($statusRows as $row) {
            if ($row['status'] !== 'UNAVAILABLE' || $row['reason_name'] !== self::AUX_REASON_ACW) {
                continue;
            }
            $overlap = $window->overlapSeconds($row['start_ts'], $row['end_ts'], $date);
            if ($overlap > 0) {
                $seconds[$row['fd_user_id']] = (isset($seconds[$row['fd_user_id']]) ? $seconds[$row['fd_user_id']] : 0) + $overlap;
            }
        }

        return $seconds;
    }

    /**
     * Báo cáo #3 - Tổng quan: mỗi dòng là một Agent
     *
     * @param  array|null  $agentIds  [fd_user_id => true] khi lọc theo Nhóm
     * @param  array  $agentNames  [fd_user_id => tên] Agent của tenant (ưu tiên tên Freshdesk)
     * @return array
     */
    public static function agentSummary(array $calls, array $statusRows, ReportTimeWindow $window, $agentIds, array $agentNames)
    {
        $stats = self::collectAgentCallStats($calls);
        foreach (self::acwByAgent($statusRows, $window) as $fdUserId => $seconds) {
            if (! isset($stats[$fdUserId])) {
                $stats[$fdUserId] = self::emptyAgentStats($fdUserId, '');
            }
            $stats[$fdUserId]['acw_seconds'] = $seconds;
        }

        $rows = [];
        foreach ($stats as $fdUserId => $row) {
            if (is_array($agentIds) && ! isset($agentIds[$fdUserId])) {
                continue;
            }
            if (isset($agentNames[$fdUserId]) && $agentNames[$fdUserId] !== '') {
                $row['agent_name'] = $agentNames[$fdUserId];
            }
            $rows[] = self::finishAgentStats($row);
        }
        usort($rows, function ($a, $b) {
            return strcasecmp($a['agent_name'], $b['agent_name']);
        });

        return $rows;
    }

    /**
     * Cộng dồn nhiều dòng Agent thành dòng tổng hợp (nhóm / toàn bộ)
     */
    public static function sumAgentRows(array $rows, $label)
    {
        $total = self::emptyAgentStats('', $label);
        foreach ($rows as $row) {
            foreach (['offered', 'answered', 'missed', 'canceled', 'other_answered', 'outbound', 'outbound_answered', 'talk_seconds', 'hold_seconds', 'acw_seconds'] as $key) {
                $total[$key] += $row[$key];
            }
        }
        $total['agent_count'] = count($rows);

        return self::finishAgentStats($total);
    }

    /**
     * Báo cáo #3 - Chi tiết: số liệu của một Agent theo từng ngày (ngày của ca khi có khung giờ qua đêm)
     */
    public static function agentDaily(array $calls, array $statusRows, ReportTimeWindow $window, $fdUserId)
    {
        $byDate = [];
        foreach ($calls as $call) {
            $byDate[$window->shiftDate($call['start_ts'])][] = $call;
        }

        $rows = [];
        foreach ($window->dates() as $date) {
            $stats = self::collectAgentCallStats(isset($byDate[$date]) ? $byDate[$date] : []);
            $row = isset($stats[$fdUserId]) ? $stats[$fdUserId] : self::emptyAgentStats($fdUserId, '');
            $acw = self::acwByAgent($statusRows, $window, $date);
            $row['acw_seconds'] = isset($acw[$fdUserId]) ? $acw[$fdUserId] : 0;
            $row['date'] = $date;
            if ($row['offered'] + $row['outbound'] + $row['acw_seconds'] > 0) {
                $rows[] = self::finishAgentStats($row);
            }
        }

        return $rows;
    }

    private static function emptyCallStats()
    {
        return [
            'inbound' => 0,
            'inbound_answered' => 0,
            'inbound_missed' => 0,
            'queued' => 0,
            'wait_seconds' => 0,
            'outbound' => 0,
            'outbound_answered' => 0,
            'outbound_unanswered' => 0,
            'agents' => [],
        ];
    }

    private static function addCall(array $stats, array $call)
    {
        if ($call['direction'] === 'inbound') {
            $stats['inbound']++;
            $stats[self::isAnswered($call) ? 'inbound_answered' : 'inbound_missed']++;
            if ($call['queue'] !== '') {
                $stats['queued']++;
                $stats['wait_seconds'] += $call['wait_seconds'];
            }
            if (self::isAnswered($call) && $call['fd_user_id'] !== '') {
                $stats['agents'][$call['fd_user_id']] = true;
            }
        } else {
            $stats['outbound']++;
            $stats[self::isAnswered($call) ? 'outbound_answered' : 'outbound_unanswered']++;
        }

        return $stats;
    }

    public static function finishCallStats(array $stats)
    {
        $stats['answer_rate'] = self::percent($stats['inbound_answered'], $stats['inbound']);
        $stats['missed_rate'] = self::percent($stats['inbound_missed'], $stats['inbound']);
        $stats['avg_wait_seconds'] = self::average($stats['wait_seconds'], $stats['queued']);
        $stats['agents_served'] = count($stats['agents']);
        unset($stats['agents']);

        return $stats;
    }

    /**
     * Mốc đầu kỳ (ngày / tuần bắt đầu thứ Hai / tháng) chứa thời điểm $ts
     */
    private static function periodStartTs($ts, $granularity)
    {
        $dayTs = strtotime(date('Y-m-d', $ts));
        if ($granularity === 'week') {
            return strtotime('-'.(date('N', $dayTs) - 1).' days', $dayTs);
        }

        return $granularity === 'month' ? strtotime(date('Y-m-01', $ts)) : $dayTs;
    }

    private static function nextPeriodTs($periodTs, $granularity)
    {
        if ($granularity === 'week') {
            return strtotime('+7 days', $periodTs);
        }

        return strtotime($granularity === 'month' ? '+1 month' : '+1 day', $periodTs);
    }

    /**
     * Báo cáo #1: số liệu theo kỳ (đủ mọi kỳ trong khoảng, kể cả kỳ không có cuộc gọi) và dòng tổng
     *
     * @param  string  $granularity  day | week | month
     * @return array ['periods' => [...], 'total' => [...]]
     */
    public static function overview(array $calls, ReportTimeWindow $window, $granularity)
    {
        $startTs = $window->dayStartTs();
        $endTs = $window->dayEndTs();
        $periods = [];
        for ($ts = self::periodStartTs($startTs, $granularity); $ts <= $endTs; $ts = self::nextPeriodTs($ts, $granularity)) {
            $periods[date('Y-m-d', $ts)] = array_merge(self::emptyCallStats(), [
                'period' => date('Y-m-d', $ts),
                'from' => date('Y-m-d', max($ts, $startTs)),
                'to' => date('Y-m-d', min(self::nextPeriodTs($ts, $granularity) - 1, $endTs)),
            ]);
        }

        $total = self::emptyCallStats();
        foreach ($calls as $call) {
            $key = date('Y-m-d', self::periodStartTs(strtotime($window->shiftDate($call['start_ts'])), $granularity));
            if (isset($periods[$key])) {
                $periods[$key] = self::addCall($periods[$key], $call);
            }
            $total = self::addCall($total, $call);
        }

        return [
            'periods' => array_values(array_map([self::class, 'finishCallStats'], $periods)),
            'total' => self::finishCallStats($total),
        ];
    }

    /**
     * Báo cáo #2 - Tổng quan: số cuộc gọi theo chiều gọi x kết quả
     */
    public static function directionResultMatrix(array $calls)
    {
        $matrix = ['inbound' => ['total' => 0, 'by_result' => []], 'outbound' => ['total' => 0, 'by_result' => []]];
        foreach ($calls as $call) {
            $cell = &$matrix[$call['direction']];
            $cell['total']++;
            $cell['by_result'][$call['result']] = (isset($cell['by_result'][$call['result']]) ? $cell['by_result'][$call['result']] : 0) + 1;
            unset($cell);
        }

        return $matrix;
    }

    /**
     * Báo cáo #5 - Tổng quan: mỗi dòng là một hàng đợi (chỉ cuộc gọi vào có qua hàng đợi)
     */
    public static function queueSummary(array $calls)
    {
        $queues = [];
        $total = self::emptyCallStats();
        foreach ($calls as $call) {
            if ($call['direction'] !== 'inbound' || $call['queue'] === '') {
                continue;
            }
            if (! isset($queues[$call['queue']])) {
                $queues[$call['queue']] = array_merge(self::emptyCallStats(), ['queue' => $call['queue']]);
            }
            $queues[$call['queue']] = self::addCall($queues[$call['queue']], $call);
            $total = self::addCall($total, $call);
        }
        ksort($queues, SORT_NATURAL);

        return [
            'queues' => array_values(array_map([self::class, 'finishCallStats'], $queues)),
            'total' => self::finishCallStats($total),
        ];
    }

    /**
     * Báo cáo #5 - Chi tiết: một hàng đợi theo ngày x ca trực (ReportShifts); chỉ trả ô (ngày, ca) có cuộc gọi
     * Ngày là ngày của ca: ca qua đêm, giờ sau nửa đêm nằm cùng ngày bắt đầu ca
     *
     * @param  array  $shifts  ReportShifts::load()
     */
    public static function queueSlots(array $calls, $queue, array $shifts)
    {
        $slots = [];
        foreach ($calls as $call) {
            if ($call['direction'] !== 'inbound' || $call['queue'] !== $queue) {
                continue;
            }
            $located = ReportShifts::locate($shifts, $call['start_ts']);
            if ($located === null) {
                continue;
            }
            $key = sprintf('%s %02d', $located['date'], $located['order']);
            if (! isset($slots[$key])) {
                $slots[$key] = array_merge(self::emptyCallStats(), ['date' => $located['date'], 'shift' => $located['order']]);
            }
            $slots[$key] = self::addCall($slots[$key], $call);
        }
        ksort($slots);

        return array_values(array_map([self::class, 'finishCallStats'], $slots));
    }
}
