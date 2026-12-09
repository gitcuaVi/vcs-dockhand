<?php

namespace App\Services;

use App\Models\CallFlowSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CallFlowService
{
    // Agent chuyển trực tiếp hỏi quyền Wrap-up khi cuộc gọi đã chuyển kết thúc hẳn
    const WRAPUP_TRIGGER_BLIND_TRANSFER_ENDED = 'blind_transfer_ended';

    // Context dialplan FreePBX tạo kênh Local cho chuyển trực tiếp (Local/<máy đích>@from-internal-xfer-...;2)
    const BLIND_TRANSFER_DIALPLAN_CONTEXT = 'from-internal-xfer';

    const TRANSFER_OUTCOME_ANSWERED = 'answered';

    const TRANSFER_OUTCOME_NOT_ANSWERED = 'not_answered';

    const TRANSFER_OUTCOME_PENDING = 'pending';

    // Trạng thái phiên đang xử lý (chưa kết thúc)
    const IN_PROGRESS_FLOW_STATUSES = [
        CallFlowSession::STATUS_INITIATED,
        CallFlowSession::STATUS_RINGING,
        CallFlowSession::STATUS_CONSULTING,
        CallFlowSession::STATUS_ACTIVE,
    ];

    // Tìm phiên hội nghị đang mở của máy được mời trong khoảng này (một cuộc gọi hội nghị không kéo dài hơn)
    const CONFERENCE_PARTICIPANT_LOOKUP_HOURS = 4;

    /**
     * Kết quả chuyển trực tiếp theo CDR của cùng linkedid: máy đích có nghe máy hay không.
     * Chưa có dòng CDR của chặng chuyển (tổng đài chưa ghi xong) -> pending.
     *
     * @param  string|null  $linkedId
     * @param  string  $targetExt
     * @return string
     */
    public static function blindTransferTargetOutcome($linkedId, $targetExt)
    {
        $linkedId = trim((string) $linkedId);
        $targetExt = trim((string) $targetExt);
        if ($linkedId === '' || $targetExt === '') {
            return self::TRANSFER_OUTCOME_PENDING;
        }

        $channelPrefix = 'Local/'.$targetExt.'@'.self::BLIND_TRANSFER_DIALPLAN_CONTEXT;
        $legs = DB::connection('asteriskcdrdb')->table('cdr')
            ->where('linkedid', $linkedId)
            ->where('channel', 'like', $channelPrefix.'%')
            ->select('disposition', 'billsec')
            ->get();

        if ($legs->isEmpty()) {
            // Máy đích bận / không gọi được: tổng đài không tạo chặng của máy đích, chỉ ghi chặng của máy chuyển
            // (dstchannel Local/<máy đích>@from-internal-xfer) với BUSY / FAILED... -> máy đích không nghe máy
            return self::blindTransferRejectedDisposition($linkedId, $targetExt) !== null
                ? self::TRANSFER_OUTCOME_NOT_ANSWERED
                : self::TRANSFER_OUTCOME_PENDING;
        }
        foreach ($legs as $leg) {
            if (strtoupper(trim((string) $leg->disposition)) === 'ANSWERED' && (int) $leg->billsec > 0) {
                return self::TRANSFER_OUTCOME_ANSWERED;
            }
        }

        return self::TRANSFER_OUTCOME_NOT_ANSWERED;
    }

    /** Kết quả quay số tới máy đích mà tổng đài trả ngay, không tạo chặng của máy đích */
    const BLIND_TRANSFER_REJECTED_DISPOSITIONS = ['BUSY', 'FAILED', 'CONGESTION', 'CHANUNAVAIL'];

    /**
     * Chặng của máy chuyển quay sang máy đích bị tổng đài từ chối (máy đích bận...): trả disposition, không có thì null
     *
     * @param  string  $linkedId
     * @param  string  $targetExt
     * @return string|null
     */
    public static function blindTransferRejectedDisposition($linkedId, $targetExt)
    {
        $disposition = DB::connection('asteriskcdrdb')->table('cdr')
            ->where('linkedid', trim((string) $linkedId))
            ->where('dstchannel', 'like', 'Local/'.trim((string) $targetExt).'@'.self::BLIND_TRANSFER_DIALPLAN_CONTEXT.'%')
            ->whereIn('disposition', self::BLIND_TRANSFER_REJECTED_DISPOSITIONS)
            ->value('disposition');

        return $disposition !== null ? strtoupper((string) $disposition) : null;
    }

    /**
     * Kiểm tra xem ID cuộc gọi có phải mã giả lập / tạm thời hay không
     *
     * @param  string|null  $id
     * @return bool
     */
    public static function isPlaceholderCallId($id)
    {
        $id = trim((string) $id);
        if (empty($id)) {
            return true;
        }
        if (preg_match('/^CALL-\d{8}-\d+$/i', $id)) {
            return true;
        }
        if (preg_match('/^call_\d+$/i', $id)) {
            return true;
        }

        return false;
    }

    /**
     * Định dạng ngữ cảnh cuộc gọi chuẩn mực và đồng nhất cho toàn hệ thống
     *
     * @param  CallFlowSession|null  $session
     * @return array
     */
    public static function formatCallContext($session = null, array $fallback = [])
    {
        if (! $session) {
            return [
                'session_id' => null,
                'tenant_id' => ! empty($fallback['tenant_id']) ? (int) $fallback['tenant_id'] : 1,
                'root_call_id' => $fallback['root_call_id'] ?? null,
                'canonical_call_uniqueid' => $fallback['canonical_call_uniqueid'] ?? null,
                'customer_call_id' => $fallback['customer_call_id'] ?? null,
                'current_leg_id' => $fallback['current_leg_id'] ?? null,
                'customer_phone' => $fallback['customer_phone'] ?? null,
                'flow_type' => $fallback['flow_type'] ?? 'normal',
                'flow_status' => $fallback['flow_status'] ?? 'active',
                'source_extension' => $fallback['source_extension'] ?? null,
                'target_extension' => $fallback['target_extension'] ?? null,
                'current_owner_extension' => $fallback['current_owner_extension'] ?? null,
                'is_transfer' => false,
                'room_id' => $fallback['room_id'] ?? null,
                'ticket_id' => $fallback['ticket_id'] ?? null,
                'ticket_granted_agent' => null,
            ];
        }

        $isTransfer = in_array($session->flow_type, [
            CallFlowSession::FLOW_BLIND_TRANSFER,
            CallFlowSession::FLOW_ATTENDED_TRANSFER,
            CallFlowSession::FLOW_CONSULTATION,
            CallFlowSession::FLOW_CONFERENCE,
        ]);

        return [
            'session_id' => (int) $session->id,
            'tenant_id' => (int) ($session->tenant_id ?: 1),
            'root_call_id' => (string) ($session->root_call_id ?: $session->canonical_call_uniqueid),
            'canonical_call_uniqueid' => (string) $session->canonical_call_uniqueid,
            'customer_call_id' => (string) $session->customer_call_id,
            'current_leg_id' => (string) $session->current_leg_id,
            'customer_phone' => (string) $session->customer_phone,
            'flow_type' => (string) $session->flow_type,
            'flow_status' => (string) $session->flow_status,
            'source_extension' => (string) ($session->source_extension ?: $session->from_extension),
            'target_extension' => (string) ($session->target_extension ?: $session->to_extension),
            'current_owner_extension' => (string) $session->current_owner_extension,
            'is_transfer' => $isTransfer,
            'room_id' => $session->room_id,
            'ticket_id' => $session->ticket_id,
            'ticket_granted_agent' => $session->ticket_granted_agent,
        ];
    }

    /**
     * Tra cứu Ticket Freshdesk đã liên kết trước đó của phiên cuộc gọi
     *
     * @param  CallFlowSession|null  $session
     * @return array|null
     */
    public static function findExistingTicketForSession($session)
    {
        if (! $session) {
            return null;
        }

        $rootCallId = $session->root_call_id;
        $canonicalId = $session->canonical_call_uniqueid;
        $customerCallId = $session->customer_call_id;

        // Truy vấn thẳng bảng (không qua model) nên tự lọc theo tenant của phiên cuộc gọi (finding A4)
        $tenantId = (int) ($session->tenant_id ?? 0);
        $existingAssoc = DB::table('call_ticket_associations')
            ->when($tenantId > 0, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where(function ($q) use ($rootCallId, $canonicalId, $customerCallId) {
                if ($rootCallId) {
                    $q->where('call_uniqueid', $rootCallId);
                }
                if ($canonicalId) {
                    $q->orWhere('call_uniqueid', $canonicalId);
                }
                if ($customerCallId) {
                    $q->orWhere('call_uniqueid', $customerCallId);
                }
            })
            ->whereNotNull('ticket_id')
            ->where('ticket_id', '<>', '')
            ->where('status', '<>', 'unlinked')
            ->first();

        if ($existingAssoc) {
            return [
                'id' => (string) $existingAssoc->ticket_id,
                'subject' => $existingAssoc->ticket_subject ?: ('Ticket #'.$existingAssoc->ticket_id),
            ];
        }

        if (! empty($session->ticket_id)) {
            return [
                'id' => (string) $session->ticket_id,
                'subject' => 'Ticket #'.$session->ticket_id,
            ];
        }

        return null;
    }

    /**
     * Ghi nhận hoặc cập nhật một luồng xử lý cuộc gọi (Chuyển trực tiếp, Tham vấn, Chuyển sau tham vấn, Hội nghị)
     * Đảm bảo Upsert an toàn, khóa Transaction lockForUpdate, không tạo trùng dòng cho cùng một Root Call.
     *
     * @param  string  $flowType  blind_transfer|consultation|attended_transfer|conference|normal|internal
     * @param  string  $canonicalCallId
     * @param  string  $fromExt
     * @param  string|null  $toExt
     * @param  string|null  $customerPhone
     * @param  string  $status  initiated|ringing|consulting|active|completed|cancelled|failed|ended
     * @return CallFlowSession
     */
    public static function recordFlow($flowType, $canonicalCallId, $fromExt, $toExt = null, $customerPhone = null, $status = CallFlowSession::STATUS_COMPLETED, array $extra = [])
    {
        $canonicalCallId = trim((string) $canonicalCallId);
        $fromExt = trim((string) $fromExt);
        $toExt = $toExt ? trim((string) $toExt) : null;
        $customerPhone = $customerPhone ? trim((string) $customerPhone) : null;
        $rootCallId = ! empty($extra['root_call_id']) ? trim((string) $extra['root_call_id']) : $canonicalCallId;
        $currentLegId = ! empty($extra['current_leg_id']) ? trim((string) $extra['current_leg_id']) : null;
        $customerCallId = ! empty($extra['customer_call_id']) ? trim((string) $extra['customer_call_id']) : null;
        $tenantId = ! empty($extra['tenant_id']) ? (int) $extra['tenant_id'] : 1;
        $ticketId = ! empty($extra['ticket_id']) ? trim((string) $extra['ticket_id']) : null;

        return DB::transaction(function () use ($flowType, $canonicalCallId, $fromExt, $toExt, $customerPhone, $status, $extra, $tenantId, $rootCallId, $currentLegId, $customerCallId, $ticketId) {
            // Tìm session hiện có theo tenant và các Call ID thực tế
            $searchIds = array_values(array_unique(array_filter([$rootCallId, $canonicalCallId, $customerCallId, $currentLegId])));

            /** @var CallFlowSession|null $session */
            $session = null;
            if (! empty($searchIds)) {
                $session = CallFlowSession::where('tenant_id', $tenantId)
                    ->where(function ($q) use ($searchIds) {
                        $q->whereIn('root_call_id', $searchIds)
                            ->orWhereIn('canonical_call_uniqueid', $searchIds)
                            ->orWhereIn('customer_call_id', $searchIds)
                            ->orWhereIn('current_leg_id', $searchIds);
                    })
                    ->lockForUpdate()
                    ->orderBy('id', 'desc')
                    ->first();
            }

            if ($session) {
                // Cập nhật session hiện có: Không cho dữ liệu rỗng ghi đè dữ liệu đúng đã có
                if (! empty($flowType)) {
                    $session->flow_type = $flowType;
                }
                if (! empty($status)) {
                    $session->flow_status = $status;
                    $session->status = $status;
                }
                if (! empty($canonicalCallId) && ! self::isPlaceholderCallId($canonicalCallId)) {
                    $session->canonical_call_uniqueid = $canonicalCallId;
                }
                if (! empty($rootCallId) && ! self::isPlaceholderCallId($rootCallId)) {
                    if (empty($session->root_call_id) || self::isPlaceholderCallId($session->root_call_id)) {
                        $session->root_call_id = $rootCallId;
                    }
                }
                if (! empty($currentLegId)) {
                    $session->current_leg_id = $currentLegId;
                }
                if (! empty($customerCallId)) {
                    $session->customer_call_id = $customerCallId;
                }
                if (! empty($customerPhone) && empty($session->customer_phone)) {
                    $session->customer_phone = $customerPhone;
                }
                if (! empty($fromExt)) {
                    $session->source_extension = $fromExt;
                    $session->from_extension = $fromExt;
                }
                if (! empty($toExt)) {
                    $session->target_extension = $toExt;
                    $session->to_extension = $toExt;
                }
                if (! empty($ticketId)) {
                    $session->ticket_id = $ticketId;
                }

                // QUY TẮC QUAN TRỌNG: Chỉ chuyển Owner sang Target khi transfer thực sự 'completed'
                if (($flowType === CallFlowSession::FLOW_BLIND_TRANSFER || $flowType === CallFlowSession::FLOW_ATTENDED_TRANSFER) && $status === CallFlowSession::STATUS_COMPLETED && ! empty($toExt)) {
                    $session->current_owner_extension = $toExt;
                } elseif (! empty($extra['current_owner_extension'])) {
                    $session->current_owner_extension = trim((string) $extra['current_owner_extension']);
                } elseif (empty($session->current_owner_extension)) {
                    $session->current_owner_extension = $fromExt;
                }

                if (isset($extra['answered'])) {
                    $session->answered = $extra['answered'] ? 1 : 0;
                }
                if (isset($extra['customer_connected'])) {
                    $session->customer_connected = $extra['customer_connected'] ? 1 : 0;
                }
                if (isset($extra['wrapup_processed'])) {
                    $session->wrapup_processed = $extra['wrapup_processed'] ? 1 : 0;
                }
                if (! empty($extra['room_id'])) {
                    $session->room_id = trim((string) $extra['room_id']);
                }

                // QUY TẮC QUAN TRỌNG: Không ghi ended_at khi transfer 'completed'
                // 'completed' của transfer chỉ là hoàn thành chuyển tiếp cuộc gọi, khách hàng vẫn đang nói chuyện với agent đích!
                if ($status === CallFlowSession::STATUS_ENDED || $status === CallFlowSession::STATUS_CANCELLED || $status === CallFlowSession::STATUS_FAILED) {
                    $session->ended_at = date('Y-m-d H:i:s');
                } elseif (in_array($status, self::IN_PROGRESS_FLOW_STATUSES, true)) {
                    // Tham vấn lại sau khi Hủy tham vấn trong cùng cuộc gọi: phiên mở lại, bỏ mốc kết thúc của lượt trước
                    // (resolveContext chỉ nhận phiên chưa kết thúc -> máy được tham vấn lần 2 không nhận ra ngữ cảnh)
                    $session->ended_at = null;
                }

                $session->save();
                Log::info("[CallFlowService::recordFlow] Cập nhật session #{$session->id} (tenant: {$tenantId}) - type: {$flowType}, status: {$status}, owner: {$session->current_owner_extension}");

                return $session;
            }

            // Nếu chưa có: Tạo mới session
            $ownerExt = ! empty($extra['current_owner_extension'])
                ? trim((string) $extra['current_owner_extension'])
                : (($toExt && ($flowType === CallFlowSession::FLOW_BLIND_TRANSFER || $flowType === CallFlowSession::FLOW_ATTENDED_TRANSFER) && $status === CallFlowSession::STATUS_COMPLETED) ? $toExt : $fromExt);

            $answered = isset($extra['answered']) ? (bool) $extra['answered'] : ($status === CallFlowSession::STATUS_COMPLETED || $status === CallFlowSession::STATUS_ACTIVE);

            $session = CallFlowSession::create([
                'tenant_id' => $tenantId,
                'root_call_id' => $rootCallId,
                'canonical_call_uniqueid' => $canonicalCallId,
                'customer_call_id' => $customerCallId,
                'current_leg_id' => $currentLegId,
                'customer_phone' => $customerPhone,
                'flow_type' => $flowType,
                'flow_status' => $status,
                'status' => $status,
                'source_extension' => $fromExt,
                'from_extension' => $fromExt,
                'target_extension' => $toExt,
                'to_extension' => $toExt,
                'current_owner_extension' => $ownerExt,
                'ticket_id' => $ticketId,
                'answered' => $answered ? 1 : 0,
                'customer_connected' => isset($extra['customer_connected']) ? ($extra['customer_connected'] ? 1 : 0) : 1,
                'wrapup_processed' => isset($extra['wrapup_processed']) ? ($extra['wrapup_processed'] ? 1 : 0) : 0,
                'room_id' => $extra['room_id'] ?? null,
                'left_agents' => $extra['left_agents'] ?? null,
                'ticket_granted_agent' => $extra['ticket_granted_agent'] ?? null,
                'ended_at' => ($status === CallFlowSession::STATUS_ENDED || $status === CallFlowSession::STATUS_CANCELLED || $status === CallFlowSession::STATUS_FAILED) ? date('Y-m-d H:i:s') : null,
            ]);

            Log::info("[CallFlowService::recordFlow] Tạo mới session #{$session->id} (tenant: {$tenantId}) - type: {$flowType}, root: {$rootCallId}, from: {$fromExt} -> to: {$toExt}, owner: {$ownerExt}, status: {$status}");

            return $session;
        });
    }

    /**
     * Tra cứu ngữ cảnh cuộc gọi chuyển tiếp (Blind Transfer / Attended Transfer / Consultation / Conference)
     * Dành cho Agent đích (ví dụ máy 2001) khi nhận cuộc gọi từ máy nhánh nguồn (ví dụ 2000).
     *
     * @param  string  $targetExtension
     * @param  string|null  $legId
     * @param  string|null  $sourceExtension
     * @param  string|null  $callUniqueId
     * @param  int  $tenantId
     * @return array
     */
    public static function resolveContext($targetExtension, $legId = null, $sourceExtension = null, $callUniqueId = null, $tenantId = 1)
    {
        $targetExtension = trim((string) $targetExtension);
        $sourceExtension = $sourceExtension ? trim((string) $sourceExtension) : null;
        $legId = $legId ? trim((string) $legId) : null;
        $callUniqueId = $callUniqueId ? trim((string) $callUniqueId) : null;
        $tenantId = (int) ($tenantId ?: 1);

        $windowMinutes = (int) config('call_center.context_resolve_window_minutes', 30);
        $thresholdTime = date('Y-m-d H:i:s', strtotime("-{$windowMinutes} minutes"));

        // Không chấp nhận placeholder ID (CALL-xxx hoặc call_xxx)
        $cleanCallId = (! empty($callUniqueId) && ! self::isPlaceholderCallId($callUniqueId)) ? $callUniqueId : null;
        $cleanLegId = (! empty($legId) && ! self::isPlaceholderCallId($legId)) ? $legId : null;

        // 1. Nếu có Call UniqueID / Leg ID chuẩn -> Tìm theo ID chính xác trước
        $searchIds = array_values(array_unique(array_filter([$cleanCallId, $cleanLegId])));

        if (! empty($searchIds)) {
            // Mở rộng từ CDR nếu có LinkedID
            try {
                $linkedRows = DB::connection('asteriskcdrdb')->table('cdr')
                    ->where(function ($q) use ($searchIds) {
                        $q->whereIn('uniqueid', $searchIds)
                            ->orWhereIn('linkedid', $searchIds);
                    })
                    ->select('uniqueid', 'linkedid')
                    ->get();
                foreach ($linkedRows as $r) {
                    if (! empty($r->uniqueid)) {
                        $searchIds[] = trim((string) $r->uniqueid);
                    }
                    if (! empty($r->linkedid)) {
                        $searchIds[] = trim((string) $r->linkedid);
                    }
                }
                $searchIds = array_values(array_unique(array_filter($searchIds)));
            } catch (\Throwable $e) {
                Log::debug('[CallFlowService::resolveContext] CDR expansion notice: '.$e->getMessage());
            }

            $session = CallFlowSession::where('tenant_id', $tenantId)
                ->where(function ($q) use ($searchIds) {
                    $q->whereIn('root_call_id', $searchIds)
                        ->orWhereIn('canonical_call_uniqueid', $searchIds)
                        ->orWhereIn('customer_call_id', $searchIds)
                        ->orWhereIn('current_leg_id', $searchIds);
                })
                ->orderBy('id', 'desc')
                ->first();

            if ($session) {
                Log::info("[CallFlowService::resolveContext] Tìm thấy theo Call ID cho máy {$targetExtension} (Session #{$session->id}, Root: {$session->root_call_id})");

                return [
                    'success' => true,
                    'code' => 'CONTEXT_RESOLVED',
                    'message' => 'Tìm thấy ngữ cảnh cuộc gọi chuyển tiếp theo Call ID',
                    'call_context' => self::formatCallContext($session),
                    'existing_ticket' => self::findExistingTicketForSession($session),
                ];
            }
        }

        // 2. Tra cứu theo target_extension và trạng thái chuyển tiếp đang active
        if (! empty($targetExtension)) {
            $query = CallFlowSession::where('tenant_id', $tenantId)
                ->where('target_extension', $targetExtension)
                ->where('created_at', '>=', $thresholdTime)
                ->whereIn('flow_type', [
                    CallFlowSession::FLOW_BLIND_TRANSFER,
                    CallFlowSession::FLOW_ATTENDED_TRANSFER,
                    CallFlowSession::FLOW_CONSULTATION,
                    CallFlowSession::FLOW_CONFERENCE,
                ])
                ->whereIn('flow_status', [
                    CallFlowSession::STATUS_INITIATED,
                    CallFlowSession::STATUS_RINGING,
                    CallFlowSession::STATUS_CONSULTING,
                    CallFlowSession::STATUS_ACTIVE,
                    CallFlowSession::STATUS_COMPLETED,
                ])
                ->where('customer_connected', 1)
                ->whereNull('ended_at');

            // Phiên 'completed' không bao giờ ghi ended_at -> chỉ tính khi vừa cập nhật gần đây
            $completedWindowMinutes = (int) config('call_center.context_completed_window_minutes', 3);
            $completedThreshold = date('Y-m-d H:i:s', strtotime("-{$completedWindowMinutes} minutes"));
            $query->where(function ($q) use ($completedThreshold) {
                $q->where('flow_status', '<>', CallFlowSession::STATUS_COMPLETED)
                    ->orWhere('updated_at', '>=', $completedThreshold);
            });

            if ($sourceExtension) {
                $query->where(function ($q) use ($sourceExtension) {
                    $q->where('source_extension', $sourceExtension)
                        ->orWhere('from_extension', $sourceExtension);
                });
            }

            $candidates = $query->orderBy('updated_at', 'desc')->orderBy('id', 'desc')->get();

            // Nhiều phiên: ưu tiên phiên đang xử lý (chưa completed), chọn phiên mới nhất.
            // Chỉ coi là mâu thuẫn khi các phiên cùng mức ưu tiên thuộc về các số khách khác nhau.
            if ($candidates->count() > 1) {
                $pending = $candidates->filter(function ($s) {
                    return $s->flow_status !== CallFlowSession::STATUS_COMPLETED;
                })->values();
                $pool = $pending->count() > 0 ? $pending : $candidates;
                $distinctPhones = $pool->pluck('customer_phone')->filter()->unique();

                if ($pool->count() === 1 || $distinctPhones->count() <= 1) {
                    Log::info("[CallFlowService::resolveContext] {$candidates->count()} phiên ứng viên cho target {$targetExtension}, chọn phiên mới nhất #{$pool->first()->id}");
                    $candidates = collect([$pool->first()]);
                }
            }

            // Nếu phát hiện nhiều hơn 1 phiên mâu thuẫn -> Trả AMBIGUOUS_CONTEXT
            if ($candidates->count() > 1) {
                Log::warning("[CallFlowService::resolveContext] AMBIGUOUS_CONTEXT: Tìm thấy {$candidates->count()} phiên đang active cho target {$targetExtension}");

                return [
                    'success' => false,
                    'code' => 'AMBIGUOUS_CONTEXT',
                    'message' => 'Phát hiện nhiều phiên xử lý đồng thời cho máy nhánh đích, không thể xác định context chính xác.',
                    'call_context' => null,
                    'candidate_count' => $candidates->count(),
                ];
            }

            if ($candidates->count() === 1) {
                $session = $candidates->first();
                Log::info("[CallFlowService::resolveContext] Tìm thấy phiên duy nhất #{$session->id} cho target {$targetExtension} từ nguồn {$session->source_extension}");

                return [
                    'success' => true,
                    'code' => 'CONTEXT_RESOLVED',
                    'message' => 'Tìm thấy ngữ cảnh cuộc gọi chuyển tiếp theo Target Extension',
                    'call_context' => self::formatCallContext($session),
                    'existing_ticket' => self::findExistingTicketForSession($session),
                ];
            }
        }

        return [
            'success' => false,
            'code' => 'CONTEXT_NOT_FOUND',
            'message' => 'Không tìm thấy ngữ cảnh chuyển tiếp cuộc gọi',
            'call_context' => null,
        ];
    }

    /**
     * Khởi tạo phiên hội nghị 3 bên ConfBridge
     *
     * @param  string  $callUniqueId
     * @param  string  $roomId
     * @param  string  $initialAgentExt
     * @param  string|null  $invitedAgentExt
     * @param  string|null  $customerPhone
     * @return CallFlowSession
     */
    /**
     * @param  string|null  $customerCallId  linkedid cuộc gọi của khách: khách gác máy, Softphone báo kết thúc theo mã này
     *                                       -> decideWrapup tìm đúng phiên hội nghị, không phụ thuộc CDR đã ghi xong hay chưa
     * @param  string|null  $ticketId  Ticket gốc khi cuộc gọi bấm từ Ticket: Agent nhận Wrap-up tự gán vào Ticket này
     * @param  bool  $isInvitePending  Đang mời (máy được mời chưa nghe, chưa ai vào phòng): chủ trì giữ quyền Wrap-up
     *                                 tới khi gộp vào phòng (markConferenceMerged), để cuộc gọi kết thúc giữa chừng vẫn có Wrap-up
     */
    public static function createConferenceSession($callUniqueId, $roomId, $initialAgentExt, $invitedAgentExt = null, $customerPhone = null, $customerCallId = null, $ticketId = null, bool $isInvitePending = false)
    {
        // Đóng các phiên hội nghị cũ của phòng này nếu còn active
        CallFlowSession::where('room_id', $roomId)
            ->where('flow_type', CallFlowSession::FLOW_CONFERENCE)
            ->where('status', CallFlowSession::STATUS_ACTIVE)
            ->update([
                'status' => CallFlowSession::STATUS_COMPLETED,
                'ended_at' => date('Y-m-d H:i:s'),
            ]);

        $session = CallFlowSession::create([
            'root_call_id' => trim((string) $callUniqueId),
            'canonical_call_uniqueid' => trim((string) $callUniqueId),
            'customer_call_id' => $customerCallId ? trim((string) $customerCallId) : null,
            'customer_phone' => $customerPhone ? trim((string) $customerPhone) : null,
            'flow_type' => CallFlowSession::FLOW_CONFERENCE,
            'flow_status' => $isInvitePending ? CallFlowSession::STATUS_RINGING : CallFlowSession::STATUS_ACTIVE,
            'status' => CallFlowSession::STATUS_ACTIVE,
            'source_extension' => trim((string) $initialAgentExt),
            'from_extension' => trim((string) $initialAgentExt),
            'target_extension' => $invitedAgentExt ? trim((string) $invitedAgentExt) : null,
            'to_extension' => $invitedAgentExt ? trim((string) $invitedAgentExt) : null,
            'current_owner_extension' => trim((string) $initialAgentExt),
            'answered' => 1,
            'customer_connected' => 1,
            'wrapup_processed' => 0,
            'room_id' => trim((string) $roomId),
            'left_agents' => [],
            'ticket_granted_agent' => $isInvitePending ? trim((string) $initialAgentExt) : null,
            'ticket_id' => $ticketId ? trim((string) $ticketId) : null,
            'ended_at' => null,
        ]);

        Log::info("[CallFlowService::createConferenceSession] Tạo phiên hội nghị #{$session->id} - room: {$roomId}, host: {$initialAgentExt}, guest: {$invitedAgentExt}, ticket: ".($ticketId ?: 'none'));

        return $session;
    }

    /**
     * Ai nhận Wrap-up khi một Agent rời phòng hội nghị (Supervisor không tính là Agent, không bao giờ nhận):
     *  - Đã cấp cho ai rồi: chỉ người đó mở popup.
     *  - Khách đã rời (khách gác máy, mọi Agent rời theo): chủ trì nhận; chủ trì đã rời từ trước thì Agent đang rời nhận.
     *  - Khách còn, không còn Agent nào khác: Agent đang rời là người cuối -> nhận, đóng phòng (khách + Supervisor kết thúc).
     *  - Khách còn, còn Agent khác: không ai nhận.
     *  - Không hỏi được tổng đài: giữ cách cũ, Agent đang rời nhận.
     *
     * @return array{grant_to: ?string, show_wrapup: bool, is_last_agent: bool, close_room: bool, reason: string}
     */
    public static function decideConferenceLeaveGrant(
        string $grantedAgent,
        string $leavingExt,
        string $hostExt,
        bool $hostLeftBefore,
        bool $isAmiOk,
        bool $isCustomerPresent,
        int $remainingAgentCount
    ): array {
        if ($grantedAgent !== '') {
            $isGranted = $grantedAgent === $leavingExt;

            return ['grant_to' => null, 'show_wrapup' => $isGranted, 'is_last_agent' => $isGranted, 'close_room' => false, 'reason' => 'ALREADY_GRANTED'];
        }
        if (! $isAmiOk) {
            return ['grant_to' => $leavingExt, 'show_wrapup' => true, 'is_last_agent' => true, 'close_room' => false, 'reason' => 'AMI_UNAVAILABLE'];
        }
        if (! $isCustomerPresent) {
            $grantTo = ($hostExt !== '' && ! $hostLeftBefore) ? $hostExt : $leavingExt;
            $isLeavingGranted = $grantTo === $leavingExt;

            // Supervisor không rời theo khách: đóng phòng để Supervisor không ở lại một mình
            return ['grant_to' => $grantTo, 'show_wrapup' => $isLeavingGranted, 'is_last_agent' => $isLeavingGranted, 'close_room' => true, 'reason' => 'CUSTOMER_LEFT'];
        }
        if ($remainingAgentCount === 0) {
            return ['grant_to' => $leavingExt, 'show_wrapup' => true, 'is_last_agent' => true, 'close_room' => true, 'reason' => 'LAST_AGENT'];
        }

        return ['grant_to' => null, 'show_wrapup' => false, 'is_last_agent' => false, 'close_room' => false, 'reason' => 'OTHER_AGENTS_REMAIN'];
    }

    /**
     * Phiên hội nghị đang mở mà máy nhánh này là chủ trì hoặc máy được mời (Softphone máy được mời không biết mã phòng)
     */
    public static function findActiveConferenceForParticipant(string $extension): ?CallFlowSession
    {
        $extension = trim($extension);
        if ($extension === '') {
            return null;
        }

        return CallFlowSession::where('flow_type', CallFlowSession::FLOW_CONFERENCE)
            ->where('status', CallFlowSession::STATUS_ACTIVE)
            ->where('created_at', '>=', date('Y-m-d H:i:s', strtotime('-'.self::CONFERENCE_PARTICIPANT_LOOKUP_HOURS.' hours')))
            ->where(function ($q) use ($extension) {
                $q->where('to_extension', $extension)
                    ->orWhere('target_extension', $extension)
                    ->orWhere('from_extension', $extension);
            })
            ->orderBy('id', 'desc')
            ->first();
    }

    /**
     * Xử lý một Agent rời phòng hội nghị với Transaction và DB lockForUpdate chống race condition
     *
     * @param  int|string  $sessionIdOrRoomId
     * @param  string  $leavingExt  Máy nhánh rời phòng
     * @param  string|null  $connectorServer
     * @return array
     */
    public static function handleConferenceLeave($sessionIdOrRoomId, $leavingExt, $connectorServer = null)
    {
        $leavingExt = trim((string) $leavingExt);

        return DB::transaction(function () use ($sessionIdOrRoomId, $leavingExt, $connectorServer) {
            $query = CallFlowSession::where('flow_type', CallFlowSession::FLOW_CONFERENCE);
            if (is_numeric($sessionIdOrRoomId)) {
                $query->where('id', (int) $sessionIdOrRoomId);
            } else {
                $query->where('room_id', trim((string) $sessionIdOrRoomId))
                    ->where('status', CallFlowSession::STATUS_ACTIVE);
            }

            /** @var CallFlowSession|null $session */
            $session = $query->lockForUpdate()->first();

            if (! $session && ! is_numeric($sessionIdOrRoomId)) {
                $session = CallFlowSession::where('flow_type', CallFlowSession::FLOW_CONFERENCE)
                    ->where('room_id', trim((string) $sessionIdOrRoomId))
                    ->orderBy('id', 'desc')
                    ->lockForUpdate()
                    ->first();
            }

            if (! $session) {
                Log::warning("[CallFlowService::handleConferenceLeave] Không tìm thấy phiên hội nghị cho: {$sessionIdOrRoomId}");

                return [
                    'success' => false,
                    'message' => 'Không tìm thấy phiên hội nghị tương ứng',
                    'show_wrapup' => false,
                    'is_last_agent' => false,
                    'ticket_granted_agent' => null,
                ];
            }

            // 1. Ghi nhận thời điểm agent rời vào left_agents (giữ danh sách trước lượt này để biết chủ trì đã rời từ trước chưa)
            $leftAgents = is_array($session->left_agents) ? $session->left_agents : [];
            $leftBefore = array_map(fn ($la) => (string) ($la['extension'] ?? ''), $leftAgents);
            if (! in_array($leavingExt, $leftBefore, true)) {
                $leftAgents[] = [
                    'extension' => $leavingExt,
                    'left_at' => date('Y-m-d H:i:s'),
                ];
                $session->left_agents = $leftAgents;
            }

            // 2. Thành viên thực tế trong ConfBridge (Agent / Supervisor / khách) qua AMI
            $amiInfo = AsteriskAmiService::getConfbridgeMembers($session->room_id, $connectorServer);
            $allMembers = $amiInfo['members'] ?? [];

            // Ngắt kênh của chính agent rời phòng (nếu kênh còn trong phòng)
            foreach ($allMembers as $m) {
                $ch = (string) ($m['channel'] ?? '');
                $mExt = (string) ($m['extension'] ?? '');
                if ($mExt === $leavingExt || strpos($ch, "/{$leavingExt}-") !== false) {
                    AsteriskAmiService::kickConfbridgeChannel($session->room_id, $ch, $connectorServer);
                    break;
                }
            }

            // 3. Agent còn lại (không tính Supervisor) và khách còn trong phòng không
            $remainingAgents = array_values(array_filter($amiInfo['agents'] ?? [], function ($ag) use ($leavingExt) {
                return (string) ($ag['extension'] ?? '') !== $leavingExt
                    && strpos((string) ($ag['channel'] ?? ''), "/{$leavingExt}-") === false;
            }));
            $isAmiOk = ! empty($amiInfo['success']);
            $isCustomerPresent = ! empty($amiInfo['customers']);
            $hostExt = trim((string) ($session->from_extension ?: $session->source_extension));

            $decision = self::decideConferenceLeaveGrant(
                (string) ($session->ticket_granted_agent ?? ''),
                $leavingExt,
                $hostExt,
                in_array($hostExt, $leftBefore, true),
                $isAmiOk,
                $isCustomerPresent,
                count($remainingAgents)
            );
            $isLastAgent = $decision['is_last_agent'];
            $showWrapup = $decision['show_wrapup'];

            if ($decision['grant_to'] !== null && empty($session->ticket_granted_agent)) {
                $session->ticket_granted_agent = $decision['grant_to'];
                $session->current_owner_extension = $decision['grant_to'];
                $session->wrapup_processed = 1;
                $session->flow_status = CallFlowSession::STATUS_COMPLETED;
                $session->status = CallFlowSession::STATUS_COMPLETED;
                $session->ended_at = date('Y-m-d H:i:s');
            }
            $session->save();

            // Agent cuối rời khi khách còn trong phòng: đóng phòng (khách và Supervisor kết thúc theo Agent)
            if ($decision['close_room']) {
                AsteriskAmiService::kickAllFromConfbridge($session->room_id, $connectorServer);
            }

            Log::info("[CallFlowService] Agent {$leavingExt} rời phiên #{$session->id}: {$decision['reason']}"
                .', Agent còn lại '.count($remainingAgents).', khách '.($isCustomerPresent ? 'còn' : 'đã rời')
                .', Wrap-up: '.($session->ticket_granted_agent ?: 'chưa cấp'));

            return [
                'success' => true,
                'session_id' => $session->id,
                'room_id' => $session->room_id,
                'is_last_agent' => $isLastAgent,
                'show_wrapup' => $showWrapup,
                'ticket_granted_agent' => $session->ticket_granted_agent ?: ($isLastAgent ? $leavingExt : null),
                'status' => $session->status,
                'remaining_agents' => count($remainingAgents),
                'call_context' => self::formatCallContext($session),
                'existing_ticket' => self::findExistingTicketForSession($session),
            ];
        });
    }

    /**
     * Máy có quyền điều khiển phiên hội nghị không (finding B2): chủ trì hoặc máy đang giữ phiên.
     * Không tìm thấy phiên thì trả true: khi đó stopConferenceKeepInitialAgent chỉ thao tác trên phòng của chính máy gửi.
     *
     * @param  int|string  $sessionIdOrRoomId
     */
    public static function isConferenceController($sessionIdOrRoomId, string $extension): bool
    {
        $session = self::conferenceSessionByRef($sessionIdOrRoomId);
        if (! $session) {
            return true;
        }

        return self::extensionIn($extension, [$session->from_extension, $session->source_extension, $session->current_owner_extension]);
    }

    /**
     * Máy có thuộc phiên hội nghị không (finding B2): chủ trì, máy được mời, máy đang giữ phiên, hoặc đã có trong danh sách
     * đã rời (app gọi rời phòng sau khi Agent gác máy nên kênh không còn trong ConfBridge, không dùng AMI để xét thành viên).
     * Không tìm thấy phiên thì trả true: khi đó handleConferenceLeave tự báo không có phiên.
     *
     * @param  int|string  $sessionIdOrRoomId
     */
    public static function isConferenceParticipant($sessionIdOrRoomId, string $extension): bool
    {
        $session = self::conferenceSessionByRef($sessionIdOrRoomId);
        if (! $session) {
            return true;
        }

        $participants = [
            $session->from_extension, $session->source_extension, $session->target_extension,
            $session->to_extension, $session->current_owner_extension,
        ];
        foreach (is_array($session->left_agents) ? $session->left_agents : [] as $left) {
            $participants[] = $left['extension'] ?? '';
        }

        return self::extensionIn($extension, $participants);
    }

    /**
     * @param  int|string  $sessionIdOrRoomId
     */
    private static function conferenceSessionByRef($sessionIdOrRoomId): ?CallFlowSession
    {
        $query = CallFlowSession::where('flow_type', CallFlowSession::FLOW_CONFERENCE);
        if (is_numeric($sessionIdOrRoomId)) {
            $query->where('id', (int) $sessionIdOrRoomId);
        } else {
            $query->where('room_id', trim((string) $sessionIdOrRoomId));
        }

        return $query->orderBy('id', 'desc')->first();
    }

    /**
     * @param  array<int, mixed>  $candidates
     */
    private static function extensionIn(string $extension, array $candidates): bool
    {
        $extension = trim($extension);
        if ($extension === '') {
            return false;
        }
        foreach ($candidates as $candidate) {
            if (trim((string) $candidate) === $extension) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dừng hội nghị 3 bên: chỉ loại Agent được mời khỏi ConfBridge,
     * giữ nguyên Agent ban đầu với khách và KHÔNG cấp popup ticket.
     *
     * @param  int|string  $sessionIdOrRoomId
     * @param  string  $initialAgentExt
     * @param  string  $invitedAgentExt
     * @param  string|null  $connectorServer
     * @return array
     */
    public static function stopConferenceKeepInitialAgent($sessionIdOrRoomId, $initialAgentExt, $invitedAgentExt, $connectorServer = null)
    {
        $initialAgentExt = trim((string) $initialAgentExt);
        $invitedAgentExt = trim((string) $invitedAgentExt);

        return DB::transaction(function () use ($sessionIdOrRoomId, $initialAgentExt, $invitedAgentExt, $connectorServer) {
            $query = CallFlowSession::where('flow_type', CallFlowSession::FLOW_CONFERENCE);
            if (is_numeric($sessionIdOrRoomId)) {
                $query->where('id', (int) $sessionIdOrRoomId);
            } else {
                $query->where('room_id', trim((string) $sessionIdOrRoomId));
            }
            /** @var CallFlowSession|null $session */
            $session = $query->lockForUpdate()->orderBy('id', 'desc')->first();

            $roomId = $session ? $session->room_id : "conf_{$initialAgentExt}";

            $amiInfo = AsteriskAmiService::getConfbridgeMembers($roomId, $connectorServer);
            $allMembers = $amiInfo['members'] ?? [];

            $kicked = false;
            foreach ($allMembers as $m) {
                $ch = (string) ($m['channel'] ?? '');
                $mExt = (string) ($m['extension'] ?? '');
                if ($mExt === $invitedAgentExt || strpos($ch, "/{$invitedAgentExt}-") !== false) {
                    AsteriskAmiService::kickConfbridgeChannel($roomId, $ch, $connectorServer);
                    $kicked = true;
                    break;
                }
            }

            if ($session) {
                $leftAgents = is_array($session->left_agents) ? $session->left_agents : [];
                $leftAgents[] = [
                    'extension' => $invitedAgentExt,
                    'left_at' => date('Y-m-d H:i:s'),
                    'reason' => 'host_stopped_conference',
                ];
                $session->left_agents = $leftAgents;
                $session->save();
            }

            Log::info("[CallFlowService::stopConferenceKeepInitialAgent] Đã loại chuyên viên {$invitedAgentExt} khỏi phòng {$roomId}. Giữ agent {$initialAgentExt} với khách");

            return [
                'success' => true,
                'message' => "Đã ngắt chuyên viên {$invitedAgentExt} khỏi hội nghị",
                'kicked' => $kicked,
                'show_wrapup' => false,
            ];
        });
    }

    /**
     * Máy được mời đã nghe máy, Agent + khách + máy được mời đã vào phòng: từ đây Wrap-up theo lượt rời phòng
     * (handleConferenceLeave), bỏ quyền tạm của chủ trì lúc đang mời.
     */
    public static function markConferenceMerged(int $sessionId, string $hostExt): ?CallFlowSession
    {
        return self::updatePendingConference($sessionId, $hostExt, function (CallFlowSession $session): void {
            $session->flow_status = CallFlowSession::STATUS_ACTIVE;
            $session->status = CallFlowSession::STATUS_ACTIVE;
            $session->ticket_granted_agent = null;
            $session->ended_at = null;
        }, 'đã gộp 3 bên vào phòng');
    }

    /**
     * Lời mời hội nghị không thành (máy được mời từ chối / bận / không nghe, Agent hủy mời, hoặc gộp phòng lỗi):
     * cuộc gọi chưa vào phòng, chủ trì vẫn là người nhận Wrap-up như cuộc gọi thường. Lịch sử ghi "không tham gia".
     */
    public static function markConferenceInviteEnded(int $sessionId, string $hostExt): ?CallFlowSession
    {
        return self::updatePendingConference($sessionId, $hostExt, function (CallFlowSession $session) use ($hostExt): void {
            $session->flow_status = CallFlowSession::STATUS_CANCELLED;
            $session->status = CallFlowSession::STATUS_COMPLETED;
            $session->ticket_granted_agent = trim($hostExt);
            $session->ended_at = date('Y-m-d H:i:s');
        }, 'lời mời không thành');
    }

    /** Cuộc gọi mời (đường 2 của chủ trì) bắt đầu ngay sau khi tạo phiên mời; nới cho trễ mạng / đồng hồ */
    const CONFERENCE_INVITE_LEG_MATCH_SECONDS = 15;

    /**
     * Mã cuộc gọi nội bộ là cuộc gọi mời hội nghị (chủ trì gọi máy được mời bằng đường 2), không phải tham vấn.
     * Lịch sử ẩn các chặng này: cuộc gọi của khách đã ghi "Hội nghị 3 bên" / "Mời hội nghị ... (không tham gia)".
     *
     * @param  array<int, array{uid: string, lid?: string, src: string, dst: string, startTs: int}>  $internalCalls
     * @return array<string, true> uniqueid / linkedid của các chặng mời
     */
    public static function conferenceInviteLegIds(array $internalCalls): array
    {
        $starts = array_filter(array_map(fn ($c) => (int) ($c['startTs'] ?? 0), $internalCalls));
        if (empty($starts)) {
            return [];
        }
        $window = self::CONFERENCE_INVITE_LEG_MATCH_SECONDS;
        $invites = CallFlowSession::where('flow_type', CallFlowSession::FLOW_CONFERENCE)
            ->whereBetween('created_at', [date('Y-m-d H:i:s', min($starts) - $window), date('Y-m-d H:i:s', max($starts) + $window)])
            ->get(['from_extension', 'to_extension', 'created_at']);

        $ids = [];
        foreach ($internalCalls as $call) {
            foreach ($invites as $invite) {
                $gap = (int) $call['startTs'] - (int) strtotime((string) $invite->created_at);
                if ($call['src'] === trim((string) $invite->from_extension) && $call['dst'] === trim((string) $invite->to_extension)
                    && $gap >= -2 && $gap <= $window) {
                    $ids[$call['uid']] = true;
                    if (! empty($call['lid'])) {
                        $ids[$call['lid']] = true;
                    }
                    break;
                }
            }
        }

        return $ids;
    }

    /**
     * Cập nhật phiên hội nghị của đúng chủ trì (chỉ chủ trì được đổi phiên mình tạo)
     *
     * @param  callable(CallFlowSession): void  $apply
     */
    private static function updatePendingConference(int $sessionId, string $hostExt, callable $apply, string $label): ?CallFlowSession
    {
        $hostExt = trim($hostExt);

        return DB::transaction(function () use ($sessionId, $hostExt, $apply, $label) {
            /** @var CallFlowSession|null $session */
            $session = CallFlowSession::where('id', $sessionId)
                ->where('flow_type', CallFlowSession::FLOW_CONFERENCE)
                ->where('from_extension', $hostExt)
                ->lockForUpdate()
                ->first();
            if (! $session) {
                return null;
            }

            $apply($session);
            $session->current_owner_extension = $hostExt;
            $session->save();
            Log::info("[CallFlowService] Phiên hội nghị #{$session->id} của {$hostExt}: {$label}");

            return $session;
        });
    }

    /**
     * Tra cứu bản đồ phiên xử lý cho danh sách Call IDs phục vụ Call History
     *
     * @return array [call_id => flow_item]
     */
    public static function getFlowMapByCallIds(array $uniqueIds)
    {
        if (empty($uniqueIds)) {
            return [];
        }

        $searchIds = array_values(array_unique(array_filter($uniqueIds)));
        $pairMap = [];

        try {
            // Mở rộng quan hệ LinkedID <-> UniqueID từ bảng CDR để không sót bất kỳ kênh nào (kể cả kênh conf_ hoặc Local)
            $linkedRows = DB::connection('asteriskcdrdb')->table('cdr')
                ->where(function ($q) use ($searchIds) {
                    $q->whereIn('uniqueid', $searchIds)
                        ->orWhereIn('linkedid', $searchIds);
                })
                ->select('uniqueid', 'linkedid')
                ->get();

            $relatedIds = [];
            foreach ($linkedRows as $r) {
                $u = trim((string) $r->uniqueid);
                $l = trim((string) $r->linkedid);
                if ($u) {
                    $relatedIds[] = $u;
                    if ($l) {
                        $pairMap[$u][] = $l;
                        $pairMap[$l][] = $u;
                    }
                }
                if ($l) {
                    $relatedIds[] = $l;
                }
            }
            if (! empty($relatedIds)) {
                $searchIds = array_values(array_unique(array_merge($searchIds, $relatedIds)));
            }
        } catch (\Throwable $e) {
            Log::debug('[CallFlowService::getFlowMapByCallIds] CDR pair expansion notice: '.$e->getMessage());
        }

        $flows = CallFlowSession::where(function ($q) use ($searchIds) {
            $q->whereIn('canonical_call_uniqueid', $searchIds)
                ->orWhereIn('root_call_id', $searchIds);
        })
            ->orderBy('id', 'desc')
            ->get()
            // Phiên đặc biệt (hội nghị, chuyển máy, tham vấn) được ưu tiên hơn phiên 'normal' của cùng cuộc gọi:
            // chủ phòng rời hội nghị trước thì kiểm tra wrap-up tạo thêm phiên 'normal' cho cuộc gọi chính,
            // phiên này không được che nhãn "Hội nghị 3 bên" trong Lịch sử. Cùng loại thì phiên mới nhất trước.
            ->sort(static function ($a, $b): int {
                $rank = static fn ($f): int => $f->flow_type === CallFlowSession::FLOW_NORMAL ? 1 : 0;

                return [$rank($a), -$a->id] <=> [$rank($b), -$b->id];
            })
            ->values();

        $map = [];
        foreach ($flows as $f) {
            $callId = $f->canonical_call_uniqueid ?: $f->root_call_id;
            $rootId = $f->root_call_id;
            $from = $f->from_extension ?: $f->source_extension;
            $to = $f->to_extension ?: $f->target_extension;
            $title = '';

            switch ($f->flow_type) {
                case CallFlowSession::FLOW_BLIND_TRANSFER:
                    $title = "Chuyển trực tiếp: {$from} → {$to}";
                    if ($f->flow_status === CallFlowSession::STATUS_FAILED) {
                        $title .= ' (không nghe máy)';
                    }
                    break;
                case CallFlowSession::FLOW_CONSULTATION:
                    $title = "Tham vấn: {$from} ↔ {$to}";
                    break;
                case CallFlowSession::FLOW_ATTENDED_TRANSFER:
                    $title = "Chuyển sau tham vấn: {$from} → {$to}";
                    break;
                case CallFlowSession::FLOW_CONFERENCE:
                    $title = $f->flow_status === CallFlowSession::STATUS_CANCELLED
                        ? "Mời hội nghị: {$from} → {$to} (không tham gia)"
                        : "Hội nghị 3 bên: {$from} + {$to} + khách";
                    break;
                case CallFlowSession::FLOW_INTERNAL:
                    $title = "Nội bộ: {$from} ↔ {$to}";
                    break;
                case CallFlowSession::FLOW_NORMAL:
                default:
                    $title = $from ? "Cuộc gọi: {$from}" : 'Cuộc gọi trực tiếp';
                    break;
            }

            $info = [
                'flow_id' => $f->id,
                'flow_type' => $f->flow_type,
                'flow_title' => $title,
                'from_extension' => $from,
                'to_extension' => $to,
                'current_owner_extension' => $f->current_owner_extension,
                'status' => $f->status,
                'flow_status' => $f->flow_status,
                'room_id' => $f->room_id,
                'ticket_granted_agent' => $f->ticket_granted_agent,
                'ticket_id' => $f->ticket_id,
            ];

            if ($callId && ! isset($map[$callId])) {
                $map[$callId] = $info;
            }
            if ($rootId && ! isset($map[$rootId])) {
                $map[$rootId] = $info;
            }

            // Ánh xạ luôn cho tất cả các LinkedID / UniqueID thuộc cùng phiên cuộc gọi này.
            // Riêng phiên hội nghị mở rộng 2 bậc (leg -> linkedid -> các leg anh em): phiên này ghi root là leg đổ chuông phụ,
            // nếu chỉ 1 bậc thì leg Agent nghe máy (dòng hiển thị trong Lịch sử) bị phiên 'normal' chiếm trước.
            // Các loại khác giữ 1 bậc: mở rộng cho chuyển máy / tham vấn làm đổi nhãn và Agent của cuộc cũ (đã so trên dữ liệu thật).
            $depth = $f->flow_type === CallFlowSession::FLOW_CONFERENCE ? 2 : 1;
            foreach (self::relatedCallIds([$callId, $rootId], $pairMap, $depth) as $relId) {
                if (! isset($map[$relId])) {
                    $map[$relId] = $info;
                }
            }
        }

        return $map;
    }

    /**
     * Các UniqueID / LinkedID liên quan tới các id cho trước, $depth bậc (1 hoặc 2) theo cặp uniqueid <-> linkedid của CDR.
     *
     * @param  array<int, string|null>  $ids
     * @param  array<string, array<int, string>>  $pairMap
     * @return array<int, string>
     */
    private static function relatedCallIds(array $ids, array $pairMap, int $depth): array
    {
        $first = [];
        foreach (array_filter($ids) as $id) {
            $first = array_merge($first, $pairMap[$id] ?? []);
        }
        $all = $first;
        if ($depth >= 2) {
            foreach (array_unique($first) as $id) {
                $all = array_merge($all, $pairMap[$id] ?? []);
            }
        }

        return array_values(array_unique(array_filter($all)));
    }

    /** Sau khi bàn giao, check-wrapup muộn của máy đã bàn giao trong khoảng này vẫn bị coi là cùng cuộc gọi */
    const HANDOFF_WINDOW_SECONDS = 180;

    /** Cuộc gọi bắt đầu sau lúc phiên kết thúc tối đa chừng này giây vẫn tính là cùng cuộc gọi (lệch đồng hồ) */
    const HANDOFF_START_TOLERANCE_SECONDS = 5;

    /**
     * Phiên hội nghị / chuyển máy vừa kết thúc mà máy này đã bàn giao cho Agent khác, dùng khi tra phiên theo mã hụt
     * (mã chặng Softphone gửi lên không trùng mã phiên đã lưu). Điều kiện chặt để không chặn nhầm cuộc gọi mới:
     *  - hội nghị: máy này là chủ trì / máy được mời và Wrap-up đã cấp cho Agent khác;
     *  - chuyển máy: máy này là máy chuyển, quyền đã sang máy đích (chuyển trực tiếp không thành -> quyền về máy chuyển, không chặn);
     *  - phiên kết thúc trong HANDOFF_WINDOW_SECONDS, cùng số khách (nếu cả hai có số);
     *  - cuộc gọi đang hỏi không bắt đầu sau lúc phiên kết thúc (cuộc gọi mới của cùng khách vẫn có Wrap-up).
     */
    private static function findRecentHandedOffSession(int $tenantId, string $agentExt, string $customerPhone, int $callStartTime): ?CallFlowSession
    {
        if ($agentExt === '') {
            return null;
        }

        $since = date('Y-m-d H:i:s', time() - self::HANDOFF_WINDOW_SECONDS);
        $candidates = CallFlowSession::where('tenant_id', $tenantId)
            ->whereIn('flow_type', [CallFlowSession::FLOW_CONFERENCE, CallFlowSession::FLOW_BLIND_TRANSFER, CallFlowSession::FLOW_ATTENDED_TRANSFER])
            ->where('updated_at', '>=', $since)
            ->orderBy('id', 'desc')
            ->limit(10)
            ->get();

        $tail = self::phoneTail($customerPhone);
        foreach ($candidates as $s) {
            $sessionTail = self::phoneTail((string) $s->customer_phone);
            if ($tail !== '' && $sessionTail !== '' && $tail !== $sessionTail) {
                continue;
            }

            if ($s->flow_type === CallFlowSession::FLOW_CONFERENCE) {
                $granted = trim((string) $s->ticket_granted_agent);
                $participants = array_map('trim', array_map('strval', array_filter([$s->from_extension, $s->source_extension, $s->to_extension, $s->target_extension])));
                $isHandedOff = $granted !== '' && $granted !== $agentExt && in_array($agentExt, $participants, true);
            } else {
                $sources = array_map('trim', array_map('strval', array_filter([$s->from_extension, $s->source_extension])));
                $owner = trim((string) $s->current_owner_extension);
                $isCompleted = in_array($s->flow_status, [CallFlowSession::STATUS_COMPLETED, CallFlowSession::STATUS_ENDED], true);
                $isHandedOff = $isCompleted && in_array($agentExt, $sources, true) && $owner !== '' && $owner !== $agentExt;
            }
            if (! $isHandedOff) {
                continue;
            }

            $endedAt = strtotime((string) ($s->ended_at ?: $s->updated_at));
            if ($callStartTime > 0 && $endedAt && $callStartTime > $endedAt + self::HANDOFF_START_TOLERANCE_SECONDS) {
                continue;
            }

            return $s;
        }

        return null;
    }

    /**
     * 9 số cuối của số điện thoại để so khớp các dạng 0xxx / 84xxx / +84xxx ('' khi không đủ số)
     */
    private static function phoneTail(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        return strlen((string) $digits) < 9 ? '' : substr((string) $digits, -9);
    }

    /**
     * Backend quyết định quyền mở Wrap-up Popup (Gán Ticket)
     * Thống nhất toàn diện 15 trường hợp ma trận nghiệp vụ, không dựa vào độ dài số máy lẻ.
     *
     * @param  array  $context  [root_call_id, leg_id, agent_extension, answered, local_flow_type, customer_phone, tenant_id]
     * @return array [show_wrapup => bool, reason => string, owner_extension => string|null, flow_type => string, root_call_id => string|null, call_context => array|null, existing_ticket => array|null]
     */
    public static function decideWrapup(array $context)
    {
        $rootCallId = trim((string) ($context['root_call_id'] ?? ''));
        $legId = trim((string) ($context['leg_id'] ?? ''));
        $agentExt = trim((string) ($context['agent_extension'] ?? ''));
        $answered = (bool) ($context['answered'] ?? false);
        $wrapupTrigger = trim((string) ($context['wrapup_trigger'] ?? 'customer_hangup'));
        $localFlowType = trim((string) ($context['local_flow_type'] ?? 'normal'));
        $customerPhone = trim((string) ($context['customer_phone'] ?? ''));
        $tenantId = ! empty($context['tenant_id']) ? (int) $context['tenant_id'] : 1;
        $callStartTime = (int) ($context['call_start_time'] ?? 0);

        // Chặn bảo vệ sớm: Tác vụ giám sát của Supervisor không mở popup và không ghi DB
        if ($localFlowType === 'supervisor_monitoring') {
            Log::info("[CallFlowService::decideWrapup] Agent {$agentExt} - Tác vụ giám sát Supervisor ({$rootCallId}) -> SKIP_SUPERVISOR_MONITORING");

            return [
                'show_wrapup' => false,
                'reason' => 'SUPERVISOR_MONITORING_CALL',
                'owner_extension' => null,
                'flow_type' => 'supervisor_monitoring',
                'root_call_id' => $rootCallId,
                'call_context' => null,
                'existing_ticket' => null,
            ];
        }

        // Chặn bảo vệ sớm: Chuyên viên được tham vấn (Consultation Callee) tuyệt đối không mở popup wrap-up
        if ($localFlowType === 'consultation' || $localFlowType === CallFlowSession::FLOW_CONSULTATION) {
            Log::info("[CallFlowService::decideWrapup] Agent {$agentExt} - Cuộc gọi tham vấn (consultation) -> SKIP_CONSULTATION_CALLEE");

            return [
                'show_wrapup' => false,
                'reason' => 'CONSULTATION_CALLEE_NO_POPUP',
                'owner_extension' => null,
                'flow_type' => CallFlowSession::FLOW_CONSULTATION,
                'root_call_id' => $rootCallId,
                'call_context' => null,
                'existing_ticket' => null,
            ];
        }

        // 1. Trường hợp cuộc gọi không được trả lời (Unanswered / Missed)
        if (! $answered) {
            Log::info("[CallFlowService::decideWrapup] Agent {$agentExt} - Cuộc gọi {$rootCallId} chưa được trả lời -> SKIP_UNANSWERED");

            return [
                'show_wrapup' => false,
                'reason' => 'UNANSWERED_CALL',
                'owner_extension' => null,
                'flow_type' => $localFlowType,
                'root_call_id' => $rootCallId,
                'call_context' => null,
                'existing_ticket' => null,
            ];
        }

        // Chặn bảo vệ: Nếu cả rootCallId và legId đều trống hoặc là mã giả lập CALL-xxx/call_xxx
        if ((empty($rootCallId) || self::isPlaceholderCallId($rootCallId)) && (empty($legId) || self::isPlaceholderCallId($legId))) {
            Log::warning("[CallFlowService::decideWrapup] Thiếu ID cuộc gọi thực tế hợp lệ (root: {$rootCallId}, leg: {$legId}) -> SKIP_NO_VALID_ID");

            return [
                'show_wrapup' => false,
                'reason' => 'MISSING_VALID_CALL_ID',
                'owner_extension' => null,
                'flow_type' => $localFlowType,
                'root_call_id' => null,
                'call_context' => null,
                'existing_ticket' => null,
            ];
        }

        return DB::transaction(function () use ($rootCallId, $legId, $agentExt, $localFlowType, $customerPhone, $tenantId, $wrapupTrigger, $callStartTime) {
            // Tra cứu phiên trong call_flow_sessions
            $cleanRoot = (! empty($rootCallId) && ! self::isPlaceholderCallId($rootCallId)) ? $rootCallId : null;
            $cleanLeg = (! empty($legId) && ! self::isPlaceholderCallId($legId)) ? $legId : null;
            $searchIds = array_values(array_unique(array_filter([$cleanRoot, $cleanLeg])));

            // Mở rộng searchIds từ CDR nếu có LinkedID & Chuẩn hóa về linkedid (Mục 5)
            $canonicalLinkedId = null;
            $allCdrLegs = collect([]);
            if (! empty($searchIds)) {
                $connections = ['asteriskcdrdb', 'pbx01'];
                foreach ($connections as $conn) {
                    try {
                        $tableName = ($conn === 'pbx01') ? 'asteriskcdrdb.cdr' : 'cdr';
                        $linkedRows = DB::connection($conn)->table($tableName)
                            ->where(function ($q) use ($searchIds) {
                                $q->whereIn('uniqueid', $searchIds)
                                    ->orWhereIn('linkedid', $searchIds);
                            })
                            ->select('uniqueid', 'linkedid', 'src', 'dst', 'channel', 'dstchannel', 'disposition', 'billsec', 'calldate')
                            ->orderBy('calldate', 'desc')
                            ->get();

                        if ($linkedRows->isNotEmpty()) {
                            $allCdrLegs = $linkedRows;
                            foreach ($linkedRows as $r) {
                                $u = trim((string) $r->uniqueid);
                                $l = trim((string) $r->linkedid);
                                if ($u) {
                                    $searchIds[] = $u;
                                }
                                if ($l) {
                                    $searchIds[] = $l;
                                    if (! $canonicalLinkedId) {
                                        $canonicalLinkedId = $l;
                                    }
                                }
                            }
                            $searchIds = array_values(array_unique(array_filter($searchIds)));
                            break;
                        }
                    } catch (\Throwable $e) {
                        Log::debug("[CallFlowService::decideWrapup] CDR expansion notice {$conn}: ".$e->getMessage());
                    }
                }
            }

            if ($canonicalLinkedId && (empty($rootCallId) || self::isPlaceholderCallId($rootCallId) || $rootCallId !== $canonicalLinkedId)) {
                $rootCallId = $canonicalLinkedId;
            }

            /** @var CallFlowSession|null $session */
            $session = null;
            if (! empty($searchIds)) {
                $session = CallFlowSession::where('tenant_id', $tenantId)
                    ->where(function ($q) use ($searchIds) {
                        $q->whereIn('root_call_id', $searchIds)
                            ->orWhereIn('canonical_call_uniqueid', $searchIds)
                            ->orWhereIn('customer_call_id', $searchIds)
                            ->orWhereIn('current_leg_id', $searchIds);
                    })
                    ->lockForUpdate()
                    ->orderBy('id', 'desc')
                    ->first();
            }

            // Kiểm tra toàn bộ các leg cùng linkedid để phát hiện chuyển máy (Transfer) hoặc leg đang active (Mục 5)
            if ($allCdrLegs->isNotEmpty()) {
                $otherAnsweredAgent = null;
                foreach ($allCdrLegs as $leg) {
                    $legDst = trim((string) $leg->dst);
                    $legSrc = trim((string) $leg->src);
                    $legDisp = strtoupper(trim((string) $leg->disposition));
                    $legBill = (int) $leg->billsec;

                    // Nếu có leg chuyển máy đến một máy nhánh khác (3-5 số) và đã ANSWERED
                    if ($legDisp === 'ANSWERED' && $legBill > 0) {
                        $targetExtInLeg = null;
                        if (preg_match('/(?:PJSIP|SIP|Local)\/(\d{3,5})/i', (string) $leg->dstchannel, $m)) {
                            $targetExtInLeg = $m[1];
                        } elseif (strlen(preg_replace('/\D/', '', $legDst)) <= 5 && ! str_starts_with($legDst, '0') && $legDst !== 's') {
                            $targetExtInLeg = $legDst;
                        }

                        if ($targetExtInLeg && $targetExtInLeg !== $agentExt) {
                            $otherAnsweredAgent = $targetExtInLeg;
                        }
                    }
                }

                // Nếu agent hiện tại là người chuyển cuộc gọi và Agent đích đã tiếp nhận cuộc gọi
                if ($otherAnsweredAgent && $session && in_array($session->flow_type, [CallFlowSession::FLOW_BLIND_TRANSFER, CallFlowSession::FLOW_ATTENDED_TRANSFER])) {
                    if ($agentExt === trim((string) $session->source_extension) || $agentExt === trim((string) $session->from_extension)) {
                        Log::info("[CallFlowService::decideWrapup] Agent {$agentExt} đã chuyển máy cho {$otherAnsweredAgent} trên cùng linkedid {$canonicalLinkedId} -> TRANSFER_SOURCE_RELEASED");

                        return [
                            'show_wrapup' => false,
                            'reason' => 'TRANSFER_SOURCE_RELEASED',
                            'owner_extension' => $otherAnsweredAgent,
                            'flow_type' => $session->flow_type,
                            'root_call_id' => $session->root_call_id ?: $canonicalLinkedId,
                            'call_context' => self::formatCallContext($session),
                            'existing_ticket' => self::findExistingTicketForSession($session),
                        ];
                    }
                }
            }

            // Nếu không tìm thấy phiên trong DB:
            if (! $session) {
                // Kiểm tra xem có phải cuộc gọi nội bộ thuần túy
                $isInternal = ($localFlowType === CallFlowSession::FLOW_INTERNAL);
                if ($isInternal) {
                    Log::info('[CallFlowService::decideWrapup] Cuộc gọi nội bộ thuần túy -> SKIP_INTERNAL');

                    return [
                        'show_wrapup' => false,
                        'reason' => 'INTERNAL_CALL',
                        'owner_extension' => null,
                        'flow_type' => CallFlowSession::FLOW_INTERNAL,
                        'root_call_id' => $canonicalLinkedId ?: $rootCallId,
                        'call_context' => null,
                        'existing_ticket' => null,
                    ];
                }

                // Không tìm ra phiên theo mã gửi lên, nhưng máy này vừa bàn giao cuộc gọi (rời hội nghị / chuyển máy)
                // cho Agent khác: không sinh phiên 'normal' dự phòng và popup thứ hai
                $handedOff = self::findRecentHandedOffSession($tenantId, $agentExt, $customerPhone, $callStartTime);
                if ($handedOff) {
                    $newOwner = trim((string) ($handedOff->ticket_granted_agent ?: $handedOff->current_owner_extension));
                    Log::info("[CallFlowService::decideWrapup] Agent {$agentExt} đã bàn giao phiên #{$handedOff->id} ({$handedOff->flow_type}) cho {$newOwner} -> SKIP_HANDED_OFF_TO_OTHER_AGENT");

                    return [
                        'show_wrapup' => false,
                        'reason' => 'HANDED_OFF_TO_OTHER_AGENT',
                        'owner_extension' => $newOwner,
                        'flow_type' => $handedOff->flow_type,
                        'root_call_id' => $handedOff->root_call_id,
                        'call_context' => self::formatCallContext($handedOff),
                        'existing_ticket' => self::findExistingTicketForSession($handedOff),
                    ];
                }

                // QUY TẮC QUAN TRỌNG: Tuyệt đối không sinh mã giả lập 'call_' . time()
                // Chỉ khởi tạo phiên fallback khi có ID Asterisk thực tế đáng tin cậy
                $validCallId = $canonicalLinkedId ?: (! self::isPlaceholderCallId($rootCallId) ? $rootCallId : (! self::isPlaceholderCallId($legId) ? $legId : null));
                if (! $validCallId) {
                    Log::warning("[CallFlowService::decideWrapup] Không có ID Asterisk thực tế để tạo fallback session cho Agent {$agentExt}");

                    return [
                        'show_wrapup' => false,
                        'reason' => 'NO_REAL_CALL_ID_FOR_SESSION',
                        'owner_extension' => null,
                        'flow_type' => $localFlowType,
                        'root_call_id' => null,
                        'call_context' => null,
                        'existing_ticket' => null,
                    ];
                }

                // Khởi tạo phiên normal mặc định cho Agent nghe máy
                $session = CallFlowSession::create([
                    'tenant_id' => $tenantId,
                    'root_call_id' => $validCallId,
                    'canonical_call_uniqueid' => $validCallId,
                    'customer_call_id' => $validCallId,
                    'current_leg_id' => $legId ?: null,
                    'customer_phone' => $customerPhone ?: null,
                    'flow_type' => CallFlowSession::FLOW_NORMAL,
                    'flow_status' => CallFlowSession::STATUS_ACTIVE,
                    'status' => CallFlowSession::STATUS_ACTIVE,
                    'source_extension' => $agentExt,
                    'from_extension' => $agentExt,
                    'current_owner_extension' => $agentExt,
                    'answered' => 1,
                    'customer_connected' => 1,
                    'wrapup_processed' => 0,
                ]);
            }

            // 2. Cuộc gọi nội bộ thuần túy -> Không hiện popup
            if ($session->flow_type === CallFlowSession::FLOW_INTERNAL) {
                Log::info("[CallFlowService::decideWrapup] Cuộc gọi nội bộ phiên #{$session->id} -> SKIP_INTERNAL");

                return [
                    'show_wrapup' => false,
                    'reason' => 'INTERNAL_CALL',
                    'owner_extension' => null,
                    'flow_type' => CallFlowSession::FLOW_INTERNAL,
                    'root_call_id' => $session->root_call_id,
                    'call_context' => self::formatCallContext($session),
                    'existing_ticket' => null,
                ];
            }

            // 3. IDEMPOTENT: Cuộc gọi đã được xử lý wrapup trước đó rồi -> Chặn dập máy trùng
            if ($session->wrapup_processed) {
                Log::info("[CallFlowService::decideWrapup] Phiên #{$session->id} đã wrapup rồi -> SKIP_ALREADY_WRAPPED_UP");

                return [
                    'show_wrapup' => false,
                    'reason' => 'ALREADY_WRAPPED_UP',
                    'owner_extension' => $session->current_owner_extension,
                    'flow_type' => $session->flow_type,
                    'root_call_id' => $session->root_call_id,
                    'call_context' => self::formatCallContext($session),
                    'existing_ticket' => self::findExistingTicketForSession($session),
                ];
            }

            // 4. Kiểm tra quyền sở hữu cuộc gọi (current_owner_extension)
            $ownerExt = trim((string) $session->current_owner_extension);

            // 4.1. Trường hợp Tham vấn (Consultation)
            if ($session->flow_type === CallFlowSession::FLOW_CONSULTATION) {
                // Agent L2 được hỏi ý kiến (target_extension) dập máy hoặc kết thúc tham vấn -> Không mở popup
                if ($agentExt === trim((string) $session->target_extension) || $agentExt === trim((string) $session->to_extension)) {
                    Log::info("[CallFlowService::decideWrapup] Agent {$agentExt} là chuyên viên được tham vấn trong phiên #{$session->id} -> SKIP_CONSULTATION_ONLY");

                    return [
                        'show_wrapup' => false,
                        'reason' => 'CONSULTATION_ONLY',
                        'owner_extension' => $ownerExt,
                        'flow_type' => $session->flow_type,
                        'root_call_id' => $session->root_call_id,
                        'call_context' => self::formatCallContext($session),
                        'existing_ticket' => self::findExistingTicketForSession($session),
                    ];
                }
            }

            // 4.2. Trường hợp Chuyển máy (Blind Transfer / Attended Transfer)
            $isBlindTransferFailed = false;
            if ($session->flow_type === CallFlowSession::FLOW_BLIND_TRANSFER || $session->flow_type === CallFlowSession::FLOW_ATTENDED_TRANSFER) {
                $isTransferSource = ($agentExt === trim((string) $session->source_extension) || $agentExt === trim((string) $session->from_extension));

                // Cuộc gọi đã chuyển trực tiếp kết thúc hẳn: đối chiếu CDR chặng chuyển sang máy đích.
                // Máy đích không nghe máy -> quyền xử lý trả về Agent chuyển để Agent này Wrap-up.
                if ($isTransferSource && $session->flow_type === CallFlowSession::FLOW_BLIND_TRANSFER && $wrapupTrigger === self::WRAPUP_TRIGGER_BLIND_TRANSFER_ENDED) {
                    $targetExt = trim((string) ($session->target_extension ?: $session->to_extension));
                    $outcome = self::blindTransferTargetOutcome($canonicalLinkedId ?: $session->root_call_id, $targetExt);
                    Log::info("[CallFlowService::decideWrapup] Kết quả chuyển trực tiếp phiên #{$session->id} ({$agentExt} -> {$targetExt}): {$outcome}");

                    if ($outcome === self::TRANSFER_OUTCOME_PENDING) {
                        return [
                            'show_wrapup' => false,
                            'reason' => 'TRANSFER_OUTCOME_PENDING',
                            'owner_extension' => trim((string) $session->current_owner_extension),
                            'flow_type' => $session->flow_type,
                            'root_call_id' => $session->root_call_id,
                            'call_context' => self::formatCallContext($session),
                            'existing_ticket' => null,
                        ];
                    }
                    if ($outcome === self::TRANSFER_OUTCOME_NOT_ANSWERED) {
                        $isBlindTransferFailed = true;
                        $isTransferSource = false;
                        $session->current_owner_extension = $agentExt;
                        $ownerExt = $agentExt;
                    }
                }

                // Agent chuyển ban đầu (source_extension) dập máy sau khi đã chuyển thành công cho L2:
                // TUYỆT ĐỐI KHÔNG mở popup cho Agent chuyển. Quyền xử lý sự vụ thuộc về chuyên viên tiếp nhận (L2)
                if ($isTransferSource) {
                    $targetExt = trim((string) ($session->target_extension ?: $session->to_extension));
                    if (! empty($targetExt) && (empty($ownerExt) || $ownerExt === $agentExt)) {
                        $session->current_owner_extension = $targetExt;
                        $session->save();
                        $ownerExt = $targetExt;
                    }
                    Log::info("[CallFlowService::decideWrapup] Agent {$agentExt} là người chuyển ban đầu (đã bàn giao cho {$ownerExt}) -> SKIP_TRANSFER_SOURCE_RELEASED");

                    return [
                        'show_wrapup' => false,
                        'reason' => 'TRANSFER_SOURCE_RELEASED',
                        'owner_extension' => $ownerExt,
                        'flow_type' => $session->flow_type,
                        'root_call_id' => $session->root_call_id,
                        'call_context' => self::formatCallContext($session),
                        'existing_ticket' => self::findExistingTicketForSession($session),
                    ];
                }
            }

            // 4.3. Trường hợp Hội nghị 3 bên (Conference)
            // Ai nhận Wrap-up do lượt rời phòng quyết định (handleConferenceLeave: Agent cuối / khách rời -> chủ trì).
            // Sự kiện gác máy đến sau (vd chủ trì đã rời từ trước, khách gác máy) không được tự cấp popup.
            if ($session->flow_type === CallFlowSession::FLOW_CONFERENCE && empty($session->ticket_granted_agent)) {
                Log::info("[CallFlowService::decideWrapup] Agent {$agentExt} - Hội nghị phiên #{$session->id} chưa có người rời cuối -> SKIP_CONFERENCE_DECIDED_BY_LEAVE");

                return [
                    'show_wrapup' => false,
                    'reason' => 'CONFERENCE_DECIDED_BY_LEAVE',
                    'owner_extension' => null,
                    'flow_type' => $session->flow_type,
                    'root_call_id' => $session->root_call_id,
                    'call_context' => self::formatCallContext($session),
                    'existing_ticket' => null,
                ];
            }
            if ($session->flow_type === CallFlowSession::FLOW_CONFERENCE) {
                // Ma trận: "Hội nghị, khách cúp máy -> Chỉ 2001 mở popup" (2001 là host tạo hội nghị)
                $hostExt = trim((string) ($session->from_extension ?: $session->source_extension));
                if (! empty($hostExt) && $agentExt !== $hostExt) {
                    Log::info("[CallFlowService::decideWrapup] Agent {$agentExt} không phải host hội nghị ({$hostExt}) phiên #{$session->id} -> SKIP_CONFERENCE_PARTICIPANT");

                    return [
                        'show_wrapup' => false,
                        'reason' => 'CONFERENCE_PARTICIPANT_LEFT',
                        'owner_extension' => $hostExt,
                        'flow_type' => $session->flow_type,
                        'root_call_id' => $session->root_call_id,
                        'call_context' => self::formatCallContext($session),
                        'existing_ticket' => self::findExistingTicketForSession($session),
                    ];
                }

                // Nếu agent này không phải người rời cuối cùng được cấp quyền (ticket_granted_agent)
                if (! empty($session->ticket_granted_agent) && $session->ticket_granted_agent !== $agentExt) {
                    Log::info("[CallFlowService::decideWrapup] Agent {$agentExt} - Hội nghị đã cấp quyền cho {$session->ticket_granted_agent} -> SKIP_CONFERENCE_PARTICIPANT_LEFT");

                    return [
                        'show_wrapup' => false,
                        'reason' => 'CONFERENCE_PARTICIPANT_LEFT',
                        'owner_extension' => $session->ticket_granted_agent,
                        'flow_type' => $session->flow_type,
                        'root_call_id' => $session->root_call_id,
                        'call_context' => self::formatCallContext($session),
                        'existing_ticket' => self::findExistingTicketForSession($session),
                    ];
                }
            }

            // 4.4. Kiểm tra xem Agent hiện tại có phải là người chịu trách nhiệm cuối cùng (current_owner_extension)
            if (! empty($ownerExt) && $ownerExt !== $agentExt) {
                Log::info("[CallFlowService::decideWrapup] Agent {$agentExt} không phải người sở hữu phiên #{$session->id} (owner: {$ownerExt}) -> Không cấp popup");

                return [
                    'show_wrapup' => false,
                    'reason' => 'TRANSFER_SOURCE_RELEASED',
                    'owner_extension' => $ownerExt,
                    'flow_type' => $session->flow_type,
                    'root_call_id' => $session->root_call_id,
                    'call_context' => self::formatCallContext($session),
                    'existing_ticket' => self::findExistingTicketForSession($session),
                ];
            }

            // 5. CẤP QUYỀN MỞ POPUP WRAP-UP CHO AGENT CHỊU TRÁCH NHIỆM CUỐI CÙNG
            $session->wrapup_processed = 1;
            $session->ticket_granted_agent = $agentExt;
            // Chuyển trực tiếp không được máy đích nghe: giữ dấu 'failed' để Lịch sử ghi máy xử lý là Agent chuyển.
            // Lời mời hội nghị không thành: giữ dấu 'cancelled' để Lịch sử ghi "Mời hội nghị ... (không tham gia)"
            $isConferenceInviteCancelled = $session->flow_type === CallFlowSession::FLOW_CONFERENCE
                && $session->flow_status === CallFlowSession::STATUS_CANCELLED;
            $session->flow_status = match (true) {
                $isBlindTransferFailed => CallFlowSession::STATUS_FAILED,
                $isConferenceInviteCancelled => CallFlowSession::STATUS_CANCELLED,
                default => CallFlowSession::STATUS_ENDED,
            };
            $session->status = CallFlowSession::STATUS_COMPLETED;
            $session->ended_at = date('Y-m-d H:i:s');
            if ($canonicalLinkedId && ($session->root_call_id !== $canonicalLinkedId || empty($session->root_call_id))) {
                $session->root_call_id = $canonicalLinkedId;
                if (empty($session->canonical_call_uniqueid)) {
                    $session->canonical_call_uniqueid = $canonicalLinkedId;
                }
            }
            $session->save();

            // 6. Lấy thông tin Ticket đã liên kết
            $existingTicket = self::findExistingTicketForSession($session);

            Log::info("[CallFlowService::decideWrapup] CẤP QUYỀN POPUP cho Agent {$agentExt} phiên #{$session->id} - type: {$session->flow_type}, ticket: ".($existingTicket['id'] ?? 'none'));

            return [
                'show_wrapup' => true,
                'reason' => 'FINAL_OWNER_ENDED_CUSTOMER_CALL',
                'owner_extension' => $agentExt,
                'flow_type' => $session->flow_type,
                'root_call_id' => $session->root_call_id ?: ($canonicalLinkedId ?: $rootCallId),
                'call_context' => self::formatCallContext($session),
                'existing_ticket' => $existingTicket,
            ];
        });
    }
}
