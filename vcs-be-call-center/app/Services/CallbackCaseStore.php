<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Báo cáo #6 - Đọc / ghi trường hợp cuộc gọi nhỡ đã tính sẵn (bảng dự án callback_cases, callback_case_sync_state)
 * Lược đồ: docs_vi_tran/patch_call_center_standalone.sql Phần 6
 */
class CallbackCaseStore
{
    const CASES_TABLE = 'callback_cases';

    const STATE_TABLE = 'callback_case_sync_state';

    const WRITE_CHUNK = 200;

    const QUERY_CHUNK = 500;

    const DATETIME_FIELDS = ['first_missed_at', 'last_missed_at', 'last_event_at', 'last_callback_at', 'completed_at'];

    const INT_FIELDS = ['missed_count', 'inbound_count', 'callback_count'];

    const TEXT_FIELDS = ['case_id', 'phone_key', 'customer_phone', 'queue', 'status', 'completed_by', 'resolution', 'ticket_id',
        'owner_fd_user_id', 'owner_name', 'owner_extension'];

    // Cột trả về cho danh sách trường hợp (không gồm lịch sử liên hệ)
    const LIST_COLUMNS = ['case_id', 'customer_phone', 'queue', 'status', 'first_missed_at', 'last_missed_at', 'missed_count', 'inbound_count',
        'callback_count', 'last_callback_at', 'completed_at', 'completed_by', 'resolution', 'ticket_id',
        'owner_fd_user_id', 'owner_name', 'owner_extension'];

    private static function encode($tenantId, array $case, $now)
    {
        $row = ['tenant_id' => $tenantId, 'created_at' => $now, 'updated_at' => $now];
        foreach (self::TEXT_FIELDS as $field) {
            // Trường hợp lưu trước khi có cột Agent phụ trách không mang owner_*: ghi null
            $value = isset($case[$field]) ? (string) $case[$field] : '';
            $row[$field] = $value === '' ? null : $value;
        }
        foreach (self::DATETIME_FIELDS as $field) {
            $row[$field] = $case[$field] === '' ? null : $case[$field];
        }
        foreach (self::INT_FIELDS as $field) {
            $row[$field] = (int) $case[$field];
        }
        $row['missed_call_ids'] = json_encode(array_values($case['missed_call_ids']), JSON_UNESCAPED_UNICODE);
        $row['history'] = json_encode(array_values($case['history']), JSON_UNESCAPED_UNICODE);

        return $row;
    }

    /**
     * Dòng CSDL -> trường hợp (cùng cấu trúc CallbackTracker); thiếu cột history / missed_call_ids thì bỏ qua
     */
    public static function decode($row)
    {
        $data = (array) $row;
        $case = [];
        foreach (array_merge(self::TEXT_FIELDS, self::DATETIME_FIELDS) as $field) {
            if (array_key_exists($field, $data)) {
                $case[$field] = $data[$field] === null ? '' : (string) $data[$field];
            }
        }
        foreach (self::INT_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $case[$field] = (int) $data[$field];
            }
        }
        foreach (['missed_call_ids', 'history'] as $field) {
            if (array_key_exists($field, $data)) {
                $decoded = json_decode((string) $data[$field], true);
                if (! is_array($decoded)) {
                    throw new \RuntimeException("callback_cases.{$field} không hợp lệ ở trường hợp ".$data['case_id']);
                }
                $case[$field] = $decoded;
            }
        }

        return $case;
    }

    /**
     * Trường hợp của các số khách hàng có thể bị ảnh hưởng khi áp dụng lại cuộc gọi từ $fromTs:
     * có liên hệ từ $fromTs trở đi hoặc chưa hoàn tất
     */
    public static function loadAffected($tenantId, array $phoneKeys, $fromTs)
    {
        $from = date('Y-m-d H:i:s', $fromTs);
        $cases = [];
        foreach (array_chunk($phoneKeys, self::QUERY_CHUNK) as $chunk) {
            $rows = DB::table(self::CASES_TABLE)
                ->where('tenant_id', $tenantId)
                ->whereIn('phone_key', $chunk)
                ->where(function ($q) use ($from) {
                    $q->where('last_event_at', '>=', $from)->orWhere('status', '<>', CallbackTracker::STATUS_DONE);
                })
                ->get();
            foreach ($rows as $row) {
                $cases[] = self::decode($row);
            }
        }

        return $cases;
    }

    /**
     * Thay thế các trường hợp: xóa $removeIds và ghi lại $cases (cùng một giao dịch, chạy lại nhiều lần cho cùng kết quả)
     */
    public static function replaceCases($tenantId, array $removeIds, array $cases)
    {
        $now = date('Y-m-d H:i:s');
        $ids = array_values(array_unique(array_merge($removeIds, array_map(function ($case) {
            return $case['case_id'];
        }, $cases))));
        DB::transaction(function () use ($tenantId, $ids, $cases, $now) {
            foreach (array_chunk($ids, self::QUERY_CHUNK) as $chunk) {
                DB::table(self::CASES_TABLE)->where('tenant_id', $tenantId)->whereIn('case_id', $chunk)->delete();
            }
            $rows = array_map(function ($case) use ($tenantId, $now) {
                return self::encode($tenantId, $case, $now);
            }, $cases);
            foreach (array_chunk($rows, self::WRITE_CHUNK) as $chunk) {
                DB::table(self::CASES_TABLE)->insert($chunk);
            }
        });
    }

    public static function clearTenant($tenantId)
    {
        DB::transaction(function () use ($tenantId) {
            DB::table(self::CASES_TABLE)->where('tenant_id', $tenantId)->delete();
            DB::table(self::STATE_TABLE)->where('tenant_id', $tenantId)->delete();
        });
    }

    /**
     * @return object|null [tenant_id, synced_until, updated_at]
     */
    public static function getState($tenantId)
    {
        return DB::table(self::STATE_TABLE)->where('tenant_id', $tenantId)->first();
    }

    public static function saveState($tenantId, $syncedUntilTs)
    {
        $values = ['synced_until' => date('Y-m-d H:i:s', $syncedUntilTs), 'updated_at' => date('Y-m-d H:i:s')];
        $exists = DB::table(self::STATE_TABLE)->where('tenant_id', $tenantId)->exists();
        if ($exists) {
            DB::table(self::STATE_TABLE)->where('tenant_id', $tenantId)->update($values);

            return;
        }
        DB::table(self::STATE_TABLE)->insert(array_merge(['tenant_id' => $tenantId], $values));
    }

    /**
     * Trường hợp thuộc kỳ báo cáo: phát sinh trong kỳ, hoặc phát sinh trước kỳ và còn mở lúc đầu kỳ (danh sách tồn)
     *
     * @param  array|null  $clock  [sql, bindings] của ReportTimeWindow::sqlClockCondition('first_missed_at'): chỉ lấy trường hợp phát sinh trong khung giờ
     * @param  array  $owner  Lọc Agent phụ trách: ['fd_user_id' => ..., 'owner_id' => ..., 'extension' => ..., 'unassigned' => bool]
     */
    private static function periodQuery($tenantId, $start, $end, $queue, $clock = null, array $owner = [])
    {
        $query = DB::table(self::CASES_TABLE)
            ->where('tenant_id', $tenantId)
            ->where(function ($q) use ($start, $end) {
                $q->whereBetween('first_missed_at', [$start, $end])
                    ->orWhere(function ($backlog) use ($start) {
                        $backlog->where('first_missed_at', '<', $start)
                            ->where(function ($open) use ($start) {
                                $open->where('status', '<>', CallbackTracker::STATUS_DONE)->orWhere('completed_at', '>=', $start);
                            });
                    });
            });
        if ($queue !== '') {
            $query->where('queue', $queue);
        }
        if ($clock !== null) {
            $query->whereRaw($clock[0], $clock[1]);
        }
        if (! empty($owner['unassigned'])) {
            $query->whereNull('owner_name');
        }
        // fd_user_id: bộ lọc Agent dùng chung; owner_id: Agent phụ trách được bấm ở bảng tổng hợp (cùng áp dụng)
        foreach (['fd_user_id', 'owner_id'] as $key) {
            if (! empty($owner[$key])) {
                $query->where('owner_fd_user_id', $owner[$key]);
            }
        }
        if (! empty($owner['extension'])) {
            $query->where('owner_extension', $owner['extension']);
        }

        return $query;
    }

    /**
     * @return array ['totals' => [NEW, IN_PROGRESS, DONE, total], 'backlog' => cùng cấu trúc, chỉ trường hợp tồn từ trước kỳ,
     *               'by_owner' => [[owner_fd_user_id, owner_name, NEW, IN_PROGRESS, DONE, total]] theo Agent phụ trách, chưa có Agent phụ trách để cuối]
     */
    public static function summarize($tenantId, $start, $end, $queue, $clock = null, array $owner = [])
    {
        $empty = array_fill_keys(array_merge(CallbackTracker::STATUSES, ['total']), 0);
        $result = ['totals' => $empty, 'backlog' => $empty, 'by_owner' => []];
        $rows = self::periodQuery($tenantId, $start, $end, $queue, $clock, $owner)
            ->selectRaw("status, COALESCE(owner_fd_user_id, '') AS owner_id, MAX(owner_name) AS owner_name, COUNT(*) AS total, SUM(first_missed_at < ?) AS backlog", [$start])
            ->groupBy('status', DB::raw("COALESCE(owner_fd_user_id, '')"))
            ->get();
        $byOwner = [];
        foreach ($rows as $row) {
            if (! isset($empty[$row->status])) {
                throw new \RuntimeException("callback_cases.status không hợp lệ: {$row->status}");
            }
            $result['totals'][$row->status] += (int) $row->total;
            $result['totals']['total'] += (int) $row->total;
            $result['backlog'][$row->status] += (int) $row->backlog;
            $result['backlog']['total'] += (int) $row->backlog;

            $ownerId = (string) $row->owner_id;
            if (! isset($byOwner[$ownerId])) {
                $byOwner[$ownerId] = array_merge(['owner_fd_user_id' => $ownerId, 'owner_name' => (string) $row->owner_name], $empty);
            }
            if ($byOwner[$ownerId]['owner_name'] === '' && (string) $row->owner_name !== '') {
                $byOwner[$ownerId]['owner_name'] = (string) $row->owner_name;
            }
            $byOwner[$ownerId][$row->status] += (int) $row->total;
            $byOwner[$ownerId]['total'] += (int) $row->total;
        }
        uasort($byOwner, function ($a, $b) {
            if (($a['owner_fd_user_id'] === '') !== ($b['owner_fd_user_id'] === '')) {
                return $a['owner_fd_user_id'] === '' ? 1 : -1;
            }

            return $b['total'] - $a['total'] ?: strcmp($a['owner_name'], $b['owner_name']);
        });
        $result['by_owner'] = array_values($byOwner);

        return $result;
    }

    /**
     * Danh sách trường hợp của kỳ theo trạng thái, mới nhất trước; trang vượt quá số trang được đưa về trang cuối
     *
     * @return array ['total' => int, 'page' => int, 'items' => array]
     */
    public static function listCases($tenantId, $start, $end, $queue, $status, $page, $perPage, $clock = null, array $owner = [])
    {
        $query = self::periodQuery($tenantId, $start, $end, $queue, $clock, $owner);
        if ($status !== '') {
            $query->where('status', $status);
        }
        $total = (clone $query)->count();
        $page = min(max(1, (int) $page), max(1, (int) ceil($total / $perPage)));
        $rows = $query->orderBy('first_missed_at', 'desc')->orderBy('id', 'desc')
            ->offset(($page - 1) * $perPage)->limit($perPage)->get(self::LIST_COLUMNS);

        return ['total' => $total, 'page' => $page, 'items' => array_map([self::class, 'decode'], $rows->all())];
    }

    /**
     * Trạng thái xử lý của từng cuộc gọi nhỡ (tab Lịch sử cuộc gọi): tìm trường hợp chứa cuộc nhỡ theo missed_call_ids
     *
     * @param  array  $missedCalls  [['call_ids' => [uniqueid, linkedid], 'phone_key' => ..., 'calldate' => ...]]
     * @return array [call_id => trường hợp (LIST_COLUMNS)]; cuộc nhỡ chưa được tác vụ nền ghi nhận thì không có trong kết quả
     */
    public static function findByMissedCalls($tenantId, array $missedCalls)
    {
        $phoneKeys = array_values(array_unique(array_filter(array_column($missedCalls, 'phone_key'))));
        if (empty($phoneKeys)) {
            return [];
        }
        $dates = array_column($missedCalls, 'calldate');
        // calldate là giờ của dòng Lịch sử (lúc máy bắt đầu reo), có thể sau last_missed_at (lúc khách bắt đầu gọi, còn nghe lời chào):
        // lùi mốc đầu để dòng nhỡ cũ nhất của trang không mất trạng thái; cuộc nhỡ vẫn khớp chính xác theo missed_call_ids
        $from = date('Y-m-d H:i:s', strtotime(min($dates)) - CallReportService::CALL_EDGE_SPAN_SECONDS);
        $columns = array_merge(self::LIST_COLUMNS, ['missed_call_ids']);

        $caseByCallId = [];
        foreach (array_chunk($phoneKeys, self::QUERY_CHUNK) as $chunk) {
            // Cuộc nhỡ thuộc trường hợp khi nằm trong [first_missed_at, last_missed_at]
            $rows = DB::table(self::CASES_TABLE)
                ->where('tenant_id', $tenantId)
                ->whereIn('phone_key', $chunk)
                ->where('first_missed_at', '<=', max($dates))
                ->where('last_missed_at', '>=', $from)
                ->get($columns);
            foreach ($rows as $row) {
                $case = self::decode($row);
                foreach ($case['missed_call_ids'] as $callId) {
                    $caseByCallId[(string) $callId] = $case;
                }
            }
        }

        $result = [];
        foreach ($missedCalls as $key => $missed) {
            foreach ($missed['call_ids'] as $callId) {
                if (isset($caseByCallId[(string) $callId])) {
                    $result[$key] = $caseByCallId[(string) $callId];
                    break;
                }
            }
        }

        return $result;
    }

    /**
     * @return array|null Trường hợp kèm lịch sử liên hệ
     */
    public static function findCase($tenantId, $caseId)
    {
        $row = DB::table(self::CASES_TABLE)->where('tenant_id', $tenantId)->where('case_id', $caseId)->first();

        return $row === null ? null : self::decode($row);
    }
}
