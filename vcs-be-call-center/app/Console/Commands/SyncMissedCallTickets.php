<?php

namespace App\Console\Commands;

use App\Http\Controllers\Managers\CallTicketController;
use App\Models\CallTicketAssociation;
use App\Services\MissedCallTenantResolver;
use App\Services\MissedTicketRetryTracker;
use App\Services\PhoneMask;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncMissedCallTickets extends Command
{
    /** Hàng đợi ghi trên Ticket khi không tìm thấy chặng Queue của cuộc gọi */
    private const DEFAULT_QUEUE = 'CSKH';

    /** Số cuộc gọi tối đa mỗi truy vấn CDR (whereIn) */
    private const QUERY_CHUNK = 500;

    /**
     * Tên lệnh Artisan:
     * php artisan calls:sync-missed-tickets {--minutes=30}
     */
    protected $signature = 'calls:sync-missed-tickets {--minutes=30 : Số phút gần nhất cần quét kiểm tra}';

    /**
     * Mô tả chức năng
     */
    protected $description = 'Tự động quét các cuộc gọi nhỡ Inbound mới nhất trong CDR và tạo Ticket Freshdesk 24/7 độc lập';

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Thực thi lệnh
     */
    public function handle()
    {
        $minutes = (int) ($this->option('minutes') ?: 30);
        $since = date('Y-m-d H:i:s', time() - ($minutes * 60));

        $this->info("[SyncMissedCallTickets] Bắt đầu quét cuộc gọi nhỡ từ: {$since}");

        try {
            // 1. Lấy toàn bộ linkedid của các cuộc gọi đã có máy nhánh nhấc máy trả lời
            $answeredLinkedIds = DB::connection('asteriskcdrdb')->table('cdr')
                ->where('calldate', '>=', $since)
                ->where('disposition', 'ANSWERED')
                ->where('billsec', '>', 0)
                ->whereNotNull('linkedid')
                ->where('linkedid', '<>', '')
                ->pluck('linkedid')
                ->unique()
                ->toArray();

            $answeredSet = array_flip($answeredLinkedIds);

            // 2. Lấy các cuộc gọi Inbound vào Queue/Hotline (số hàng đợi lấy động từ group_hotline)
            $queueNumbers = $this->publishedQueueNumbers();
            if (empty($queueNumbers)) {
                $this->warn('[SyncMissedCallTickets] group_hotline chưa có hàng đợi nào (status = publish): chỉ lọc theo dcontext/lastapp.');
            }
            $candidateCdrs = DB::connection('asteriskcdrdb')->table('cdr')
                ->where('calldate', '>=', $since)
                ->where(function ($q) use ($queueNumbers) {
                    $q->where('dcontext', 'ext-queues')
                        ->orWhere('lastapp', 'Queue');
                    if (! empty($queueNumbers)) {
                        $q->orWhereIn('dst', $queueNumbers);
                    }
                })
                ->whereRaw('LENGTH(src) > 4')
                ->select('uniqueid', 'linkedid', 'src', 'dst', 'calldate', 'disposition')
                ->orderBy('calldate', 'asc')
                ->get();

            // Không có cuộc mới vẫn chạy tiếp để thử lại cuộc nhỡ đã tạo Ticket lỗi
            if ($candidateCdrs->isEmpty()) {
                $this->info('[SyncMissedCallTickets] Không có cuộc gọi nhỡ Inbound mới.');
            }

            // 3. Gom nhóm theo linkedid để loại trừ cuộc gọi đã nghe và trùng lặp
            $missedSessions = [];
            foreach ($candidateCdrs as $cdr) {
                $lId = (string) ($cdr->linkedid ?: $cdr->uniqueid);
                if (empty($lId) || isset($answeredSet[$lId])) {
                    continue;
                }

                if (! isset($missedSessions[$lId])) {
                    $missedSessions[$lId] = [
                        'call_uniqueid' => $lId,
                        'customer_phone' => trim($cdr->src),
                        'queue' => trim($cdr->dst) ?: 'CSKH',
                        'missed_reason' => $cdr->disposition ?: 'NO ANSWER',
                        'call_time' => $cdr->calldate,
                    ];
                }
            }

            // 4. Lọc các cuộc gọi đã được ghi nhận trong call_ticket_associations (cuộc tạo Ticket lỗi đi theo dueRetryCalls)
            $existingSet = array_flip($this->recordedCallIds($missedSessions));

            $pendingCalls = [];
            foreach ($missedSessions as $lId => $callData) {
                if (! isset($existingSet[$lId])) {
                    $pendingCalls[] = $callData + ['attempts' => 0];
                }
            }

            return $this->processCalls(array_merge($pendingCalls, $this->dueRetryCalls()));
        } catch (\Exception $e) {
            // Câu SQL lỗi và tham số hàm trong trace có thể chứa số khách (finding N11)
            $error = PhoneMask::scrub($e->getMessage());
            $this->error('[SyncMissedCallTickets] Lỗi xử lý: '.$error);
            \Log::error('[SyncMissedCallTickets] Exception: '.$error, ['trace' => PhoneMask::scrub($e->getTraceAsString())]);

            return 1;
        }
    }

    /**
     * Mã cuộc nhỡ đã có liên kết của đúng tenant xử lý cuộc đó (finding A4: cùng mã ở tenant khác không tính là đã ghi nhận).
     * Chỉ có 1 tenant dùng hàng đợi, hoặc không xác định được tenant của cuộc: có liên kết ở bất kỳ tenant nào là đã ghi nhận (như cũ).
     *
     * @param  array<string, array<string, mixed>>  $missedSessions
     * @return array<int, string>
     */
    private function recordedCallIds(array $missedSessions): array
    {
        if ($missedSessions === []) {
            return [];
        }
        $tenantsByCall = [];
        foreach (DB::table('call_ticket_associations')->whereIn('call_uniqueid', array_keys($missedSessions))->get(['call_uniqueid', 'tenant_id']) as $row) {
            $tenantsByCall[(string) $row->call_uniqueid][] = (int) $row->tenant_id;
        }

        $multiTenant = count(MissedCallTenantResolver::publishedTenantIds()) > 1 && config('app.missed_call_multi_tenant');
        $recorded = [];
        foreach ($tenantsByCall as $callId => $tenants) {
            $owner = $multiTenant ? MissedCallTenantResolver::resolve((string) $missedSessions[$callId]['queue']) : null;
            if ($owner === null || in_array($owner, $tenants, true)) {
                $recorded[] = (string) $callId;
            }
        }

        return $recorded;
    }

    /**
     * Cuộc nhỡ đã ghi nhận nhưng tạo Ticket lỗi (chưa có ticket_id, không phải Blacklist) trong 2 giờ gần nhất, đến lượt thử lại.
     * Cuộc đã hết lượt chỉ cảnh báo (1 lần), không thử nữa.
     *
     * @return array[]
     */
    private function dueRetryCalls(): array
    {
        $tracker = new MissedTicketRetryTracker;
        $now = time();
        $failed = CallTicketAssociation::where('is_missed_call', 1)
            ->whereNull('ticket_id')
            ->where('status', 'unassigned')
            ->where(function ($q) {
                $q->whereNull('missed_reason')->orWhere('missed_reason', '<>', 'BLACKLIST_BLOCKED');
            })
            ->where('created_at', '>=', date('Y-m-d H:i:s', $now - MissedTicketRetryTracker::LOOKBACK_SECONDS))
            ->orderBy('created_at')
            ->get();

        // Một lượt truy vấn cho cả danh sách thay vì mỗi cuộc một truy vấn vào CDR
        $queues = $this->queuesOfCalls($failed->pluck('call_uniqueid')->map(static fn ($id): string => (string) $id)->all());

        $due = [];
        foreach ($failed as $assoc) {
            $call = [
                'call_uniqueid' => (string) $assoc->call_uniqueid,
                'customer_phone' => (string) $assoc->customer_phone,
                'queue' => $queues[(string) $assoc->call_uniqueid] ?? self::DEFAULT_QUEUE,
                'missed_reason' => (string) ($assoc->missed_reason ?: 'NO ANSWER'),
                'call_time' => (string) $assoc->created_at,
                // Tenant đã ghi trên liên kết: thử lại dùng đúng tenant này
                'tenant_id' => (int) ($assoc->tenant_id ?? 0),
            ];
            $state = $tracker->stateOfRow($assoc, strtotime((string) $assoc->updated_at) ?: $now);
            if (MissedTicketRetryTracker::isExhausted($state['attempts'])) {
                $tracker->markExhaustedAlert($call, $state['attempts'], $state['last']);

                continue;
            }
            if (MissedTicketRetryTracker::isDue($state['attempts'], $state['last'], $now)) {
                $due[] = $call + ['attempts' => $state['attempts']];
            }
        }

        return $due;
    }

    /**
     * Số hàng đợi của các cuộc gọi (chặng Queue trong CDR) để mô tả Ticket đúng như lần tạo đầu.
     * Mỗi cuộc lấy chặng Queue sớm nhất; cuộc không có chặng Queue (hoặc dst rỗng) không có trong kết quả (dùng DEFAULT_QUEUE).
     *
     * @param  array<int, string>  $linkedIds
     * @return array<string, string> linkedid => số hàng đợi
     */
    private function queuesOfCalls(array $linkedIds): array
    {
        $queues = [];
        foreach (array_chunk(array_values(array_unique($linkedIds)), self::QUERY_CHUNK) as $chunk) {
            $rows = DB::connection('asteriskcdrdb')->table('cdr')
                ->where('lastapp', 'Queue')
                ->whereIn('linkedid', $chunk)
                ->orderBy('calldate')
                ->orderBy('uniqueid')
                ->get(['linkedid', 'dst']);
            foreach ($rows as $row) {
                $queue = trim((string) $row->dst);
                if ($queue !== '' && ! isset($queues[(string) $row->linkedid])) {
                    $queues[(string) $row->linkedid] = $queue;
                }
            }
        }

        return $queues;
    }

    /**
     * Gắn tenant (process_tenant) cho từng cuộc nhỡ để dùng đúng Freshdesk, ca trực, blacklist và liên kết (finding N4).
     * Cuộc không xác định được đúng 1 tenant thì bỏ qua và ghi cảnh báo để xử lý tay, không lấy tạm tenant nào.
     *
     * @param  array[]  $calls
     * @return array[]
     */
    private function callsWithTenant(array $calls, MissedTicketRetryTracker $tracker): array
    {
        $resolved = [];
        foreach ($calls as $call) {
            $recordedTenant = (int) ($call['tenant_id'] ?? 0);
            $tenantId = $recordedTenant > 0 ? $recordedTenant : MissedCallTenantResolver::resolve((string) $call['queue']);
            if ($tenantId === null) {
                $tracker->alertTenantUnresolved($call);

                continue;
            }
            $resolved[] = $call + ['process_tenant' => $tenantId];
        }
        if (count($resolved) < count($calls)) {
            $this->warn('[SyncMissedCallTickets] Bỏ qua '.(count($calls) - count($resolved)).' cuộc không xác định được tenant (đã ghi cảnh báo).');
        }

        return $resolved;
    }

    /**
     * Tạo Ticket cho cuộc nhỡ mới và cuộc đến lượt thử lại; ghi nhận lỗi / thử lại thành công vào log cảnh báo riêng
     *
     * @param  array[]  $calls  mỗi phần tử có attempts = số lần đã thử trước đó (cuộc mới = 0)
     */
    private function processCalls(array $calls): int
    {
        if (empty($calls)) {
            $this->info('[SyncMissedCallTickets] Không có cuộc gọi nhỡ nào cần tạo mới vé.');

            return 0;
        }

        $tracker = new MissedTicketRetryTracker;
        $tenantCount = count(MissedCallTenantResolver::publishedTenantIds());
        if ($tenantCount > 1 && ! config('app.missed_call_multi_tenant')) {
            // Công tắc rào chặn (CTI_MISSED_CALL_MULTI_TENANT=false): tắt xử lý đa tenant, cron chỉ chạy khi có đúng 1 tenant
            foreach ($calls as $call) {
                $tracker->alertMultiTenantUnsupported($call, $tenantCount);
            }
            $this->warn('[SyncMissedCallTickets] Có '.$tenantCount.' tenant dùng hàng đợi và xử lý đa tenant đang tắt: bỏ qua '.count($calls).' cuộc (đã ghi cảnh báo).');

            return 0;
        }

        $calls = $this->callsWithTenant($calls, $tracker);
        if ($calls === []) {
            return 0;
        }

        // Giới hạn tối đa 15 cuộc mỗi phút để bảo vệ an toàn tuyệt đối cho hạn mức API Freshdesk
        $batchLimit = 15;
        $processBatch = array_slice($calls, 0, $batchLimit);

        $this->info('[SyncMissedCallTickets] Phát hiện '.count($calls).' cuộc nhỡ. Đang xử lý đợt '.count($processBatch).' cuộc...');

        // 5. Khởi tạo controller độc lập và xử lý tạo vé Freshdesk
        $controller = app(CallTicketController::class);
        $successCount = 0;

        foreach ($processBatch as $call) {
            $res = $controller->processMissedCallLogic(
                $call['process_tenant'],
                $call['call_uniqueid'],
                $call['customer_phone'],
                $call['queue'],
                $call['missed_reason'],
                $call['call_time']
            );

            if (! empty($res['is_locked'])) {
                // API hoặc lượt cron khác đang xử lý cuộc này (finding N5): chưa có kết quả nên không đổi trạng thái thử lại, lượt sau xét lại
                $this->line(" -> {$call['call_uniqueid']} đang được tiến trình khác xử lý, lượt sau xét lại");

                continue;
            }

            if (! empty($res['ticket_failed'])) {
                $tracker->recordFailure($call, $call['attempts'], (string) ($res['failure_detail'] ?? ''), time(), (int) ($res['retry_after'] ?? 0));
                if ((int) ($res['retry_after'] ?? 0) > 0 && $call['attempts'] >= 1) {
                    $this->warn(" -> Freshdesk đang giới hạn, hoãn {$call['call_uniqueid']} {$res['retry_after']} giây (không tính lần thử)");
                } else {
                    $this->warn(" -> Chưa tạo được Ticket cho {$call['call_uniqueid']} (lần ".($call['attempts'] + 1).'): '.($res['failure_detail'] ?? ''));
                }
            } elseif ($call['attempts'] > 0 && ! empty($res['success'])) {
                $tracker->recordRecovered($call, $call['attempts'], $res['ticket_id'] ?? ($res['data']->ticket_id ?? null));
            }

            if (! empty($res['success']) && empty($res['ticket_failed'])) {
                $ticketId = $res['ticket_id'] ?? ($res['data']->ticket_id ?? 'N/A');
                $this->info(" -> Đã tạo/gộp Ticket #{$ticketId} cho số ".PhoneMask::mask((string) $call['customer_phone'])." ({$call['call_uniqueid']})");
                $successCount++;
            } elseif (empty($res['ticket_failed'])) {
                $this->warn(" -> Bỏ qua {$call['call_uniqueid']}: ".PhoneMask::scrub((string) ($res['message'] ?? 'Không rõ lý do')));
            }

            // Nghỉ nhẹ 0.2s giữa các cuộc gọi API để tránh dồn dập
            usleep(200000);
        }

        $this->info("[SyncMissedCallTickets] Hoàn thành. Đã xử lý thành công: {$successCount}/".count($processBatch).' cuộc gọi nhỡ.');

        return 0;
    }

    /**
     * Số hàng đợi của mọi tenant, lấy từ group_hotline.queues (chuỗi phân tách bằng dấu phẩy)
     *
     * @return string[]
     */
    private function publishedQueueNumbers()
    {
        $numbers = [];
        foreach (\App\Services\MitekNative\SharedTables::table('group_hotline')->where('status', 'publish')->pluck('queues') as $queues) {
            foreach (explode(',', (string) $queues) as $queue) {
                $queue = trim($queue);
                if ($queue !== '') {
                    $numbers[$queue] = true;
                }
            }
        }

        return array_keys($numbers);
    }
}
