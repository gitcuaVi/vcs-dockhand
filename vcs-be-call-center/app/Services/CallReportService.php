<?php

namespace App\Services;

use App\Models\CallFlowSession;
use App\Models\CallTicketAssociation;
use App\Models\FreshdeskConfig;
use App\Models\Group;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Dựng danh sách cuộc gọi cho các báo cáo #1, #2, #3, #5, #6
 * - 1 cuộc gọi = 1 linkedid của cdr (gộp các dòng chuyển máy / hội nghị); chỉ lấy cuộc gọi vào / ra có số bên ngoài
 * - Lịch sử phân phối hàng đợi lấy từ queue_log (callid = linkedid)
 * - Máy nhánh -> Agent theo phiên Hotdesk (agent_status_logs), chưa có phiên thì theo freshdesk_config
 * - Chỉ đọc bảng tổng đài (cdr, queue_log) và bảng dự án
 */
class CallReportService
{
    const MIN_EXTERNAL_DIGITS = 8;

    const PHONE_MATCH_DIGITS = 9;

    const QUERY_CHUNK = 500;

    // Cuộc gọi dài nhất vẫn được dựng đủ chặng khi mốc đầu / cuối khoảng đọc rơi giữa cuộc (xem completeCallsAtEdges)
    const CALL_EDGE_SPAN_SECONDS = 21600;

    const CACHE_MINUTES = 1;

    const CDR_COLUMNS = ['calldate', 'src', 'dst', 'channel', 'dstchannel', 'lastapp', 'dcontext', 'disposition', 'duration', 'billsec', 'uniqueid', 'linkedid', 'recordingfile'];

    const SPY_APPS = ['chanspy', 'extenspy'];

    const TRANSFER_EVENTS = ['TRANSFER', 'BLINDTRANSFER', 'ATTENDEDTRANSFER'];

    const COMPLETE_EVENTS = ['COMPLETECALLER', 'COMPLETEAGENT'];

    const TRANSFER_FLOW_TYPES = ['blind_transfer', 'consultation', 'attended_transfer', 'conference'];

    // Kiểu chuyển máy giao cuộc gọi cho máy nhận khi máy nhận đã nghe (resolveHandler)
    const HANDOVER_FLOW_TYPES = ['blind_transfer', 'attended_transfer', 'pbx_transfer'];

    // Lượt đổ chuông bị tổng đài hủy vì máy khác trong hàng đợi đã nghe (không có trong queue_log)
    const EVENT_RING_OTHER_ANSWERED = 'RINGOTHER';

    const QUEUE_RING_MATCH_SLACK_SECONDS = 2;

    // Sự kiện rời hàng đợi khi chưa có Agent nhận -> kết quả cuộc gọi vào
    const EXIT_RESULTS = ['ABANDON' => 'ABANDONED', 'EXITWITHKEY' => 'ABANDONED', 'EXITWITHTIMEOUT' => 'TIMEOUT', 'EXITEMPTY' => 'NO_AGENT'];

    // disposition của leg ra trung kế -> kết quả cuộc gọi ra
    const OUTBOUND_RESULTS = ['BUSY' => 'BUSY', 'NO ANSWER' => 'NO_ANSWER', 'FAILED' => 'FAILED', 'CONGESTION' => 'FAILED'];

    private $tenantId;

    private $scopeExts = [];

    private $scopeQueues = [];

    private $configByExt = [];

    private $hotdeskByExt = [];

    private $holdByExt = [];

    private $statusRows = [];

    /**
     * @param  Group  $tenant
     */
    public function __construct($tenant)
    {
        $this->tenantId = (int) $tenant->id;
        $this->loadScope($tenant);
    }

    /**
     * Máy nhánh từ giá trị cột agent của queue_log ("2000", "Local/2000@from-queue/n") hoặc chuỗi kênh ("PJSIP/2000-0000a1")
     *
     * @param  string  $value
     * @return string
     */
    public static function normalizeExt($value)
    {
        return preg_match('/^(?:[A-Za-z]+\/)?(\d{2,6})(?:[@\-].*)?$/', trim((string) $value), $m) ? $m[1] : '';
    }

    /**
     * Máy nhánh trong chuỗi kênh cdr; kênh trung kế (PJSIP/<tên trunk>-...) trả rỗng
     *
     * @param  string  $channel
     * @return string
     */
    public static function extractChannelExt($channel)
    {
        return preg_match('/^(?:PJSIP|SIP|Local)\/(\d{2,6})[\-@]/i', trim((string) $channel), $m) ? $m[1] : '';
    }

    /**
     * Máy nhánh của kênh thiết bị thật (PJSIP/SIP), bỏ qua kênh Local
     *
     * @param  string  $channel
     * @return string
     */
    public static function extractDeviceExt($channel)
    {
        return preg_match('/^(?:PJSIP|SIP)\/(\d{2,6})-/i', trim((string) $channel), $m) ? $m[1] : '';
    }

    public static function isExternalNumber($number)
    {
        return strlen(preg_replace('/\D/', '', (string) $number)) >= self::MIN_EXTERNAL_DIGITS;
    }

    /**
     * Khóa so khớp số khách hàng (bỏ tiền tố 0 / 84): lấy 9 chữ số cuối
     *
     * @param  string  $number
     * @return string
     */
    public static function phoneKey($number)
    {
        $digits = preg_replace('/\D/', '', (string) $number);

        return strlen($digits) >= self::MIN_EXTERNAL_DIGITS ? substr($digits, -self::PHONE_MATCH_DIGITS) : '';
    }

    private static function splitList($value)
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $value)), 'strlen'));
    }

    /**
     * Phạm vi tenant: máy nhánh (freshdesk_config, group_hotline) và hàng đợi (groups.hl_exts_queues, group_hotline)
     */
    private function loadScope($tenant)
    {
        $configs = FreshdeskConfig::where('groupId', $this->tenantId)->get(['fd_userId', 'fd_name', 'extension']);
        foreach ($configs as $cfg) {
            $ext = self::normalizeExt($cfg->extension);
            if ($ext !== '') {
                $this->scopeExts[$ext] = true;
                $this->configByExt[$ext] = ['fd_user_id' => (string) $cfg->fd_userId, 'agent_name' => (string) $cfg->fd_name];
            }
        }

        $hotlines = \App\Services\MitekNative\SharedTables::table('group_hotline')->where('groupId', $this->tenantId)->where('status', 'publish')->get(['extensions', 'queues']);
        foreach ($hotlines as $hotline) {
            foreach (self::splitList($hotline->extensions) as $ext) {
                $ext = self::normalizeExt($ext);
                if ($ext !== '') {
                    $this->scopeExts[$ext] = true;
                }
            }
            foreach (self::splitList($hotline->queues) as $queue) {
                $this->scopeQueues[$queue] = true;
            }
        }

        $parts = explode('##', (string) $tenant->hl_exts_queues);
        foreach (self::splitList(isset($parts[1]) ? $parts[1] : '') as $queue) {
            $this->scopeQueues[$queue] = true;
        }
    }

    /**
     * Danh sách hàng đợi của tenant (cho bộ lọc)
     *
     * @return string[]
     */
    public function getScopeQueues()
    {
        $queues = array_keys($this->scopeQueues);
        sort($queues);

        return $queues;
    }

    /**
     * Các khoảng trạng thái (agent_status_logs) đã nạp cùng lần getCalls gần nhất
     *
     * @return array
     */
    public function getStatusRows()
    {
        return $this->statusRows;
    }

    /**
     * Nạp phiên Hotdesk (máy nhánh -> Agent theo thời gian) và các khoảng Giữ máy trong kỳ
     */
    private function loadAgentStatus($start, $end)
    {
        $nowTs = time();
        $rows = DB::table('agent_status_logs')
            ->where('tenant_id', $this->tenantId)
            ->where('status', '<>', 'OFFLINE')
            ->where('started_at', '<=', $end)
            ->where(function ($q) use ($start) {
                $q->whereNull('ended_at')->orWhere('ended_at', '>=', $start);
            })
            ->orderBy('started_at')
            ->get(['fd_user_id', 'agent_name', 'extension', 'hotdesk_session_key', 'status', 'reason_name', 'started_at', 'ended_at']);

        $sessions = [];
        $this->statusRows = [];
        $this->holdByExt = [];
        foreach ($rows as $row) {
            $ext = self::normalizeExt($row->extension);
            $startTs = strtotime($row->started_at);
            $endTs = $row->ended_at === null ? $nowTs : strtotime($row->ended_at);
            $item = [
                'fd_user_id' => (string) $row->fd_user_id,
                'agent_name' => (string) $row->agent_name,
                'status' => (string) $row->status,
                'reason_name' => strtoupper(trim((string) $row->reason_name)),
                'start_ts' => $startTs,
                'end_ts' => $endTs,
            ];
            $this->statusRows[] = $item;
            if ($item['status'] === 'ON_HOLD' && $ext !== '') {
                $this->holdByExt[$ext][] = $item;
            }

            $key = $ext.'|'.$row->hotdesk_session_key;
            if (! isset($sessions[$key])) {
                $sessions[$key] = ['ext' => $ext, 'start' => $startTs, 'end' => $endTs, 'agent' => ['fd_user_id' => $item['fd_user_id'], 'agent_name' => $item['agent_name']]];
            }
            $sessions[$key]['start'] = min($sessions[$key]['start'], $startTs);
            $sessions[$key]['end'] = max($sessions[$key]['end'], $endTs);
        }

        $this->hotdeskByExt = [];
        foreach ($sessions as $session) {
            if ($session['ext'] !== '') {
                $this->hotdeskByExt[$session['ext']][] = $session;
            }
        }
    }

    /**
     * Agent đang dùng máy nhánh tại thời điểm $ts
     *
     * @param  string  $ext
     * @param  int  $ts
     * @return array ['fd_user_id', 'agent_name']
     */
    public function resolveAgent($ext, $ts)
    {
        if ($ext === '') {
            return ['fd_user_id' => '', 'agent_name' => ''];
        }
        if (isset($this->hotdeskByExt[$ext])) {
            foreach ($this->hotdeskByExt[$ext] as $session) {
                if ($ts >= $session['start'] && $ts <= $session['end']) {
                    return $session['agent'];
                }
            }
        }
        if (isset($this->configByExt[$ext])) {
            return $this->configByExt[$ext];
        }

        return ['fd_user_id' => 'ext:'.$ext, 'agent_name' => 'Máy nhánh '.$ext];
    }

    /**
     * Danh sách cuộc gọi (đã gộp theo linkedid) bắt đầu trong khoảng [start, end], sắp xếp theo thời điểm bắt đầu
     *
     * @param  string  $start  Y-m-d H:i:s
     * @param  string  $end  Y-m-d H:i:s
     * @return array
     */
    public function getCalls($start, $end)
    {
        // Drill-down / phân trang / xuất CSV gọi lại cùng kỳ liên tiếp: dùng lại kết quả trong CACHE_MINUTES phút
        $cacheKey = 'callrep_'.$this->tenantId.'_'.substr(hash('sha256', $start.'|'.$end), 0, 32);
        $cached = Cache::remember($cacheKey, self::CACHE_MINUTES * 60, function () use ($start, $end) {
            return ['calls' => $this->fetchCalls($start, $end), 'status_rows' => $this->statusRows];
        });
        $this->statusRows = $cached['status_rows'];

        return $cached['calls'];
    }

    /**
     * Như getCalls nhưng không dùng cache: cho lệnh nền chạy bằng root qua cron (schedule:run),
     * tránh tạo thư mục cache thuộc root mà Apache (www-data) không ghi được
     *
     * @param  string  $start  Y-m-d H:i:s
     * @param  string  $end  Y-m-d H:i:s
     * @return array
     */
    public function fetchCalls($start, $end)
    {
        $this->loadAgentStatus($start, $end);
        $rows = DB::connection('asteriskcdrdb')->table('cdr')
            ->whereBetween('calldate', [$start, $end])
            ->orderBy('calldate')
            ->orderBy('uniqueid')
            ->get(self::CDR_COLUMNS);

        return $this->buildCalls($this->completeCallsAtEdges($rows, $start, $end));
    }

    /**
     * Mỗi cuộc gọi chỉ thuộc khoảng chứa dòng cdr đầu tiên của nó và luôn đủ các chặng.
     * Cuộc gọi hàng đợi nhiều vòng đổ chuông có nhiều dòng cdr cách nhau 20 giây; mốc đầu / cuối của khoảng rơi giữa cuộc gọi
     * thì cuộc gọi bị dựng thành hai bản dở dang (trùng mã) ở hai khoảng liền nhau:
     * - bỏ cuộc đã bắt đầu trước mốc đầu (thuộc khoảng trước)
     * - bổ sung các dòng sau mốc cuối của cuộc bắt đầu trong khoảng
     *
     * @param  \Illuminate\Support\Collection  $rows  dòng cdr có calldate trong [$start, $end]
     * @param  string  $start  Y-m-d H:i:s
     * @param  string  $end  Y-m-d H:i:s
     * @return \Illuminate\Support\Collection
     */
    private function completeCallsAtEdges($rows, $start, $end)
    {
        if ($rows->isEmpty()) {
            return $rows;
        }
        $startTs = strtotime($start);
        $endTs = strtotime($end);
        $lidOf = function ($row) {
            return trim((string) ($row->linkedid ?: $row->uniqueid));
        };

        // Chỉ hỏi các mã cuộc gọi có trong kết quả, chia đợt: không nạp toàn bộ dòng cdr của cả tổng đài trong 6 giờ trước kỳ (N10)
        $startedBefore = [];
        $windowLids = [];
        foreach ($rows as $row) {
            $windowLids[$lidOf($row)] = true;
        }
        foreach (array_chunk(array_keys($windowLids), self::QUERY_CHUNK) as $chunk) {
            $earlier = DB::connection('asteriskcdrdb')->table('cdr')
                ->where('calldate', '>=', date('Y-m-d H:i:s', $startTs - self::CALL_EDGE_SPAN_SECONDS))
                ->where('calldate', '<', date('Y-m-d H:i:s', $startTs))
                ->where(function ($q) use ($chunk) {
                    $q->whereIn('linkedid', $chunk)->orWhereIn('uniqueid', $chunk);
                })
                ->get(['linkedid', 'uniqueid']);
            foreach ($earlier as $row) {
                $startedBefore[$lidOf($row)] = true;
            }
        }
        $kept = $rows->reject(function ($row) use ($startedBefore, $lidOf) {
            return isset($startedBefore[$lidOf($row)]);
        });

        $tailIds = [];
        foreach ($kept as $row) {
            if (strtotime($row->calldate) >= $endTs - self::CALL_EDGE_SPAN_SECONDS) {
                $tailIds[$lidOf($row)] = true;
            }
        }
        $later = collect([]);
        foreach (array_chunk(array_keys($tailIds), self::QUERY_CHUNK) as $chunk) {
            $later = $later->concat(DB::connection('asteriskcdrdb')->table('cdr')
                ->where('calldate', '>', date('Y-m-d H:i:s', $endTs))
                ->where('calldate', '<=', date('Y-m-d H:i:s', $endTs + self::CALL_EDGE_SPAN_SECONDS))
                ->where(function ($q) use ($chunk) {
                    $q->whereIn('linkedid', $chunk)->orWhereIn('uniqueid', $chunk);
                })
                ->get(self::CDR_COLUMNS));
        }

        return $kept->concat($later)->sortBy([['calldate', 'asc'], ['uniqueid', 'asc']])->values();
    }

    /**
     * Một cuộc gọi theo linkedid (báo cáo #2 - chi tiết); không có hoặc ngoài phạm vi tenant trả null
     *
     * @param  string  $callId
     * @return array|null
     */
    public function getCallById($callId)
    {
        $rows = DB::connection('asteriskcdrdb')->table('cdr')
            ->where('linkedid', $callId)
            ->orderBy('calldate')
            ->orderBy('uniqueid')
            ->get(self::CDR_COLUMNS);
        if ($rows->isEmpty()) {
            return null;
        }
        $endTs = 0;
        foreach ($rows as $row) {
            $endTs = max($endTs, strtotime($row->calldate) + (int) $row->duration);
        }
        $this->loadAgentStatus((string) $rows->first()->calldate, date('Y-m-d H:i:s', $endTs));
        $calls = $this->buildCalls($rows);

        return empty($calls) ? null : $calls[0];
    }

    /**
     * Gộp các dòng cdr theo linkedid và dựng cuộc gọi (cần nạp loadAgentStatus trước)
     *
     * @param  Collection  $rows
     * @return array
     */
    private function buildCalls($rows)
    {
        $groups = [];
        $uidToLid = [];
        foreach ($rows as $row) {
            if ($this->isSupportRow($row)) {
                continue;
            }
            $lid = trim((string) ($row->linkedid ?: $row->uniqueid));
            $groups[$lid][] = $row;
            $uidToLid[(string) $row->uniqueid] = $lid;
            $uidToLid[$lid] = $lid;
        }

        $events = $this->loadQueueEvents(array_keys($groups));
        $tickets = $this->loadTickets($uidToLid);

        $calls = [];
        foreach ($groups as $lid => $legs) {
            $call = $this->buildCall((string) $lid, $legs, isset($events[$lid]) ? $events[$lid] : []);
            if ($call === null) {
                continue;
            }
            $call['ticket_id'] = isset($tickets[$lid]) ? $tickets[$lid] : '';
            $calls[] = $call;
        }
        usort($calls, function ($a, $b) {
            return $a['start_ts'] - $b['start_ts'];
        });

        return $calls;
    }

    /**
     * Dòng cdr không thuộc nghiệp vụ: giám sát (ChanSpy / ExtenSpy / INVITE_SPY) và phòng hội nghị conf_*
     */
    private function isSupportRow($row)
    {
        $lastApp = strtolower(trim((string) $row->lastapp));
        $dcontext = strtoupper((string) $row->dcontext);

        return in_array($lastApp, self::SPY_APPS, true)
            || strpos($dcontext, 'INVITE_SPY') !== false
            || strpos($dcontext, 'INVITE_SWP') !== false
            || strpos((string) $row->src, 'conf_') === 0
            || strpos((string) $row->dst, 'conf_') === 0;
    }

    /**
     * @param  string[]  $callIds
     * @return array [callid => queue_log rows theo thứ tự thời gian]
     */
    public function loadQueueEvents(array $callIds)
    {
        $events = [];
        foreach (array_chunk($callIds, self::QUERY_CHUNK) as $chunk) {
            $rows = DB::connection('voice_server_1')->table('queue_log')
                ->whereIn('callid', $chunk)
                ->orderBy('time')
                ->orderBy('id')
                ->get(['time', 'callid', 'queuename', 'agent', 'event', 'data1', 'data2', 'data3']);
            foreach ($rows as $row) {
                $events[(string) $row->callid][] = $row;
            }
        }

        return $events;
    }

    /**
     * @param  array  $uidToLid  [uniqueid => linkedid]
     * @return array [linkedid => ticket_id]
     */
    private function loadTickets(array $uidToLid)
    {
        $tickets = [];
        foreach (array_chunk(array_keys($uidToLid), self::QUERY_CHUNK) as $chunk) {
            $rows = CallTicketAssociation::whereIn('call_uniqueid', $chunk)->whereNotNull('ticket_id')->get(['call_uniqueid', 'ticket_id']);
            foreach ($rows as $row) {
                $lid = $uidToLid[(string) $row->call_uniqueid];
                if (! isset($tickets[$lid]) && (string) $row->ticket_id !== '') {
                    $tickets[$lid] = (string) $row->ticket_id;
                }
            }
        }

        return $tickets;
    }

    /**
     * Dựng 1 cuộc gọi từ các dòng cdr cùng linkedid; cuộc gọi nội bộ hoặc ngoài phạm vi tenant trả null
     */
    private function buildCall($lid, array $legs, array $events)
    {
        $call = $this->buildCallCore($lid, $legs, $events);
        if ($call === null || ! $this->isInScope($call)) {
            return null;
        }

        $call['hold_seconds'] = $this->sumHold($call);
        foreach ($call['attempts'] as $idx => $attempt) {
            $agent = $this->resolveAgent($attempt['extension'], $attempt['ts']);
            $call['attempts'][$idx]['fd_user_id'] = $agent['fd_user_id'];
            $call['attempts'][$idx]['agent_name'] = $agent['agent_name'];
        }
        foreach ($call['transfers'] as $idx => $transfer) {
            $agent = $this->resolveAgent($transfer['extension'], $transfer['start_ts']);
            $call['transfers'][$idx]['fd_user_id'] = $agent['fd_user_id'];
            $call['transfers'][$idx]['agent_name'] = $agent['agent_name'];
            $call['transfers'][$idx]['hold_seconds'] = $this->sumHoldForExt($transfer['extension'], $transfer['start_ts'], $transfer['end_ts']);
        }
        $agent = $this->resolveAgent($call['extension'], self::handlerAnswerTs($call));
        $call['fd_user_id'] = $agent['fd_user_id'];
        $call['agent_name'] = $agent['agent_name'];

        return $call;
    }

    /**
     * Mốc tra Agent xử lý chính: lúc máy nhánh xử lý nghe máy (lượt CONNECT đầu tiên của máy đó).
     * Agent vừa đổi máy nhánh (Hotdesk) sau khi khách vào hàng đợi vẫn tra đúng; không có lượt nghe (gọi ra) thì dùng lúc bắt đầu cuộc gọi.
     */
    private static function handlerAnswerTs(array $call)
    {
        foreach ($call['attempts'] as $attempt) {
            if ($attempt['event'] === 'CONNECT' && $attempt['extension'] === (string) $call['extension']) {
                return $attempt['ts'];
            }
        }

        return $call['start_ts'];
    }

    /**
     * Dựng cuộc gọi vào / ra từ các dòng cdr cùng linkedid (chưa lọc phạm vi tenant, chưa gán Agent); cuộc gọi nội bộ trả null
     */
    private function buildCallCore($lid, array $legs, array $events)
    {
        $origin = $legs[0];
        foreach ($legs as $leg) {
            if ((string) $leg->uniqueid === $lid) {
                $origin = $leg;
                break;
            }
        }

        $originExt = self::extractChannelExt($origin->channel);
        if ($originExt === '') {
            return self::isExternalNumber($origin->src) ? $this->buildInbound($lid, $legs, $events, $origin) : null;
        }

        return $this->buildOutbound($lid, $legs, $originExt);
    }

    /**
     * Thời gian đàm thoại của các cuộc gọi đã trả lời theo đúng cách tính của báo cáo (dùng chung cho tab Lịch sử)
     *
     * @param  string[]  $callIds  linkedid
     * @return array [linkedid => talk_seconds]
     */
    public function talkSecondsByCallIds(array $callIds)
    {
        $talk = [];
        $callIds = array_values(array_unique(array_filter(array_map('strval', $callIds))));
        foreach (array_chunk($callIds, self::QUERY_CHUNK) as $chunk) {
            $rows = DB::connection('asteriskcdrdb')->table('cdr')
                ->whereIn('linkedid', $chunk)
                ->orderBy('calldate')
                ->orderBy('uniqueid')
                ->get(self::CDR_COLUMNS);
            $groups = [];
            foreach ($rows as $row) {
                if (! $this->isSupportRow($row)) {
                    $groups[trim((string) ($row->linkedid ?: $row->uniqueid))][] = $row;
                }
            }
            $events = $this->loadQueueEvents(array_keys($groups));
            foreach ($groups as $lid => $legs) {
                $call = $this->buildCallCore((string) $lid, $legs, isset($events[$lid]) ? $events[$lid] : []);
                if ($call !== null && $call['result'] === 'ANSWERED') {
                    $talk[(string) $lid] = (int) $call['talk_seconds'];
                }
            }
        }

        return $talk;
    }

    private function isInScope(array $call)
    {
        // Tổng đài dùng chung: chỉ tính cuộc gọi qua hàng đợi hoặc máy nhánh đã khai báo cho tenant
        if ($call['queue'] !== '' && isset($this->scopeQueues[$call['queue']])) {
            return true;
        }
        if ($call['extension'] !== '' && isset($this->scopeExts[$call['extension']])) {
            return true;
        }
        foreach (array_merge($call['attempts'], $call['transfers']) as $leg) {
            if (isset($this->scopeExts[$leg['extension']])) {
                return true;
            }
        }

        return false;
    }

    private function baseCall($lid, array $legs)
    {
        $startTs = PHP_INT_MAX;
        $endTs = 0;
        $recordingUid = '';
        $recordingBillsec = -1;
        foreach ($legs as $leg) {
            $ts = strtotime($leg->calldate);
            $startTs = min($startTs, $ts);
            $endTs = max($endTs, $ts + (int) $leg->duration);
            // Hàng đợi đổ chuông nhiều máy: mỗi máy có 1 chặng ghi âm; chọn chặng có đàm thoại dài nhất,
            // không lấy chặng đầu tiên (thường là máy không nghe, ghi âm 0 giây).
            // Chặng chưa ai nghe (billsec = 0) vẫn có tên file nhưng không có nội dung -> không tính là có ghi âm
            if (trim((string) $leg->recordingfile) !== '' && (int) $leg->billsec > 0 && (int) $leg->billsec > $recordingBillsec) {
                $recordingUid = (string) $leg->uniqueid;
                $recordingBillsec = (int) $leg->billsec;
            }
        }

        return [
            'call_id' => $lid,
            'direction' => '',
            'started_at' => date('Y-m-d H:i:s', $startTs),
            'start_ts' => $startTs,
            'end_ts' => $endTs,
            'customer_phone' => '',
            'hotline' => '',
            'queue' => '',
            'extension' => '',
            'fd_user_id' => '',
            'agent_name' => '',
            'result' => '',
            'wait_seconds' => 0,
            'talk_seconds' => 0,
            'hold_seconds' => 0,
            'transfer_count' => 0,
            'attempts' => [],
            'transfers' => [],
            'recording_uid' => $recordingUid,
            'ticket_id' => '',
        ];
    }

    private function buildInbound($lid, array $legs, array $events, $origin)
    {
        $call = $this->baseCall($lid, $legs);
        $call['direction'] = 'inbound';
        $call['customer_phone'] = trim((string) $origin->src);

        // Leg Agent đã nghe máy (dstchannel là máy nhánh) theo cdr
        $answeredExts = [];
        $ringLegs = [];
        foreach ($legs as $leg) {
            $ext = self::extractChannelExt($leg->dstchannel);
            if ($ext === '') {
                continue;
            }
            $isAnswered = strtoupper((string) $leg->disposition) === 'ANSWERED' && (int) $leg->billsec > 0;
            if ($isAnswered) {
                $answeredExts[$ext] = (isset($answeredExts[$ext]) ? $answeredExts[$ext] : 0) + (int) $leg->billsec;
            }
            $ringLegs[] = ['extension' => $ext, 'event' => $isAnswered ? 'CONNECT' : 'RINGNOANSWER', 'ring_seconds' => max(0, (int) $leg->duration - (int) $leg->billsec), 'ts' => strtotime($leg->calldate)];
        }

        if (! empty($events)) {
            $this->applyQueueEvents($call, $events);
            self::addUnloggedQueueRings($call, $legs);
        } else {
            // Gọi thẳng máy nhánh, không qua hàng đợi: lượt đổ chuông lấy từ cdr
            $call['attempts'] = $ringLegs;
        }

        if ($call['result'] === '') {
            if (! empty($answeredExts)) {
                $call['result'] = 'ANSWERED';
                $call['extension'] = (string) key($answeredExts);
            } else {
                $call['result'] = 'NO_ANSWER';
            }
        }
        if ($call['result'] === 'ANSWERED' && $call['talk_seconds'] === 0) {
            $call['talk_seconds'] = array_sum($answeredExts);
        }
        $call['transfer_count'] = max($call['transfer_count'], count($answeredExts) - 1);
        if ($call['result'] === 'ANSWERED') {
            $call['transfers'] = self::collectTransfers($legs, $call['extension']);
            // Có chuyển máy: Agent xử lý chính chỉ tính phần đàm thoại của chính máy nhánh đó, phần sau chuyển tính cho Agent nhận
            $handlerLegs = self::answeredByExt($legs);
            if (! empty($call['transfers']) && isset($handlerLegs[$call['extension']])) {
                $call['handler_talk_seconds'] = $handlerLegs[$call['extension']]['talk_seconds'];
            }
            // Chuyển trực tiếp: kênh hàng đợi của máy chuyển vẫn nối với khách tới khi cuộc gọi kết thúc nên queue_log
            // tính cả thời gian khách nghe chuông ở máy đích -> đàm thoại = tổng các chặng máy thật đã nghe (cdr)
            if (self::hasBlindTransferLeg($legs) && ! empty($handlerLegs)) {
                $call['talk_seconds'] = array_sum(array_column($handlerLegs, 'talk_seconds'));
            }
        }

        return $call;
    }

    /**
     * Áp các sự kiện queue_log của cuộc gọi: hàng đợi, hotline, lượt phân phối, kết quả, thời gian chờ / đàm thoại
     */
    private function applyQueueEvents(array &$call, array $events)
    {
        foreach ($events as $ev) {
            $event = strtoupper((string) $ev->event);
            $ts = strtotime($ev->time);
            $ext = self::normalizeExt($ev->agent);

            if ($event === 'DID') {
                $call['hotline'] = trim((string) $ev->data1);
            } elseif ($event === 'ENTERQUEUE') {
                $call['queue'] = $call['queue'] !== '' ? $call['queue'] : (string) $ev->queuename;
            } elseif ($event === 'CONNECT') {
                if ($call['result'] === '') {
                    $call['result'] = 'ANSWERED';
                    $call['extension'] = $ext;
                    $call['wait_seconds'] = (int) $ev->data1;
                }
                $call['attempts'][] = ['extension' => $ext, 'event' => 'CONNECT', 'ring_seconds' => (int) $ev->data3, 'ts' => $ts];
            } elseif ($event === 'RINGNOANSWER' || $event === 'RINGCANCELED') {
                // RINGNOANSWER data1 = 0: máy nhánh bận / không khả dụng, chưa thực sự đổ chuông
                $ringMs = (int) $ev->data1;
                if ($event === 'RINGCANCELED' || $ringMs > 0) {
                    $call['attempts'][] = ['extension' => $ext, 'event' => $event, 'ring_seconds' => (int) round($ringMs / 1000), 'ts' => $ts];
                }
            } elseif (in_array($event, self::COMPLETE_EVENTS, true)) {
                $call['talk_seconds'] += (int) $ev->data2;
            } elseif (in_array($event, self::TRANSFER_EVENTS, true)) {
                $call['transfer_count']++;
            } elseif (array_key_exists($event, self::EXIT_RESULTS) && $call['result'] === '') {
                $call['result'] = self::EXIT_RESULTS[$event];
                $call['wait_seconds'] = (int) $ev->data3;
            }
        }
    }

    /**
     * Hàng đợi đổ chuông nhiều máy cùng lúc: khi một máy nghe hoặc khách cúp, tổng đài hủy chuông các máy còn lại
     * mà không ghi queue_log. Bổ sung các lượt đó từ chặng cdr Local/{ext}@from-queue -> máy thật không nghe máy
     * (VCS G6: số lượt phân phối tính theo số lần cuộc gọi thực tế đổ chuông tới Agent).
     */
    private static function addUnloggedQueueRings(array &$call, array $legs)
    {
        $isAdded = false;
        foreach ($legs as $leg) {
            $ext = self::extractDeviceExt($leg->dstchannel);
            if ($ext === '' || stripos(trim((string) $leg->channel), "Local/{$ext}@from-queue") !== 0 || strtoupper((string) $leg->disposition) === 'ANSWERED') {
                continue;
            }
            $startTs = strtotime($leg->calldate);
            $endTs = $startTs + (int) $leg->duration;
            if (self::hasAttemptBetween($call['attempts'], $ext, $startTs, $endTs)) {
                continue;
            }
            $call['attempts'][] = [
                'extension' => $ext,
                'event' => self::unloggedRingEvent($call['result']),
                'ring_seconds' => (int) $leg->duration,
                'ts' => $endTs,
            ];
            $isAdded = true;
        }
        if ($isAdded) {
            usort($call['attempts'], function ($a, $b) {
                return $a['ts'] - $b['ts'];
            });
        }
    }

    /**
     * Sự kiện của lượt đổ chuông tổng đài không ghi queue_log, theo kết quả cuộc gọi:
     * máy khác nghe -> "Máy khác đã nghe"; khách ngắt khi chờ -> RINGCANCELED (tổng đài chỉ ghi RINGCANCELED
     * khi khách ngắt, đối chiếu 60 ngày queue_log ngày 30/11/2026); hết thời gian chờ / lý do khác -> Agent không nghe máy
     */
    public static function unloggedRingEvent(string $result): string
    {
        if ($result === 'ANSWERED') {
            return self::EVENT_RING_OTHER_ANSWERED;
        }

        return $result === 'ABANDONED' ? 'RINGCANCELED' : 'RINGNOANSWER';
    }

    /**
     * queue_log đã có lượt của máy nhánh trong khoảng đổ chuông của chặng cdr (sự kiện ghi lúc kết thúc đổ chuông)
     */
    private static function hasAttemptBetween(array $attempts, $ext, $startTs, $endTs)
    {
        foreach ($attempts as $attempt) {
            if ($attempt['extension'] === $ext && $attempt['ts'] >= $startTs - self::QUEUE_RING_MATCH_SLACK_SECONDS && $attempt['ts'] <= $endTs + self::QUEUE_RING_MATCH_SLACK_SECONDS) {
                return true;
            }
        }

        return false;
    }

    private function buildOutbound($lid, array $legs, $originExt)
    {
        $call = $this->baseCall($lid, $legs);
        $call['direction'] = 'outbound';
        $call['extension'] = $originExt;

        $lastDisposition = '';
        $isAnswered = false;
        foreach ($legs as $leg) {
            if (! self::isExternalNumber($leg->dst) || self::extractChannelExt($leg->channel) === '') {
                continue;
            }
            if ($call['customer_phone'] === '') {
                $call['customer_phone'] = trim((string) $leg->dst);
            }
            $disposition = strtoupper((string) $leg->disposition);
            if ($disposition === 'ANSWERED' && (int) $leg->billsec > 0) {
                $isAnswered = true;
                $call['talk_seconds'] += (int) $leg->billsec;
            }
            $lastDisposition = $disposition;
        }
        if ($call['customer_phone'] === '') {
            return null;
        }

        $call['result'] = $isAnswered ? 'ANSWERED' : (array_key_exists($lastDisposition, self::OUTBOUND_RESULTS) ? self::OUTBOUND_RESULTS[$lastDisposition] : 'NO_ANSWER');
        $call['transfers'] = self::collectTransfers($legs, $originExt);
        $call['transfer_count'] = count($call['transfers']);

        return $call;
    }

    /**
     * Chặng khách được chuyển (chuyển trực tiếp / chuyển sau tham vấn) sang máy nhánh khác máy xử lý và đã nghe máy.
     * Mỗi máy nhánh nhận một mục; nhiều chặng của cùng máy nhánh được cộng dồn thời gian đàm thoại.
     * Chuyển trực tiếp đi qua kênh Local (from-internal-xfer) sinh 2 dòng cdr cho cùng một chặng:
     * dòng Local/<ext>@...;1 (billsec gồm cả thời gian đổ chuông) và dòng máy thật PJSIP/<ext>.
     * Ưu tiên dòng máy thật; chỉ dùng dòng Local khi máy nhánh đó không có dòng máy thật.
     *
     * @param  array  $legs  Các dòng cdr cùng linkedid
     * @param  string  $handlingExt  Máy nhánh xử lý chính của cuộc gọi
     * @return array [['extension', 'talk_seconds', 'start_ts', 'end_ts'], ...]
     */
    private static function collectTransfers(array $legs, $handlingExt)
    {
        $answered = self::answeredByExt($legs);
        unset($answered[(string) $handlingExt]);

        return array_values($answered);
    }

    /**
     * Các chặng đã nghe theo máy nhánh nhận (dstchannel), ưu tiên dòng máy thật hơn dòng kênh Local
     *
     * @return array [ext => ['extension', 'talk_seconds', 'start_ts', 'end_ts']]
     */
    private static function answeredByExt(array $legs)
    {
        $deviceLegs = [];
        $localLegs = [];
        foreach ($legs as $leg) {
            $ext = self::extractChannelExt($leg->dstchannel);
            if ($ext === '' || strtoupper((string) $leg->disposition) !== 'ANSWERED' || (int) $leg->billsec <= 0) {
                continue;
            }
            if (stripos(trim((string) $leg->dstchannel), 'Local/') === 0) {
                $localLegs[$ext][] = $leg;
            } else {
                $deviceLegs[$ext][] = $leg;
            }
        }

        $result = [];
        foreach ($deviceLegs + $localLegs as $ext => $extLegs) {
            $result[(string) $ext] = self::summarizeTransferLegs((string) $ext, $extLegs);
        }

        return $result;
    }

    /**
     * Cuộc gọi có chặng chuyển trực tiếp (kênh Local/<máy đích>@from-internal-xfer) hay không
     */
    private static function hasBlindTransferLeg(array $legs)
    {
        $pattern = '/^Local\/\d+@'.preg_quote(CallFlowService::BLIND_TRANSFER_DIALPLAN_CONTEXT, '/').'/i';
        foreach ($legs as $leg) {
            if (preg_match($pattern, trim((string) $leg->channel))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gộp các chặng đã nghe của một máy nhánh nhận chuyển: tổng đàm thoại, thời điểm bắt đầu / kết thúc
     */
    private static function summarizeTransferLegs($ext, array $extLegs)
    {
        $summary = ['extension' => $ext, 'talk_seconds' => 0, 'start_ts' => PHP_INT_MAX, 'end_ts' => 0];
        foreach ($extLegs as $leg) {
            $startTs = strtotime($leg->calldate);
            $summary['talk_seconds'] += (int) $leg->billsec;
            $summary['start_ts'] = min($summary['start_ts'], $startTs);
            $summary['end_ts'] = max($summary['end_ts'], $startTs + (int) $leg->duration);
        }

        return $summary;
    }

    /**
     * Số giây Giữ máy (agent_status_logs ON_HOLD của máy nhánh xử lý) nằm trong thời gian cuộc gọi
     */
    private function sumHold(array $call)
    {
        if ($call['result'] !== 'ANSWERED') {
            return 0;
        }

        return $this->sumHoldForExt($call['extension'], $call['start_ts'], $call['end_ts']);
    }

    /**
     * Số giây Giữ máy của một máy nhánh trong khoảng [startTs, endTs]
     */
    private function sumHoldForExt($ext, $startTs, $endTs)
    {
        if (! isset($this->holdByExt[$ext])) {
            return 0;
        }
        $seconds = 0;
        foreach ($this->holdByExt[$ext] as $hold) {
            $seconds += max(0, min($hold['end_ts'], $endTs) - max($hold['start_ts'], $startTs));
        }

        return $seconds;
    }

    /**
     * Lịch sử chuyển máy của 1 cuộc gọi cho báo cáo #2 (VCS: "lịch sử chuyển máy").
     * Kiểu chuyển lấy từ phiên chuyển máy Softphone ghi nhận (call_flow_sessions), kết quả và đàm thoại lấy từ cdr.
     * Máy nhận đã nghe theo cdr mà không có phiên Softphone (chuyển trên thiết bị khác) vẫn được liệt kê.
     *
     * @param  string  $callId  linkedid
     * @param  array  $call  Cuộc gọi đã dựng (có 'transfers' theo cdr)
     * @return array [['time', 'type', 'from', 'to', 'result', 'talk_seconds'], ...]
     */
    public function getTransferHistory($callId, array $call)
    {
        $answered = [];
        foreach (self::transfersOfCall($call) as $transfer) {
            $answered[(string) $transfer['extension']] = $transfer;
        }

        $relatedIds = DB::connection('asteriskcdrdb')->table('cdr')->where('linkedid', $callId)->pluck('uniqueid')->all();
        $relatedIds[] = $callId;
        $sessions = CallFlowSession::where(function ($q) use ($relatedIds) {
            $q->whereIn('root_call_id', $relatedIds)->orWhereIn('canonical_call_uniqueid', $relatedIds);
        })
            ->whereIn('flow_type', self::TRANSFER_FLOW_TYPES)
            ->orderBy('id')
            ->get(['flow_type', 'flow_status', 'from_extension', 'source_extension', 'to_extension', 'target_extension', 'created_at']);

        // Một máy nhận có thể xuất hiện ở nhiều phiên (ví dụ mở hội nghị 2 lần): đàm thoại theo cdr chỉ ghi ở phiên cuối của máy đó
        $lastIndexByExt = [];
        foreach ($sessions as $idx => $session) {
            $lastIndexByExt[trim((string) ($session->to_extension ?: $session->target_extension))] = $idx;
        }

        $rows = [];
        foreach ($sessions as $idx => $session) {
            $to = trim((string) ($session->to_extension ?: $session->target_extension));
            $isAnswered = isset($answered[$to]);
            $rows[] = [
                'time' => (string) $session->created_at,
                'type' => (string) $session->flow_type,
                'from' => trim((string) ($session->from_extension ?: $session->source_extension)),
                'to' => $to,
                'result' => self::transferResult($session, $isAnswered),
                'talk_seconds' => ($isAnswered && $lastIndexByExt[$to] === $idx) ? (int) $answered[$to]['talk_seconds'] : 0,
            ];
        }

        $coveredExts = array_column($rows, 'to');
        foreach ($answered as $ext => $transfer) {
            if (! in_array((string) $ext, $coveredExts, true)) {
                $rows[] = [
                    'time' => date('Y-m-d H:i:s', $transfer['start_ts']),
                    'type' => 'pbx_transfer',
                    'from' => (string) $call['extension'],
                    'to' => (string) $ext,
                    'result' => 'ANSWERED',
                    'talk_seconds' => (int) $transfer['talk_seconds'],
                ];
            }
        }

        return $rows;
    }

    /**
     * Agent phụ trách cuộc gọi (cùng quy tắc quyền Wrap-up):
     * - Cuộc gọi 1-1: Agent nghe / gọi
     * - Chuyển trực tiếp / chuyển sau tham vấn mà máy nhận đã nghe: máy nhận cuối cùng còn với khách
     * - Hội nghị: giữ máy chủ trì (người có cuộc gọi trước khi mời)
     * - Tham vấn không chuyển, chuyển mà máy nhận không nghe: không đổi
     *
     * @param  array  $call  Cuộc gọi đã dựng (getCalls / fetchCalls)
     * @return array ['fd_user_id', 'agent_name', 'extension']
     */
    public function resolveHandler(array $call)
    {
        $ext = (string) $call['extension'];
        if (! empty($call['transfers'])) {
            foreach ($this->getTransferHistory($call['call_id'], $call) as $row) {
                if ($row['type'] === CallFlowSession::FLOW_CONFERENCE) {
                    break;
                }
                if ($row['result'] === 'ANSWERED' && $row['to'] !== '' && in_array($row['type'], self::HANDOVER_FLOW_TYPES, true)) {
                    $ext = $row['to'];
                }
            }
        }
        if ($ext === (string) $call['extension']) {
            return ['fd_user_id' => (string) $call['fd_user_id'], 'agent_name' => (string) $call['agent_name'], 'extension' => $ext];
        }

        return array_merge($this->resolveAgent($ext, $call['start_ts']), ['extension' => $ext]);
    }

    private static function transfersOfCall(array $call)
    {
        return isset($call['transfers']) ? $call['transfers'] : [];
    }

    /**
     * Kết quả một phiên chuyển máy: tham vấn chưa chuyển, máy nhận đã nghe, hoặc không nghe máy
     */
    private static function transferResult($session, $isAnswered)
    {
        if ($session->flow_type === CallFlowSession::FLOW_CONSULTATION) {
            return 'CONSULT_ONLY';
        }
        if ($session->flow_status === CallFlowSession::STATUS_FAILED) {
            return 'NOT_ANSWERED';
        }

        return $isAnswered ? 'ANSWERED' : 'NOT_ANSWERED';
    }

    /**
     * Nhật ký hàng đợi (queue_log) của 1 cuộc gọi cho báo cáo #2
     *
     * @param  string  $callId  linkedid
     * @return array ['events' => [...]]
     */
    public function getCallTrace($callId)
    {
        $eventList = [];
        $events = $this->loadQueueEvents([$callId]);
        foreach (isset($events[$callId]) ? $events[$callId] : [] as $ev) {
            $ext = self::normalizeExt($ev->agent);
            $agent = $ext !== '' ? $this->resolveAgent($ext, strtotime($ev->time)) : ['agent_name' => ''];
            $eventList[] = [
                'time' => (string) $ev->time,
                'queue' => (string) $ev->queuename,
                'extension' => $ext,
                'agent_name' => $agent['agent_name'],
                'event' => (string) $ev->event,
                'data1' => (string) $ev->data1,
                'data2' => (string) $ev->data2,
                'data3' => (string) $ev->data3,
            ];
        }

        return ['events' => $eventList];
    }
}
