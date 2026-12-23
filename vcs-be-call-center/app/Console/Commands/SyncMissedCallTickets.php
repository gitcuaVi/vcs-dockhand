<?php

namespace App\Console\Commands;

use App\Http\Controllers\Managers\CallTicketController;
use App\Models\CallTicketAssociation;
use App\Services\MissedCallTenantResolver;
use App\Services\MissedTicketRetryTracker;
use App\Services\PhoneMask;
use App\Services\QueueCallEvidence;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncMissedCallTickets extends Command
{
    /** Hàng đợi ghi trên Ticket khi không tìm thấy chặng Queue của cuộc gọi */
    private const DEFAULT_QUEUE = 'CSKH';

    private const NO_ANSWER = 'NO ANSWER';

    /** Số máy nhánh dài tối đa 4 chữ số: số gọi dài hơn là khách */
    private const MAX_INTERNAL_NUMBER_LENGTH = 4;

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
            // 1. Cuộc gọi đã tới hàng đợi, đã kết thúc và không ai nghe
            $missedSessions = $this->missedQueueSessions($since);
            // Không có cuộc mới vẫn chạy tiếp để thử lại cuộc nhỡ đã tạo Ticket lỗi
            if ($missedSessions === []) {
                $this->info('[SyncMissedCallTickets] Không có cuộc gọi nhỡ Inbound mới.');
            }
            // 2. Lọc các cuộc gọi đã được ghi nhận trong call_ticket_associations (cuộc tạo Ticket lỗi đi theo dueRetryCalls)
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
     * Số hàng đợi của các cuộc gọi (chặng Queue trong CDR, không có thì theo queue_log) để mô tả Ticket đúng như lần tạo đầu.
     * Mỗi cuộc lấy chặng Queue sớm nhất; cuộc không tìm thấy hàng đợi ở cả hai nơi không có trong kết quả (dùng DEFAULT_QUEUE).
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
        $withoutQueueLeg = array_values(array_diff($linkedIds, array_map('strval', array_keys($queues))));
        foreach (QueueCallEvidence::fromQueueLogOrEmpty($withoutQueueLeg) as $callId => $found) {
            if ($found['queue'] !== '') {
                $queues[(string) $callId] = $found['queue'];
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

        // 3. Khởi tạo controller độc lập và xử lý tạo vé Freshdesk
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
     * Cuộc gọi vào từ $since đã tới hàng đợi, đã kết thúc và không có người thật nghe máy.
     * CDR ghi ANSWERED cả khi chỉ có nhạc chờ / bản ghi âm nhấc máy, và mất chặng Queue khi không máy nào đổ chuông,
     * nên việc tới hàng đợi và việc có người nghe xét theo cả queue_log (QueueCallEvidence).
     *
     * @return array<string, array<string, string>> linkedid => cuộc nhỡ
     */
    private function missedQueueSessions(string $since): array
    {
        $legs = DB::connection('asteriskcdrdb')->table('cdr')
            ->where('calldate', '>=', $since)
            ->orderBy('calldate', 'asc')
            ->get(['uniqueid', 'linkedid', 'src', 'dst', 'channel', 'dstchannel', 'lastapp', 'calldate', 'disposition', 'billsec']);

        $answered = [];
        $customerLegs = [];
        foreach ($legs as $leg) {
            $callId = (string) ($leg->linkedid ?: $leg->uniqueid);
            if (QueueCallEvidence::isAnsweredByPerson($leg)) {
                $answered[$callId] = true;
            }
            // Chặng của chính khách chỉ được ghi khi cuộc gọi kết thúc: cuộc còn đang chờ mới có chặng đổ chuông của máy nhánh thì chưa xét
            $isCustomerLeg = (string) $leg->uniqueid === $callId || QueueCallEvidence::isQueueLeg($leg);
            if ($callId !== '' && $isCustomerLeg && strlen((string) $leg->src) > self::MAX_INTERNAL_NUMBER_LENGTH) {
                $customerLegs[$callId][] = $leg;
            }
        }
        $customerLegs = array_diff_key($customerLegs, $answered);
        if ($customerLegs === []) {
            return [];
        }

        $evidence = QueueCallEvidence::fromQueueLogOrEmpty(array_map('strval', array_keys($customerLegs)));
        $sessions = [];
        foreach ($customerLegs as $callId => $callLegs) {
            $callId = (string) $callId;
            $found = $evidence[$callId] ?? null;
            $queueLeg = collect($callLegs)->first(static fn (object $leg): bool => QueueCallEvidence::isQueueLeg($leg));
            if (($found['is_connected'] ?? false) || ($found === null && $queueLeg === null)) {
                continue;
            }
            $first = $queueLeg ?? $callLegs[0];
            $sessions[$callId] = [
                'call_uniqueid' => $callId,
                'customer_phone' => trim((string) $first->src),
                'queue' => ($found['queue'] ?? '') ?: (trim((string) $first->dst) ?: self::DEFAULT_QUEUE),
                // ANSWERED ở đây là tổng đài tự nhấc máy, với khách vẫn là không ai nghe
                'missed_reason' => in_array($first->disposition, [null, '', 'ANSWERED'], true) ? self::NO_ANSWER : (string) $first->disposition,
                'call_time' => (string) $callLegs[0]->calldate,
            ];
        }

        return $sessions;
    }
}
