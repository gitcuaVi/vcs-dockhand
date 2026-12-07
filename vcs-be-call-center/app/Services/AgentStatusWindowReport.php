<?php

namespace App\Services;

/**
 * Báo cáo #4 (agent_status_logs) khi có khung giờ: cắt từng khoảng trạng thái theo khung giờ của từng ngày trong kỳ.
 * Trả dữ liệu cùng dạng với các truy vấn SQL gộp của CallTicketController để phần xử lý sau dùng chung.
 * Không có khung giờ thì CallTicketController vẫn dùng truy vấn SQL như trước.
 */
final class AgentStatusWindowReport
{
    /**
     * Khoảng [bắt đầu, kết thúc] của một dòng; dòng đang mở tính đến hiện tại
     *
     * @return array [startTs, endTs]
     */
    private static function rowSpan($row, $nowTs)
    {
        $startTs = strtotime($row->started_at);
        $endTs = $row->ended_at === null ? $nowTs : strtotime($row->ended_at);

        return [$startTs, max($startTs, $endTs)];
    }

    /**
     * Cấp 1 (Tổng quan): thời lượng theo Agent / trạng thái / lý do và thông tin Agent
     *
     * @param  iterable  $rows  dòng agent_status_logs (fd_user_id, agent_name, extension, hotdesk_session_key, status, reason_name, started_at, ended_at)
     * @return array [durationRows: [{fd_user_id, status, reason_name, seconds}], metaRows: Collection keyBy fd_user_id {agent_name, sessions, extensions}]
     */
    public static function summaryRows($rows, ReportTimeWindow $window, $nowTs)
    {
        $durations = [];
        $meta = [];
        foreach ($rows as $row) {
            [$startTs, $endTs] = self::rowSpan($row, $nowTs);
            $seconds = $window->overlapSeconds($startTs, $endTs);
            if ($seconds <= 0) {
                continue;
            }
            $id = (string) $row->fd_user_id;
            $reason = (string) ($row->reason_name ?? '');
            $key = $id.'|'.$row->status.'|'.$reason;
            if (! isset($durations[$key])) {
                $durations[$key] = (object) ['fd_user_id' => $id, 'status' => (string) $row->status, 'reason_name' => $reason, 'seconds' => 0];
            }
            $durations[$key]->seconds += $seconds;

            if (! isset($meta[$id])) {
                $meta[$id] = ['agent_name' => '', 'sessions' => [], 'extensions' => []];
            }
            if ((string) $row->agent_name > $meta[$id]['agent_name']) {
                $meta[$id]['agent_name'] = (string) $row->agent_name;
            }
            $meta[$id]['sessions'][(string) $row->hotdesk_session_key] = true;
            if ((string) $row->extension !== '') {
                $meta[$id]['extensions'][(string) $row->extension] = true;
            }
        }

        $metaRows = [];
        foreach ($meta as $id => $item) {
            $metaRows[$id] = (object) [
                'fd_user_id' => $id,
                'agent_name' => $item['agent_name'],
                'sessions' => count($item['sessions']),
                'extensions' => implode(',', array_keys($item['extensions'])),
            ];
        }

        return [array_values($durations), collect($metaRows)];
    }

    /**
     * Cấp 2 (Phiên): gộp theo phiên / trạng thái, mốc bắt đầu / kết thúc cắt theo khung giờ
     *
     * @param  iterable  $rows  dòng agent_status_logs (hotdesk_session_key, extension, status, started_at, ended_at)
     * @return array [{hotdesk_session_key, status, extension, first_start, last_end, open_rows, seconds}]
     */
    public static function sessionRows($rows, ReportTimeWindow $window, $nowTs)
    {
        $groups = [];
        foreach ($rows as $row) {
            [$startTs, $endTs] = self::rowSpan($row, $nowTs);
            $bounds = $window->clipBounds($startTs, $endTs);
            if ($bounds === null) {
                continue;
            }
            $key = $row->hotdesk_session_key.'|'.$row->status;
            if (! isset($groups[$key])) {
                $groups[$key] = (object) [
                    'hotdesk_session_key' => (string) $row->hotdesk_session_key,
                    'status' => (string) $row->status,
                    'extension' => '',
                    'first_start' => date('Y-m-d H:i:s', $bounds[0]),
                    'last_end' => date('Y-m-d H:i:s', $bounds[1]),
                    'open_rows' => 0,
                    'seconds' => 0,
                ];
            }
            $group = $groups[$key];
            if ((string) $row->extension > $group->extension) {
                $group->extension = (string) $row->extension;
            }
            $group->first_start = min($group->first_start, date('Y-m-d H:i:s', $bounds[0]));
            $group->last_end = max($group->last_end, date('Y-m-d H:i:s', $bounds[1]));
            if ($row->ended_at === null && $bounds[1] >= $nowTs) {
                $group->open_rows++;
            }
            $group->seconds += $window->overlapSeconds($startTs, $endTs);
        }

        return array_values($groups);
    }

    /**
     * Cấp 3 (Khoảng trạng thái): chỉ khoảng giao khung giờ, mốc và thời lượng cắt theo khung giờ
     *
     * @param  iterable  $rows  dòng agent_status_logs đã sắp theo started_at
     * @return array dòng đã cắt (cùng các trường như bảng), kèm is_open
     */
    public static function intervalRows($rows, ReportTimeWindow $window, $nowTs)
    {
        $data = [];
        foreach ($rows as $row) {
            [$startTs, $endTs] = self::rowSpan($row, $nowTs);
            $bounds = $window->clipBounds($startTs, $endTs);
            if ($bounds === null) {
                continue;
            }
            $isOpen = $row->ended_at === null && $bounds[1] >= $nowTs;
            $data[] = [
                'id' => (int) $row->id,
                'extension' => (string) $row->extension,
                'status' => (string) $row->status,
                'reason_name' => (string) $row->reason_name,
                'reason_note' => (string) $row->reason_note,
                'call_id' => (string) $row->call_id,
                'started_at' => date('Y-m-d H:i:s', $bounds[0]),
                'ended_at' => $isOpen ? '' : date('Y-m-d H:i:s', $bounds[1]),
                'is_open' => $isOpen,
                'duration_seconds' => $window->overlapSeconds($startTs, $endTs),
            ];
        }

        return $data;
    }
}
