<?php

namespace App\Services;

/**
 * Báo cáo #4 - Cấp Ngày: thời gian làm việc của một Agent theo từng ngày trong kỳ (agent_status_logs).
 * Mỗi khoảng trạng thái được chia vào các ngày theo ReportTimeWindow::segments($date): không có khung giờ là cả ngày,
 * có khung giờ thì chỉ phần trong khung của ngày đó (khung qua đêm thuộc ngày bắt đầu).
 * Số phiên của một ngày khớp danh sách phiên khi xem kỳ từ ngày đó đến ngày đó (report-sessions).
 */
final class AgentStatusDayReport
{
    /**
     * @param  iterable  $rows  dòng agent_status_logs không gồm OFFLINE (hotdesk_session_key, extension, status, reason_name, started_at, ended_at)
     * @param  int  $nowTs
     * @return array [{date, first_start, last_end, is_open, sessions, extensions, total_seconds, by_status, by_reason}] mới nhất trước
     */
    public static function dayRows($rows, ReportTimeWindow $window, $nowTs)
    {
        $segmentsByDate = [];
        foreach ($window->dates() as $date) {
            $segmentsByDate[$date] = $window->segments($date);
        }

        $days = [];
        foreach ($rows as $row) {
            $startTs = strtotime($row->started_at);
            $isOpenRow = $row->ended_at === null;
            $endTs = max($startTs, $isOpenRow ? $nowTs : strtotime($row->ended_at));
            foreach ($segmentsByDate as $date => $segments) {
                $bounds = self::dayBounds($startTs, $endTs, $segments, $window->hasWindow());
                if ($bounds === null) {
                    continue;
                }
                if (! isset($days[$date])) {
                    $days[$date] = [
                        'date' => $date,
                        'first_start' => $bounds[0],
                        'last_end' => $bounds[1],
                        'is_open' => false,
                        'sessions' => [],
                        'extensions' => [],
                        'total_seconds' => 0,
                        'by_status' => [],
                        'by_reason' => [],
                    ];
                }
                $day = &$days[$date];
                $day['first_start'] = min($day['first_start'], $bounds[0]);
                $day['last_end'] = max($day['last_end'], $bounds[1]);
                $day['is_open'] = $day['is_open'] || ($isOpenRow && $bounds[1] >= $nowTs);
                $day['sessions'][(string) $row->hotdesk_session_key] = true;
                if ((string) $row->extension !== '') {
                    $day['extensions'][(string) $row->extension] = true;
                }
                $seconds = self::daySeconds($startTs, $endTs, $date, $window);
                $status = (string) $row->status;
                $day['total_seconds'] += $seconds;
                $day['by_status'][$status] = ($day['by_status'][$status] ?? 0) + $seconds;
                $reason = AuxReasonDefaults::reportKey((string) $row->reason_name);
                if ($status === 'UNAVAILABLE' && $reason !== '') {
                    $day['by_reason'][$reason] = ($day['by_reason'][$reason] ?? 0) + $seconds;
                }
                unset($day);
            }
        }

        krsort($days);
        $result = [];
        foreach ($days as $day) {
            $result[] = array_merge($day, [
                'first_start' => date('Y-m-d H:i:s', $day['first_start']),
                'last_end' => date('Y-m-d H:i:s', $day['last_end']),
                'sessions' => count($day['sessions']),
                'extensions' => array_keys($day['extensions']),
            ]);
        }

        return $result;
    }

    /**
     * Số giây của khoảng trong ngày $date. Không có khung giờ: ngày tính đến 00:00 hôm sau (ngày cuối kỳ đến 23:59:59 như cấp Tổng quan)
     * để khoảng kéo qua nửa đêm không mất 1 giây và tổng các ngày bằng tổng của cả kỳ.
     */
    private static function daySeconds($startTs, $endTs, $date, ReportTimeWindow $window)
    {
        if ($window->hasWindow()) {
            return $window->overlapSeconds($startTs, $endTs, $date);
        }
        $dayTs = strtotime($date.' 00:00:00');
        $segStart = max($dayTs, $window->dayStartTs());
        $segEnd = min($dayTs + ReportTimeWindow::DAY_SECONDS, $window->dayEndTs());

        return max(0, min($endTs, $segEnd) - max($startTs, $segStart));
    }

    /**
     * Phần của khoảng [$startTs, $endTs] nằm trong các khoảng tính giờ của một ngày.
     * Không có khung giờ: giao kể cả chạm mốc (như điều kiện chồng lấn SQL của report-sessions);
     * có khung giờ: phải giao thật sự (như ReportTimeWindow::clipBounds).
     *
     * @return array|null [startTs, endTs]
     */
    private static function dayBounds($startTs, $endTs, array $segments, $hasWindow)
    {
        $first = null;
        $last = null;
        foreach ($segments as $segment) {
            $s = max($startTs, $segment[0]);
            $e = min($endTs, $segment[1]);
            if ($hasWindow ? $e > $s : $e >= $s) {
                $first = $first === null ? $s : min($first, $s);
                $last = $last === null ? $e : max($last, $e);
            }
        }

        return $first === null ? null : [$first, $last];
    }
}
