<?php

namespace App\Http\Controllers\Managers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\CtiAuth;
use App\Models\FreshdeskConfig;
use App\Models\FreshdeskGroup;
use App\Models\Group;
use App\Services\CallbackCaseStore;
use App\Services\CallbackTracker;
use App\Services\CallReportAggregator;
use App\Services\CallReportService;
use App\Services\CtiAuth\OwnCallScope;
use App\Services\ReportShifts;
use App\Services\ReportTimeWindow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Báo cáo cuộc gọi của tab Báo cáo (Full Page App)
 * #1 Tổng quan cuộc gọi, #2 Chi tiết cuộc gọi, #3 Hiệu suất Agent, #5 Hàng đợi & khung giờ, #6 Theo dõi xử lý cuộc gọi nhỡ
 * Endpoint: POST /api/v1/call-report/*  (xác thực tenant bắt buộc theo secret)
 */
class CallReportController extends Controller
{
    const MAX_MONTHS = 3;

    const MAX_DAYS = self::MAX_MONTHS * 31;

    const MAX_PER_PAGE = 200;

    const EXPORT_LIMIT = 10000;

    // Báo cáo #6 báo lỗi khi bảng callback_cases không được cập nhật quá số phút này
    const CALLBACK_STALE_MINUTES = 10;

    const GRANULARITIES = ['day', 'week', 'month'];

    const AGENT_METRICS = ['offered', 'answered', 'missed', 'canceled', 'other_answered', 'outbound', 'outbound_answered'];

    private function resolveTenant(Request $request)
    {
        $secret = trim((string) ($request->header('X-Secret') ?: $request->input('secret')));

        return $secret === '' ? null : Group::where('secret', $secret)->first();
    }

    /**
     * Kỳ báo cáo [from, to] kèm khung giờ tùy chọn [time_from, time_to] lặp lại mỗi ngày
     * start/end: khoảng đọc dữ liệu; start_ts/end_ts: 00:00:00 ngày đầu và 23:59:59 ngày cuối kỳ
     *
     * @return array|string ['start', 'end', 'start_ts', 'end_ts', 'window'] hoặc thông báo lỗi
     */
    private function resolveRange(Request $request)
    {
        try {
            $window = ReportTimeWindow::parse($request->input('from'), $request->input('to'), $request->input('time_from'), $request->input('time_to'));
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
        if (($window->dayEndTs() - $window->dayStartTs()) > self::MAX_DAYS * 86400) {
            return 'Kỳ báo cáo không hợp lệ (tối đa '.self::MAX_MONTHS.' tháng)';
        }

        return [
            'start' => date('Y-m-d H:i:s', $window->fetchStartTs()),
            'end' => date('Y-m-d H:i:s', $window->fetchEndTs()),
            'start_ts' => $window->dayStartTs(),
            'end_ts' => $window->dayEndTs(),
            'window' => $window,
        ];
    }

    private function error($code, $message)
    {
        return response()->json(['code' => $code, 'message' => $message], $code);
    }

    private function success(array $data)
    {
        return response()->json(['code' => 200, 'message' => 'Success', 'data' => $data], 200);
    }

    /**
     * Agent của một Nhóm Freshdesk (freshdesk_groups.agent_ids); không lọc nhóm trả null
     *
     * @return array|null [fd_user_id => true]
     */
    private function resolveGroupAgents(Request $request)
    {
        $groupId = trim((string) $request->input('group_id'));
        if ($groupId === '') {
            return null;
        }
        $agentIds = FreshdeskGroup::where('group_id', $groupId)->value('agent_ids');
        $decoded = is_array($agentIds) ? $agentIds : json_decode((string) $agentIds, true);

        return array_fill_keys(array_map('strval', is_array($decoded) ? $decoded : []), true);
    }

    /**
     * Bộ lọc cuộc gọi dùng chung (CallReportAggregator::filterCalls)
     */
    private function buildFilter(Request $request, $withResult, ReportTimeWindow $window)
    {
        $hour = $request->input('hour');
        $metric = trim((string) $request->input('agent_metric'));
        $date = trim((string) $request->input('date'));

        return [
            'queue' => trim((string) $request->input('queue')) === 'all' ? '' : trim((string) $request->input('queue')),
            'direction' => $withResult ? (string) $this->pick($request->input('direction'), ['inbound', 'outbound']) : '',
            'result_group' => $withResult ? (string) $this->pick($request->input('result_group'), ['answered', 'missed']) : '',
            'result' => $withResult ? strtoupper(preg_replace('/[^A-Za-z_]/', '', (string) $request->input('result'))) : '',
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : '',
            'hour' => (ctype_digit((string) $hour) && (int) $hour <= 23) ? (int) $hour : null,
            'agent_ids' => $this->resolveGroupAgents($request),
            'fd_user_id' => trim((string) $request->input('fd_user_id')),
            'agent_metric' => in_array($metric, self::AGENT_METRICS, true) ? $metric : '',
            // Bộ lọc Agent (fd_user_id chọn từ danh sách) / Máy nhánh (đúng số) trên thanh lọc chung của Tab Báo cáo
            'agent_id' => self::agentIdFilter($request),
            'agent_ext' => self::agentExtFilter($request),
            'window' => $window,
        ];
    }

    /**
     * Agent hiển thị ở báo cáo #3: theo Nhóm, giao với Agent khớp bộ lọc Agent / Máy nhánh (nếu có)
     *
     * @param  array  $filter  kết quả buildFilter
     * @param  array  $calls  cuộc gọi trong kỳ (chưa lọc theo Agent)
     * @return array|null [fd_user_id => true], null = không giới hạn
     */
    private function agentRowIds(array $filter, array $calls)
    {
        if ($filter['agent_id'] === '' && $filter['agent_ext'] === '') {
            return $filter['agent_ids'];
        }
        $matched = CallReportAggregator::matchingAgentIds($calls, $filter['agent_id'], $filter['agent_ext']);
        // Chỉ chọn Agent: vẫn hiện Agent đó khi trong kỳ chưa có cuộc gọi (chỉ có thời gian ACW)
        if ($filter['agent_id'] !== '' && $filter['agent_ext'] === '') {
            $matched[$filter['agent_id']] = true;
        }

        return is_array($filter['agent_ids']) ? array_intersect_key($filter['agent_ids'], $matched) : $matched;
    }

    private static function agentIdFilter(Request $request)
    {
        $agentId = trim((string) $request->input('agent_id', ''));

        return preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $agentId) ? $agentId : '';
    }

    private static function agentExtFilter(Request $request)
    {
        return substr(preg_replace('/\D/', '', (string) $request->input('ext_filter', '')), 0, 10);
    }

    private function pick($value, array $allowed)
    {
        return in_array($value, $allowed, true) ? $value : '';
    }

    /**
     * Thực thi một báo cáo: xác thực tenant, kiểm tra kỳ, bắt lỗi chung
     */
    private function runReport(Request $request, $name, callable $build)
    {
        $tenant = $this->resolveTenant($request);
        if (! $tenant) {
            return $this->error(403, 'Tenant không hợp lệ');
        }
        $range = $this->resolveRange($request);
        if (is_string($range)) {
            return $this->error(400, $range);
        }
        try {
            $service = new CallReportService($tenant);

            return $this->success($build($service, $range, $tenant));
        } catch (\Throwable $e) {
            \Log::error("[CallReportController@{$name}] Lỗi tổng hợp báo cáo: ".$e->getMessage());

            return $this->error(500, 'Lỗi máy chủ khi tổng hợp báo cáo');
        }
    }

    /**
     * Dòng cuộc gọi trả về cho bảng danh sách (bỏ dữ liệu nội bộ của bộ dựng)
     */
    private function presentCall(array $call)
    {
        return [
            'call_id' => $call['call_id'],
            'direction' => $call['direction'],
            'started_at' => $call['started_at'],
            'customer_phone' => $call['customer_phone'],
            'hotline' => $call['hotline'],
            'queue' => $call['queue'],
            'extension' => $call['extension'],
            'agent_name' => $call['agent_name'],
            'result' => $call['result'],
            'wait_seconds' => $call['wait_seconds'],
            'talk_seconds' => $call['talk_seconds'],
            'hold_seconds' => $call['hold_seconds'],
            'transfer_count' => $call['transfer_count'],
            'attempt_count' => count($call['attempts']),
            'recording_uid' => $call['recording_uid'],
            'ticket_id' => $call['ticket_id'],
        ];
    }

    /**
     * Cắt trang trước rồi mới chuyển đổi dòng ($present) để không xử lý toàn bộ danh sách
     */
    private function paginate(Request $request, array $items, ?callable $present = null, $pageParam = 'page')
    {
        $total = count($items);
        $isExport = (bool) $request->input('export');
        $perPage = $isExport ? self::EXPORT_LIMIT : max(1, min(self::MAX_PER_PAGE, (int) $request->input('per_page', 25)));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, (int) $request->input($pageParam, 1)), $totalPages);
        $slice = array_slice($items, ($page - 1) * $perPage, $perPage);

        return [
            'items' => $present ? array_map($present, $slice) : $slice,
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages],
            'truncated' => $isExport && $total > $perPage,
        ];
    }

    /**
     * Cắt trang danh sách $rows và trả về dưới khóa $key, kèm thông tin phân trang
     */
    private function pageRows(Request $request, array $rows, $key)
    {
        $paged = $this->paginate($request, $rows);

        return [$key => $paged['items'], 'pagination' => $paged['pagination'], 'truncated' => $paged['truncated']];
    }

    /**
     * Danh sách chọn của tài khoản chỉ xem cuộc gọi của mình: chính Agent đó và máy nhánh đang gán.
     *
     * @param  array<string, mixed>  $claims
     * @return array{agents: array<int, array{fd_user_id: string, name: string}>, extensions: array<int, string>}
     */
    private function ownFilterOptions(array $claims): array
    {
        $config = FreshdeskConfig::where('id', (int) ($claims['sub'] ?? 0))->where('groupId', (int) ($claims['gid'] ?? 0))->first(['fd_userId', 'fd_name', 'extension']);
        if (! $config) {
            return ['agents' => [], 'extensions' => []];
        }
        $fdUserId = trim((string) $config->fd_userId);
        // Máy nhánh đang gán và mọi máy nhánh Agent đã dùng theo phiên Hotdesk (một Agent có thể dùng nhiều máy nhánh)
        $extensions = [(string) preg_replace('/\D/', '', (string) $config->extension)];
        if ($fdUserId !== '') {
            foreach (DB::table('agent_status_logs')->where('tenant_id', (int) ($claims['gid'] ?? 0))->where('fd_user_id', $fdUserId)->distinct()->pluck('extension') as $used) {
                $extensions[] = (string) preg_replace('/\D/', '', (string) $used);
            }
        }
        $extensions = array_values(array_unique(array_filter($extensions, 'strlen')));
        sort($extensions, SORT_NATURAL);

        return [
            'agents' => $fdUserId === '' ? [] : [['fd_user_id' => $fdUserId, 'name' => trim((string) $config->fd_name) ?: $fdUserId]],
            'extensions' => $extensions,
        ];
    }

    /**
     * Danh sách chọn cho bộ lọc Agent / Máy nhánh của Lịch sử cuộc gọi và Tab Báo cáo (lấy động, không gán cứng)
     * Agent: toàn bộ Agent trong cấu hình Freshdesk của tenant + Agent từng có phiên làm việc (agent_status_logs)
     * Máy nhánh: máy nhánh đã gán cho Agent + máy nhánh từng dùng trong phiên làm việc
     * Endpoint: POST /api/v1/calls/filter-options [secret] (quyền tab.history hoặc reports.view)
     */
    public function filterOptions(Request $request)
    {
        $tenant = $this->resolveTenant($request);
        if (! $tenant) {
            return $this->error(403, 'Tenant không hợp lệ');
        }
        // history.view_own (finding T11): chỉ trả chính Agent và máy nhánh của tài khoản, không lộ danh sách đồng nghiệp
        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);
        if (OwnCallScope::isOwnOnly($claims, OwnCallScope::FULL_RECORDING_SPEC)) {
            return $this->success($this->ownFilterOptions($claims));
        }
        try {
            $agents = [];
            $extensions = [];
            foreach (FreshdeskConfig::where('groupId', $tenant->id)->get(['fd_userId', 'fd_name', 'extension']) as $config) {
                $fdUserId = trim((string) $config->fd_userId);
                if ($fdUserId !== '') {
                    $agents[$fdUserId] = trim((string) $config->fd_name) ?: $fdUserId;
                }
                $ext = preg_replace('/\D/', '', (string) $config->extension);
                if ($ext !== '') {
                    $extensions[$ext] = true;
                }
            }
            $logged = DB::table('agent_status_logs')->where('tenant_id', $tenant->id)
                ->selectRaw('fd_user_id, MAX(agent_name) AS agent_name, GROUP_CONCAT(DISTINCT extension) AS extensions')
                ->groupBy('fd_user_id')->get();
            foreach ($logged as $row) {
                $fdUserId = trim((string) $row->fd_user_id);
                if ($fdUserId !== '' && ! isset($agents[$fdUserId])) {
                    $agents[$fdUserId] = trim((string) $row->agent_name) ?: $fdUserId;
                }
                foreach (explode(',', (string) $row->extensions) as $ext) {
                    $ext = preg_replace('/\D/', '', $ext);
                    if ($ext !== '') {
                        $extensions[$ext] = true;
                    }
                }
            }

            $agentList = [];
            foreach ($agents as $fdUserId => $name) {
                $agentList[] = ['fd_user_id' => (string) $fdUserId, 'name' => (string) $name];
            }
            usort($agentList, function ($a, $b) {
                return strcasecmp($a['name'], $b['name']);
            });
            $extList = array_map('strval', array_keys($extensions));
            sort($extList, SORT_NATURAL);

            return $this->success(['agents' => $agentList, 'extensions' => $extList]);
        } catch (\Throwable $e) {
            \Log::error('[CallReportController@filterOptions] Lỗi đọc danh sách Agent / Máy nhánh: '.$e->getMessage());

            return $this->error(500, 'Lỗi máy chủ khi đọc danh sách Agent / Máy nhánh');
        }
    }

    /**
     * Báo cáo #1: số liệu theo ngày / tuần / tháng
     * Endpoint: POST /api/v1/call-report/overview [secret, from, to, queue, group_id, granularity, page, per_page, export]
     */
    public function overview(Request $request)
    {
        return $this->runReport($request, 'overview', function ($service, $range) use ($request) {
            $granularity = (string) $this->pick($request->input('granularity'), self::GRANULARITIES) ?: 'day';
            $calls = CallReportAggregator::filterCalls($service->getCalls($range['start'], $range['end']), $this->buildFilter($request, false, $range['window']));
            $report = CallReportAggregator::overview($calls, $range['window'], $granularity);

            return array_merge(
                $report,
                $this->pageRows($request, $report['periods'], 'periods'),
                ['granularity' => $granularity, 'queues' => $service->getScopeQueues()]
            );
        });
    }

    /**
     * Báo cáo #2 (và drill-down của #1, #3, #5): bảng chiều gọi x kết quả + danh sách cuộc gọi theo bộ lọc
     * Endpoint: POST /api/v1/call-report/calls [secret, from, to, queue, group_id, direction, result_group, result, date, hour, shift, fd_user_id, agent_metric, page, per_page, export]
     * shift: thứ tự ca trực (drill-down ô Ngày x Ca của #5), đi cùng date là ngày bắt đầu ca
     */
    public function calls(Request $request)
    {
        $shiftOrder = (string) $request->input('shift');
        $shift = null;
        if (ctype_digit($shiftOrder)) {
            $tenant = $this->resolveTenant($request);
            $shift = $tenant ? ReportShifts::find(ReportShifts::load($tenant->id), (int) $shiftOrder) : null;
            if ($tenant && $shift === null) {
                return $this->error(400, 'Ca trực không tồn tại');
            }
        }

        return $this->runReport($request, 'calls', function ($service, $range) use ($request, $shift) {
            $fetchEnd = $shift ? $this->shiftFetchEnd($range, [$shift]) : $range['end'];
            $baseCalls = CallReportAggregator::filterCalls($service->getCalls($range['start'], $fetchEnd), array_merge($this->buildFilter($request, false, $range['window']), ['shift' => $shift]));
            $calls = array_reverse(CallReportAggregator::filterCalls($baseCalls, array_merge($this->buildFilter($request, true, $range['window']), ['shift' => $shift])));

            return array_merge(
                ['matrix' => CallReportAggregator::directionResultMatrix($baseCalls)],
                $this->paginate($request, $calls, [$this, 'presentCall'])
            );
        });
    }

    /**
     * Báo cáo #2 - Chi tiết một cuộc gọi: lịch sử phân phối (queue_log), các leg / chuyển máy (cdr), ghi âm và Ticket
     * Endpoint: POST /api/v1/call-report/call-detail [secret, call_id, attempts_page, legs_page, events_page, per_page, export]
     */
    public function callDetail(Request $request)
    {
        $tenant = $this->resolveTenant($request);
        if (! $tenant) {
            return $this->error(403, 'Tenant không hợp lệ');
        }
        $callId = trim((string) $request->input('call_id'));
        if (! preg_match('/^\d+\.\d+$/', $callId)) {
            return $this->error(400, 'Mã cuộc gọi không hợp lệ');
        }

        try {
            $service = new CallReportService($tenant);
            $found = $service->getCallById($callId);
            if ($found === null) {
                return $this->error(404, 'Không tìm thấy cuộc gọi trong phạm vi doanh nghiệp');
            }

            $attempts = array_map(function ($attempt) {
                return [
                    'time' => date('Y-m-d H:i:s', $attempt['ts']),
                    'extension' => $attempt['extension'],
                    'agent_name' => $attempt['agent_name'],
                    'event' => $attempt['event'],
                    'ring_seconds' => $attempt['ring_seconds'],
                ];
            }, $found['attempts']);

            $trace = $service->getCallTrace($callId);
            $pagedAttempts = $this->paginate($request, $attempts, null, 'attempts_page');
            $pagedTransfers = $this->paginate($request, $service->getTransferHistory($callId, $found), null, 'transfers_page');
            $pagedEvents = $this->paginate($request, $trace['events'], null, 'events_page');

            return $this->success([
                'call' => $this->presentCall($found),
                'attempts' => $pagedAttempts['items'],
                'transfers' => $pagedTransfers['items'],
                'events' => $pagedEvents['items'],
                'section_pagination' => [
                    'attempts' => $pagedAttempts['pagination'],
                    'transfers' => $pagedTransfers['pagination'],
                    'events' => $pagedEvents['pagination'],
                ],
            ]);
        } catch (\Throwable $e) {
            \Log::error('[CallReportController@callDetail] Lỗi đọc chi tiết cuộc gọi: '.$e->getMessage());

            return $this->error(500, 'Lỗi máy chủ khi đọc chi tiết cuộc gọi');
        }
    }

    /**
     * Báo cáo #3 - Tổng quan: mỗi dòng là một Agent, kèm dòng tổng hợp theo Nhóm và toàn bộ
     * Dòng tổng theo nhóm và toàn bộ tính trên tất cả Agent, không phụ thuộc trang đang xem
     * Endpoint: POST /api/v1/call-report/agents [secret, from, to, queue, group_id, page, per_page, export]
     */
    public function agents(Request $request)
    {
        return $this->runReport($request, 'agents', function ($service, $range, $tenant) use ($request) {
            $filter = $this->buildFilter($request, false, $range['window']);
            // Số liệu của mỗi Agent tính trên toàn bộ cuộc gọi; bộ lọc Nhóm / Agent / Máy nhánh chỉ chọn Agent hiển thị
            $calls = CallReportAggregator::filterCalls(
                $service->getCalls($range['start'], $range['end']),
                array_merge($filter, ['agent_ids' => null, 'agent_id' => '', 'agent_ext' => ''])
            );
            $agentNames = FreshdeskConfig::where('groupId', $tenant->id)->pluck('fd_name', 'fd_userId')->toArray();
            $rows = CallReportAggregator::agentSummary($calls, $service->getStatusRows(), $range['window'], $this->agentRowIds($filter, $calls), $agentNames);

            $groupRows = [];
            foreach (FreshdeskGroup::where('status', 'active')->orderBy('group_name')->get(['group_id', 'group_name', 'agent_ids']) as $group) {
                $decoded = is_array($group->agent_ids) ? $group->agent_ids : json_decode((string) $group->agent_ids, true);
                $members = array_fill_keys(array_map('strval', is_array($decoded) ? $decoded : []), true);
                $memberRows = array_values(array_filter($rows, function ($row) use ($members) {
                    return isset($members[$row['fd_user_id']]);
                }));
                if (! empty($memberRows)) {
                    $groupRows[] = array_merge(CallReportAggregator::sumAgentRows($memberRows, (string) $group->group_name), ['group_id' => (string) $group->group_id]);
                }
            }

            return array_merge($this->pageRows($request, $rows, 'agents'), [
                'groups' => $groupRows,
                'total' => CallReportAggregator::sumAgentRows($rows, 'Tổng cộng'),
                'queues' => $service->getScopeQueues(),
            ]);
        });
    }

    /**
     * Báo cáo #3 - Chi tiết: một Agent theo từng ngày
     * Endpoint: POST /api/v1/call-report/agent-daily [secret, from, to, queue, fd_user_id, page, per_page, export]
     */
    public function agentDaily(Request $request)
    {
        $fdUserId = trim((string) $request->input('fd_user_id'));
        if ($fdUserId === '' || strlen($fdUserId) > 64) {
            return $this->error(400, 'Agent không hợp lệ');
        }

        return $this->runReport($request, 'agentDaily', function ($service, $range) use ($request, $fdUserId) {
            $filter = array_merge($this->buildFilter($request, false, $range['window']), ['agent_ids' => null, 'fd_user_id' => '', 'agent_id' => '', 'agent_ext' => '']);
            $calls = CallReportAggregator::filterCalls($service->getCalls($range['start'], $range['end']), $filter);

            return $this->pageRows($request, CallReportAggregator::agentDaily($calls, $service->getStatusRows(), $range['window'], $fdUserId), 'days');
        });
    }

    /**
     * Báo cáo #5 - Tổng quan: mỗi dòng là một hàng đợi
     * Endpoint: POST /api/v1/call-report/queues [secret, from, to, group_id, page, per_page, export]
     */
    public function queues(Request $request)
    {
        return $this->runReport($request, 'queues', function ($service, $range) use ($request) {
            $filter = array_merge($this->buildFilter($request, false, $range['window']), ['queue' => '']);
            $report = CallReportAggregator::queueSummary(CallReportAggregator::filterCalls($service->getCalls($range['start'], $range['end']), $filter));

            return array_merge($report, $this->pageRows($request, $report['queues'], 'queues'));
        });
    }

    /**
     * Báo cáo #5 - Chi tiết: một hàng đợi theo ngày x ca trực (ca của tenant, tab Máy nhánh & Phân quyền > Ca trực)
     * Endpoint: POST /api/v1/call-report/queue-slots [secret, from, to, queue, group_id, page, per_page, export]
     */
    public function queueSlots(Request $request)
    {
        $queue = trim((string) $request->input('queue'));
        if ($queue === '' || $queue === 'all' || strlen($queue) > 64) {
            return $this->error(400, 'Hàng đợi không hợp lệ');
        }
        $tenant = $this->resolveTenant($request);
        $shifts = $tenant ? ReportShifts::load($tenant->id) : [];
        if ($tenant && empty($shifts)) {
            return $this->error(400, 'Chưa cấu hình ca trực: vào Máy nhánh & Phân quyền > Ca trực để khai báo');
        }

        return $this->runReport($request, 'queueSlots', function ($service, $range) use ($request, $queue, $shifts) {
            $calls = CallReportAggregator::filterCalls($service->getCalls($range['start'], $this->shiftFetchEnd($range, $shifts)), $this->buildFilter($request, false, $range['window']));
            // Chỉ giữ ca của các ngày trong kỳ (giờ rạng sáng ngày đầu kỳ thuộc ca qua đêm của ngày trước)
            $fromDate = date('Y-m-d', $range['start_ts']);
            $toDate = date('Y-m-d', $range['end_ts']);
            $slots = array_values(array_filter(CallReportAggregator::queueSlots($calls, $queue, $shifts), function ($slot) use ($fromDate, $toDate) {
                return $slot['date'] >= $fromDate && $slot['date'] <= $toDate;
            }));

            return array_merge($this->pageRows($request, $slots, 'slots'), ['shifts' => ReportShifts::present($shifts)]);
        });
    }

    /**
     * Mốc cuối khoảng đọc dữ liệu khi chia theo ca: ca qua đêm của ngày cuối kỳ kéo sang sáng hôm sau
     */
    private function shiftFetchEnd(array $range, array $shifts)
    {
        $shiftEndTs = $range['end_ts'] + ReportShifts::overnightTailSeconds($shifts);

        return date('Y-m-d H:i:s', max(strtotime($range['end']), $shiftEndTs));
    }

    /**
     * Báo cáo #6: theo dõi xử lý cuộc gọi nhỡ (đọc bảng callback_cases do lệnh calls:sync-callback-cases cập nhật)
     * Endpoint: POST /api/v1/call-report/callbacks [secret, from, to, queue, agent_id, ext_filter, owner_id, status, section, case_id, page, per_page, export]
     * Kỳ báo cáo gồm trường hợp phát sinh trong kỳ và trường hợp tồn từ trước kỳ còn mở lúc đầu kỳ (is_backlog)
     * section = "summary": số trường hợp theo trạng thái và theo Agent phụ trách; section = "history": một trường hợp (case_id) kèm lịch sử liên hệ đã phân trang;
     * không truyền section: phân trang danh sách trường hợp
     */
    public function callbacks(Request $request)
    {
        $tenant = $this->resolveTenant($request);
        if (! $tenant) {
            return $this->error(403, 'Tenant không hợp lệ');
        }
        $range = $this->resolveRange($request);
        if (is_string($range)) {
            return $this->error(400, $range);
        }
        // Có khung giờ: kỳ bắt đầu từ giờ bắt đầu của ngày đầu, chỉ lấy trường hợp phát sinh trong khung giờ
        $periodStart = date('Y-m-d H:i:s', $range['window']->windowStartTs());
        $clock = $range['window']->sqlClockCondition('first_missed_at');

        try {
            $state = CallbackCaseStore::getState($tenant->id);
            if ($state === null) {
                return $this->error(503, 'Dữ liệu theo dõi cuộc gọi nhỡ chưa được khởi tạo: tác vụ nền calls:sync-callback-cases chưa chạy lần nào (HTTP 503)');
            }
            if (time() - strtotime($state->synced_until) > self::CALLBACK_STALE_MINUTES * 60) {
                return $this->error(503, "Dữ liệu theo dõi cuộc gọi nhỡ mới được cập nhật đến {$state->synced_until}: tác vụ nền calls:sync-callback-cases đang nạp dữ liệu hoặc không chạy, kiểm tra cron schedule:run (HTTP 503)");
            }

            $queue = $this->buildFilter($request, false, $range['window'])['queue'];
            // Bộ lọc Agent / Máy nhánh dùng chung áp dụng cho Agent phụ trách; owner_id = Agent phụ trách được bấm ('none' = chưa có)
            $owner = ['fd_user_id' => self::agentIdFilter($request), 'extension' => self::agentExtFilter($request)];
            $ownerId = trim((string) $request->input('owner_id'));
            if ($ownerId === 'none') {
                $owner['unassigned'] = true;
            } elseif (preg_match('/^[A-Za-z0-9_:\-]{1,64}$/', $ownerId)) {
                $owner['owner_id'] = $ownerId;
            }
            $present = function (array $case) use ($periodStart) {
                return array_merge($case, ['is_backlog' => $case['first_missed_at'] < $periodStart]);
            };

            $section = (string) $this->pick($request->input('section'), ['summary', 'history']);
            if ($section === 'history') {
                $caseId = trim((string) $request->input('case_id'));
                $case = preg_match('/^\d+\.\d+$/', $caseId) ? CallbackCaseStore::findCase($tenant->id, $caseId) : null;
                if ($case === null) {
                    return $this->error(404, 'Không tìm thấy trường hợp cuộc gọi nhỡ (HTTP 404)');
                }

                return $this->success(array_merge($present($case), $this->pageRows($request, $case['history'], 'history')));
            }
            if ($section === 'summary') {
                return $this->success([
                    'summary' => CallbackCaseStore::summarize($tenant->id, $periodStart, $range['end'], $queue, $clock, $owner),
                    'synced_at' => $state->synced_until,
                ]);
            }

            $status = (string) $this->pick($request->input('status'), CallbackTracker::STATUSES);
            $isExport = (bool) $request->input('export');
            $perPage = $isExport ? self::EXPORT_LIMIT : max(1, min(self::MAX_PER_PAGE, (int) $request->input('per_page', 25)));
            $result = CallbackCaseStore::listCases($tenant->id, $periodStart, $range['end'], $queue, $status, $request->input('page', 1), $perPage, $clock, $owner);

            return $this->success([
                'items' => array_map($present, $result['items']),
                'pagination' => ['page' => $result['page'], 'per_page' => $perPage, 'total' => $result['total'], 'total_pages' => max(1, (int) ceil($result['total'] / $perPage))],
                'truncated' => $isExport && $result['total'] > $perPage,
            ]);
        } catch (\Throwable $e) {
            \Log::error('[CallReportController@callbacks] Lỗi đọc báo cáo cuộc gọi nhỡ: '.$e->getMessage());

            return $this->error(500, 'Lỗi máy chủ khi đọc báo cáo cuộc gọi nhỡ (HTTP 500)');
        }
    }
}
