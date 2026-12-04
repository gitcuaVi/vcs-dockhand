<?php

namespace App\Services;

/**
 * Báo cáo #6 - Theo dõi xử lý cuộc gọi nhỡ, trạng thái tự suy ra từ cdr (phương án a của Q3, VCS feedback 10/11/2026)
 * - Trường hợp: cuộc gọi vào chưa được trả lời, tính theo ngày phát sinh cuộc nhỡ đầu tiên
 * - Khi trường hợp chưa hoàn tất, các cuộc nhỡ tiếp theo cùng số được gộp vào (kể cả sang ngày sau); sau khi hoàn tất, cuộc nhỡ tiếp theo là trường hợp mới
 * - Gọi lại: cuộc gọi ra tới cùng số (so 9 chữ số cuối) sau thời điểm nhỡ
 * - Chưa xử lý: tổng đài chưa gọi lại (khách gọi lại nhưng chưa Agent nào nghe vẫn là Chưa xử lý)
 * - Đang xử lý: tổng đài đã gọi lại ít nhất một lần nhưng chưa kết nối được với khách
 * - Hoàn tất: tổng đài gọi lại và khách nghe máy, hoặc khách gọi lại và được Agent trả lời (VCS ô G13)
 * - Lịch sử liên hệ: mọi lần gọi vào / gọi ra của trường hợp theo thời điểm thực tế
 * - Agent phụ trách: Agent phụ trách lần tổng đài gọi lại đầu tiên; chưa gọi lại mà khách gọi lại được trả lời thì là Agent tiếp nhận
 *   (Agent phụ trách một cuộc gọi: CallReportService::resolveHandler); Chưa xử lý thì chưa có Agent phụ trách
 * Trường hợp được lưu ở bảng callback_cases (CallbackCaseSync); lớp này chỉ tính toán, không truy cập CSDL
 */
class CallbackTracker
{
    const STATUS_NEW = 'NEW';

    const STATUS_IN_PROGRESS = 'IN_PROGRESS';

    const STATUS_DONE = 'DONE';

    const STATUSES = [self::STATUS_NEW, self::STATUS_IN_PROGRESS, self::STATUS_DONE];

    /**
     * Áp dụng tuần tự các cuộc gọi lên trường hợp đang theo dõi của từng số khách hàng
     *
     * @param  array  $seeds  [phone_key => trường hợp đang mở trước cuộc gọi đầu tiên của $calls]
     * @param  array  $calls  Cuộc gọi theo thứ tự thời gian (CallReportService::getCalls)
     * @return array Các trường hợp sau khi áp dụng: trường hợp gốc đã cập nhật và trường hợp mới phát sinh
     */
    public static function replay(array $seeds, array $calls)
    {
        $timeline = [];
        foreach ($calls as $call) {
            $key = CallReportService::phoneKey($call['customer_phone']);
            if ($key !== '') {
                $timeline[$key][] = $call;
            }
        }

        $cases = [];
        foreach ($seeds as $key => $seed) {
            if (! isset($timeline[$key])) {
                $cases[] = $seed;
            }
        }
        foreach ($timeline as $key => $phoneCalls) {
            $current = isset($seeds[$key]) ? $seeds[$key] : null;
            foreach ($phoneCalls as $call) {
                $isMissed = $call['direction'] === 'inbound' && ! CallReportAggregator::isAnswered($call);
                $isOpen = $current !== null && $current['status'] !== self::STATUS_DONE;
                if ($isMissed && $isOpen) {
                    $current = self::addMissed($current, $call);
                } elseif ($isMissed) {
                    if ($current !== null) {
                        $cases[] = $current;
                    }
                    $current = self::newCase($key, $call);
                } elseif ($isOpen) {
                    $current = self::applyContact($current, $call);
                }
            }
            if ($current !== null) {
                $cases[] = $current;
            }
        }

        return $cases;
    }

    /**
     * Áp dụng lại các cuộc gọi bắt đầu từ $fromTs lên các trường hợp đã lưu
     * - Trường hợp phát sinh từ mốc: xóa và dựng lại từ cuộc gọi
     * - Trường hợp phát sinh trước mốc (mới nhất của mỗi số): cắt về trước mốc làm điểm xuất phát
     *
     * @param  array  $affected  Trường hợp đã lưu của các số có cuộc gọi, có liên hệ từ $fromTs hoặc chưa hoàn tất
     * @param  array  $calls  Cuộc gọi bắt đầu từ $fromTs, theo thứ tự thời gian
     * @return array ['remove_ids' => case_id cần xóa, 'cases' => trường hợp cần ghi]
     */
    public static function applyWindow(array $affected, array $calls, $fromTs)
    {
        $removeIds = [];
        $latestBefore = [];
        foreach ($affected as $case) {
            $key = $case['phone_key'];
            if (strtotime($case['first_missed_at']) >= $fromTs) {
                $removeIds[] = $case['case_id'];
            } elseif (! isset($latestBefore[$key]) || $latestBefore[$key]['first_missed_at'] < $case['first_missed_at']) {
                $latestBefore[$key] = $case;
            }
        }
        $seeds = [];
        foreach ($latestBefore as $key => $case) {
            $removeIds[] = $case['case_id'];
            $seeds[$key] = self::truncate($case, $fromTs);
        }

        return ['remove_ids' => $removeIds, 'cases' => self::replay($seeds, $calls)];
    }

    /**
     * Dựng lại trường hợp từ các lần liên hệ trước $beforeTs (để áp dụng lại các cuộc gọi từ $beforeTs)
     *
     * @return array|null null khi trường hợp phát sinh từ $beforeTs trở đi
     */
    public static function truncate(array $case, $beforeTs)
    {
        $calls = [];
        foreach ($case['history'] as $entry) {
            if (strtotime($entry['started_at']) < $beforeTs) {
                $calls[] = array_merge($entry, [
                    'customer_phone' => $case['customer_phone'],
                    'start_ts' => strtotime($entry['started_at']),
                    'ticket_id' => '',
                ]);
            }
        }
        if (empty($calls)) {
            return null;
        }
        $rebuilt = self::replay([], $calls);

        return array_merge($rebuilt[0], ['ticket_id' => $case['ticket_id']]);
    }

    /**
     * Một dòng lịch sử liên hệ: chiều gọi, thời điểm, kết quả, hàng đợi và Agent thực hiện / tiếp nhận
     */
    private static function historyEntry(array $call)
    {
        $handler = self::handlerOf($call);

        return [
            'call_id' => $call['call_id'],
            'started_at' => $call['started_at'],
            'direction' => $call['direction'],
            'queue' => $call['queue'],
            'agent_name' => $call['agent_name'],
            'result' => $call['result'],
            'talk_seconds' => $call['talk_seconds'],
            'handler_fd_user_id' => $handler['fd_user_id'],
            'handler_name' => $handler['agent_name'],
            'handler_extension' => $handler['extension'],
        ];
    }

    /**
     * Agent phụ trách của một lần liên hệ: cuộc gọi mới đọc từ cdr mang 'handler' (CallbackCaseSync),
     * dòng lịch sử đã lưu mang các trường handler_*; lịch sử lưu trước khi có Agent phụ trách thì lấy Agent của cuộc gọi
     *
     * @return array ['fd_user_id', 'agent_name', 'extension']
     */
    private static function handlerOf(array $call)
    {
        if (isset($call['handler'])) {
            return $call['handler'];
        }
        if (isset($call['handler_name'])) {
            return ['fd_user_id' => (string) $call['handler_fd_user_id'], 'agent_name' => (string) $call['handler_name'], 'extension' => (string) $call['handler_extension']];
        }

        return [
            'fd_user_id' => isset($call['fd_user_id']) ? (string) $call['fd_user_id'] : '',
            'agent_name' => (string) $call['agent_name'],
            'extension' => isset($call['extension']) ? (string) $call['extension'] : '',
        ];
    }

    private static function newCase($phoneKey, array $call)
    {
        return [
            'case_id' => $call['call_id'],
            'phone_key' => $phoneKey,
            'customer_phone' => $call['customer_phone'],
            'queue' => $call['queue'],
            'first_missed_at' => $call['started_at'],
            'last_missed_at' => $call['started_at'],
            'last_event_at' => $call['started_at'],
            'missed_count' => 1,
            'inbound_count' => 1,
            'missed_call_ids' => [$call['call_id']],
            'ticket_id' => $call['ticket_id'],
            'status' => self::STATUS_NEW,
            'callback_count' => 0,
            'last_callback_at' => '',
            'completed_at' => '',
            'completed_by' => '',
            'owner_fd_user_id' => '',
            'owner_name' => '',
            'owner_extension' => '',
            'resolution' => '',
            'history' => [self::historyEntry($call)],
        ];
    }

    private static function addMissed(array $case, array $call)
    {
        $case['last_missed_at'] = $call['started_at'];
        $case['last_event_at'] = $call['started_at'];
        $case['missed_count']++;
        $case['inbound_count']++;
        $case['missed_call_ids'][] = $call['call_id'];
        $case['history'][] = self::historyEntry($call);
        if ($case['ticket_id'] === '') {
            $case['ticket_id'] = $call['ticket_id'];
        }

        return $case;
    }

    /**
     * Ghi nhận một lần liên hệ sau cuộc nhỡ: tổng đài gọi ra (gọi lại) hoặc khách gọi vào lại và được trả lời
     */
    private static function applyContact(array $case, array $call)
    {
        $isAnswered = CallReportAggregator::isAnswered($call);
        $entry = self::historyEntry($call);
        $case['history'][] = $entry;
        $case['last_event_at'] = $call['started_at'];
        // Agent phụ trách: lần liên hệ đầu tiên (gọi lại đầu tiên, hoặc khách gọi lại được trả lời khi chưa gọi lại)
        if (empty($case['owner_name']) && $entry['handler_name'] !== '') {
            $case['owner_fd_user_id'] = $entry['handler_fd_user_id'];
            $case['owner_name'] = $entry['handler_name'];
            $case['owner_extension'] = $entry['handler_extension'];
        }

        if ($call['direction'] === 'outbound') {
            $case['callback_count']++;
            $case['last_callback_at'] = $call['started_at'];
            $case['status'] = $isAnswered ? self::STATUS_DONE : self::STATUS_IN_PROGRESS;
            $case['resolution'] = $isAnswered ? 'callback' : '';
        } else {
            $case['inbound_count']++;
            $case['status'] = self::STATUS_DONE;
            $case['resolution'] = 'customer_called_back';
        }

        if ($case['status'] === self::STATUS_DONE) {
            $case['completed_at'] = $call['started_at'];
            $case['completed_by'] = $call['agent_name'];
        }

        return $case;
    }
}
