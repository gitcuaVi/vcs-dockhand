<?php

namespace App\Http\Controllers\Managers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\CtiAuth;
use App\Models\CallFlowSession;
use App\Models\CallTicketAssociation;
use App\Models\CtiRole;
use App\Models\CtiUserRole;
use App\Models\CustomerBlacklist;
use App\Models\FreshdeskConfig;
use App\Services\CtiAuth\BootstrapAdmin;
use App\Services\CtiAuth\CtiPermissions;
use App\Services\CtiAuth\CurrentTenant;
use App\Services\CtiAuth\OwnCallScope;
use App\Models\FreshdeskGroup;
use App\Models\Group;
use App\Services\AgentStatusDayReport;
use App\Services\AgentStatusWindowReport;
use App\Services\Ami\AmiAction;
use App\Services\AsteriskAmiService;
use App\Services\AuxReasonDefaults;
use App\Services\CallbackCaseStore;
use App\Services\CallFlowService;
use App\Services\CallReportService;
use App\Services\ConferenceMergePlan;
use App\Services\Freshdesk\FreshdeskApi;
use App\Services\Freshdesk\FreshdeskKey;
use App\Services\HistoryQueueLegs;
use App\Services\HotdeskAgentResolver;
use App\Services\MissedCallLock;
use App\Services\MissedCallTenantResolver;
use App\Services\NamedLock;
use App\Services\OwnCallLegs;
use App\Services\PhoneMask;
use App\Services\QueueCallEvidence;
use App\Services\RecordingConverter;
use App\Services\RecordingName;
use App\Services\RecordingStorage;
use App\Services\RecordingNoteRetry;
use App\Services\ReportTimeWindow;
use App\Services\SupervisorConferenceResolver;
use App\Services\WorkforceCallSessionAggregator;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Controller độc lập quản lý:
 * 1. Liên kết Cuộc gọi Asterisk & Ticket Freshdesk (Gán, Đổi vé Re-assign, Gỡ vé Unlink)
 * 2. Danh mục phòng ban Freshdesk (Đồng bộ, Active / Inactive, Đổi tên)
 * 3. Tự động hóa tạo vé Cuộc gọi nhỡ (Missed Call)
 *
 * Chuẩn mã nguồn: Tuân thủ 100% cấu trúc helper và bảo mật của Mitek.
 */
class CallTicketController extends Controller
{
    /*
     * Câu báo lỗi dùng chung cho người dùng: không nêu tên tham số, biến cấu hình hay lỗi gốc
     * (chi tiết kỹ thuật chỉ ghi log).
     */
    private const INVALID_REQUEST = 'Dữ liệu gửi lên chưa đúng. Vui lòng tải lại trang rồi thử lại.';

    private const SESSION_INVALID = 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang.';

    /** Thời gian đổ chuông tối đa của máy nhánh do backend gọi qua AMI Originate (mili giây): giám sát, mời hội nghị */
    private const RING_TIMEOUT_MS = 120000;

    private const PBX_UNAVAILABLE ='Không kết nối được tổng đài. Vui lòng thử lại hoặc báo quản trị viên.';

    private const RECORDING_UNAVAILABLE = 'Chưa lấy được file ghi âm của cuộc gọi này. Vui lòng thử lại sau ít phút.';

    private const RECORDING_EXPIRED = 'Ghi âm của cuộc gọi này đã hết hạn lưu.';

    /** Context dialplan của chặng hàng đợi đổ chuông tới máy nhánh (Local/<máy>@from-queue-...) */
    private const QUEUE_DIALPLAN_CONTEXT = 'from-queue';

    /** Số dòng CDR thô đọc tối đa khi xem Lịch sử (mặc định) */
    private const HISTORY_VIEW_RAW_LIMIT = 5000;

    /** Số dòng CDR thô đọc tối đa khi xuất file Lịch sử (cũng là trần của raw_limit) */
    private const HISTORY_EXPORT_RAW_LIMIT = 10000;

    private const MONITORING_ACTION_DENIED = 'Tài khoản không có quyền thực hiện thao tác giám sát này.';

    private const CONFERENCE_NOT_PARTICIPANT = 'Máy nhánh này không thuộc phiên hội nghị.';

    private const CONFERENCE_NOT_CONTROLLER = 'Chỉ máy chủ trì mới dừng được hội nghị này.';

    private const CALL_NOT_FOUND = 'Không tìm thấy cuộc gọi này. Vui lòng tải lại Lịch sử cuộc gọi rồi thử lại.';

    private const CALL_NOT_READY = 'Tổng đài chưa ghi nhận xong cuộc gọi này. Vui lòng thử lại sau ít phút, hoặc gán Ticket ở tab Lịch sử cuộc gọi.';

    private const AMBIGUOUS_CALL = 'Có nhiều cuộc gọi cùng lúc nên chưa xác định được đúng cuộc gọi. Vui lòng gán Ticket ở tab Lịch sử cuộc gọi.';

    /**
     * Lấy thông tin xác thực Freshdesk (Domain & API Key).
     * Finding T10: chỉ lấy domain và API key từ cấu hình của tenant trong CSDL (groups.config). Domain / key client gửi lên
     * không bao giờ được dùng để gọi Freshdesk (không để client chỉ đường gửi API key của tenant sang domain khác);
     * tenant chưa cấu hình thì trả domain / key rỗng để nơi gọi báo "Chưa cấu hình kết nối Freshdesk",
     * không mượn cấu hình của tenant khác.
     *
     * @param  int|null  $tenantId  tenant truyền tường minh (lệnh chạy nền); null = tenant của $request
     */
    private function getFreshdeskCredentials(?Request $request = null, ?int $tenantId = null)
    {
        $reqDomain = $request ? ($request->input('domain') ?: $request->input('freshdesk_domain')) : null;
        $dbDomain = null;
        $dbKey = null;

        try {
            $tenant = $tenantId !== null ? Group::find($tenantId) : ($request ? CurrentTenant::group() : null);
            if ($tenant && ! empty($tenant->config)) {
                $cfg = json_decode($tenant->config, true);
                if (is_array($cfg)) {
                    $dbDomain = ! empty($cfg['domain']) ? $cfg['domain'] : ($cfg['freshdesk']['domain'] ?? ($cfg['freshdesk']['freshdesk_domain'] ?? null));
                    $dbKey = FreshdeskKey::fromConfig($cfg) ?: null;
                }
            }
        } catch (\Exception $e) {
            \Log::warning('[CallTicket] Lỗi lấy thông tin Freshdesk từ tenant: '.$e->getMessage());
        }

        if (! empty($reqDomain) && strcasecmp(rtrim((string) preg_replace('#^https?://#', '', (string) $dbDomain), '/'), (string) $reqDomain) !== 0) {
            \Log::warning('[CallTicket] Domain Freshdesk client gửi khác cấu hình của tenant, chỉ dùng cấu hình của tenant', ['client' => $reqDomain, 'tenant_configured' => ! empty($dbDomain)]);
        }

        // Không gán cứng và không nhận từ client: lấy 100% từ cấu hình tenant trong CSDL
        $domain = ! empty($dbDomain) ? preg_replace('#^https?://#', '', rtrim((string) $dbDomain, '/')) : null;
        $apiKey = ! empty($dbKey) ? trim((string) $dbKey) : null;

        return ['domain' => $domain, 'api_key' => $domain !== null ? $apiKey : null];
    }

    /**
     * Thực thi cURL gọi API Freshdesk chuẩn xác, trực tiếp và an toàn
     */
    protected function executeCurl($url, $method, $data, $headers)
    {
        if ($waiting = $this->freshdeskRateLimitedResult($url)) {
            return $waiting;
        }

        $responseHeaders = [];
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if (! empty($data)) {
            $payload = is_array($data) ? json_encode($data) : $data;
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, $this->collectResponseHeaders($responseHeaders));

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if (! empty($err)) {
            return ['code' => 500, 'error' => $err];
        }

        $decoded = json_decode($response, true);

        return $this->noteFreshdeskRateLimit($url, [
            'code' => $httpCode,
            'data' => $decoded !== null ? $decoded : $response,
        ], $responseHeaders);
    }

    /**
     * Finding T9: Freshdesk đang giới hạn domain này (một lần 429 trước đó, dùng chung với FreshdeskApi) thì không gọi nữa
     * cho tới hết Retry-After; trả kết quả 429 ngay để nơi gọi xử lý như lỗi Freshdesk thông thường.
     *
     * @return array<string, mixed>|null
     */
    private function freshdeskRateLimitedResult(string $url): ?array
    {
        $wait = FreshdeskApi::rateLimitedFor((string) parse_url($url, PHP_URL_HOST));
        if ($wait <= 0) {
            return null;
        }

        return $this->rateLimitedResult($wait);
    }

    /**
     * @return array<string, mixed>
     */
    private function rateLimitedResult(int $retryAfter): array
    {
        $message = "Freshdesk đang giới hạn số lệnh gọi, thử lại sau {$retryAfter} giây.";

        return ['code' => 429, 'error' => $message, 'data' => ['description' => $message], 'retry_after' => $retryAfter];
    }

    /**
     * Finding T9: Freshdesk trả 429 thì đọc Retry-After và ghi nhận để mọi đường gọi cùng chờ.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, string>  $responseHeaders  tên header viết thường
     * @return array<string, mixed>
     */
    private function noteFreshdeskRateLimit(string $url, array $result, array $responseHeaders): array
    {
        if (($result['code'] ?? 0) !== 429) {
            return $result;
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        $wait = (int) ($responseHeaders['retry-after'] ?? 0) ?: FreshdeskApi::DEFAULT_RETRY_AFTER_SECONDS;
        FreshdeskApi::markRateLimited($host, $wait);
        \Log::warning("[CallTicket] Freshdesk 429 ({$host}), tạm dừng gọi {$wait}s");

        return $result + ['retry_after' => $wait];
    }

    /**
     * Hàm nhận từng dòng header của phản hồi cURL, lưu vào $store (khoá viết thường).
     *
     * @param  array<string, string>  $store
     */
    private function collectResponseHeaders(array &$store): \Closure
    {
        return static function ($curl, string $line) use (&$store): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $store[strtolower(trim($parts[0]))] = trim($parts[1]);
            }

            return strlen($line);
        };
    }

    /**
     * Thực thi cURL Multipart form-data để upload file đính kèm lên Freshdesk
     */
    private function executeMultipartCurl($url, array $fields, array $headers)
    {
        if ($waiting = $this->freshdeskRateLimitedResult($url)) {
            return $waiting;
        }

        $responseHeaders = [];
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, $this->collectResponseHeaders($responseHeaders));

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if (! empty($err)) {
            return ['code' => 500, 'error' => $err];
        }

        $decoded = json_decode($response, true);

        return $this->noteFreshdeskRateLimit($url, [
            'code' => $httpCode,
            'data' => $decoded !== null ? $decoded : $response,
        ], $responseHeaders);
    }

    /**
     * 1. Đồng bộ danh mục phòng ban từ Freshdesk API về bảng freshdesk_groups
     * Quy tắc vòng đời: Mới -> active, Đổi tên -> update, Xóa trên FD -> inactive (không xóa DB)
     */
    public function syncGroups(Request $request)
    {
        $creds = $this->getFreshdeskCredentials($request);
        $domain = $creds['domain'];
        $apiKey = $creds['api_key'];
        if (empty($domain) || empty($apiKey)) {
            return response()->json([
                'code' => 406,
                'message' => 'Chưa cấu hình kết nối Freshdesk. Vui lòng báo Admin kiểm tra Cài đặt > Tenant & Kết nối.',
            ], 406);
        }

        $authHeader = 'Basic '.base64_encode(trim($apiKey).':X');
        $requestUrl = "https://{$domain}/api/v2/admin/groups?per_page=100";
        $headers = [
            'accept: application/json',
            'content-type: application/json; charset=utf-8',
            "Authorization: {$authHeader}",
        ];

        // Sử dụng hàm cURL nội bộ chuẩn xác
        $response = $this->executeCurl($requestUrl, 'GET', [], $headers);

        if (! isset($response['code']) || $response['code'] != 200 || ! is_array($response['data'])) {
            return response([
                'code' => 406,
                'message' => 'Không kết nối được Freshdesk để lấy danh sách nhóm. Vui lòng kiểm tra API key ở Cài đặt > Tenant & Kết nối.',
                'error_detail' => $response,
            ], 406);
        }

        $freshdeskGroups = $response['data'];
        $activeGroupIds = [];
        $totalSynced = 0;

        DB::beginTransaction();
        try {
            foreach ($freshdeskGroups as $item) {
                if (! isset($item['id'])) {
                    continue;
                }

                $groupId = $item['id'];
                $groupName = $item['name'] ?? 'Chưa đặt tên';
                $agentIds = isset($item['agent_ids']) && is_array($item['agent_ids']) ? $item['agent_ids'] : [];

                $activeGroupIds[] = $groupId;

                // Upsert: Nếu có rồi thì cập nhật tên mới & agent mới, giữ trạng thái active
                FreshdeskGroup::updateOrCreate(
                    ['group_id' => $groupId],
                    [
                        'group_name' => $groupName,
                        'agent_ids' => $agentIds,
                        'status' => 'active',
                    ]
                );
                $totalSynced++;
            }

            // Quy tắc: Nếu group có trong DB nhưng KHÔNG CÒN trên Freshdesk -> Chuyển sang inactive
            // Tuyệt đối KHÔNG xóa dòng dữ liệu để bảo vệ lịch sử Ticket cũ
            if (! empty($activeGroupIds)) {
                FreshdeskGroup::whereNotIn('group_id', $activeGroupIds)
                    ->update(['status' => 'inactive']);
            }

            DB::commit();

            $totalActive = FreshdeskGroup::where('status', 'active')->count();
            $totalInactive = FreshdeskGroup::where('status', 'inactive')->count();

            return response([
                'code' => 200,
                'message' => "Đồng bộ thành công {$totalSynced} nhóm phòng ban từ Freshdesk.",
                'data' => [
                    'total_synced' => $totalSynced,
                    'total_active' => $totalActive,
                    'total_inactive' => $totalInactive,
                ],
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('[syncGroups] Lỗi lưu danh mục phòng ban: '.$e->getMessage());

            return response([
                'code' => 500,
                'message' => 'Không lưu được danh sách nhóm từ Freshdesk. Vui lòng thử lại.',
            ], 500);
        }
    }

    /**
     * 2. Lấy danh sách nhóm & agent trực thuộc phục vụ Modal Chuyển máy & Màn hình Giám sát
     */
    public function getGroups(Request $request)
    {
        $status = $request->query('status', 'active');
        $query = FreshdeskGroup::query();

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $groups = $query->orderBy('group_name', 'ASC')->get();

        return response([
            'code' => 200,
            'message' => 'Thành công',
            'data' => $groups,
        ], 200);
    }

    /**
     * 3. Lấy bản đồ Ticket Map cho danh sách cuộc gọi trên Tab History
     * Thay thế hoàn toàn cơ chế lưu tạm vào localStorage trên máy Client
     */
    public function getTicketMap(Request $request)
    {
        $uniqueIds = $request->input('call_uniqueids', []);
        if (empty($uniqueIds) || ! is_array($uniqueIds)) {
            return response(['code' => 200, 'data' => (object) []], 200);
        }

        // Tự động xử lý và tạo Ticket 100% ở Backend cho các cuộc gọi nhỡ Inbound chưa có vé
        $missedCalls = $request->input('missed_calls', []);
        $missedTenantId = ! empty($missedCalls) && is_array($missedCalls) ? CurrentTenant::group()?->id : null;
        if ($missedTenantId !== null) {
            // Sắp xếp các cuộc gọi nhỡ theo thứ tự thời gian tăng dần (cũ đến mới)
            usort($missedCalls, function ($a, $b) {
                return strtotime($a['call_time'] ?? 0) - strtotime($b['call_time'] ?? 0);
            });

            foreach ($missedCalls as $mc) {
                $mUniqueId = $mc['call_uniqueid'] ?? null;
                $mPhone = $mc['customer_phone'] ?? null;
                $mQueue = $mc['queue'] ?? 'CSKH';
                $mReason = $mc['missed_reason'] ?? 'ABANDON';
                $mTime = $mc['call_time'] ?? date('Y-m-d H:i:s');
                if ($mUniqueId && $mPhone) {
                    $this->processMissedCallLogic((int) $missedTenantId, $mUniqueId, $mPhone, $mQueue, $mReason, $mTime);
                }
            }
        }

        $records = CallTicketAssociation::whereIn('call_uniqueid', $uniqueIds)
            ->get(['call_uniqueid', 'ticket_id', 'previous_ticket_id', 'ticket_subject', 'status', 'customer_phone', 'agent_extension', 'contact_id', 'contact_name', 'is_missed_call', 'missed_reason', 'recording_url'])
            ->keyBy('call_uniqueid')
            ->toArray();

        // Tra cứu 2 chiều qua CDR (ghép đôi linkedid <-> uniqueid) cho các ID chưa tìm thấy
        $answeredIds = $request->input('answered_ids', []);
        $answeredSet = is_array($answeredIds) ? array_flip($answeredIds) : [];

        $missingIds = array_diff($uniqueIds, array_keys($records));
        if (! empty($missingIds)) {
            try {
                $cdrPairs = \DB::connection('asteriskcdrdb')->table('cdr')
                    ->where(function ($q) use ($missingIds) {
                        $q->whereIn('linkedid', $missingIds)
                            ->orWhereIn('uniqueid', $missingIds);
                    })
                    ->select('uniqueid', 'linkedid', 'billsec', 'disposition')
                    ->get();

                $linkedIds = [];
                foreach ($cdrPairs as $pair) {
                    if (! empty($pair->linkedid)) {
                        $linkedIds[] = (string) $pair->linkedid;
                    }
                }
                $linkedIds = array_unique(array_filter($linkedIds));

                // Lấy toàn bộ các kênh con (peers) thuộc cùng linkedid trong phiên gọi
                if (! empty($linkedIds)) {
                    $allPeers = \DB::connection('asteriskcdrdb')->table('cdr')
                        ->whereIn('linkedid', $linkedIds)
                        ->select('uniqueid', 'linkedid', 'billsec', 'disposition')
                        ->get();
                } else {
                    $allPeers = $cdrPairs;
                }

                $altIds = [];
                $linkedToUnique = [];
                $uniqueToLinked = [];
                foreach ($allPeers as $pair) {
                    $uId = (string) $pair->uniqueid;
                    $lId = (string) $pair->linkedid;
                    $isAns = ($pair->disposition === 'ANSWERED' && (int) $pair->billsec > 0);
                    if ($isAns) {
                        if ($uId) {
                            $answeredSet[$uId] = true;
                        }
                        if ($lId) {
                            $answeredSet[$lId] = true;
                        }
                    }
                    if ($uId && $lId) {
                        $altIds[] = $uId;
                        $altIds[] = $lId;
                        $linkedToUnique[$lId][] = $uId;
                        $uniqueToLinked[$uId][] = $lId;
                    }
                }
                $altIds = array_unique(array_filter($altIds));

                if (! empty($altIds)) {
                    $foundAssocs = CallTicketAssociation::whereIn('call_uniqueid', $altIds)
                        ->get(['call_uniqueid', 'ticket_id', 'previous_ticket_id', 'ticket_subject', 'status', 'customer_phone', 'agent_extension', 'is_missed_call', 'missed_reason', 'recording_url'])
                        ->keyBy('call_uniqueid')
                        ->toArray();

                    // Gộp thêm các bản ghi đã có sẵn trong $records vào $foundAssocs để tra cứu chéo
                    foreach ($records as $rUid => $rItem) {
                        if (! isset($foundAssocs[$rUid])) {
                            $foundAssocs[$rUid] = $rItem;
                        }
                    }

                    foreach ($missingIds as $mId) {
                        $isCurrentAnswered = isset($answeredSet[$mId]);
                        // 1. Kiểm tra nếu mId là linkedid
                        if (isset($linkedToUnique[$mId])) {
                            foreach ($linkedToUnique[$mId] as $targetUid) {
                                if (isset($foundAssocs[$targetUid])) {
                                    $item = $foundAssocs[$targetUid];
                                    $isMissedAutoTicket = (! empty($item['is_missed_call']) && ! in_array($item['status'] ?? '', ['assigned', 'reassigned']));
                                    if ($isCurrentAnswered && $isMissedAutoTicket) {
                                        continue;
                                    }
                                    $item['call_uniqueid'] = $mId;
                                    $records[$mId] = $item;
                                    break;
                                }
                            }
                        }
                        // 2. Kiểm tra nếu mId là uniqueid -> tìm qua linkedid cha -> tìm sang các peer uniqueids
                        if (! isset($records[$mId]) && isset($uniqueToLinked[$mId])) {
                            foreach ($uniqueToLinked[$mId] as $targetLid) {
                                // Kiểm tra vé gán trực tiếp cho linkedid
                                if (isset($foundAssocs[$targetLid])) {
                                    $item = $foundAssocs[$targetLid];
                                    $isMissedAutoTicket = (! empty($item['is_missed_call']) && ! in_array($item['status'] ?? '', ['assigned', 'reassigned']));
                                    if ($isCurrentAnswered && $isMissedAutoTicket) {
                                        continue;
                                    }
                                    $item['call_uniqueid'] = $mId;
                                    $records[$mId] = $item;
                                    break;
                                }
                                // Kiểm tra vé gán cho máy nhánh đồng nghiệp (peer) cùng linkedid
                                if (isset($linkedToUnique[$targetLid])) {
                                    foreach ($linkedToUnique[$targetLid] as $peerUid) {
                                        if (isset($foundAssocs[$peerUid])) {
                                            $item = $foundAssocs[$peerUid];
                                            $isMissedAutoTicket = (! empty($item['is_missed_call']) && ! in_array($item['status'] ?? '', ['assigned', 'reassigned']));
                                            if ($isCurrentAnswered && $isMissedAutoTicket) {
                                                continue;
                                            }
                                            $item['call_uniqueid'] = $mId;
                                            $records[$mId] = $item;
                                            break 2;
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            } catch (\Exception $cdrEx) {
                \Log::warning('[getTicketMap] Không thể tra cứu chéo linkedid/uniqueid từ CDR: '.$cdrEx->getMessage());
            }
        }

        // Khóa chặn: Với các cuộc gọi đã nhấc máy, chỉ loại bỏ nếu là vé nhỡ tự động chưa từng được Agent chủ động gán
        foreach ($records as $uid => $rec) {
            if (isset($answeredSet[$uid])) {
                $isManualAssigned = (isset($rec['status']) && in_array($rec['status'], ['assigned', 'reassigned']));
                if (! $isManualAssigned && ! empty($rec['is_missed_call'])) {
                    unset($records[$uid]);
                }
            }
        }

        return response([
            'code' => 200,
            'message' => 'Thành công',
            'data' => (object) $records,
        ], 200);
    }

    /**
     * Kiểm tra mã cuộc gọi có phải định dạng Asterisk Canonical ID chuẩn (timestamp.counter, ví dụ: 1793933946.533)
     */
    protected function isAsteriskCanonicalId($id)
    {
        if (empty($id)) {
            return false;
        }
        $id = trim((string) $id);

        return (bool) preg_match('/^\d+\.\d+$/', $id);
    }

    /**
     * 4. Gán Ticket hoặc Đổi Ticket gán nhầm (Re-assign)
     * Tuân thủ kiến trúc đa tầng: Chỉ chấp nhận Canonical Call ID từ Gateway hoặc Fallback CDR duy nhất
     */
    public function assignTicket(Request $request)
    {
        $ticketId = trim((string) $request->input('ticket_id'));
        $invalidCallIds = ['', '--', 'null', 'undefined'];
        $resolvedRecordingUrl = null;
        $uniqueId = trim((string) $request->input('call_uniqueid'));

        $shouldResolve = (bool) $request->input('resolve_fallback');
        // Không coi UUID SIP (dạng 36 ký tự hex-dash) là canonical CDR ID hợp lệ
        if (! $shouldResolve && (! empty($uniqueId) && ! $this->isAsteriskCanonicalId($uniqueId))) {
            $shouldResolve = true;
        }

        // TẦNG 3: Fallback CDR Resolver (chỉ kích hoạt khi Gateway không trả mã thật sau thời gian chờ hoặc nhận UUID)
        if ($shouldResolve) {
            $customerPhone = trim((string) $request->input('customer_phone'));
            $agentExt = trim((string) $request->input('agent_extension'));
            $callStartTime = (int) $request->input('call_start_time', time());

            if (! empty($customerPhone)) {
                $resolveResult = $this->resolveCanonicalCdrSession($customerPhone, $agentExt, $callStartTime);
                if ($resolveResult['status'] === 'resolved') {
                    $uniqueId = (string) $resolveResult['canonical_id'];
                    $resolvedRecordingUrl = $resolveResult['recording_url'] ?? null;
                } elseif ($resolveResult['status'] === 'ambiguous') {
                    return response([
                        'code' => 409,
                        'status' => 'ambiguous',
                        'message' => self::AMBIGUOUS_CALL,
                    ], 409);
                } elseif ($request->input('resolve_fallback')) {
                    return response([
                        'code' => 404,
                        'status' => 'pending',
                        'message' => self::CALL_NOT_READY,
                    ], 404);
                }
            }
        }

        // TẦNG 4: Luồng chính thức - Từ chối triệt để mã tạm out-* hoặc mã rỗng
        if (empty($uniqueId) || in_array(strtolower($uniqueId), $invalidCallIds, true) || str_starts_with(strtolower($uniqueId), 'out-') || empty($ticketId)) {
            return response([
                'code' => 406,
                'message' => self::CALL_NOT_READY,
            ], 406);
        }

        if (! $this->canLinkCallToTenant($uniqueId) || ! $this->canManageCall($request, $uniqueId)) {
            return $this->callNotFoundResponse($uniqueId);
        }

        // Hỏi lại Ticket trên Freshdesk trước khi gán (ADR-0020): đã xóa / spam / không tồn tại thì báo Agent và bỏ khỏi bản sao;
        // Resolved / Closed vẫn cho gán (Lịch sử gán cuộc cũ vào Ticket đã xong) nhưng cập nhật bản sao để không còn gợi ý
        $missingTicket = $this->checkTicketBeforeAssign((int) $request->input('groupId'), (string) $ticketId);
        if ($missingTicket !== null) {
            return response(['code' => 404, 'status' => 'ticket_missing', 'message' => $missingTicket], 404);
        }

        DB::beginTransaction();
        try {
            $existing = CallTicketAssociation::where('call_uniqueid', $uniqueId)->lockForUpdate()->first();
            $isReassign = ($existing && ! empty($existing->ticket_id) && (string) $existing->ticket_id !== (string) $ticketId);
            // Mã Note đang lưu thuộc Ticket đang gán (hoặc vừa gỡ); sang Ticket khác thì Ticket mới phải có Note riêng
            $hasNoteOnOtherTicket = $existing && ! empty($existing->freshdesk_note_id)
                && (string) ($existing->ticket_id ?: $existing->previous_ticket_id) !== (string) $ticketId;

            $data = [
                'ticket_id' => (string) $ticketId,
                'ticket_subject' => $request->input('ticket_subject', $existing ? $existing->ticket_subject : null),
                'contact_id' => $request->input('contact_id', $existing ? $existing->contact_id : null),
                'contact_name' => $request->input('contact_name', $existing ? $existing->contact_name : null),
                'customer_phone' => $request->input('customer_phone', $existing ? $existing->customer_phone : ''),
                'agent_extension' => $request->input('agent_extension', $existing ? $existing->agent_extension : null),
                'agent_name' => $request->input('agent_name', $existing ? $existing->agent_name : null),
                'status' => $isReassign ? 'reassigned' : 'assigned',
                'is_missed_call' => 0,
            ];

            if ($request->has('direction') || ($existing && ! empty($existing->direction))) {
                $data['direction'] = $request->input('direction', $existing ? $existing->direction : null);
            }
            if ($request->has('duration_seconds') || ($existing && ! empty($existing->duration_seconds))) {
                $data['duration_seconds'] = (int) $request->input('duration_seconds', $existing ? $existing->duration_seconds : 0);
            }
            // Cuộc gọi cũ đã có recording_url thì giữ nguyên; bản ghi mới không lưu URL WAV vào database trước
            if ($existing && ! empty($existing->recording_url)) {
                $data['recording_url'] = $existing->recording_url;
            }

            if ($isReassign) {
                $data['previous_ticket_id'] = $existing->ticket_id;
                $data['reassign_reason'] = $request->input('reason', 'Đổi vé gán nhầm');
                $data['reassigned_by'] = $request->input('reassigned_by', 'Agent');
            }
            if ($hasNoteOnOtherTicket) {
                $data['freshdesk_note_id'] = null;
            }

            $record = CallTicketAssociation::updateOrCreate(
                ['call_uniqueid' => $uniqueId],
                $data
            );

            // Đồng bộ dữ liệu thực tế từ CDR (thời lượng, hướng gọi) nếu record còn thiếu
            $cdr = $this->findCdrRecord($uniqueId);
            if ($cdr) {
                $needSave = false;
                if (empty($record->duration_seconds) && isset($cdr->billsec)) {
                    $record->duration_seconds = (int) $cdr->billsec;
                    $needSave = true;
                }
                if (empty($record->direction)) {
                    $srcClean = preg_replace('/\D/', '', (string) $cdr->src);
                    $dstClean = preg_replace('/\D/', '', (string) $cdr->dst);
                    $record->direction = (strlen($srcClean) <= 5 && strlen($dstClean) >= 8) ? 'outbound' : 'inbound';
                    $needSave = true;
                }
                if ($needSave) {
                    $record->save();
                }
            }

            // Kiểm tra chống tạo Note trùng (Idempotent):
            // CHỈ bỏ qua nếu bản ghi ĐÃ CÓ recording_url OGG đính kèm.
            // Nếu trước đó mới chỉ tạo note text thông tin (chưa có file OGG), thì vẫn cho phép tạo thêm note đính kèm file ghi âm khi sẵn sàng.
            $hasExistingRec = (! empty($record->recording_url) && strpos($record->recording_url, '.ogg') !== false);
            $alreadyHasNote = (! empty($record->freshdesk_note_id) && ! $isReassign && $hasExistingRec);

            if (! $alreadyHasNote) {
                $noteId = $this->addRecordingNoteToTicket($ticketId, $uniqueId, $request, $resolvedRecordingUrl);
                if (! empty($noteId)) {
                    $record->freshdesk_note_id = (string) $noteId;
                    $record->save();
                    RecordingNoteRetry::markCreated($uniqueId, (int) $record->tenant_id);
                } else {
                    RecordingNoteRetry::markPending($uniqueId, $request, (int) $record->tenant_id);
                }
            } else {
                \Log::info("[CallTicket] Cuộc gọi {$uniqueId} đã có Freshdesk Note ID {$record->freshdesk_note_id} kèm ghi âm, bỏ qua tạo note trùng.");
            }

            $record = $record->fresh() ?: $record;

            DB::commit();

            return response([
                'code' => 200,
                'message' => $isReassign ? 'Đã đổi sang Ticket mới thành công' : 'Gán Ticket thành công',
                'data' => array_merge($record->toArray(), ['recording_attachment' => $this->lastRecordingAttachment]),
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('[CallTicket] Lỗi trong assignTicket: '.PhoneMask::scrub($e->getMessage()));

            return response([
                'code' => 500,
                'message' => 'Không gán được Ticket do lỗi hệ thống. Vui lòng thử lại.',
            ], 500);
        }
    }

    /**
     * 5. Gỡ liên kết Ticket khỏi cuộc gọi (Unlink)
     * Tuyệt đối không xóa Call Record hay Recording
     */
    public function unlinkTicket(Request $request)
    {
        $uniqueId = $request->input('call_uniqueid');
        if (empty($uniqueId)) {
            return response(['code' => 406, 'message' => self::INVALID_REQUEST], 406);
        }

        $record = CallTicketAssociation::where('call_uniqueid', $uniqueId)->first();
        // Lịch sử hiển thị Ticket của dòng qua các chặng cùng phiên gọi (getTicketMap), nên gỡ cũng tìm như vậy khi không có liên kết
        // đúng mã dòng: mã trên dòng (chặng đã nghe) có thể khác mã đã lưu lúc gán ở Wrap-up (chặng đầu của phiên)
        if (! $record) {
            $record = $this->findTicketAssociationInSession((string) $uniqueId);
            if ($record) {
                \Log::info("[unlinkTicket] Gỡ qua chặng cùng phiên: dòng {$uniqueId} -> liên kết {$record->call_uniqueid}");
            }
        }
        if (! $record || empty($record->ticket_id)) {
            return response(['code' => 406, 'message' => 'Cuộc gọi này chưa có Ticket liên kết để gỡ.'], 406);
        }
        if (! $this->canManageCall($request, (string) $uniqueId, (string) $record->agent_extension)
            && ! $this->canManageCall($request, (string) $record->call_uniqueid, (string) $record->agent_extension)) {
            return $this->callNotFoundResponse((string) $uniqueId);
        }

        $record->previous_ticket_id = $record->ticket_id;
        $record->ticket_id = null;
        $record->ticket_subject = null;
        $record->status = 'unlinked';
        $record->reassign_reason = $request->input('reason', 'Gỡ liên kết Ticket');
        $record->reassigned_by = $request->input('reassigned_by', 'Supervisor');
        $record->save();

        return response([
            'code' => 200,
            'message' => 'Đã gỡ liên kết Ticket thành công. Cuộc gọi đã chuyển về trạng thái Chưa gán.',
            'data' => $record,
        ], 200);
    }

    /**
     * Liên kết có Ticket của phiên gọi (cùng linkedid trong CDR) chứa mã cuộc gọi này, theo cách getTicketMap ghép khi hiển thị.
     * Chỉ trả về khi có đúng MỘT ứng viên (không đoán). Với dòng cuộc đã nghe thì bỏ qua Ticket tự tạo của cuộc nhỡ
     * (chưa từng được Agent gán), giống phần hiển thị.
     */
    private function findTicketAssociationInSession(string $uniqueId): ?CallTicketAssociation
    {
        try {
            $linkedIds = \DB::connection('asteriskcdrdb')->table('cdr')
                ->where(fn ($q) => $q->where('uniqueid', $uniqueId)->orWhere('linkedid', $uniqueId))
                ->pluck('linkedid')
                ->map(static fn ($id): string => (string) $id)
                ->filter()
                ->unique()
                ->values()
                ->all();
            if ($linkedIds === []) {
                return null;
            }
            $peers = \DB::connection('asteriskcdrdb')->table('cdr')
                ->whereIn('linkedid', $linkedIds)
                ->get(['uniqueid', 'linkedid', 'billsec', 'disposition']);
        } catch (\Throwable $e) {
            \Log::warning("[unlinkTicket] Không tra được phiên gọi của {$uniqueId} trong CDR: ".$e->getMessage());

            return null;
        }

        $sessionIds = [];
        $isAnswered = false;
        foreach ($peers as $peer) {
            $sessionIds[(string) $peer->uniqueid] = true;
            $sessionIds[(string) $peer->linkedid] = true;
            if ($peer->disposition === 'ANSWERED' && (int) $peer->billsec > 0
                && ((string) $peer->uniqueid === $uniqueId || (string) $peer->linkedid === $uniqueId)) {
                $isAnswered = true;
            }
        }
        unset($sessionIds[$uniqueId], $sessionIds['']);
        if ($sessionIds === []) {
            return null;
        }

        $candidates = CallTicketAssociation::whereIn('call_uniqueid', array_keys($sessionIds))
            ->whereNotNull('ticket_id')
            ->where('ticket_id', '<>', '')
            ->get()
            ->reject(static fn (CallTicketAssociation $c): bool => $isAnswered && ! empty($c->is_missed_call)
                && ! in_array($c->status, ['assigned', 'reassigned'], true));

        return $candidates->count() === 1 ? $candidates->first() : null;
    }

    /**
     * 6. Lấy danh sách các cuộc gọi gắn với 1 Ticket (Ticket Top Navigation Widget)
     */
    public function getCallsByTicket($ticketId)
    {
        if (empty($ticketId)) {
            return response(['code' => 200, 'data' => []], 200);
        }

        $calls = CallTicketAssociation::where('ticket_id', (string) $ticketId)
            ->orderBy('created_at', 'DESC')
            ->get();

        return response([
            'code' => 200,
            'message' => 'Thành công',
            'data' => $calls,
        ], 200);
    }

    /**
     * 7. Tạo vé mới trên Freshdesk và gán ngay vào cuộc gọi
     */
    public function createTicketAndAssign(Request $request)
    {
        $uniqueId = trim((string) $request->input('call_uniqueid'));
        $subject = trim((string) $request->input('subject', 'Yêu cầu hỗ trợ từ cuộc gọi'));
        $customerPhone = trim((string) $request->input('customer_phone'));
        $cleanPhone = preg_replace('/\D+/', '', $customerPhone);

        if (empty($customerPhone) || empty($cleanPhone)) {
            return response(['code' => 406, 'message' => 'Thiếu số điện thoại khách hàng hợp lệ.'], 406);
        }

        if (empty($subject)) {
            return response(['code' => 406, 'message' => 'Thiếu tiêu đề Ticket.'], 406);
        }

        $creds = $this->getFreshdeskCredentials($request);
        $domain = $creds['domain'];
        $apiKey = $creds['api_key'];

        if (empty($domain) || empty($apiKey)) {
            return response([
                'code' => 406,
                'message' => 'Chưa cấu hình kết nối Freshdesk. Vui lòng báo Admin kiểm tra Cài đặt > Tenant & Kết nối.',
            ], 406);
        }

        $invalidCallIds = ['', '--', 'null', 'undefined'];
        $lowerUniqueId = strtolower($uniqueId);
        $resolvedRecordingUrl = null;

        $shouldResolve = in_array($lowerUniqueId, $invalidCallIds, true) ||
            str_starts_with($lowerUniqueId, 'out-') ||
            $request->input('resolve_fallback') ||
            (! empty($uniqueId) && ! $this->isAsteriskCanonicalId($uniqueId));

        if ($shouldResolve) {
            $callStartTime = (int) $request->input('call_start_time', time());
            if ($callStartTime > 9999999999) {
                $callStartTime = (int) floor($callStartTime / 1000);
            }

            $resolveResult = $this->resolveCanonicalCdrSession(
                $customerPhone,
                trim((string) $request->input('agent_extension')),
                $callStartTime
            );

            if ($resolveResult['status'] === 'resolved') {
                $uniqueId = (string) $resolveResult['canonical_id'];
                $resolvedRecordingUrl = $resolveResult['recording_url'] ?? null;
            } elseif ($resolveResult['status'] === 'ambiguous') {
                return response([
                    'code' => 409,
                    'status' => 'ambiguous',
                    'message' => self::AMBIGUOUS_CALL,
                ], 409);
            } else {
                // $resolveResult['status'] === 'pending'
                // Không chặn cứng luồng tạo vé của Agent trên màn hình S04 Wrap-up.
                // Nếu chưa tìm thấy CDR (Asterisk đang flush), dùng mã phiên hiện tại hoặc sinh mã duy nhất.
                // File ghi âm sẽ được tiến trình retryPendingRecordingNote tự động bổ sung sau.
                if (empty($uniqueId) || in_array($lowerUniqueId, $invalidCallIds, true) || ! $this->isAsteriskCanonicalId($uniqueId)) {
                    $uniqueId = 'call-'.date('YmdHis').'-'.substr($cleanPhone, -4);
                }
            }
        }

        if (! $this->canLinkCallToTenant($uniqueId) || ! $this->canManageCall($request, $uniqueId)) {
            return $this->callNotFoundResponse($uniqueId);
        }

        $lockName ='cti_ticket_'.substr(hash('sha256', $uniqueId), 0, 40);
        $lockRow = DB::selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lockName]);
        if (! $lockRow || (int) $lockRow->acquired !== 1) {
            return response([
                'code' => 409,
                'status' => 'busy',
                'message' => 'Cuộc gọi này đang được tạo Ticket, vui lòng chờ kết quả.',
            ], 409);
        }

        try {
            $contactResult = $this->resolveOrCreateFreshdeskContact(
                $domain,
                $apiKey,
                $customerPhone,
                $request->input('contact_id')
            );

            if ($contactResult['status'] !== 'resolved') {
                $httpCode = $contactResult['status'] === 'ambiguous' ? 409 : 406;

                return response([
                    'code' => $httpCode,
                    'status' => $contactResult['status'],
                    'message' => $contactResult['message'],
                ], $httpCode);
            }

            $contact = $contactResult['contact'];
            $contactId = (string) $contact['id'];
            $contactName = trim((string) ($contact['name'] ?? '')) ?: $cleanPhone;
            $recordingUrl = $resolvedRecordingUrl ?: $this->resolveRecordingUrl($uniqueId, $request->input('recording_url'));

            $existing = CallTicketAssociation::where('call_uniqueid', $uniqueId)->first();
            if ($existing && ! empty($existing->ticket_id)) {
                $existing->contact_id = $contactId;
                $existing->contact_name = $contactName;
                $existing->customer_phone = $cleanPhone;

                $hasExistingRec = (! empty($existing->recording_url) && strpos($existing->recording_url, '.ogg') !== false);
                if (empty($existing->freshdesk_note_id) || ! $hasExistingRec) {
                    $noteId = $this->addRecordingNoteToTicket($existing->ticket_id, $uniqueId, $request, $recordingUrl);
                    if (! empty($noteId)) {
                        $existing->freshdesk_note_id = (string) $noteId;
                    }
                }
                $existing->save();
                if (empty($existing->freshdesk_note_id)) {
                    RecordingNoteRetry::markPending($uniqueId, $request, (int) $existing->tenant_id);
                } elseif (isset($noteId) && ! empty($noteId)) {
                    RecordingNoteRetry::markCreated($uniqueId, (int) $existing->tenant_id);
                }
                $existing = $existing->fresh() ?: $existing;

                return response([
                    'code' => 200,
                    'success' => true,
                    'message' => "Ticket #{$existing->ticket_id} đã được tạo trước đó, không tạo trùng.",
                    'data' => [
                        'ticket_id' => (string) $existing->ticket_id,
                        'ticket_subject' => $existing->ticket_subject,
                        'contact_id' => $contactId,
                        'contact_name' => $contactName,
                        'call_uniqueid' => $uniqueId,
                        'recording_note_status' => empty($existing->freshdesk_note_id) ? 'pending' : 'created',
                        'recording_attachment' => $this->lastRecordingAttachment,
                        'freshdesk_note_id' => $existing->freshdesk_note_id,
                        'reused' => true,
                        'record' => $existing,
                    ],
                ], 200);
            }

            $descriptionHtml = '<p>Cuộc gọi hỗ trợ khách hàng từ số điện thoại: <b>'.
                htmlspecialchars($cleanPhone, ENT_QUOTES, 'UTF-8').'</b></p>';
            $ticketPayload = [
                'subject' => $subject,
                'description' => $descriptionHtml,
                'requester_id' => (int) $contactId,
            ];

            if ($request->has('group_id') && ! empty($request->input('group_id'))) {
                $ticketPayload['group_id'] = (int) $request->input('group_id');
            }
            if ($request->has('responder_id') && ! empty($request->input('responder_id'))) {
                $ticketPayload['responder_id'] = (int) $request->input('responder_id');
            }
            if ($request->has('priority') && ! empty($request->input('priority'))) {
                $ticketPayload['priority'] = (int) $request->input('priority');
            }

            $headers = $this->freshdeskJsonHeaders($apiKey);
            $requestUrl = "https://{$domain}/api/v2/tickets";
            $res = $this->executeCurl($requestUrl, 'POST', json_encode($ticketPayload), $headers);

            if (! isset($res['code']) || ($res['code'] != 200 && $res['code'] != 201) || ! isset($res['data']['id'])) {
                \Log::warning('[CallTicket] Tạo vé Freshdesk thất bại: '.PhoneMask::scrub((string) json_encode($res)));

                return response([
                    'code' => 406,
                    'message' => 'Không thể tạo vé trên Freshdesk.',
                    'error_detail' => $res,
                ], 406);
            }

            $ticketId = (string) $res['data']['id'];
            // Ticket mới ghi ngay vào bản sao: lần tra sau thấy luôn, không chờ đồng bộ phút sau
            \App\Services\Freshdesk\FreshdeskMirror::applyTicket((int) $request->input('groupId'), (array) $res['data']);
            $record = CallTicketAssociation::updateOrCreate(
                ['call_uniqueid' => $uniqueId],
                [
                    'ticket_id' => $ticketId,
                    'ticket_subject' => $subject,
                    'contact_id' => $contactId,
                    'contact_name' => $contactName,
                    'customer_phone' => $cleanPhone,
                    'direction' => $request->input('direction', 'inbound'),
                    'agent_extension' => $request->input('agent_extension'),
                    'agent_name' => $request->input('agent_name'),
                    'duration_seconds' => (int) $request->input('duration_seconds', 0),
                    'recording_url' => ($existing && ! empty($existing->recording_url)) ? $existing->recording_url : null,
                    // Cuộc đã gỡ khỏi Ticket cũ: mã Note cũ không thuộc Ticket vừa tạo
                    'freshdesk_note_id' => null,
                    'status' => 'assigned',
                ]
            );

            $noteId = $this->addRecordingNoteToTicket($ticketId, $uniqueId, $request, $recordingUrl);
            if (! empty($noteId)) {
                $record->freshdesk_note_id = (string) $noteId;
                $record->save();
            } else {
                RecordingNoteRetry::markPending($uniqueId, $request, (int) $record->tenant_id);
            }
            $record = $record->fresh() ?: $record;

            return response([
                'code' => 200,
                'success' => true,
                'message' => "Đã tạo Ticket #{$ticketId} và gán vào cuộc gọi thành công.",
                'data' => [
                    'ticket_id' => $ticketId,
                    'ticket_subject' => $subject,
                    'contact_id' => $contactId,
                    'contact_name' => $contactName,
                    'call_uniqueid' => $uniqueId,
                    'recording_note_status' => empty($noteId) ? 'pending' : 'created',
                    'recording_attachment' => $this->lastRecordingAttachment,
                    'freshdesk_note_id' => $noteId,
                    'reused' => false,
                    'record' => $record,
                ],
            ], 200);
        } catch (\Throwable $e) {
            \Log::error('[CallTicket] Lỗi createTicketAndAssign: '.PhoneMask::scrub($e->getMessage()));

            return response([
                'code' => 500,
                'message' => 'Lỗi hệ thống khi tạo và gán Ticket.',
            ], 500);
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        }
    }

    private function freshdeskJsonHeaders($apiKey)
    {
        return [
            'accept: application/json',
            'content-type: application/json; charset=utf-8',
            'Authorization: Basic '.base64_encode(trim($apiKey).':X'),
        ];
    }

    /**
     * Ticket sắp gán còn tồn tại trên Freshdesk không; cập nhật bản sao theo trạng thái thật.
     * Trả câu báo lỗi khi Ticket đã xóa / spam / không tồn tại; null = gán tiếp (kể cả không hỏi được Freshdesk).
     */
    private function checkTicketBeforeAssign(int $tenantId, string $ticketId): ?string
    {
        $api = \App\Services\Freshdesk\FreshdeskApi::forTenant($tenantId);
        if ($api === null || ! ctype_digit($ticketId)) {
            return null;
        }
        try {
            $ticket = $api->get("/api/v2/tickets/{$ticketId}")->json();
        } catch (\App\Services\Freshdesk\FreshdeskLookupFailed $e) {
            if ($e->status === 404) {
                \App\Services\Freshdesk\FreshdeskMirror::removeTicket($tenantId, $ticketId);

                return "Ticket #{$ticketId} không còn tồn tại trên Freshdesk. Vui lòng chọn Ticket khác.";
            }
            \Log::warning("[assignTicket] Không kiểm tra được Ticket #{$ticketId} trước khi gán: ".$e->getMessage());

            return null;
        } catch (\App\Services\Freshdesk\FreshdeskRateLimited $e) {
            return null;
        }
        if (! is_array($ticket)) {
            return null;
        }
        \App\Services\Freshdesk\FreshdeskMirror::applyTicket($tenantId, $ticket);
        if (! empty($ticket['deleted']) || ! empty($ticket['spam'])) {
            return "Ticket #{$ticketId} đã bị xóa hoặc đánh dấu spam trên Freshdesk. Vui lòng chọn Ticket khác.";
        }

        return null;
    }

    /**
     * Trạng thái hiện tại của Ticket trên Freshdesk (2 Open, 3 Pending, 4 Resolved, 5 Closed...).
     * Ticket đã xóa / không tìm thấy trả 0 (coi như đã đóng); không hỏi được (mất kết nối, 429) trả null.
     */
    /**
     * Ticket cuộc nhỡ đã tạo cho cuộc gọi này ở lần thử trước (mô tả có "Mã cuộc gọi: ..."), tìm trong Ticket
     * gần đây của người yêu cầu. Không hỏi được Freshdesk thì trả null (tạo Ticket như cũ, không chặn xử lý).
     */
    private function findTicketCreatedForCall($domain, $apiKey, ?int $requesterId, string $guestEmail, string $uniqueId, int $callTimestamp): ?string
    {
        if (empty($domain) || empty($apiKey) || ($requesterId === null && $guestEmail === '')) {
            return null;
        }
        $filter = $requesterId !== null ? 'requester_id='.$requesterId : 'email='.rawurlencode($guestEmail);
        $since = gmdate('Y-m-d\TH:i:s\Z', $callTimestamp - 3600);
        $url = "https://{$domain}/api/v2/tickets?{$filter}&include=description&updated_since={$since}&per_page=30";

        $res = $this->executeCurl($url, 'GET', [], $this->freshdeskJsonHeaders($apiKey));
        if ((int) ($res['code'] ?? 0) !== 200 || ! is_array($res['data'] ?? null)) {
            return null;
        }
        // Mã đứng riêng một đoạn: "1733.1" không được khớp nhầm "1733.12"
        $marker = '/Mã cuộc gọi: '.preg_quote($uniqueId, '/').'(?![0-9A-Za-z._-])/u';
        foreach ($res['data'] as $ticket) {
            if (! is_array($ticket) || empty($ticket['id'])) {
                continue;
            }
            $text = (string) ($ticket['description_text'] ?? '').' '.strip_tags((string) ($ticket['description'] ?? ''));
            if (preg_match($marker, $text) === 1) {
                return (string) $ticket['id'];
            }
        }

        return null;
    }

    private function freshdeskTicketStatus($domain, $apiKey, string $ticketId): ?int
    {
        if (empty($domain) || empty($apiKey) || ! ctype_digit($ticketId)) {
            return null;
        }
        $res = $this->executeCurl("https://{$domain}/api/v2/tickets/{$ticketId}", 'GET', [], $this->freshdeskJsonHeaders($apiKey));
        $code = (int) ($res['code'] ?? 0);
        if ($code === 404) {
            return 0;
        }
        if ($code !== 200 || ! is_array($res['data'] ?? null)) {
            \Log::warning("[processMissedCallLogic] Không hỏi được trạng thái Ticket #{$ticketId}: HTTP {$code}");

            return null;
        }
        if (! empty($res['data']['deleted']) || ! empty($res['data']['spam'])) {
            return 0;
        }

        return (int) ($res['data']['status'] ?? 0);
    }

    private function normalizeFreshdeskPhone($phone)
    {
        return preg_replace('/\D+/', '', (string) $phone);
    }

    private function freshdeskContactMatchesPhone(array $contact, $cleanPhone)
    {
        return $this->normalizeFreshdeskPhone($contact['phone'] ?? '') === $cleanPhone ||
            $this->normalizeFreshdeskPhone($contact['mobile'] ?? '') === $cleanPhone;
    }

    private function updateUnknownFreshdeskContactName($domain, $apiKey, array $contact, $cleanPhone)
    {
        $currentName = trim((string) ($contact['name'] ?? ''));
        if ($currentName !== '' && strtolower($currentName) !== 'unknown') {
            return ['status' => 'resolved', 'contact' => $contact];
        }

        $contactId = $contact['id'] ?? null;
        if (empty($contactId)) {
            return ['status' => 'error', 'message' => 'Contact Freshdesk không có ID hợp lệ.'];
        }

        $res = $this->executeCurl(
            "https://{$domain}/api/v2/contacts/{$contactId}",
            'PUT',
            json_encode(['name' => $cleanPhone]),
            $this->freshdeskJsonHeaders($apiKey)
        );

        if (! isset($res['code']) || ($res['code'] != 200 && $res['code'] != 201)) {
            \Log::warning("[CallTicket] Không thể cập nhật tên Contact {$contactId}: ".PhoneMask::scrub((string) json_encode($res)));

            return ['status' => 'error', 'message' => 'Không thể cập nhật tên Contact Freshdesk theo số điện thoại.'];
        }

        $updatedContact = is_array($res['data'] ?? null) ? $res['data'] : $contact;
        $updatedContact['name'] = $cleanPhone;

        return ['status' => 'resolved', 'contact' => $updatedContact];
    }

    private function resolveOrCreateFreshdeskContact($domain, $apiKey, $customerPhone, $requestedContactId = null)
    {
        $cleanPhone = $this->normalizeFreshdeskPhone($customerPhone);
        if (empty($cleanPhone)) {
            return ['status' => 'error', 'message' => 'Số điện thoại không hợp lệ để tra cứu Contact.'];
        }

        $headers = $this->freshdeskJsonHeaders($apiKey);
        if (! empty($requestedContactId)) {
            $res = $this->executeCurl(
                "https://{$domain}/api/v2/contacts/".rawurlencode((string) $requestedContactId),
                'GET',
                [],
                $headers
            );
            if (isset($res['code']) && $res['code'] == 200 && is_array($res['data']) && $this->freshdeskContactMatchesPhone($res['data'], $cleanPhone)) {
                return $this->updateUnknownFreshdeskContactName($domain, $apiKey, $res['data'], $cleanPhone);
            }
        }

        $contactsById = [];
        $searchFailed = false;
        foreach (['phone', 'mobile'] as $field) {
            $res = $this->executeCurl(
                "https://{$domain}/api/v2/contacts?{$field}=".rawurlencode($cleanPhone),
                'GET',
                [],
                $headers
            );
            if (! isset($res['code']) || $res['code'] != 200 || ! is_array($res['data'])) {
                $searchFailed = true;
                \Log::warning("[CallTicket] Tra Contact theo {$field} thất bại: ".PhoneMask::scrub((string) json_encode($res)));

                continue;
            }
            foreach ($res['data'] as $contact) {
                if (is_array($contact) && ! empty($contact['id']) && $this->freshdeskContactMatchesPhone($contact, $cleanPhone)) {
                    $contactsById[(string) $contact['id']] = $contact;
                }
            }
        }

        if (count($contactsById) > 1) {
            return [
                'status' => 'ambiguous',
                'message' => 'Có nhiều Contact Freshdesk cùng số điện thoại, cần xử lý trùng trước khi tạo Ticket.',
            ];
        }

        if (count($contactsById) === 1) {
            return $this->updateUnknownFreshdeskContactName($domain, $apiKey, reset($contactsById), $cleanPhone);
        }

        if ($searchFailed) {
            return [
                'status' => 'error',
                'message' => 'Không thể xác minh Contact hiện có trên Freshdesk, tạm dừng để tránh tạo trùng.',
            ];
        }

        $createPayload = [
            'name' => $cleanPhone,
            'phone' => $cleanPhone,
            'mobile' => $cleanPhone,
        ];
        $createRes = $this->executeCurl(
            "https://{$domain}/api/v2/contacts",
            'POST',
            json_encode($createPayload),
            $headers
        );

        if (isset($createRes['code']) && ($createRes['code'] == 200 || $createRes['code'] == 201) && ! empty($createRes['data']['id'])) {
            return ['status' => 'resolved', 'contact' => $createRes['data']];
        }

        if (isset($createRes['code']) && $createRes['code'] == 409) {
            foreach (['phone', 'mobile'] as $field) {
                $retryRes = $this->executeCurl(
                    "https://{$domain}/api/v2/contacts?{$field}=".rawurlencode($cleanPhone),
                    'GET',
                    [],
                    $headers
                );
                if (isset($retryRes['code']) && $retryRes['code'] == 200 && is_array($retryRes['data'])) {
                    foreach ($retryRes['data'] as $contact) {
                        if (is_array($contact) && ! empty($contact['id']) && $this->freshdeskContactMatchesPhone($contact, $cleanPhone)) {
                            return $this->updateUnknownFreshdeskContactName($domain, $apiKey, $contact, $cleanPhone);
                        }
                    }
                }
            }
        }

        \Log::warning('[CallTicket] Không thể resolve/create Contact Freshdesk: '.PhoneMask::scrub((string) json_encode($createRes)));

        return ['status' => 'error', 'message' => 'Không thể tra cứu hoặc tạo Contact trên Freshdesk.'];
    }

    /**
     * Chuẩn hóa cách chọn recording leg dùng chung (Mục 7):
     * 1. Cùng root_call_id hoặc linkedid (đã lọc trong danh sách cdrs)
     * 2. Có recordingfile
     * 3. Trạng thái ANSWERED
     * 4. Thuộc chặng khách hàng, không phải chặng nội bộ tham vấn
     * 5. Khớp agent chịu trách nhiệm cuối cùng
     * 6. Có thời gian bắt đầu gần nhất với cuộc gọi hiển thị
     */
    public function selectBestRecordingCdrLeg($cdrs, $finalAgent = null, $callDate = null)
    {
        if (empty($cdrs) || (is_object($cdrs) && method_exists($cdrs, 'isEmpty') && $cdrs->isEmpty())) {
            return null;
        }

        $collection = is_array($cdrs) ? collect($cdrs) : $cdrs;
        if ($collection->isEmpty()) {
            return null;
        }

        $baseTs = (! empty($callDate) && strtotime($callDate)) ? strtotime($callDate) : null;

        $sorted = $collection->sort(function ($a, $b) use ($finalAgent, $baseTs) {
            $aObj = is_array($a) ? (object) $a : $a;
            $bObj = is_array($b) ? (object) $b : $b;

            // 2. Bắt buộc ưu tiên có recordingfile
            $aRec = ! empty($aObj->recordingfile) ? 1 : 0;
            $bRec = ! empty($bObj->recordingfile) ? 1 : 0;
            if ($aRec !== $bRec) {
                return $bRec <=> $aRec;
            }

            // 3. Trạng thái ANSWERED
            $aAns = (strtoupper($aObj->disposition ?? '') === 'ANSWERED') ? 1 : 0;
            $bAns = (strtoupper($bObj->disposition ?? '') === 'ANSWERED') ? 1 : 0;
            if ($aAns !== $bAns) {
                return $bAns <=> $aAns;
            }

            // 4. Thuộc chặng khách hàng, không phải chặng nội bộ tham vấn
            $cleanSrcA = preg_replace('/\D/', '', (string) ($aObj->src ?? ''));
            $cleanDstA = preg_replace('/\D/', '', (string) ($aObj->dst ?? ''));
            $isAInternal = (strlen($cleanSrcA) <= 4 && ! str_starts_with((string) ($aObj->src ?? ''), '0') &&
                strlen($cleanDstA) <= 4 && ! str_starts_with((string) ($aObj->dst ?? ''), '0'));

            $cleanSrcB = preg_replace('/\D/', '', (string) ($bObj->src ?? ''));
            $cleanDstB = preg_replace('/\D/', '', (string) ($bObj->dst ?? ''));
            $isBInternal = (strlen($cleanSrcB) <= 4 && ! str_starts_with((string) ($bObj->src ?? ''), '0') &&
                strlen($cleanDstB) <= 4 && ! str_starts_with((string) ($bObj->dst ?? ''), '0'));

            $aExtLeg = $isAInternal ? 0 : 1;
            $bExtLeg = $isBInternal ? 0 : 1;
            if ($aExtLeg !== $bExtLeg) {
                return $bExtLeg <=> $aExtLeg;
            }

            // 5. Khớp agent chịu trách nhiệm cuối cùng
            if (! empty($finalAgent)) {
                $aMatch = ((string) ($aObj->src ?? '') === (string) $finalAgent || (string) ($aObj->dst ?? '') === (string) $finalAgent) ? 1 : 0;
                $bMatch = ((string) ($bObj->src ?? '') === (string) $finalAgent || (string) ($bObj->dst ?? '') === (string) $finalAgent) ? 1 : 0;
                if ($aMatch !== $bMatch) {
                    return $bMatch <=> $aMatch;
                }
            }

            // 6. Có thời gian bắt đầu gần nhất với cuộc gọi hiển thị
            if ($baseTs !== null) {
                $aTs = ! empty($aObj->calldate) ? strtotime($aObj->calldate) : $baseTs;
                $bTs = ! empty($bObj->calldate) ? strtotime($bObj->calldate) : $baseTs;
                $aDiff = abs($aTs - $baseTs);
                $bDiff = abs($bTs - $baseTs);
                if ($aDiff !== $bDiff) {
                    return $aDiff <=> $bDiff;
                }
            }

            // Fallback: billsec lớn hơn
            $aBill = (int) ($aObj->billsec ?? 0);
            $bBill = (int) ($bObj->billsec ?? 0);
            if ($aBill !== $bBill) {
                return $bBill <=> $aBill;
            }

            return strcmp($bObj->calldate ?? '', $aObj->calldate ?? '');
        });

        $first = $sorted->first();

        return is_array($first) ? (object) $first : $first;
    }

    /**
     * Tra cứu bản ghi CDR chi tiết từ tổng đài Asterisk theo canonical ID / uniqueid / linkedid
     * Áp dụng quy tắc chuẩn hóa chọn recording leg dùng chung (Mục 7)
     */
    /**
     * Cuộc gọi có thuộc tenant trong token không (finding A3): có liên kết Ticket của tenant,
     * hoặc một chặng CDR có máy nhánh / hotline / hàng đợi của tenant.
     * Không có token (lệnh nền, tắt xác thực ngoài production): không kiểm tra.
     */
    private function callBelongsToTenant(string $uniqueId): bool
    {
        $tenantId = CurrentTenant::fromToken();
        if ($tenantId === null) {
            return true;
        }
        if (CallTicketAssociation::where('call_uniqueid', $uniqueId)->exists()) {
            return true;
        }

        return $this->cdrLegsMatch($uniqueId, fn (): array => $this->tenantPhoneNumbers($tenantId)) === true;
    }

    /**
     * Có được gán Ticket vào cuộc gọi này không (finding P1): chặn cuộc gọi của tenant khác.
     * Chỉ chặn khi có bằng chứng: tenant khác đã liên kết, hoặc CDR có chặng nhưng không chặng nào thuộc tenant.
     * Chưa có CDR (cuộc gọi đang diễn ra, tổng đài chỉ ghi khi kết thúc) hoặc mã chưa phải mã tổng đài: không có gì để đối chiếu.
     * Không có token (lệnh nền): không kiểm tra.
     */
    private function canLinkCallToTenant(string $uniqueId): bool
    {
        $tenantId = CurrentTenant::fromToken();
        if ($tenantId === null || ! $this->isAsteriskCanonicalId($uniqueId)) {
            return true;
        }
        $linkedByOtherTenant = DB::table('call_ticket_associations')
            ->where('call_uniqueid', $uniqueId)
            ->where('tenant_id', '<>', $tenantId)
            ->exists();
        if ($linkedByOtherTenant) {
            return false;
        }

        return $this->cdrLegsMatch($uniqueId, fn (): array => $this->tenantPhoneNumbers($tenantId)) !== false;
    }

    /**
     * Tài khoản có được gán / tạo / gỡ Ticket trên cuộc gọi này không (finding T11).
     * Người có đủ history.view_all và history.manage_ticket (tab.history gồm cả hai: Admin, Supervisor) thao tác được mọi cuộc gọi
     * của tenant; người khác chỉ trên cuộc gọi có chặng với máy nhánh của chính mình (kể cả máy được mời hội nghị / chuyển).
     * Chưa có CDR (cuộc gọi đang diễn ra) thì không có gì để đối chiếu và cho qua, trừ khi liên kết đã ghi máy nhánh khác.
     * Không có token (lệnh nền): không kiểm tra.
     */
    private function canManageCall(Request $request, string $uniqueId, ?string $recordedExtension = null): bool
    {
        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);
        if (! isset($claims['sub'])) {
            return true;
        }
        $granted = OwnCallScope::granted($claims);
        if (CtiPermissions::allows($granted, CtiPermissions::HISTORY_VIEW_ALL) && CtiPermissions::allows($granted, CtiPermissions::HISTORY_MANAGE_TICKET)) {
            return true;
        }

        $identity = OwnCallScope::identity($claims);
        if ($identity['fd_user_id'] === '') {
            return false;
        }
        $recorded = trim((string) $recordedExtension);
        if ($recorded !== '' && $recorded === $identity['extension']) {
            return true;
        }

        $match = $this->callHeldByOwnAgent($uniqueId, $claims);

        return $match === true || ($match === null && $recorded === '');
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function hasPermission(array $claims, string $permission): bool
    {
        $role = (string) ($claims['role'] ?? '');
        $stored = CtiRole::findForTenant((int) ($claims['gid'] ?? 0), $role)?->permissions;
        $granted = \App\Services\CtiAuth\CtiPermissions::resolve($role, $stored);

        return \App\Services\CtiAuth\CtiPermissions::allows($granted, $permission);
    }

    /**
     * Máy có được rời phiên hội nghị này không (finding B2): thành viên của phiên, hoặc tài khoản có quyền giám sát
     * (Supervisor / Admin tham gia hội nghị không nằm trong các cột của phiên). Không có token: không kiểm tra.
     *
     * @param  int|string  $sessionRef
     */
    private function canLeaveConference(Request $request, $sessionRef, string $extension): bool
    {
        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);
        if (! isset($claims['sub']) || $this->hasPermission($claims, 'tab.monitoring')) {
            return true;
        }

        return CallFlowService::isConferenceParticipant($sessionRef, $extension);
    }

    /**
     * @param  int|string  $sessionRef
     */
    private function conferenceNotParticipantResponse($sessionRef, string $extension)
    {
        \Log::warning("[conference-leave] Từ chối: máy {$extension} không thuộc phiên hội nghị {$sessionRef}");

        return response()->json(['code' => 403, 'message' => self::CONFERENCE_NOT_PARTICIPANT], 403);
    }

    private function callNotFoundResponse(string $uniqueId)
    {
        \Log::warning("[CallTicket] Từ chối thao tác Ticket trên cuộc gọi {$uniqueId}: không thuộc tenant hoặc máy nhánh của tài khoản ".CurrentTenant::fromToken());

        return response(['code' => 404, 'status' => 'call_not_found', 'message' => self::CALL_NOT_FOUND], 404);
    }

    /**
     * Đối chiếu các chặng CDR của cuộc gọi với số của tenant (máy nhánh, hotline, số cố định, DID, hàng đợi).
     *
     * Chỉ lấy danh sách số cần đối chiếu khi CDR đã có chặng.
     *
     * @param  callable(): array<string, true>  $numbersProvider
     * @return bool|null true: có chặng khớp; false: có chặng nhưng không chặng nào khớp; null: chưa có CDR
     */
    private function cdrLegsMatch(string $uniqueId, callable $numbersProvider): ?bool
    {
        foreach (['asteriskcdrdb', 'pbx01', 'voice_server_1'] as $conn) {
            try {
                $tableName = ($conn === 'pbx01') ? 'asteriskcdrdb.cdr' : 'cdr';
                $legs = \DB::connection($conn)->table($tableName)
                    ->where(fn ($q) => $q->where('uniqueid', $uniqueId)->orWhere('linkedid', $uniqueId))
                    ->get();
            } catch (\Throwable $e) {
                continue;
            }
            if ($legs->isEmpty()) {
                continue;
            }
            $numbers = $numbersProvider();
            foreach ($legs as $leg) {
                if ($this->legBelongsToNumbers($leg, $numbers)) {
                    return true;
                }
            }

            return false;
        }

        return null;
    }

    /**
     * Chặng CDR có số hoặc kênh thuộc danh sách số đã cho không (src, dst, cnum, hoặc máy nhánh trong tên kênh).
     *
     * @param  array<string, true>  $numbers
     */
    private function legBelongsToNumbers(object $leg, array $numbers): bool
    {
        foreach ([$leg->src ?? '', $leg->dst ?? '', $leg->cnum ?? ''] as $value) {
            if (isset($numbers[trim((string) $value)])) {
                return true;
            }
        }
        foreach ([$leg->channel ?? '', $leg->dstchannel ?? ''] as $channel) {
            if (preg_match('#/(\d{2,8})[-@]#', (string) $channel, $m) === 1 && isset($numbers[$m[1]])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Máy nhánh, hotline, số cố định, DID, hàng đợi của tenant (khoá = số)
     *
     * @return array<string, true>
     */
    private function tenantPhoneNumbers(int $tenantId): array
    {
        $numbers = FreshdeskConfig::where('groupId', $tenantId)->whereNotNull('extension')->pluck('extension')->all();
        foreach (\App\Services\MitekNative\SharedTables::table('group_hotline')->where('groupId', $tenantId)->get() as $hotline) {
            foreach (['extensions', 'queues'] as $listField) {
                $numbers = array_merge($numbers, explode(',', (string) ($hotline->{$listField} ?? '')));
            }
            // hotline_number và fixed_number lưu dạng JSON (["0281234"]), phải giải mã mới khớp src / dst của CDR
            $numbers = array_merge($numbers, $this->numbersFromColumn($hotline->hotline_number ?? null), $this->numbersFromColumn($hotline->fixed_number ?? null));
        }
        if (\Illuminate\Support\Facades\Schema::connection(\App\Services\MitekNative\SharedTables::connectionName())->hasColumn('groups', 'did')) {
            $numbers = array_merge($numbers, $this->numbersFromColumn(\App\Services\MitekNative\SharedTables::table('groups')->where('id', $tenantId)->value('did')));
        }

        $result = [];
        foreach ($numbers as $number) {
            $number = trim((string) $number);
            if ($number !== '') {
                $result[$number] = true;
            }
        }

        return $result;
    }

    /**
     * Danh sách số trong một cột của tenant: JSON (["0281234"]) hoặc chuỗi cách nhau bằng dấu phẩy / khoảng trắng.
     *
     * @return array<int, string>
     */
    private function numbersFromColumn(mixed $raw): array
    {
        return \App\Services\MissedCallTenantResolver::numbersFromColumn($raw);
    }

    private function recordingDeniedForTenant(string $uniqueId): ?JsonResponse
    {
        if (! $this->callBelongsToTenant($uniqueId)) {
            \Log::warning("[Recording] Từ chối ghi âm {$uniqueId}: cuộc gọi không thuộc tenant ".CurrentTenant::fromToken());

            return response()->json(['code' => 404, 'message' => self::RECORDING_UNAVAILABLE], 404);
        }
        // Tài khoản chỉ có history.view_own (finding T11): chỉ nghe / tải ghi âm của cuộc gọi có chặng với máy nhánh của chính mình
        if ($this->isOwnOnlyRecordingAccess() && ! $this->ownsCall($uniqueId)) {
            \Log::warning("[Recording] Từ chối ghi âm {$uniqueId}: không phải cuộc gọi của máy nhánh tài khoản (history.view_own)");

            return response()->json(['code' => 404, 'message' => self::RECORDING_UNAVAILABLE], 404);
        }

        return null;
    }

    /**
     * Tài khoản chỉ được nghe ghi âm cuộc gọi của mình (không có history.view_all / reports.view, chỉ history.view_own).
     */
    private function isOwnOnlyRecordingAccess(): bool
    {
        $claims = (array) request()->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);

        return OwnCallScope::isOwnOnly($claims, OwnCallScope::FULL_RECORDING_SPEC);
    }

    /**
     * Cuộc gọi có chặng với máy nhánh đang gán cho tài khoản trong token (kể cả máy được mời hội nghị / nhận chuyển), không tính
     * lượt đổ chuông mà Agent khác đã nghe thay. Chưa có CDR hoặc chưa có máy nhánh thì không chứng minh được nên từ chối.
     */
    private function ownsCall(string $uniqueId): bool
    {
        $claims = (array) request()->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);

        return $this->callHeldByOwnAgent($uniqueId, $claims, true) === true;
    }

    /**
     * Cuộc gọi có chặng ở máy nhánh mà Agent của token đang giữ vào lúc gọi (theo phiên Hotdesk, không theo máy nhánh hiện tại).
     * Máy nhánh không có phiên Hotdesk nào vào lúc đó thì tính cho Agent đang được gán máy này.
     *
     * @param  array<string, mixed>  $claims
     * @param  bool  $excludeTakenByOthers  không tính lượt đổ chuông mà Agent khác đã nghe thay. Kiểm quyền Ticket không bật: Agent lỡ
     *                                      lượt đầu rồi được chuyển lại cuộc gọi thì khi đang nói chuyện, CDR chưa có chặng Agent nghe
     * @return bool|null true: là cuộc của Agent; false: có CDR nhưng không phải; null: chưa có CDR
     */
    private function callHeldByOwnAgent(string $uniqueId, array $claims, bool $excludeTakenByOthers = false): ?bool
    {
        $identity = OwnCallScope::identity($claims);
        if ($identity['fd_user_id'] === '') {
            return false;
        }
        foreach (['asteriskcdrdb', 'pbx01', 'voice_server_1'] as $conn) {
            try {
                $tableName = ($conn === 'pbx01') ? 'asteriskcdrdb.cdr' : 'cdr';
                $legs = \DB::connection($conn)->table($tableName)
                    ->where(fn ($q) => $q->where('uniqueid', $uniqueId)->orWhere('linkedid', $uniqueId))
                    ->get();
            } catch (\Throwable $e) {
                continue;
            }
            if ($legs->isEmpty()) {
                continue;
            }
            $times = $legs->map(static fn (object $leg): int => (int) strtotime((string) ($leg->calldate ?? '')))->filter()->all();
            $from = date('Y-m-d H:i:s', ($times ? min($times) : time()) - 6 * 3600);
            $to = date('Y-m-d H:i:s', ($times ? max($times) : time()) + 6 * 3600);
            try {
                $resolver = new HotdeskAgentResolver((int) ($claims['gid'] ?? 0), $from, $to, []);
            } catch (\Throwable $e) {
                // Không đọc được phiên Hotdesk: kiểm theo máy nhánh đang gán như trước, không để thao tác bị lỗi
                \Log::warning('[Ownership] Không đọc được phiên Hotdesk, kiểm theo máy nhánh đang gán: '.$e->getMessage());
                $current = $identity['extension'];

                return $current !== '' && $legs->contains(fn (object $leg): bool => $this->legBelongsToNumbers($leg, [$current => true]));
            }

            $ownLegs = $legs->filter($this->legHeldByAgentCheck($resolver, $identity['fd_user_id'], $identity['extension']))->values();

            return ($excludeTakenByOthers ? OwnCallLegs::withoutTakenByOthers($ownLegs, $conn, $tableName) : $ownLegs)->isNotEmpty();
        }

        return null;
    }

    /**
     * Hàm kiểm tra một chặng CDR có thuộc Agent không: máy nhánh trong chặng do Agent đó giữ vào lúc gọi (phiên Hotdesk), hoặc
     * không có phiên nào ghi nhận và là máy đang gán cho Agent đó.
     */
    private function legHeldByAgentCheck(HotdeskAgentResolver $resolver, string $fdUserId, string $currentExtension): \Closure
    {
        return function (object $leg) use ($resolver, $fdUserId, $currentExtension): bool {
            $ts = (int) strtotime((string) ($leg->calldate ?? ''));
            foreach ($this->legExtensions($leg) as $extension) {
                $holder = $resolver->idAt($extension, $ts);
                if ($holder === $fdUserId || ($holder === null && $currentExtension !== '' && $extension === $currentExtension)) {
                    return true;
                }
            }

            return false;
        };
    }

    /**
     * Các máy nhánh xuất hiện trong chặng CDR: src, dst, cnum (số 3-5 chữ số) và máy lẻ trong tên kênh.
     *
     * @return array<int, string>
     */
    private function legExtensions(object $leg): array
    {
        $extensions = [];
        foreach ([$leg->src ?? '', $leg->dst ?? '', $leg->cnum ?? ''] as $value) {
            $value = trim((string) $value);
            if (preg_match('/^[1-9]\d{2,4}$/', $value) === 1) {
                $extensions[$value] = true;
            }
        }
        foreach ([$leg->channel ?? '', $leg->dstchannel ?? ''] as $channel) {
            if (preg_match('#/(\d{2,8})[-@]#', (string) $channel, $m) === 1) {
                $extensions[$m[1]] = true;
            }
        }

        return array_map('strval', array_keys($extensions));
    }

    private function findCdrRecord($uniqueId, $finalAgent = null, $callDate = null)
    {
        if (empty($uniqueId) || $uniqueId === '--') {
            return null;
        }

        $connections = ['asteriskcdrdb', 'pbx01', 'voice_server_1'];
        foreach ($connections as $conn) {
            try {
                $tableName = ($conn === 'pbx01') ? 'asteriskcdrdb.cdr' : 'cdr';
                $cdrs = \DB::connection($conn)->table($tableName)
                    ->where(function ($q) use ($uniqueId) {
                        $q->where('uniqueid', $uniqueId)
                            ->orWhere('linkedid', $uniqueId);
                    })
                    ->get();

                if ($cdrs->isNotEmpty()) {
                    return $this->selectBestRecordingCdrLeg($cdrs, $finalAgent, $callDate);
                }
            } catch (\Throwable $e) {
                \Log::debug("[CallTicket] findCdrRecord ({$conn}) error: ".$e->getMessage());
            }
        }

        return null;
    }

    /**
     * Tạo URL WAV chuẩn có đường dẫn ngày YYYY/MM/DD/ từ bản ghi CDR
     * Định dạng chuẩn: https://callcenter-rec.t-plus.vn/YYYY/MM/DD/tên-file.WAV
     */
    public function buildWavUrlFromCdr($cdr)
    {
        if (! $cdr || empty($cdr->recordingfile)) {
            return null;
        }

        $clean = trim((string) $cdr->recordingfile);

        // Nếu chứa tham số f= (VD: cvf.php?f=...), giải mã Base64
        if (preg_match('/[?&]f=([^&]+)/', $clean, $m)) {
            $decoded = base64_decode(urldecode($m[1]), true);
            if ($decoded) {
                $clean = trim($decoded);
            }
        }

        $recBase = config('app.recording_url', 'https://callcenter-rec.t-plus.vn');
        $clean = preg_replace('#^https?://callcenter-rec\.t-plus\.vn/#', '', $clean);
        $clean = ltrim($clean, '/');

        // Nếu đã có sẵn cấu trúc ngày YYYY/MM/DD/
        if (preg_match('#^\d{4}/\d{2}/\d{2}/#', $clean)) {
            return rtrim($recBase, '/').'/'.$clean;
        }

        // Tổng đài cất file theo ngày trong tên file; calldate của chặng sau nửa đêm có thể đã sang ngày khác
        $datePrefix = RecordingName::dateFolder($clean) ?? '';
        if ($datePrefix === '' && ! empty($cdr->calldate)) {
            $datePrefix = date('Y/m/d/', strtotime($cdr->calldate));
        }

        return rtrim($recBase, '/').'/'.$datePrefix.$clean;
    }

    /**
     * Tra cứu link file ghi âm WAV chuẩn từ Asterisk CDR theo uniqueid / linkedid
     * Không tin tưởng recording_url do frontend gửi lên, backend tự xác định nguồn WAV.
     */
    private function resolveRecordingUrl($uniqueId, $directUrl = null)
    {
        try {
            $cdr = null;
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $cdr = $this->findCdrRecord($uniqueId);
                if ($cdr && ! empty($cdr->recordingfile)) {
                    break;
                }

                if ($attempt < 3) {
                    usleep(600000); // Đợi 600ms để Asterisk hoàn tất flush CDR
                }
            }

            if ($cdr && ! empty($cdr->recordingfile)) {
                return $this->buildWavUrlFromCdr($cdr);
            }
        } catch (\Exception $e) {
            \Log::warning('[CallTicket] Không thể resolve recording URL: '.$e->getMessage());
        }

        return null;
    }

    /**
     * Xếp dòng Lịch sử cuộc gọi theo giờ hiển thị (calldate) mới nhất trước; cùng giờ giữ thứ tự cũ
     */
    public static function sortCallsByDisplayTimeDesc(array $calls): array
    {
        $indexed = [];
        foreach (array_values($calls) as $i => $call) {
            $indexed[] = [$i, strtotime((string) ($call['calldate'] ?? '')) ?: 0, $call];
        }
        usort($indexed, function ($a, $b) {
            return ($b[1] <=> $a[1]) ?: ($a[0] <=> $b[0]);
        });

        return array_map(fn ($item) => $item[2], $indexed);
    }

    /**
     * Mã chung, giờ bắt đầu và thời lượng đàm thoại của cuộc gọi cho Private Note.
     * Một chặng có thể có nhiều dòng CDR (vd: đổ chuông + nghe máy, rồi vào phòng hội nghị) nên không lấy riêng 1 dòng:
     * - Mã chung: linkedid của chặng (khớp mã cuộc gọi ở Báo cáo / Lịch sử)
     * - Giờ bắt đầu: dòng CDR sớm nhất của cuộc gọi (lúc khách gọi vào / Agent bấm gọi)
     * - Thời lượng: từ lúc chặng được nghe máy đến lúc dòng cuối của chặng kết thúc (khớp file ghi âm)
     *
     * @param  iterable  $rows  các dòng CDR cùng linkedid
     * @param  string  $legUniqueId  uniqueid chặng có ghi âm (chặng của Agent)
     * @return array{call_id: string, started_at: ?string, talk_seconds: ?int} talk_seconds null khi chặng chưa nghe máy
     */
    public static function callNoteTiming(iterable $rows, string $legUniqueId): array
    {
        $callId = '';
        $startTs = null;
        $answerTs = null;
        $endTs = null;
        foreach ($rows as $row) {
            $row = (object) $row;
            $ts = strtotime((string) ($row->calldate ?? ''));
            if ($ts === false) {
                continue;
            }
            $startTs = $startTs === null ? $ts : min($startTs, $ts);
            if ((string) ($row->uniqueid ?? '') !== $legUniqueId) {
                continue;
            }
            if ($callId === '' && ! empty($row->linkedid)) {
                $callId = (string) $row->linkedid;
            }
            $duration = (int) ($row->duration ?? 0);
            $billsec = (int) ($row->billsec ?? 0);
            if (strtoupper((string) ($row->disposition ?? '')) !== 'ANSWERED' || $billsec <= 0) {
                continue;
            }
            $legAnswerTs = $ts + max(0, $duration - $billsec);
            $answerTs = $answerTs === null ? $legAnswerTs : min($answerTs, $legAnswerTs);
            $endTs = $endTs === null ? $ts + $duration : max($endTs, $ts + $duration);
        }

        return [
            'call_id' => $callId !== '' ? $callId : $legUniqueId,
            'started_at' => $startTs === null ? null : date('Y-m-d H:i:s', $startTs),
            'talk_seconds' => $answerTs === null ? null : max(0, $endTs - $answerTs),
        ];
    }

    /**
     * Mọi dòng CDR của cuộc gọi theo linkedid (tra lần lượt các kết nối như findCdrRecord)
     */
    private function findCallSessionRows(string $linkedId)
    {
        if ($linkedId === '') {
            return collect();
        }
        foreach (['asteriskcdrdb', 'pbx01', 'voice_server_1'] as $conn) {
            try {
                $tableName = ($conn === 'pbx01') ? 'asteriskcdrdb.cdr' : 'cdr';
                $rows = \DB::connection($conn)->table($tableName)->where('linkedid', $linkedId)->get();
                if ($rows->isNotEmpty()) {
                    return $rows;
                }
            } catch (\Throwable $e) {
                \Log::debug("[CallTicket] findCallSessionRows ({$conn}) error: ".$e->getMessage());
            }
        }

        return collect();
    }

    /**
     * Tên Agent trống, chỉ gồm chữ số (số máy nhánh) hoặc dạng "Máy nhánh xxx" -> coi như chưa có tên
     */
    public static function isMissingAgentName(string $agentName, string $agentExt): bool
    {
        $name = trim($agentName);

        return $name === '' || $name === trim($agentExt) || ctype_digit($name) || str_starts_with($name, 'Máy nhánh');
    }

    /**
     * Tên Agent dùng máy nhánh $ext lúc $ts theo phiên Hotdesk (agent_status_logs), ưu tiên tên Freshdesk; không tra được trả null
     */
    private function agentNameAtCall(?int $tenantId, string $ext, int $ts): ?string
    {
        if ($ext === '' || $tenantId === null) {
            return null;
        }
        try {
            $resolver = new HotdeskAgentResolver(
                $tenantId,
                date('Y-m-d H:i:s', $ts - 60),
                date('Y-m-d H:i:s', $ts + 60),
                FreshdeskConfig::where('groupId', $tenantId)->pluck('fd_name', 'fd_userId')->toArray()
            );

            return $resolver->nameAt($ext, $ts);
        } catch (\Throwable $e) {
            \Log::warning("[CallTicket] Không tra được tên Agent của máy nhánh {$ext}: ".$e->getMessage());

            return null;
        }
    }

    /**
     * Chuẩn hóa nội dung Private Note:
     * 1. Ghi chú của Agent (nếu có)
     * 2. Thông tin cuộc gọi (Hướng gọi, Số KH, Số gọi đi/đến, Agent & Máy nhánh, Thời gian bắt đầu, Thời lượng, Mã cuộc gọi)
     * File ghi âm được upload dưới dạng attachment OGG của Private Note.
     *
     * @param  int|null  $tenantId  tenant của lệnh chạy nền (thử lại Note, không có token); null = tenant trong token
     */
    private function buildCallNoteHtml($uniqueId, Request $request, $cdr = null, $recordingUrl = null, ?array $timing = null, ?int $tenantId = null)
    {
        $customNote = trim((string) $request->input('note_body'));
        $reqDirection = strtolower(trim((string) $request->input('direction')));

        // 1. Số khách hàng
        $customerPhone = trim((string) $request->input('customer_phone'));
        if (empty($customerPhone) && $cdr) {
            $srcDigits = preg_replace('/\D/', '', (string) $cdr->src);
            $dstDigits = preg_replace('/\D/', '', (string) $cdr->dst);
            if (strlen($srcDigits) >= 9) {
                $customerPhone = $cdr->src;
            } elseif (strlen($dstDigits) >= 9) {
                $customerPhone = $cdr->dst;
            }
        }

        // 2. Hướng gọi (Ưu tiên CDR thực tế trước dữ liệu request)
        $directionLabel = '';
        if ($cdr) {
            $srcDigits = preg_replace('/\D/', '', (string) $cdr->src);
            $dstDigits = preg_replace('/\D/', '', (string) $cdr->dst);
            $cusDigits = preg_replace('/\D/', '', (string) $customerPhone);

            if (! empty($cusDigits) && $dstDigits === $cusDigits) {
                // Số nhận là khách hàng -> Cuộc gọi đi
                $directionLabel = 'Cuộc gọi đi (Outbound)';
            } elseif (! empty($cusDigits) && $srcDigits === $cusDigits) {
                // Số gọi là khách hàng -> Cuộc gọi đến
                $directionLabel = 'Cuộc gọi đến (Inbound)';
            } elseif (strlen($srcDigits) <= 5 && strlen($dstDigits) >= 8) {
                // Máy nhánh ngắn gọi ra ngoài -> Cuộc gọi đi
                $directionLabel = 'Cuộc gọi đi (Outbound)';
            } elseif (strlen($srcDigits) >= 8 && strlen($dstDigits) <= 5) {
                // Số ngoài gọi vào máy nhánh -> Cuộc gọi đến
                $directionLabel = 'Cuộc gọi đến (Inbound)';
            }
        }

        // Fallback: Nếu CDR chưa có hoặc chưa xác định được, dùng direction từ request
        if (empty($directionLabel)) {
            if ($reqDirection === 'inbound' || $reqDirection === 'in') {
                $directionLabel = 'Cuộc gọi đến (Inbound)';
            } elseif ($reqDirection === 'outbound' || $reqDirection === 'out') {
                $directionLabel = 'Cuộc gọi đi (Outbound)';
            } else {
                $directionLabel = 'Cuộc gọi thoại';
            }
        }

        // 3. Số gọi đi / gọi đến
        $srcDisplay = $cdr ? $cdr->src : ($request->input('agent_extension') ?: '--');
        $dstDisplay = $cdr ? $cdr->dst : ($customerPhone ?: '--');
        if (($reqDirection === 'inbound' || strpos($directionLabel, 'Inbound') !== false) && empty($cdr)) {
            $srcDisplay = $customerPhone ?: '--';
            $dstDisplay = $request->input('agent_extension') ?: '--';
        }
        $legDisplay = htmlspecialchars($srcDisplay, ENT_QUOTES, 'UTF-8').' &rarr; '.htmlspecialchars($dstDisplay, ENT_QUOTES, 'UTF-8');

        // 4. Agent và máy nhánh
        $agentName = trim((string) $request->input('agent_name'));
        $agentExt = trim((string) $request->input('agent_extension'));
        if (empty($agentExt) && $cdr) {
            $srcDigits = preg_replace('/\D/', '', (string) $cdr->src);
            $dstDigits = preg_replace('/\D/', '', (string) $cdr->dst);
            if (strlen($srcDigits) <= 5 && ! empty($srcDigits)) {
                $agentExt = $srcDigits;
            } elseif (strlen($dstDigits) <= 5 && ! empty($dstDigits)) {
                $agentExt = $dstDigits;
            }
        }
        // Tab Lịch sử gửi số máy nhánh vào agent_name -> tra tên Agent dùng máy nhánh lúc gọi (phiên Hotdesk)
        if (self::isMissingAgentName($agentName, $agentExt)) {
            $callTs = ($cdr && ! empty($cdr->calldate)) ? (strtotime($cdr->calldate) ?: time()) : time();
            $agentName = (string) $this->agentNameAtCall($tenantId ?? CurrentTenant::fromToken(), $agentExt, $callTs);
        }
        $agentDisplay = ! empty($agentName) ? htmlspecialchars($agentName, ENT_QUOTES, 'UTF-8') : 'Agent';
        if (! empty($agentExt)) {
            $agentDisplay .= ' ('.htmlspecialchars($agentExt, ENT_QUOTES, 'UTF-8').')';
        }

        // 5. Thời gian bắt đầu
        $callTime = null;
        if (! empty($timing['started_at'])) {
            $callTime = $timing['started_at'];
        } elseif ($cdr && ! empty($cdr->calldate)) {
            $callTime = $cdr->calldate;
        } else {
            $rawStart = $request->input('call_start_time') ?: $request->input('call_time');
            if (! empty($rawStart)) {
                if (is_numeric($rawStart)) {
                    $ts = (int) $rawStart;
                    if ($ts > 9999999999) {
                        $ts = (int) floor($ts / 1000);
                    }
                    $callTime = date('Y-m-d H:i:s', $ts);
                } else {
                    $callTime = date('Y-m-d H:i:s', strtotime($rawStart) ?: time());
                }
            } else {
                $callTime = date('Y-m-d H:i:s');
            }
        }

        // 6. Thời lượng đàm thoại (Ưu tiên lấy từ CDR)
        $billsec = 0;
        if (isset($timing['talk_seconds'])) {
            $billsec = (int) $timing['talk_seconds'];
        } elseif ($cdr && isset($cdr->billsec)) {
            $billsec = (int) $cdr->billsec;
        } else {
            $billsec = (int) $request->input('duration_seconds', 0);
        }
        $mins = floor($billsec / 60);
        $secs = $billsec % 60;
        $durationFormatted = sprintf('%02d:%02d (%d giây)', $mins, $secs, $billsec);

        // Xây dựng chuỗi HTML
        $html = '';

        // Phần 1: Ghi chú của Agent (nếu có)
        if (! empty($customNote)) {
            $html .= '<div style="margin-bottom: 12px; padding: 8px 12px; background: #f8fafc; border-left: 3px solid #0284c7; border-radius: 4px;">';
            $html .= '<p style="margin: 0; font-size: 13px; color: #334155;"><b>Ghi chú:</b> '.nl2br(htmlspecialchars($customNote, ENT_QUOTES, 'UTF-8')).'</p>';
            $html .= '</div>';
        }

        // Phần 2: Thông tin cuộc gọi (BẮT BUỘC ĐỨNG TRƯỚC AUDIO PLAYER)
        $html .= '<p style="margin: 0 0 6px 0; font-size: 13px;"><b>Thông tin cuộc gọi:</b></p>';
        $html .= '<ul style="margin: 0 0 12px 18px; padding: 0; font-size: 13px; line-height: 1.6; color: #1e293b;">';
        $html .= '<li><b>Hướng gọi:</b> '.htmlspecialchars($directionLabel, ENT_QUOTES, 'UTF-8').'</li>';
        $html .= '<li><b>Số khách hàng:</b> '.htmlspecialchars($customerPhone ?: '--', ENT_QUOTES, 'UTF-8').'</li>';
        $html .= '<li><b>Số gọi đi / gọi đến:</b> '.$legDisplay.'</li>';
        $html .= '<li><b>Agent & Máy nhánh:</b> '.$agentDisplay.'</li>';
        $html .= '<li><b>Thời gian bắt đầu:</b> '.htmlspecialchars($callTime, ENT_QUOTES, 'UTF-8').'</li>';
        $html .= '<li><b>Thời lượng:</b> '.htmlspecialchars($durationFormatted, ENT_QUOTES, 'UTF-8').'</li>';
        $displayCallId = ! empty($timing['call_id']) ? $timing['call_id'] : $uniqueId;
        $html .= '<li><b>Mã cuộc gọi:</b> <code>'.htmlspecialchars((string) $displayCallId, ENT_QUOTES, 'UTF-8').'</code></li>';
        $html .= '</ul>';

        // Phần 3: Thanh phát + link ghi âm (đi kèm file OGG đính kèm trong cùng Private Note)
        // Freshdesk xóa thuộc tính src đặt trực tiếp trên <audio> nhưng giữ <source src>, nên phải dùng <source>.
        if (! empty($recordingUrl)) {
            $safeUrl = htmlspecialchars($recordingUrl, ENT_QUOTES, 'UTF-8');
            $html .= '<audio controls preload="metadata"><source src="'.$safeUrl.'" type="audio/ogg"></audio>';
            $html .= '<p style="margin: 0; font-size: 13px;"><b>File ghi âm:</b> <a href="'.$safeUrl.'" target="_blank" rel="noopener noreferrer">Nghe lại cuộc gọi / Tải file ghi âm</a></p>';
        }

        return $html;
    }

    /**
     * TẦNG 3: Khớp nối phiên CDR duy nhất khi Gateway không kịp trả mã thật
     * Điều kiện nghiêm ngặt: Outbound, đúng số chuẩn hóa, đúng máy nhánh, thời điểm bắt đầu, ANSWERED, billsec > 0, có recordingfile
     */
    private function resolveCanonicalCdrSession($customerPhone, $agentExt, $callStartTime)
    {
        $windowSeconds = (int) config('app.cdr_resolve_window', 180);
        $start = date('Y-m-d H:i:s', $callStartTime - 30);
        $end = date('Y-m-d H:i:s', $callStartTime + $windowSeconds);

        $cleanDigits = preg_replace('/\D/', '', $customerPhone);
        $phoneVariants = array_unique(array_filter([
            $customerPhone,
            $cleanDigits,
            ltrim($cleanDigits, '0'),
            '0'.ltrim($cleanDigits, '0'),
            '84'.ltrim($cleanDigits, '0'),
        ]));

        $group = CurrentTenant::group();
        $conn = (! empty($group) && ! empty($group->connector_server)) ? $group->connector_server : 'voice_server_1';

        $queryCdr = function ($connectionName) use ($start, $end, $phoneVariants, $cleanDigits, $agentExt) {
            try {
                $cdrTable = ($connectionName === 'pbx01') ? 'asteriskcdrdb.cdr' : 'cdr';
                $q = \DB::connection($connectionName)->table($cdrTable)
                    ->whereBetween('calldate', [$start, $end])
                    ->where(function ($qPhone) use ($phoneVariants, $cleanDigits) {
                        $qPhone->whereIn('dst', $phoneVariants)
                            ->orWhereIn('src', $phoneVariants)
                            ->orWhereIn('cnum', $phoneVariants);
                        if (! empty($cleanDigits)) {
                            $qPhone->orWhere('dstchannel', 'LIKE', "%{$cleanDigits}%")
                                ->orWhere('channel', 'LIKE', "%{$cleanDigits}%");
                        }
                    });

                if (! empty($agentExt)) {
                    $q->where(function ($qAgent) use ($agentExt) {
                        $qAgent->where('src', $agentExt)
                            ->orWhere('cnum', $agentExt)
                            ->orWhere('dst', $agentExt)
                            ->orWhere('channel', 'LIKE', "%/{$agentExt}-%")
                            ->orWhere('channel', 'LIKE', "%/{$agentExt}@%")
                            ->orWhere('dstchannel', 'LIKE', "%/{$agentExt}-%")
                            ->orWhere('dstchannel', 'LIKE', "%/{$agentExt}@%");
                    });
                }

                return $q->orderBy('calldate', 'desc')->get();
            } catch (\Throwable $e) {
                \Log::debug("[CallTicket] Query CDR connection {$connectionName} error: ".PhoneMask::scrub($e->getMessage()));

                return collect([]);
            }
        };

        $cdrRows = $queryCdr('asteriskcdrdb');
        if ($cdrRows->isEmpty() && $conn !== 'asteriskcdrdb') {
            $cdrRows = $queryCdr($conn);
        }
        if ($cdrRows->isEmpty() && $conn !== 'pbx01') {
            $cdrRows = $queryCdr('pbx01');
        }

        // Nhóm các leg theo phiên cha (linkedid hoặc uniqueid)
        $sessions = [];
        foreach ($cdrRows as $row) {
            $sid = ! empty($row->linkedid) ? (string) $row->linkedid : (string) $row->uniqueid;
            if (! isset($sessions[$sid])) {
                $sessions[$sid] = $row;
            }
        }

        $sessionCount = count($sessions);
        if ($sessionCount === 0) {
            \Log::info("[CallTicket] Fallback CDR Resolver: Không tìm thấy phiên cuộc gọi phù hợp cho số ".PhoneMask::mask((string) $customerPhone)." và Ext {$agentExt}.");

            return ['status' => 'pending'];
        }

        if ($sessionCount > 1) {
            \Log::warning("[CallTicket] Fallback CDR Resolver: Phát hiện {$sessionCount} phiên cuộc gọi trùng khớp cho số ".PhoneMask::mask((string) $customerPhone).', từ chối gán nhầm.');

            return ['status' => 'ambiguous'];
        }

        $matchedRow = reset($sessions);
        // Canonical ID: Thống nhất với Tab 2 History (ưu tiên linkedid, sau đó đến uniqueid)
        $canonicalId = ! empty($matchedRow->linkedid) ? (string) $matchedRow->linkedid : (string) $matchedRow->uniqueid;

        // Chọn leg ghi âm tốt nhất của phiên (leg con chứa recording file thực tế)
        $bestLeg = $this->findCdrRecord($canonicalId) ?: $matchedRow;
        $recordingUrl = $this->buildWavUrlFromCdr($bestLeg);

        if (empty($recordingUrl) && ! empty($matchedRow->recordingfile)) {
            $recBase = config('app.recording_url', 'https://callcenter-rec.t-plus.vn/');
            $datePrefix = date('Y/m/d/', strtotime($matchedRow->calldate));
            $recordingUrl = rtrim($recBase, '/').'/'.$datePrefix.ltrim($matchedRow->recordingfile, '/');
        }

        $recUniqueId = ! empty($bestLeg->uniqueid) ? (string) $bestLeg->uniqueid : $canonicalId;
        \Log::info("[CallTicket] Fallback CDR Resolver: Đã tìm thấy duy nhất 1 phiên canonical linkedid {$canonicalId}, recording leg {$recUniqueId} với file ghi âm {$recordingUrl}.");

        return [
            'status' => 'resolved',
            'canonical_id' => $canonicalId,
            'recording_uniqueid' => $recUniqueId,
            'recording_url' => $recordingUrl,
            'cdr_row' => $bestLeg,
        ];
    }

    /**
     * Dung lượng tối đa Freshdesk cho phép đính kèm (20MB); file ghi âm lớn hơn chỉ gửi link trong Private Note
     */
    const FRESHDESK_ATTACHMENT_MAX_BYTES = 20 * 1024 * 1024;

    /**
     * Kết quả ghi âm của Private Note gần nhất (addRecordingNoteToTicket), trả về app qua recording_attachment:
     * attached = đính kèm file OGG, link_only = file vượt 20MB chỉ có link, none = không có file / chưa tạo note
     */
    private string $lastRecordingAttachment = 'none';

    /**
     * Upload Private Note chứa thông tin cuộc gọi và đính kèm OGG (nếu có) vào Freshdesk Ticket
     * Đảm bảo: Thông tin cuộc gọi luôn được lưu vào Private Note ngay cả khi chuyển đổi OGG lỗi
     */
    /**
     * Thử lại Private Note ghi âm đã lỗi (lệnh calls:retry-recording-notes, finding T9).
     * Dựng lại yêu cầu từ dữ liệu đã lưu lúc lỗi; Freshdesk lấy theo đúng tenant của dòng, không theo token.
     *
     * @param  array<string, mixed>  $payload  dữ liệu yêu cầu gán Ticket đã lưu (RecordingNoteRetry::markPending)
     * @return array{note_id: ?string, rate_limited_for: int}  rate_limited_for > 0: Freshdesk đang giới hạn, chưa gọi hoặc bị 429
     */
    public function retryRecordingNote(string $ticketId, string $uniqueId, array $payload, int $tenantId): array
    {
        $domain = (string) ($this->getFreshdeskCredentials(null, $tenantId)['domain'] ?? '');
        $waiting = $domain !== '' ? FreshdeskApi::rateLimitedFor($domain) : 0;
        if ($waiting > 0) {
            return ['note_id' => null, 'rate_limited_for' => $waiting];
        }

        $request = Request::create('/', 'POST', $payload + ['groupId' => $tenantId]);
        $noteId = $this->addRecordingNoteToTicket($ticketId, $uniqueId, $request, $payload['recording_url'] ?? null, $tenantId);
        if (! empty($noteId)) {
            return ['note_id' => (string) $noteId, 'rate_limited_for' => 0];
        }

        return ['note_id' => null, 'rate_limited_for' => $domain !== '' ? FreshdeskApi::rateLimitedFor($domain) : 0];
    }

    /** Mã Private Note cuộc gọi đã có trên đúng Ticket này (null = chưa có) */
    private function existingNoteId(string $uniqueId, string $ticketId, ?int $tenantId): ?string
    {
        $noteId = CallTicketAssociation::where('call_uniqueid', $uniqueId)
            ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('ticket_id', $ticketId)
            ->value('freshdesk_note_id');

        return empty($noteId) ? null : (string) $noteId;
    }

    private function addRecordingNoteToTicket($ticketId, $uniqueId, Request $request, $directRecordingUrl = null, ?int $tenantId = null)
    {
        $converter = new RecordingConverter;
        $tempFiles = [];
        $this->lastRecordingAttachment = 'none';

        try {
            // 1. Lấy Freshdesk credentials
            $creds = $this->getFreshdeskCredentials($request, $tenantId);
            $domain = $creds['domain'];
            $apiKey = $creds['api_key'];

            if (empty($domain) || empty($apiKey)) {
                \Log::warning("[CallTicket] Không có credentials Freshdesk để tạo note cho ticket {$ticketId}.");

                return null;
            }

            // 2. Tìm CDR
            $cdr = $this->findCdrRecord($uniqueId);

            // 3. Thử tìm hoặc chuyển đổi OGG (tên theo mã trong tên file ghi âm: cùng một file với Lịch sử và lệnh cti:recordings-archive)
            $conversion = null;
            $oggFilename = $converter->oggFilename(RecordingName::callId((string) $this->buildWavUrlFromCdr($cdr)) ?? $uniqueId);
            $persistentPath = $converter->getStorageDir().DIRECTORY_SEPARATOR.$oggFilename;

            // Cuộc gọi ra khách không nghe máy (Softphone gửi is_unanswered): không có đàm thoại nên không đính kèm ghi âm
            if (filter_var($request->input('is_unanswered'), FILTER_VALIDATE_BOOLEAN)) {
                \Log::info("[CallTicket] Cuộc gọi {$uniqueId} khách không nghe máy -> tạo Private Note không kèm ghi âm.");
            } elseif (file_exists($persistentPath) && filesize($persistentPath) > 0 && $converter->verifyOggFormat($persistentPath)) {
                $conversion = [
                    'path' => $persistentPath,
                    'filename' => $oggFilename,
                    'url' => $converter->getPublicUrl($oggFilename),
                    'mime_type' => 'audio/ogg',
                    'temp_files' => [],
                ];
            } else {
                $recordingUrl = $this->resolveRecordingUrl($uniqueId, $directRecordingUrl);
                if (! empty($recordingUrl)) {
                    $conversion = $converter->convertToOgg($recordingUrl, RecordingName::callId($recordingUrl) ?? $uniqueId);
                }
            }

            // Cập nhật recording_url OGG vào association nếu chuyển đổi thành công
            if ($conversion && ! empty($conversion['url']) && file_exists($conversion['path']) && filesize($conversion['path']) > 0) {
                $association = CallTicketAssociation::where('call_uniqueid', $uniqueId)
                    ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))
                    ->first();
                if ($association) {
                    $association->recording_url = $conversion['url'];
                    $association->save();
                    \Log::info("[CallTicket] Đã cập nhật recording_url OGG vào database cho cuộc gọi {$uniqueId}: {$conversion['url']}");
                }
            } else {
                $conversion = null;
                \Log::info("[CallTicket] Cuộc gọi {$uniqueId} chưa có OGG, tiếp tục tạo Private Note thông tin cuộc gọi không kèm file đính kèm.");
            }

            // Cuộc đã có Note trên đúng Ticket này và lần này không có ghi âm để bổ sung -> không ghi lặp
            // (yêu cầu có thể bị trình duyệt / proxy tự gửi lại khi kết nối đứt)
            if ($conversion === null) {
                $noteIdOnTicket = $this->existingNoteId($uniqueId, (string) $ticketId, $tenantId);
                if ($noteIdOnTicket !== null) {
                    \Log::info("[CallTicket] Cuộc gọi {$uniqueId} đã có Private Note {$noteIdOnTicket} trên ticket #{$ticketId}, không ghi lặp.");

                    return $noteIdOnTicket;
                }
            }

            // 4. Tạo nội dung Private Note (luôn có đầy đủ thông tin cuộc gọi)
            // Mã chung / giờ bắt đầu / thời lượng tính trên mọi dòng CDR của cuộc gọi, không theo riêng dòng ghi âm
            $timing = $cdr ? self::callNoteTiming(
                $this->findCallSessionRows((string) ($cdr->linkedid ?? '')),
                (string) ($cdr->uniqueid ?? '')
            ) : null;
            $noteHtml = $this->buildCallNoteHtml($uniqueId, $request, $cdr, $conversion ? $conversion['url'] : null, $timing, $tenantId);
            if (empty($noteHtml)) {
                return null;
            }

            // File ghi âm vượt giới hạn đính kèm của Freshdesk -> chỉ gửi link ghi âm trong nội dung note
            $isAttachable = true;
            if ($conversion) {
                $oggSize = filesize($conversion['path']);
                if ($oggSize > self::FRESHDESK_ATTACHMENT_MAX_BYTES) {
                    $isAttachable = false;
                    \Log::warning("[CallTicket] File ghi âm {$conversion['filename']} ({$oggSize} bytes) vượt giới hạn đính kèm Freshdesk ".self::FRESHDESK_ATTACHMENT_MAX_BYTES." bytes -> chỉ gửi link ghi âm cho ticket #{$ticketId}.");
                    $noteHtml .= '<p style="margin: 6px 0 0 0; font-size: 12px; color: #64748b;">File ghi âm vượt 20MB nên không đính kèm, vui lòng nghe/tải qua link.</p>';
                }
            }

            $authHeader = 'Basic '.base64_encode(trim($apiKey).':X');
            $requestUrl = "https://{$domain}/api/v2/tickets/{$ticketId}/notes";

            // 5. Nếu có OGG thành công -> Gửi Private Note kèm attachment OGG (multipart/form-data)
            if ($conversion && $isAttachable) {
                $headers = [
                    'accept: application/json',
                    "Authorization: {$authHeader}",
                ];

                $fields = [
                    'body' => $noteHtml,
                    'private' => 'true',
                    'attachments[]' => curl_file_create(
                        $conversion['path'],
                        $conversion['mime_type'] ?? 'audio/ogg',
                        $conversion['filename'] ?? $converter->oggFilename($uniqueId)
                    ),
                ];

                $res = $this->executeMultipartCurl($requestUrl, $fields, $headers);
            } else {
                // Không có OGG / SoX lỗi / OGG vượt 20MB -> Gửi Private Note chỉ chứa nội dung cuộc gọi (kèm link nếu có) dạng JSON
                $headers = [
                    'accept: application/json',
                    'Content-Type: application/json',
                    "Authorization: {$authHeader}",
                ];

                $res = $this->executeCurl(
                    $requestUrl,
                    'POST',
                    json_encode([
                        'body' => $noteHtml,
                        'private' => true,
                    ]),
                    $headers
                );
            }

            // 6. Nếu Freshdesk trả 200/201, lưu note ID
            if (isset($res['code']) && ($res['code'] == 200 || $res['code'] == 201) && isset($res['data']['id'])) {
                $noteType = ($conversion && $isAttachable)
                    ? 'kèm attachment OGG'
                    : ($conversion ? 'chỉ link ghi âm (OGG vượt 20MB)' : 'không kèm file đính kèm (thông tin cuộc gọi)');
                \Log::info("[CallTicket] Đã upload Private Note ({$noteType}) thành công cho ticket #{$ticketId}, noteId={$res['data']['id']}");
                $this->lastRecordingAttachment = $conversion ? ($isAttachable ? 'attached' : 'link_only') : 'none';

                return (string) $res['data']['id'];
            }

            \Log::warning("[CallTicket] Upload Private Note thất bại ticket {$ticketId}: ".PhoneMask::scrub((string) json_encode($res)));

            return null;
        } catch (\Exception $e) {
            \Log::warning("[CallTicket] Không thể thêm recording note vào ticket {$ticketId}: ".PhoneMask::scrub($e->getMessage()));

            return null;
        } finally {
            if (! empty($tempFiles)) {
                $converter->cleanup($tempFiles);
            }
        }
    }

    /**
     * Hàm lõi xử lý nghiệp vụ cuộc gọi nhỡ Inbound:
     * - Chống trùng lặp (Idempotency theo call_uniqueid)
     * - R1.1: Bộ lọc Blacklist (customer_blacklist) -> Bỏ qua tạo Ticket nếu is_blacklist = 1
     * - R1.2: Throttle Cooldown 15 phút -> Không tạo Ticket mới, cập nhật số lần nháy máy vào Ticket hiện tại
     * - R2: Tự động tạo Ticket độc lập vào nhóm L1 CSKH (DEC-08) và lưu vào call_ticket_associations
     */
    /**
     * Có cuộc gọi được nghe máy với số khách trong khoảng [$fromTs, $toTs) không (gọi lại khách nghe / khách gọi vào được trả lời)
     * So số theo 9 chữ số cuối như Báo cáo #6 (CallReportService::phoneKey); chỉ tính khi có người thật nghe máy, khách nghe IVR / nhạc chờ
     * rồi cúp không phải là đã liên hệ (QueueCallEvidence::isAnsweredByPerson)
     * Lỗi đọc CDR: coi như chưa liên hệ (giữ cách gộp Ticket như trước)
     *
     * @param  string  $phone
     * @param  int  $fromTs
     * @param  int  $toTs
     * @return bool
     */
    private function hasAnsweredContactBetween($phone, $fromTs, $toTs, int $tenantId)
    {
        $phoneKey = CallReportService::phoneKey($phone);
        if ($phoneKey === '' || ! $fromTs || ! $toTs || $fromTs >= $toTs) {
            return false;
        }
        try {
            $query = \DB::connection('asteriskcdrdb')->table('cdr')
                ->where('calldate', '>=', date('Y-m-d H:i:s', $fromTs))
                ->where('calldate', '<', date('Y-m-d H:i:s', $toTs))
                ->where('disposition', 'ANSWERED')
                ->where('billsec', '>', 0)
                ->where(function ($q) use ($phoneKey) {
                    $q->where('src', 'like', '%'.$phoneKey)->orWhere('dst', 'like', '%'.$phoneKey);
                });
            $answeredLegs = $query->get()->filter(static fn (object $leg): bool => QueueCallEvidence::isAnsweredByPerson($leg));
            // Hệ thống chỉ có một tenant: mọi cuộc gọi trên tổng đài là của tenant đó, không cần so số
            if ($answeredLegs->isEmpty() || MissedCallTenantResolver::onlyTenant() === $tenantId) {
                return $answeredLegs->isNotEmpty();
            }

            // Chỉ tính cuộc gọi có chặng thuộc tenant (máy nhánh, hàng đợi, hotline, DID): cuộc gọi của tenant khác tới cùng số
            // không phải là đã liên hệ khách của tenant này (finding N4)
            $numbers = $this->tenantPhoneNumbers($tenantId);
            foreach ($answeredLegs as $leg) {
                if ($this->legBelongsToNumbers($leg, $numbers)) {
                    return true;
                }
            }

            return false;
        } catch (\Exception $e) {
            \Log::warning("[hasAnsweredContactBetween] Lỗi đọc CDR kiểm tra liên hệ với ".PhoneMask::mask((string) $phone).': '.PhoneMask::scrub($e->getMessage()));

            return false;
        }
    }

    /**
     * Xử lý một cuộc nhỡ, mỗi cuộc chỉ một tiến trình tại một thời điểm (finding N5): hai lượt cron chồng nhau
     * hoặc cron cùng API handle-missed-call không được cùng tạo Ticket cho một cuộc gọi.
     * Công tắc quay lui: CTI_MISSED_CALL_GUARD=false (bỏ khóa và bước kiểm tra Ticket đã tạo trước đó).
     *
     * @param  int  $tenantId  tenant sở hữu cuộc gọi, bắt buộc (finding N4): API lấy từ token, cron lấy theo hàng đợi / hotline
     */
    public function processMissedCallLogic(int $tenantId, $uniqueId, $phone, $queue = 'CSKH', $reason = 'ABANDON', $callTime = null)
    {
        if (! config('app.missed_call_guard', true) || empty($uniqueId) || empty($phone)) {
            return $this->processMissedCallUnlocked($tenantId, $uniqueId, $phone, $queue, $reason, $callTime);
        }

        if (! MissedCallLock::acquire($tenantId, (string) $uniqueId)) {
            \Log::info("[processMissedCallLogic] Cuộc {$uniqueId} đang được tiến trình khác xử lý, bỏ qua lượt này");

            return [
                'success' => true,
                'code' => 200,
                'is_locked' => true,
                'message' => "Cuộc gọi {$uniqueId} đang được xử lý, bỏ qua lượt này.",
            ];
        }

        try {
            return $this->processMissedCallUnlocked($tenantId, $uniqueId, $phone, $queue, $reason, $callTime);
        } finally {
            MissedCallLock::release($tenantId, (string) $uniqueId);
        }
    }

    /**
     * Cuộc gọi không phải cuộc nhỡ cần Ticket: đã có người thật nghe máy, hoặc khách cúp máy trong IVR / thông báo ghi âm
     * (tổng đài nhấc máy nhưng chưa tới hàng đợi, DEV-02). Trả null khi vẫn là cuộc nhỡ hoặc không đọc được CDR.
     *
     * @return array<string, mixed>|null
     */
    private function notMissedCallResult(string $uniqueId): ?array
    {
        try {
            $cdr = \DB::connection('asteriskcdrdb')->table('cdr');
            $linkedId = (string) ((clone $cdr)->where('uniqueid', $uniqueId)->value('linkedid') ?: $uniqueId);
            $searchIds = array_values(array_unique([$uniqueId, $linkedId]));
            $answeredLegs = (clone $cdr)
                ->where(fn ($q) => $q->whereIn('linkedid', $searchIds)->orWhereIn('uniqueid', $searchIds))
                ->where('disposition', 'ANSWERED')
                ->where('billsec', '>', 0)
                ->get(['lastapp', 'dstchannel', 'disposition', 'billsec']);
        } catch (\Exception $e) {
            \Log::warning('[processMissedCallLogic] Lỗi kiểm tra cuộc gọi đã nhấc máy từ CDR: '.PhoneMask::scrub($e->getMessage()));

            return null;
        }
        if ($answeredLegs->isEmpty()) {
            return null;
        }

        $evidence = QueueCallEvidence::fromQueueLogOrEmpty($searchIds);
        $isConnected = in_array(true, array_column($evidence, 'is_connected'), true);
        if ($isConnected || $answeredLegs->contains(static fn (object $leg): bool => QueueCallEvidence::isAnsweredByPerson($leg))) {
            return [
                'success' => true,
                'code' => 200,
                'is_answered' => true,
                'message' => "Cuộc gọi {$uniqueId} (linkedid: {$linkedId}) đã có máy nhánh nhấc máy trả lời, bỏ qua không tạo Ticket cuộc gọi nhỡ.",
            ];
        }
        if ($evidence !== [] || $answeredLegs->contains(static fn (object $leg): bool => QueueCallEvidence::isQueueLeg($leg))) {
            return null;
        }

        return [
            'success' => true,
            'code' => 200,
            'is_not_queued' => true,
            'message' => "Cuộc gọi {$uniqueId} kết thúc khi chưa vào hàng đợi, bỏ qua không tạo Ticket cuộc gọi nhỡ.",
        ];
    }

    private function processMissedCallUnlocked(int $tenantId, $uniqueId, $phone, $queue, $reason, $callTime)
    {
        if (empty($uniqueId) || empty($phone)) {
            return [
                'success' => false,
                'code' => 406,
                'message' => self::INVALID_REQUEST,
            ];
        }

        $uniqueId = trim($uniqueId);
        $phone = trim($phone);
        // Gộp cuộc nhỡ theo ca trực của tenant (MissedTicketMergePolicy)
        $shifts = \App\Services\ReportShifts::load($tenantId);
        $callTimestamp = (! empty($callTime) && strtotime($callTime)) ? strtotime($callTime) : time();
        $callTime = date('Y-m-d H:i:s', $callTimestamp);
        $cleanDigits = preg_replace('/[^0-9]/', '', $phone);

        // 0. Chặn sinh vé nhỡ giả: cuộc gọi đã có người nghe, hoặc khách cúp máy khi chưa vào hàng đợi
        $skipped = $this->notMissedCallResult($uniqueId);
        if ($skipped !== null) {
            return $skipped;
        }

        // 1. Chống trùng lặp (Idempotency theo call_uniqueid)
        // Finding A4: cùng mã cuộc gọi có thể có liên kết ở tenant khác; lệnh chạy nền không có token nên lọc tenant tường minh
        $existing = CallTicketAssociation::where('call_uniqueid', $uniqueId)
            ->where('tenant_id', $tenantId)
            ->first();
        if ($existing) {
            // Chuẩn hóa created_at theo đúng calldate thực tế của cuộc gọi nếu chưa khớp
            if (! empty($callTime) && (string) $existing->created_at != $callTime) {
                CallTicketAssociation::where('id', $existing->id)->update(['created_at' => $callTime]);
                $existing->created_at = $callTime;
            }

            if (! empty($existing->ticket_id)) {
                // Kiểm tra Ticket này có bị gán nhầm cuộc nhỡ của ca trực khác không (lỗi gộp cũ)
                $firstCall = CallTicketAssociation::where('ticket_id', $existing->ticket_id)
                    ->where('tenant_id', $tenantId)
                    ->where('is_missed_call', 1)
                    ->orderBy('created_at', 'asc')
                    ->first();

                $isMismatchedTime = false;
                if ($firstCall && $firstCall->call_uniqueid !== $uniqueId) {
                    $firstTimestamp = null;
                    if (! empty($firstCall->ticket_subject) && preg_match('/(\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2})/', $firstCall->ticket_subject, $mTime)) {
                        $firstTimestamp = strtotime($mTime[1]);
                    }
                    if (! $firstTimestamp) {
                        $firstTimestamp = strtotime((string) $firstCall->created_at);
                    }
                    $thisTimestamp = strtotime($callTime);
                    if ($firstTimestamp && $thisTimestamp && ! \App\Services\MissedTicketMergePolicy::inSameShift($shifts, (int) $firstTimestamp, (int) $thisTimestamp)) {
                        $isMismatchedTime = true;
                    }
                }

                if (! $isMismatchedTime) {
                    return [
                        'success' => true,
                        'code' => 200,
                        'message' => 'Cuộc gọi nhỡ này đã được tạo Ticket trước đó.',
                        'data' => $existing,
                    ];
                }
                // Nếu bị gán nhầm vào Ticket của ca trực khác, xóa ticket_id cũ để tạo Ticket mới độc lập bên dưới
                $existing->ticket_id = null;
                $existing->save();
            }
            if ($existing->missed_reason === 'BLACKLIST_BLOCKED') {
                return [
                    'success' => true,
                    'code' => 200,
                    'is_blacklisted' => true,
                    'message' => "Số điện thoại {$phone} thuộc danh sách Blacklist chặn cuộc gọi rác, hệ thống bỏ qua không tạo Ticket.",
                    'data' => $existing,
                ];
            }
        }

        // 2. R1.1: Kiểm tra Blacklist trong CSDL customer_blacklist
        $isBlacklisted = false;
        try {
            $isBlacklisted = CustomerBlacklist::where(function ($q) {
                $q->where('is_blacklist', 1)
                    ->orWhereNull('is_blacklist');
            })
                ->where('groupId', $tenantId)
                ->where('phone', $phone)
                ->exists();
        } catch (\Exception $e) {
            \Log::warning('[handleMissedCall] Lỗi kiểm tra customer_blacklist: '.PhoneMask::scrub($e->getMessage()));
        }

        if ($isBlacklisted) {
            // Lưu bản ghi liên kết ghi nhận bị chặn blacklist, không gọi Freshdesk API tạo Ticket
            $record = CallTicketAssociation::updateOrCreate(
                ['tenant_id' => $tenantId, 'call_uniqueid' => $uniqueId],
                [
                    'ticket_id' => null,
                    'ticket_subject' => "[Bị chặn Blacklist] Số rác {$phone}",
                    'customer_phone' => $phone,
                    'direction' => 'inbound',
                    'duration_seconds' => 0,
                    'is_missed_call' => 1,
                    'missed_reason' => 'BLACKLIST_BLOCKED',
                    'status' => 'unassigned',
                    'created_at' => $callTime,
                ]
            );

            return [
                'success' => true,
                'code' => 200,
                'is_blacklisted' => true,
                'message' => "Số điện thoại {$phone} thuộc danh sách Blacklist chặn cuộc gọi rác, hệ thống bỏ qua không tạo Ticket.",
                'data' => $record,
            ];
        }

        $creds = $this->getFreshdeskCredentials(null, $tenantId);
        $domain = $creds['domain'];
        $apiKey = $creds['api_key'];

        // 3. R1.2: Gộp vào Ticket nhỡ đang có của số này (MissedTicketMergePolicy: cùng ca trực, Ticket còn mở, chưa liên hệ được khách)
        // Tra cứu Ticket cuộc gọi nhỡ gần nhất trong 24 giờ trước (một ca không dài quá 24 giờ), dựa trên calldate thực tế
        $callTimestamp = strtotime($callTime);
        if (! $callTimestamp) {
            $callTimestamp = time();
        }
        $windowStart = date('Y-m-d H:i:s', $callTimestamp - \App\Services\ReportShifts::DAY_SECONDS);
        $windowEnd = date('Y-m-d H:i:s', $callTimestamp);

        $recentMissed = CallTicketAssociation::where('customer_phone', $phone)
            ->where('tenant_id', $tenantId)
            ->where('is_missed_call', 1)
            ->whereNotNull('ticket_id')
            ->where('ticket_id', '<>', '')
            ->where('call_uniqueid', '<>', $uniqueId)
            ->whereBetween('created_at', [$windowStart, $windowEnd])
            ->orderBy('created_at', 'desc')
            ->first();

        if ($recentMissed && ! empty($recentMissed->ticket_id)) {
            $existingTicketId = $recentMissed->ticket_id;

            // Kiểm tra mốc thời gian của cuộc gọi đầu tiên tạo ra Ticket này
            $firstCall = CallTicketAssociation::where('ticket_id', $existingTicketId)
                ->where('tenant_id', $tenantId)
                ->where('is_missed_call', 1)
                ->orderBy('created_at', 'asc')
                ->first();

            // Ticket thuộc ca trực khác (tính theo cuộc nhỡ đầu tiên của Ticket): ca mới tạo Ticket mới
            $isTicketExpired = false;
            if ($firstCall) {
                $firstTimestamp = null;
                if (! empty($firstCall->ticket_subject) && preg_match('/(\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2})/', $firstCall->ticket_subject, $mTime)) {
                    $firstTimestamp = strtotime($mTime[1]);
                }
                if (! $firstTimestamp) {
                    $firstTimestamp = strtotime((string) $firstCall->created_at);
                }
                if ($firstTimestamp && ! \App\Services\MissedTicketMergePolicy::inSameShift($shifts, (int) $firstTimestamp, (int) $callTimestamp)) {
                    $isTicketExpired = true;
                }
            }

            // Từ cuộc nhỡ đầu tiên của Ticket đã liên hệ được với khách (gọi lại khách nghe / khách gọi vào được trả lời)
            // -> Ticket cũ đã được xử lý, cuộc nhỡ này là lần liên hệ mới: tạo Ticket mới, không gộp
            $sinceTimestamp = ($firstCall && ! empty($firstTimestamp)) ? $firstTimestamp : strtotime((string) $recentMissed->created_at);
            $wasContacted = ! $isTicketExpired && $this->hasAnsweredContactBetween($phone, $sinceTimestamp, $callTimestamp, $tenantId);
            if ($wasContacted) {
                \Log::info('[processMissedCallLogic] Số '.PhoneMask::mask((string) $phone)." đã được liên hệ sau cuộc nhỡ đầu tiên của Ticket #{$existingTicketId} -> tạo Ticket nhỡ mới cho cuộc {$uniqueId}");
            }

            // Ticket còn mở trên Freshdesk mới gộp (Agent đã đóng / Resolved thì cuộc nhỡ mới là việc mới); chỉ hỏi khi 2 điều kiện kia đã đúng
            $ticketStatus = (! $isTicketExpired && ! $wasContacted) ? $this->freshdeskTicketStatus($domain, $apiKey, (string) $existingTicketId) : null;
            $shouldMerge = \App\Services\MissedTicketMergePolicy::shouldMerge(! $isTicketExpired, $ticketStatus, $wasContacted);
            if (! $isTicketExpired && ! $wasContacted && ! $shouldMerge) {
                \Log::info("[processMissedCallLogic] Ticket nhỡ #{$existingTicketId} của số ".PhoneMask::mask((string) $phone).' không còn mở (trạng thái: '.($ticketStatus ?? 'không hỏi được').") -> tạo Ticket nhỡ mới cho cuộc {$uniqueId}");
            }

            if ($shouldMerge) {
                // Đếm số lần nháy máy liên tục đã ghi nhận cho Ticket này (bao gồm cuộc gọi hiện tại)
                $missedCount = CallTicketAssociation::where('ticket_id', $existingTicketId)
                    ->where('tenant_id', $tenantId)
                    ->where('is_missed_call', 1)
                    ->count() + 1;
                $newSubject = "{$missedCount} cuộc gọi nhỡ từ {$phone}";

                // Cập nhật Freshdesk Ticket: Chỉ đổi tiêu đề subject (không tạo Private Note để tránh làm rối ticket)
                if (! empty($domain) && ! empty($apiKey)) {
                    try {
                        $authHeader = 'Basic '.base64_encode(trim($apiKey).':X');
                        $headers = [
                            'accept: application/json',
                            'content-type: application/json; charset=utf-8',
                            "Authorization: {$authHeader}",
                        ];

                        // Cập nhật subject Freshdesk Ticket thành "N cuộc gọi nhỡ từ {phone}"
                        $updateTicketUrl = "https://{$domain}/api/v2/tickets/{$existingTicketId}";
                        $updateRes = $this->executeCurl($updateTicketUrl, 'PUT', json_encode([
                            'subject' => $newSubject,
                        ]), $headers);

                        if (! isset($updateRes['code']) || ($updateRes['code'] != 200 && $updateRes['code'] != 201)) {
                            \Log::warning("[handleMissedCall] Cập nhật subject ticket {$existingTicketId} thất bại: ".PhoneMask::scrub((string) json_encode($updateRes)));
                        } elseif (is_array($updateRes['data'] ?? null)) {
                            \App\Services\Freshdesk\FreshdeskMirror::applyTicket($tenantId, $updateRes['data']);
                        }
                    } catch (\Exception $exUpdate) {
                        \Log::warning("[handleMissedCall] Không thể cập nhật ticket {$existingTicketId}: ".PhoneMask::scrub($exUpdate->getMessage()));
                    }
                }

                // Gán cuộc gọi mới vào chính ticket hiện tại, cập nhật ticket_subject mới
                $record = CallTicketAssociation::updateOrCreate(
                    ['tenant_id' => $tenantId, 'call_uniqueid' => $uniqueId],
                    [
                        'ticket_id' => (string) $existingTicketId,
                        'ticket_subject' => $newSubject,
                        'customer_phone' => $phone,
                        'direction' => 'inbound',
                        'duration_seconds' => 0,
                        'is_missed_call' => 1,
                        'missed_reason' => $reason,
                        'status' => 'assigned',
                        'created_at' => $callTime,
                    ]
                );

                // Đồng bộ ticket_subject mới cho toàn bộ các cuộc gọi đã gán vào ticket này (mã Ticket chỉ duy nhất trong một Freshdesk)
                CallTicketAssociation::where('ticket_id', (string) $existingTicketId)
                    ->where('tenant_id', $tenantId)
                    ->update(['ticket_subject' => $newSubject]);

                return [
                    'success' => true,
                    'code' => 200,
                    'throttled' => true,
                    'message' => "Số điện thoại {$phone} đã có Ticket nhỡ #{$existingTicketId} đang mở trong cùng ca trực. Đã cập nhật tiêu đề ('{$newSubject}') vào Ticket.",
                    'ticket_id' => $existingTicketId,
                    'ticket_subject' => $newSubject,
                    'missed_count' => $missedCount,
                    'data' => $record,
                ];
            }
        }

        // 4. R2: Tự động Tạo Ticket Cuộc gọi nhỡ Độc lập (DEC-08). Không gửi group_id: Freshdesk của tenant tự gán nhóm L1 mặc định
        $subject = "1 cuộc gọi nhỡ từ {$phone}";
        // Mã cuộc gọi ghi trong mô tả: dùng để nhận ra Ticket đã tạo ở lần thử trước (N5), Agent cũng tra được cuộc gọi gốc
        $description = "<p>Cuộc gọi nhỡ từ số <b>{$phone}</b> lúc {$callTime} (Hàng đợi: {$queue} - {$reason}).</p>"
            .'<p>Mã cuộc gọi: '.htmlspecialchars($uniqueId, ENT_QUOTES).'</p>';

        $ticketPayload = [
            'subject' => $subject,
            'description' => $description,
        ];

        // Chuẩn hóa người yêu cầu (Requester): Tra cứu Contact thật của khách trên Freshdesk theo số điện thoại
        $contactId = null;
        $contactName = null;
        if (! empty($domain) && ! empty($apiKey)) {
            $contactRes = $this->resolveOrCreateFreshdeskContact($domain, $apiKey, $phone);
            if (isset($contactRes['status']) && $contactRes['status'] === 'resolved' && ! empty($contactRes['contact']['id'])) {
                $contactId = (int) $contactRes['contact']['id'];
                $contactName = $contactRes['contact']['name'] ?? null;
                $ticketPayload['requester_id'] = $contactId;
            }
        }

        if (empty($ticketPayload['requester_id'])) {
            $ticketPayload['name'] = $phone;
            $fdPhone = (! empty($cleanDigits) ? ((substr(trim($phone), 0, 1) === '+' ? '+' : '').$cleanDigits) : null);
            if (! empty($fdPhone)) {
                $ticketPayload['phone'] = $fdPhone;
            }
            $ticketPayload['email'] = ($cleanDigits ?: 'caller').'@guest.callcenter.vn';
        }

        $newTicketId = null;
        $retryAfter = 0;
        $failureDetail = \App\Services\PbxAdmin\TenantConfigService::FRESHDESK_MISSING;
        if (! empty($domain) && ! empty($apiKey)) {
            $authHeader = 'Basic '.base64_encode(trim($apiKey).':X');
            $requestUrl = "https://{$domain}/api/v2/tickets";
            $headers = [
                'accept: application/json',
                'content-type: application/json; charset=utf-8',
                "Authorization: {$authHeader}",
            ];

            // Lần thử lại: lần trước có thể đã tạo Ticket nhưng không nhận được phản hồi (timeout); tìm trước khi tạo thêm (N5)
            $createdEarlier = ($existing && empty($existing->ticket_id) && config('app.missed_call_guard', true))
                ? $this->findTicketCreatedForCall($domain, $apiKey, $contactId, (string) ($ticketPayload['email'] ?? ''), $uniqueId, $callTimestamp)
                : null;

            if ($createdEarlier !== null) {
                \Log::warning("[processMissedCallLogic] Cuộc {$uniqueId} đã có Ticket #{$createdEarlier} từ lần thử trước, không tạo thêm");
                $res = ['code' => 200, 'data' => ['id' => $createdEarlier]];
            } else {
                $res = $this->executeCurl($requestUrl, 'POST', json_encode($ticketPayload), $headers);
            }
            $newTicketId = ($res && isset($res['data']['id'])) ? $res['data']['id'] : null;
            if (! $newTicketId) {
                \Log::warning('[handleMissedCall] Tạo vé Freshdesk thất bại: '.PhoneMask::scrub((string) json_encode($res)).' | Payload: '.PhoneMask::scrub((string) json_encode($ticketPayload)));
                // Freshdesk có thể nhắc lại số khách trong câu lỗi; chi tiết này được cron in ra, ghi log và lưu vào missed_ticket_error (N11)
                $failureDetail = PhoneMask::scrub(self::describeFreshdeskFailure($res));
                // Freshdesk giới hạn (429): lệnh thử lại hoãn theo Retry-After và không tính lần thử
                $retryAfter = ((int) ($res['code'] ?? 0) === 429) ? (int) ($res['retry_after'] ?? 0) : 0;
            } elseif ($createdEarlier === null) {
                \App\Services\Freshdesk\FreshdeskMirror::applyTicket($tenantId, (array) $res['data']);
            }
        }

        $record = CallTicketAssociation::updateOrCreate(
            ['tenant_id' => $tenantId, 'call_uniqueid' => $uniqueId],
            [
                'ticket_id' => $newTicketId ? (string) $newTicketId : null,
                'ticket_subject' => $subject,
                'contact_id' => $contactId ? (string) $contactId : null,
                'contact_name' => $contactName,
                'customer_phone' => $phone,
                'direction' => 'inbound',
                'duration_seconds' => 0,
                'is_missed_call' => 1,
                'missed_reason' => $reason,
                'status' => $newTicketId ? 'assigned' : 'unassigned',
                'created_at' => $callTime,
            ]
        );

        return [
            'success' => true,
            'code' => 200,
            'message' => $newTicketId ? "Đã tạo Ticket cuộc gọi nhỡ #{$newTicketId} thành công" : 'Đã ghi nhận cuộc gọi nhỡ vào hệ thống',
            'ticket_id' => $newTicketId,
            'ticket_subject' => $subject,
            // Chưa tạo được Ticket: lệnh calls:sync-missed-tickets thử lại và ghi log cảnh báo (MissedTicketRetryTracker)
            'ticket_failed' => ! $newTicketId,
            'failure_detail' => $newTicketId ? null : $failureDetail,
            'retry_after' => $newTicketId ? 0 : $retryAfter,
            'data' => $record,
        ];
    }

    /**
     * Lý do Freshdesk từ chối tạo Ticket, ngắn gọn cho log cảnh báo (mã HTTP + mô tả, không gồm payload / số khách)
     */
    public static function describeFreshdeskFailure($res): string
    {
        if (! is_array($res)) {
            return 'Không nhận được phản hồi từ Freshdesk';
        }
        $code = $res['code'] ?? 0;
        $detail = '';
        if (! empty($res['error'])) {
            $detail = is_string($res['error']) ? $res['error'] : json_encode($res['error'], JSON_UNESCAPED_UNICODE);
        } elseif (is_array($res['data'] ?? null)) {
            $detail = (string) ($res['data']['description'] ?? $res['data']['message'] ?? '');
            if (! empty($res['data']['errors']) && is_array($res['data']['errors'])) {
                $fields = array_map(fn ($e) => is_array($e) ? (($e['field'] ?? '').' '.($e['message'] ?? '')) : (string) $e, $res['data']['errors']);
                $detail = trim($detail.' '.implode('; ', $fields));
            }
        }
        // 429 trước tiên: kết quả "đang chờ hết cờ 429" (rateLimitedResult) cũng có khóa error nhưng không phải lỗi mạng
        if ((int) $code === 429) {
            $label = 'Freshdesk quá hạn mức (429)';
        } elseif (! empty($res['error']) || $code <= 0) {
            // executeCurl: lỗi mạng / timeout trả code 500 kèm error (không phải mã HTTP thật của Freshdesk)
            $label = 'Không kết nối được Freshdesk';
        } else {
            $label = "HTTP {$code}";
        }

        return mb_substr(trim($label.($detail !== '' ? ': '.$detail : '')), 0, 300);
    }

    /**
     * 8. Tự động xử lý Cuộc gọi nhỡ (Missed Call)
     * Tạo vé Freshdesk, gán vào nhóm L1 CSKH theo Quyết định DEC-08
     */
    public function handleMissedCall(Request $request)
    {
        $uniqueId = $request->input('call_uniqueid');
        $phone = $request->input('customer_phone') ?: $request->input('phone');
        $queue = $request->input('queue', 'CSKH');
        $reason = $request->input('missed_reason', 'ABANDON');
        $callTime = $request->input('call_time', date('Y-m-d H:i:s'));

        if (empty($uniqueId) || empty($phone)) {
            return response(['code' => 406, 'message' => self::INVALID_REQUEST], 406);
        }

        $tenant = CurrentTenant::group();
        if (! $tenant) {
            return response(['code' => 401, 'message' => self::SESSION_INVALID], 401);
        }

        $result = $this->processMissedCallLogic((int) $tenant->id, $uniqueId, $phone, $queue, $reason, $callTime);

        return response($result, $result['code'] ?? 200);
    }

    /**
     * 9. Tải trực tiếp file ghi âm về máy người dùng (Force download với Content-Disposition: attachment)
     * Tương thích Laravel 5.4 & PHP 7.x/8.x
     */
    public function downloadRecording(Request $request)
    {
        $url = $request->query('url');
        $filename = $request->query('filename');

        if (empty($url)) {
            return response()->json(['code' => 400, 'message' => self::INVALID_REQUEST], 400);
        }
        if (! $this->isAllowedRecordingSource($url)) {
            return response()->json(['code' => 403, 'message' => self::RECORDING_UNAVAILABLE], 403);
        }

        // Xác định phần mở rộng thực tế từ URL (.ogg hoặc .wav)
        $urlPath = parse_url($url, PHP_URL_PATH);
        $urlExt = strtolower(pathinfo($urlPath, PATHINFO_EXTENSION));
        if (! in_array($urlExt, ['ogg', 'wav', 'gsm'])) {
            $urlExt = 'ogg';
        }

        // File OGG của CTI (recording-<uniqueid với "." đổi thành "_">-<mã kiểm tra>.ogg): kiểm tra cuộc gọi thuộc tenant (finding A3)
        $isCtiOgg = preg_match('/^recording-(\d+)_(\d+)(?:-[0-9a-f]+)?\.ogg$/', basename((string) $urlPath), $m) === 1;
        if ($isCtiOgg && ($denied = $this->recordingDeniedForTenant("{$m[1]}.{$m[2]}"))) {
            return $denied;
        }
        // history.view_own (finding T11): URL không phải file OGG của CTI thì không suy ra được cuộc gọi, không chứng minh là của mình
        if (! $isCtiOgg && $this->isOwnOnlyRecordingAccess()) {
            return response()->json(['code' => 403, 'message' => self::RECORDING_UNAVAILABLE], 403);
        }

        if (empty($filename)) {
            $filename = basename($urlPath) ?: ("recording.{$urlExt}");
        }
        $fileExt = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (empty($fileExt) || ! in_array($fileExt, ['ogg', 'wav', 'gsm'])) {
            $filename .= '.'.$urlExt;
            $fileExt = $urlExt;
        }

        $contentType = ($fileExt === 'ogg') ? 'audio/ogg' : 'audio/x-wav';

        // Nếu file nằm trực tiếp trên storage cục bộ, đọc trực tiếp để tối ưu tốc độ
        // (chỉ nhận đúng link nghe lại của app có mã kiểm tra, chống đọc file tuỳ ý qua "../")
        $localFullPath = $this->appRecordingPath((string) $url);
        if ($localFullPath !== null) {
            $content = file_get_contents($localFullPath);
        } else {
            // Tải nội dung âm thanh qua cURL chuẩn
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            // Không đi theo chuyển hướng: host trong danh sách cho phép có thể chuyển sang máy nội bộ (SSRF)
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_TIMEOUT, 60);
            $content = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($httpCode !== 200 || empty($content)) {
                \Log::warning("[DownloadRecording] Không thể tải file từ {$url}, code={$httpCode}, err={$err}");

                return response()->json(['code' => 404, 'message' => 'File ghi âm chưa sẵn sàng trên máy chủ'], 404);
            }
        }

        return response($content, 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="'.addslashes($filename).'"',
            'Content-Length' => strlen($content),
        ]);
    }

    /**
     * Chống SSRF (finding N1): chỉ tải file ghi âm từ host do người vận hành đặt: APP_URL, RECORDING_URL, CTI_RECORDING_HOSTS.
     * Ô "Máy chủ ghi âm" Admin tenant nhập không còn mở thêm host (bật CTI_RECORDING_TENANT_HOST=true để quay về hành vi cũ).
     */
    private function isAllowedRecordingSource($url)
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }

        return in_array($host, $this->allowedRecordingHosts(), true);
    }

    private function allowedRecordingHosts()
    {
        $hosts = (array) config('cti_auth.recording_hosts', []);
        $hosts[] = parse_url((string) config('app.url'), PHP_URL_HOST);
        $hosts[] = parse_url((string) config('app.recording_url'), PHP_URL_HOST);
        $hosts[] = app(RecordingStorage::class)->publicHost();
        if (config('cti_auth.recording_tenant_host')) {
            $tenant = CurrentTenant::group();
            if ($tenant && ! empty($tenant->recording_url)) {
                $hosts[] = parse_url((string) $tenant->recording_url, PHP_URL_HOST);
            }
        }

        return array_values(array_filter(array_map(function ($host) {
            return strtolower(trim((string) $host));
        }, $hosts)));
    }

    /**
     * File trên máy chủ ứng với link nghe lại của app (/uploads/recordings/<tên>); máy chủ không còn thì kéo về từ kho S3.
     * Trả null nếu không phải link của app hoặc không có file.
     */
    private function appRecordingPath(string $url): ?string
    {
        $urlPath = (string) parse_url($url, PHP_URL_PATH);
        $filename = basename($urlPath);
        if (! str_ends_with($urlPath, '/uploads/recordings/'.$filename) || preg_match(RecordingStorage::FILENAME_PATTERN, $filename) !== 1) {
            return null;
        }
        $path = (new RecordingConverter)->getStorageDir().DIRECTORY_SEPARATOR.$filename;
        $storage = app(RecordingStorage::class);
        if (! $storage->pullIfMissing($filename, $path)) {
            return null;
        }
        $storage->discardLocalCopyAfterUse($filename, $path);

        return $path;
    }

    /**
     * Kho S3 đã có file và lần nghe trước đã ghi thời lượng: trả link luôn, không kéo file về máy chủ.
     * Trả null khi chưa đủ thông tin, file trên kho đã khác lần nghe trước (được thay bằng bản đầy đủ hơn)
     * hoặc kho không truy cập được (đi tiếp luồng thường).
     *
     * @return array<string, mixed>|null
     */
    private function storedRecordingData(string $uniqueId, string $oggFilename): ?array
    {
        $meta = \Cache::get("rec_meta_v2_{$uniqueId}");
        $storage = app(RecordingStorage::class);
        if (! is_array($meta) || empty($meta['recording_duration_seconds']) || $storage->isLocal()) {
            return null;
        }
        try {
            $size = $storage->sizeOf($oggFilename);
            if ($size === null || $size !== ($meta['recording_file_size'] ?? null)) {
                return null;
            }
        } catch (\Throwable $e) {
            \Log::warning("[getCallRecording] Chưa kiểm tra được kho ghi âm cho cuộc gọi {$uniqueId}: ".$e->getMessage());

            return null;
        }

        return [
            'call_uniqueid' => $uniqueId,
            'recording_uniqueid' => $meta['recording_uniqueid'] ?? $uniqueId,
            'recording_url' => (new RecordingConverter)->getPublicUrl($oggFilename),
            'recording_duration_seconds' => $meta['recording_duration_seconds'],
            'mime_type' => 'audio/ogg',
        ];
    }

    /** Không có file OGG để trả: phân biệt cuộc gọi đã quá thời hạn lưu với lỗi chuyển đổi */
    private function recordingNotCreatedResponse(string $oggFilename): JsonResponse
    {
        if (app(RecordingStorage::class)->isExpired($oggFilename)) {
            return response()->json(['code' => 410, 'message' => self::RECORDING_EXPIRED], 410);
        }

        return response()->json(['code' => 500, 'message' => self::RECORDING_UNAVAILABLE], 500);
    }

    /**
     * Endpoint API nghe bản ghi âm OGG theo call_uniqueid
     * - Kiểm tra quyền truy cập tenant
     * - Tìm OGG có sẵn hoặc chuyển đổi từ CDR WAV
     * - Trả về JSON chứa URL OGG ổn định (hoặc stream trực tiếp nếu yêu cầu ?stream=1)
     */
    public function getCallRecording(Request $request, $callUniqueid)
    {
        try {
            $uniqueId = trim((string) $callUniqueid);
            if (empty($uniqueId) || $uniqueId === '--') {
                return response()->json(['code' => 400, 'message' => self::INVALID_REQUEST], 400);
            }
            if ($denied = $this->recordingDeniedForTenant($uniqueId)) {
                return $denied;
            }

            $converter = new RecordingConverter;
            $cdr = $this->findCdrRecord($uniqueId);
            $wavUrl = $this->buildWavUrlFromCdr($cdr);
            $recordingId = RecordingName::callId((string) $wavUrl) ?? $uniqueId;
            $oggFilename = $converter->oggFilename($recordingId);
            $persistentPath = $converter->getStorageDir().DIRECTORY_SEPARATOR.$oggFilename;

            $stored = $request->query('stream') == '1' ? null : $this->storedRecordingData($uniqueId, $oggFilename);
            if ($stored !== null) {
                return response()->json(['code' => 200, 'message' => 'Thành công', 'data' => $stored], 200);
            }

            // 1. Nếu OGG đã tồn tại và hợp lệ trên storage bền vững
            if (file_exists($persistentPath) && filesize($persistentPath) > 0 && $converter->verifyOggFormat($persistentPath)) {
                $publicUrl = $converter->getPublicUrl($oggFilename);
                $durationSec = $converter->getAudioDuration($persistentPath);
                $fileSize = filesize($persistentPath);

                $recUniqueId = ! empty($cdr->uniqueid) ? (string) $cdr->uniqueid : $uniqueId;
                $linkedId = ! empty($cdr->linkedid) ? (string) $cdr->linkedid : $uniqueId;

                // Cache metadata ghi âm (Mục 9)
                $recMeta = [
                    'recording_uniqueid' => $recUniqueId,
                    'linkedid' => $linkedId,
                    'recording_url' => $publicUrl,
                    'recording_duration_seconds' => $durationSec,
                    'recording_file_size' => $fileSize,
                    'recording_updated_at' => date('Y-m-d H:i:s'),
                ];
                \Cache::forever("rec_meta_v2_{$uniqueId}", $recMeta);
                if (! empty($recUniqueId) && $recUniqueId !== $uniqueId) {
                    \Cache::forever("rec_meta_v2_{$recUniqueId}", $recMeta);
                }

                // Cập nhật association nếu chưa có recording_url
                try {
                    $assoc = CallTicketAssociation::where('call_uniqueid', $uniqueId)->first();
                    if ($assoc && empty($assoc->recording_url)) {
                        $assoc->recording_url = $publicUrl;
                        $assoc->save();
                    }
                } catch (\Exception $e) {
                }

                if ($request->query('stream') == '1') {
                    return response()->file($persistentPath, [
                        'Content-Type' => 'audio/ogg',
                        'Accept-Ranges' => 'bytes',
                        'Content-Disposition' => "inline; filename=\"{$oggFilename}\"",
                    ]);
                }

                return response()->json([
                    'code' => 200,
                    'message' => 'Thành công',
                    'data' => [
                        'call_uniqueid' => $uniqueId,
                        'recording_uniqueid' => $recUniqueId,
                        'recording_url' => $publicUrl,
                        'recording_duration_seconds' => $durationSec,
                        'mime_type' => 'audio/ogg',
                    ],
                ], 200);
            }

            // 2. Nếu chưa có OGG, chuyển đổi từ WAV của dòng CDR
            if (! $cdr || empty($cdr->recordingfile)) {
                return response()->json([
                    'code' => 404,
                    'message' => 'Không tìm thấy bản ghi âm cho cuộc gọi này trên hệ thống tổng đài.',
                ], 404);
            }

            if (empty($wavUrl)) {
                return response()->json([
                    'code' => 404,
                    'message' => self::RECORDING_UNAVAILABLE,
                ], 404);
            }

            $conversion = $converter->convertToOgg($wavUrl, $recordingId);
            if (! $conversion || empty($conversion['url']) || ! file_exists($conversion['path']) || filesize($conversion['path']) === 0) {
                return $this->recordingNotCreatedResponse($oggFilename);
            }

            $durationSec = $conversion['duration_seconds'] ?? $converter->getAudioDuration($conversion['path']);
            $fileSize = file_exists($conversion['path']) ? filesize($conversion['path']) : 0;
            $recUniqueId = ! empty($cdr->uniqueid) ? (string) $cdr->uniqueid : $uniqueId;
            $linkedId = ! empty($cdr->linkedid) ? (string) $cdr->linkedid : $uniqueId;

            // Cache metadata ghi âm (Mục 9)
            $recMeta = [
                'recording_uniqueid' => $recUniqueId,
                'linkedid' => $linkedId,
                'recording_url' => $conversion['url'],
                'recording_duration_seconds' => $durationSec,
                'recording_file_size' => $fileSize,
                'recording_updated_at' => date('Y-m-d H:i:s'),
            ];
            \Cache::forever("rec_meta_v2_{$uniqueId}", $recMeta);
            if (! empty($recUniqueId) && $recUniqueId !== $uniqueId) {
                \Cache::forever("rec_meta_v2_{$recUniqueId}", $recMeta);
            }

            // Cập nhật association nếu có
            try {
                $assoc = CallTicketAssociation::where('call_uniqueid', $uniqueId)->first();
                if ($assoc) {
                    $assoc->recording_url = $conversion['url'];
                    $assoc->save();
                }
            } catch (\Exception $e) {
            }

            if ($request->query('stream') == '1') {
                return response()->file($conversion['path'], [
                    'Content-Type' => 'audio/ogg',
                    'Accept-Ranges' => 'bytes',
                    'Content-Disposition' => "inline; filename=\"{$oggFilename}\"",
                ]);
            }

            return response()->json([
                'code' => 200,
                'message' => 'Thành công',
                'data' => [
                    'call_uniqueid' => $uniqueId,
                    'recording_uniqueid' => $recUniqueId,
                    'recording_url' => $conversion['url'],
                    'recording_duration_seconds' => $durationSec,
                    'mime_type' => 'audio/ogg',
                ],
            ], 200);
        } catch (\Throwable $e) {
            \Log::error('[getCallRecording] Lỗi: '.$e->getMessage()."\n".$e->getTraceAsString());

            return response()->json([
                'code' => 500,
                'message' => self::RECORDING_UNAVAILABLE,
            ], 500);
        }
    }

    /**
     * Endpoint API tải bản ghi âm chuẩn hóa OGG theo call_uniqueid
     * Chỉ cho phép tải OGG theo mã cuộc gọi, không cho phép truyền URL tùy ý
     */
    public function downloadCallRecording(Request $request, $callUniqueid)
    {
        try {
            $uniqueId = trim((string) $callUniqueid);
            if (empty($uniqueId) || $uniqueId === '--') {
                return response()->json(['code' => 400, 'message' => self::INVALID_REQUEST], 400);
            }
            if ($denied = $this->recordingDeniedForTenant($uniqueId)) {
                return $denied;
            }

            $converter = new RecordingConverter;
            $cdr = $this->findCdrRecord($uniqueId);
            $wavUrl = $this->buildWavUrlFromCdr($cdr);
            $recordingId = RecordingName::callId((string) $wavUrl) ?? $uniqueId;
            $oggFilename = $converter->oggFilename($recordingId);
            $persistentPath = $converter->getStorageDir().DIRECTORY_SEPARATOR.$oggFilename;

            // 1. Nếu OGG đã có sẵn
            if (file_exists($persistentPath) && filesize($persistentPath) > 0 && $converter->verifyOggFormat($persistentPath)) {
                return response()->download($persistentPath, $oggFilename, [
                    'Content-Type' => 'audio/ogg',
                ]);
            }

            // 2. Nếu chưa có, chuyển đổi từ WAV của dòng CDR
            if (! $cdr || empty($cdr->recordingfile)) {
                return response()->json([
                    'code' => 404,
                    'message' => 'Không tìm thấy file ghi âm cho cuộc gọi này.',
                ], 404);
            }

            if (empty($wavUrl)) {
                return response()->json([
                    'code' => 404,
                    'message' => self::RECORDING_UNAVAILABLE,
                ], 404);
            }

            $conversion = $converter->convertToOgg($wavUrl, $recordingId);
            if (! $conversion || empty($conversion['path']) || ! file_exists($conversion['path'])) {
                return $this->recordingNotCreatedResponse($oggFilename);
            }

            return response()->download($conversion['path'], $oggFilename, [
                'Content-Type' => 'audio/ogg',
            ]);
        } catch (\Throwable $e) {
            \Log::error('[downloadCallRecording] Lỗi: '.$e->getMessage()."\n".$e->getTraceAsString());

            return response()->json([
                'code' => 500,
                'message' => self::RECORDING_UNAVAILABLE,
            ], 500);
        }
    }

    /**
     * 10. Lấy toàn bộ danh mục Vai trò CTI và ma trận quyền permissions
     * Phục vụ đổ dữ liệu động 100% lên giao diện Tab 4 (Tuân thủ Quy tắc 5 AGENTS.md)
     */
    public function getCtiRoles(Request $request)
    {
        try {
            // Ma trận quyền của tenant đang đăng nhập (dòng riêng nếu Admin đã sửa, không thì mặc định) - finding A5
            $roles = CtiRole::listForTenant((int) $request->input('groupId'));
            if ($roles->isEmpty()) {
                $roles = [
                    [
                        'role_code' => 'cti_admin',
                        'role_name' => 'Admin',
                        'description' => 'Toàn quyền cấu hình máy nhánh, phân bổ vai trò, ma trận quyền và quản trị toàn bộ hệ thống tổng đài',
                        'permissions' => CtiPermissions::DEFAULTS['cti_admin'],
                    ],
                    [
                        'role_code' => 'cti_supervisor',
                        'role_name' => 'Supervisor',
                        'description' => 'Theo dõi giám sát trực tiếp Wallboard, tra cứu lịch sử, xem báo cáo hiệu suất và xem cấu hình máy nhánh',
                        'permissions' => CtiPermissions::DEFAULTS['cti_supervisor'],
                    ],
                    [
                        'role_code' => 'cti_agent',
                        'role_name' => 'Agent',
                        'description' => 'Tác nghiệp đàm thoại trên CTI Softphone WebRTC và màn hình chi tiết Ticket (Không truy cập Portal quản trị)',
                        'permissions' => CtiPermissions::DEFAULTS['cti_agent'],
                    ],
                ];
            }

            return response()->json([
                'code' => 200,
                'message' => 'Lấy danh mục vai trò CTI thành công',
                'data' => $roles,
            ], 200);
        } catch (\Exception $e) {
            \Log::error('[getCtiRoles] Lỗi: '.$e->getMessage());

            return response()->json(['code' => 500, 'message' => 'Không tải được danh mục vai trò. Vui lòng thử lại.'], 500);
        }
    }

    /**
     * 11. Cập nhật ma trận quyền permissions cho 1 Vai trò CTI
     */
    public function updateCtiRolePermissions(Request $request)
    {
        $roleCode = (string) $request->input('role_code');
        $permissions = $request->input('permissions');

        if (! CtiRole::isValidCode($roleCode) || ! is_array($permissions)) {
            return response()->json(['code' => 400, 'message' => self::INVALID_REQUEST], 400);
        }

        try {
            // Chỉ sửa ma trận của tenant đang đăng nhập: chưa có dòng riêng thì tạo từ dòng mặc định (finding A5)
            $tenantId = (int) $request->input('groupId');
            $base = CtiRole::findForTenant($tenantId, $roleCode);
            if (! $base) {
                return response()->json(['code' => 404, 'message' => "Không tìm thấy vai trò {$roleCode}"], 404);
            }

            $role = (int) $base->tenant_id === $tenantId ? $base : new CtiRole([
                'tenant_id' => $tenantId,
                'role_code' => $roleCode,
                'role_name' => $base->role_name,
                'description' => $base->description,
            ]);
            $role->permissions = array_values($permissions);
            $role->save();
            \Cache::forget(CtiRole::permissionsCacheKey($tenantId, $roleCode));

            return response()->json([
                'code' => 200,
                'message' => "Đã cập nhật quyền cho vai trò {$role->role_name} thành công",
                'data' => $role,
            ], 200);
        } catch (\Exception $e) {
            \Log::error('[updateCtiRolePermissions] Lỗi: '.$e->getMessage());

            return response()->json(['code' => 500, 'message' => 'Không lưu được phân quyền. Vui lòng thử lại.'], 500);
        }
    }

    /**
     * 12. Lấy quyền CTI của Agent đang đăng nhập dựa trên email hoặc userId
     * Phục vụ cấm view và ẩn các tính năng trên Frontend App
     */
    public function getMyCtiPermissions(Request $request)
    {
        // Người dùng lấy từ token (không tin email/userId trong body). Chỉ khi tắt xác thực (rollback, không có token)
        // mới tra theo body như cũ, và vẫn giới hạn trong tenant của request.
        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);
        $email = $request->input('email');
        $userId = $request->input('userId');

        if (! isset($claims['sub']) && empty($email) && empty($userId)) {
            return response()->json(['code' => 400, 'message' => self::INVALID_REQUEST], 400);
        }

        try {
            $tenantId = (int) $request->input('groupId');
            $query = FreshdeskConfig::query()->when($tenantId > 0, fn ($q) => $q->where('groupId', $tenantId));
            if (isset($claims['sub'])) {
                $query->where('id', (int) $claims['sub']);
            } elseif (! empty($email)) {
                $query->where('fd_email', $email);
            } else {
                $query->where('fd_userId', $userId);
            }

            $config = $query->first();
            $roleCode = $config ? CtiUserRole::roleOf((int) $config->groupId, (string) $config->fd_userId) : 'cti_agent';

            $role = CtiRole::findForTenant($config ? (int) $config->groupId : $tenantId, (string) $roleCode);
            $permissions = ($role && is_array($role->permissions)) ? $role->permissions : [];
            if (empty($permissions)) {
                if ($roleCode === 'cti_admin') {
                    $permissions = ['app.cti_softphone', 'app.ticket_top_nav', 'tab.monitoring', 'tab.history', 'tab.reports', 'tab.settings', 'tab.settings_view', 'monitoring.view', 'reports.view', 'admin.manage_users'];
                } elseif ($roleCode === 'cti_supervisor') {
                    $permissions = ['app.cti_softphone', 'app.ticket_top_nav', 'tab.monitoring', 'tab.history', 'tab.reports', 'tab.settings_view', 'monitoring.view', 'reports.view'];
                } else {
                    $permissions = ['app.cti_softphone', 'app.ticket_top_nav'];
                }
            }
            $roleName = $role ? $role->role_name : ($roleCode === 'cti_admin' ? 'Admin' : ($roleCode === 'cti_supervisor' ? 'Supervisor' : 'Agent'));

            return response()->json([
                'code' => 200,
                'message' => 'Thành công',
                'data' => [
                    'role_code' => $roleCode,
                    'role_name' => $roleName,
                    'permissions' => $permissions,
                    'extension' => $config ? $config->extension : null,
                    'cti_status' => $config ? $config->status : 'disabled',
                ],
            ], 200);
        } catch (\Exception $e) {
            \Log::error('[getMyCtiPermissions] Lỗi: '.$e->getMessage());

            return response()->json(['code' => 500, 'message' => 'Không tải được quyền của bạn. Vui lòng tải lại trang.'], 500);
        }
    }

    /**
     * 13. Cập nhật vai trò CTI (role_code) độc lập cho nhân sự Freshdesk
     * Tách biệt 100% khỏi IntegrationController của Mitek để chống xung đột (conflict)
     * Endpoint: POST /api/v1/cti/users/update-role
     */
    public function updateUserCtiRole(Request $request)
    {
        $groupId = (int) $request->input('groupId');
        $fdUserId = $request->input('fd_userId');
        $roleCode = (string) $request->input('role_code', 'cti_agent');

        if (empty($fdUserId) || ! CtiRole::isValidCode($roleCode)) {
            return response()->json([
                'code' => 400,
                'message' => self::INVALID_REQUEST,
            ], 400);
        }

        // Không tự đổi vai trò của chính mình (tránh Admin tự hạ quyền / tự khóa mình khỏi màn quản trị)
        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);
        if (isset($claims['uid']) && (string) $claims['uid'] === (string) $fdUserId) {
            return response()->json([
                'code' => 403,
                'message' => 'Không thể tự đổi vai trò của chính mình. Nhờ Admin khác đổi giúp.',
            ], 403);
        }

        // Admin mặc định (CTI_BOOTSTRAP_ADMIN_EMAILS) luôn là Admin: hạ quyền thì lần đăng nhập sau lại tự thành Admin
        $targetEmail = FreshdeskConfig::where('groupId', $groupId)->where('fd_userId', $fdUserId)->value('fd_email');
        if ($roleCode !== 'cti_admin' && BootstrapAdmin::isBootstrapEmail($targetEmail)) {
            return response()->json([
                'code' => 403,
                'message' => 'Đây là tài khoản Admin mặc định của hệ thống (cấu hình máy chủ), không đổi vai trò được.',
            ], 403);
        }

        try {
            // Vai trò lưu ở bảng riêng cti_user_roles (không ghi vào freshdesk_config của Mitek);
            // chỉ cập nhật khi Agent có trong freshdesk_config của tenant, giống điều kiện cũ
            $agentExists = FreshdeskConfig::where('groupId', $groupId)->where('fd_userId', $fdUserId)->exists();
            if ($agentExists) {
                CtiUserRole::updateOrCreate(
                    ['tenant_id' => (int) $groupId, 'fd_user_id' => (string) $fdUserId],
                    ['role_code' => $roleCode]
                );
                // GIAI ĐOẠN CHUYỂN TIẾP: đăng nhập CTI còn qua mibe, mibe cấp token với vai trò đọc từ cột cũ
                // freshdesk_config.role_code (cột do dự án thêm). Ghi cả cột này cho tới khi bỏ cột (tài liệu 35 mục 10 bước 7).
                if (Schema::hasColumn('freshdesk_config', 'role_code')) {
                    DB::table('freshdesk_config')->where('groupId', $groupId)->where('fd_userId', $fdUserId)->update(['role_code' => $roleCode]);
                }
            }
            $updated = $agentExists ? 1 : 0;

            return response()->json([
                'code' => 200,
                'message' => 'Cập nhật vai trò CTI thành công',
                'data' => [
                    'fd_userId' => $fdUserId,
                    'role_code' => $roleCode,
                    'updated' => $updated,
                ],
            ], 200);
        } catch (\Exception $e) {
            \Log::error('[updateUserCtiRole] Lỗi: '.$e->getMessage());

            return response()->json([
                'code' => 500,
                'message' => 'Không lưu được vai trò. Vui lòng thử lại.',
            ], 500);
        }
    }

    /**
     * Trạng thái ExtensionState của Asterisk: thiết bị chưa đăng ký / không liên lạc được
     */
    const EXTENSION_STATE_UNAVAILABLE = 4;

    private function stringInput(Request $request, string $key, string $default): string
    {
        $value = $request->input($key, $default);

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * Máy Supervisor phải là máy gán cho tài khoản trong token, máy Agent phải gán cho Agent của tenant.
     * Trả về thông báo lỗi, hoặc null khi hợp lệ.
     */
    /**
     * Máy nhánh gửi lên phải là máy đang gán cho tài khoản trong token (chặn thao tác thay máy của người khác).
     * Không có token (chế độ chưa bắt buộc xác thực): không biết người gọi, bỏ qua kiểm tra.
     */
    private function ownExtensionError(Request $request, string $extension): ?string
    {
        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);
        if (! isset($claims['sub'])) {
            return null;
        }
        $ownExt = trim((string) FreshdeskConfig::where('id', (int) $claims['sub'])
            ->where('groupId', (int) $request->input('groupId'))->value('extension'));

        return ($ownExt !== '' && $ownExt === $extension)
            ? null
            : "Máy nhánh {$extension} không phải máy đang gán cho tài khoản của bạn. Tải lại Softphone rồi thử lại.";
    }

    private function ownExtensionDenied(Request $request, string $extension, string $action): ?JsonResponse
    {
        $error = $this->ownExtensionError($request, $extension);
        if ($error === null) {
            return null;
        }
        \Log::warning("[{$action}] Từ chối: máy {$extension} không thuộc tài khoản đang đăng nhập");

        return response()->json(['code' => 403, 'message' => $error], 403);
    }

    private function supervisorExtensionsError(Request $request, string $supervisorExt, string $agentExt): ?string
    {
        $tenantId = (int) $request->input('groupId');
        $ownError = $this->ownExtensionError($request, $supervisorExt);
        if ($ownError !== null) {
            return $ownError;
        }

        $isTenantAgent = FreshdeskConfig::where('groupId', $tenantId)->where('extension', $agentExt)->exists();

        return $isTenantAgent ? null : "Máy nhánh {$agentExt} không gán cho Agent nào trong hệ thống.";
    }

    /**
     * Biểu đồ Nhân sự: khoảng ngày tối đa (app gửi 30 ngày gần nhất)
     */
    const WORKFORCE_MAX_RANGE_DAYS = 31;

    // Cuộc gọi nội bộ của máy được mời bắt đầu cách lúc tạo phiên hội nghị không quá (đổ chuông tối đa 120 giây + trễ mạng)
    const CONFERENCE_INVITE_MATCH_SECONDS = 180;

    /**
     * Kiểm tra khoảng ngày của biểu đồ Nhân sự. Trả về thông báo lỗi, hoặc null khi hợp lệ.
     */
    private function validateWorkforceRange(mixed $startDate, mixed $endDate): ?string
    {
        $start = $this->parseWorkforceDate($startDate);
        $end = $this->parseWorkforceDate($endDate);
        if ($start === null || $end === null) {
            return 'start_date / end_date phải có dạng YYYY-MM-DD HH:MM:SS';
        }
        if ($end < $start) {
            return 'end_date phải sau start_date';
        }
        $days = (int) $start->setTime(0, 0)->diff($end->setTime(0, 0))->days + 1;
        if ($days > self::WORKFORCE_MAX_RANGE_DAYS) {
            return 'Khoảng thời gian tối đa '.self::WORKFORCE_MAX_RANGE_DAYS.' ngày';
        }

        return null;
    }

    private function parseWorkforceDate(mixed $value): ?\DateTimeImmutable
    {
        if (! is_string($value)) {
            return null;
        }
        foreach (['!Y-m-d H:i:s', '!Y-m-d'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, trim($value));
            if ($date !== false && $date->format(ltrim($format, '!')) === trim($value)) {
                return $date;
            }
        }

        return null;
    }

    /**
     * 14. Tác vụ can thiệp trực tiếp của Supervisor (ChanSpy: Nghe ngầm, Nhắc thoại, Tham gia)
     * Endpoint: POST /api/v1/calls/supervisor-action
     */
    public function supervisorAction(Request $request)
    {
        $clientRequestId = trim((string) $request->input('client_request_id', ''));
        if (empty($clientRequestId) || ! preg_match('/^[a-zA-Z0-9_\-]+$/', $clientRequestId) || strlen($clientRequestId) > 64) {
            $clientRequestId = 'mon_'.time().'_'.bin2hex(random_bytes(4));
        }

        // Gửi mảng / object thay vì chuỗi: coi như thiếu (tránh lỗi 500 khi trim)
        $supervisorExt = $this->stringInput($request, 'supervisor_ext', '');
        $agentExt = $this->stringInput($request, 'agent_ext', '');
        $actionType = $this->stringInput($request, 'action_type', 'spy');

        if (empty($supervisorExt) || empty($agentExt)) {
            return response()->json([
                'code' => 400,
                'status' => 'error',
                'client_request_id' => $clientRequestId,
                'message' => self::INVALID_REQUEST,
            ], 400);
        }

        // Validate định dạng máy nhánh
        if (! preg_match('/^[0-9]+$/', $supervisorExt) || ! preg_match('/^[0-9]+$/', $agentExt)) {
            return response()->json([
                'code' => 400,
                'status' => 'error',
                'client_request_id' => $clientRequestId,
                'message' => self::INVALID_REQUEST,
            ], 400);
        }

        // Không cho Supervisor giám sát chính máy nhánh của mình
        if ($supervisorExt === $agentExt) {
            return response()->json([
                'code' => 400,
                'status' => 'error',
                'client_request_id' => $clientRequestId,
                'message' => 'Supervisor không thể giám sát chính máy nhánh của mình',
            ], 400);
        }

        // Chuẩn hóa actionType nếu truyền vào kiểu eavesDropCall / chanspyCall / meetMeCall
        if ($actionType === 'eavesDropCall') {
            $actionType = 'spy';
        } elseif ($actionType === 'chanspyCall') {
            $actionType = 'whisper';
        } elseif ($actionType === 'meetMeCall') {
            $actionType = 'barge';
        }

        // Chỉ chấp nhận: spy, whisper, barge
        $validActions = ['spy', 'whisper', 'barge'];
        if (! in_array($actionType, $validActions, true)) {
            return response()->json([
                'code' => 400,
                'status' => 'error',
                'client_request_id' => $clientRequestId,
                'message' => self::INVALID_REQUEST,
            ], 400);
        }

        // Quyền theo từng hành động (finding T11): monitoring.spy / monitoring.whisper / monitoring.barge, kế thừa từ tab.monitoring
        // đúng như giao diện (can() trong app), nên Admin và Supervisor mặc định không đổi; chỉ chặn vai trò chỉ có monitoring.view
        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);
        if (isset($claims['sub']) && ! $this->hasPermission($claims, "monitoring.{$actionType}|tab.monitoring")) {
            \Log::warning("[supervisorAction] Từ chối {$actionType}: vai trò ".($claims['role'] ?? '?').' không có quyền thao tác này');

            return response()->json([
                'code' => 403,
                'status' => 'error',
                'client_request_id' => $clientRequestId,
                'message' => self::MONITORING_ACTION_DENIED,
            ], 403);
        }

        // Tổng đài đổ chuông máy supervisor_ext rồi nối vào cuộc gọi của agent_ext: máy đổ chuông phải là máy của chính người
        // đăng nhập (không làm đổ chuông / mở kênh nghe ngầm tới máy người khác), máy bị giám sát phải là Agent của tenant
        $ownershipError = $this->supervisorExtensionsError($request, $supervisorExt, $agentExt);
        if ($ownershipError !== null) {
            \Log::warning("[supervisorAction] Từ chối {$actionType}: supervisor={$supervisorExt}, agent={$agentExt} - {$ownershipError}");

            return response()->json([
                'code' => 403,
                'status' => 'error',
                'client_request_id' => $clientRequestId,
                'message' => $ownershipError,
            ], 403);
        }

        // Tổng đài gọi vào máy Supervisor trước rồi mới nối vào cuộc gọi của Agent. Softphone của Supervisor chưa đăng ký
        // (đang mở ở tab / trình duyệt khác, mất mạng) thì AMI vẫn nhận lệnh nhưng không gọi được -> báo ngay, không để chờ.
        // Lỗi tra cứu (không kết nối được AMI) thì không chặn, để bước gửi lệnh báo lỗi như cũ.
        $supervisorState = AsteriskAmiService::getExtensionState($supervisorExt);
        if (! empty($supervisorState['success']) && (int) ($supervisorState['status_code'] ?? -1) === self::EXTENSION_STATE_UNAVAILABLE) {
            \Log::warning("[supervisorAction] Máy Supervisor {$supervisorExt} chưa đăng ký với tổng đài, không gửi lệnh {$actionType}");

            return response()->json([
                'code' => 409,
                'status' => 'error',
                'client_request_id' => $clientRequestId,
                'message' => "Softphone máy nhánh {$supervisorExt} của bạn chưa kết nối tổng đài (có thể đang mở ở tab hoặc trình duyệt khác). Mở lại Softphone ở tab này rồi thử lại.",
            ], 409);
        }

        // Ánh xạ cấu hình cờ ChanSpy:
        // - spy: PJSIP/{agent_ext},q  (Nghe ngầm)
        // - whisper: PJSIP/{agent_ext},qw  (Nhắc thoại)
        // - barge: PJSIP/{agent_ext},qB  (Tham gia 3 bên)
        $actionMap = [
            'spy' => [
                'flag' => 'qE',
                'label' => "Nghe ngam: {$agentExt}",
            ],
            'whisper' => [
                'flag' => 'qwE',
                'label' => "Nhac thoai: {$agentExt}",
            ],
            'barge' => [
                'flag' => 'qBE',
                'label' => "Tham gia: {$agentExt}",
            ],
        ];

        $config = $actionMap[$actionType];
        $channel = "PJSIP/{$supervisorExt}";
        // ChanSpy chọn kênh theo tiền tố tên: thêm "-" để PJSIP/2002 không khớp nhầm máy 5 chữ số PJSIP/20021-...
        $data = "PJSIP/{$agentExt}-,".$config['flag'];
        $callerId = "{$config['label']} <{$agentExt}>";
        $actionId = 'spy_'.uniqid().'_'.time();
        $originateFields = [
            'Channel' => $channel,
            'Application' => 'ChanSpy',
            'Data' => $data,
        ];

        // Agent đang ở phòng hội nghị: ChanSpy làm Softphone của Agent rời phòng và cuộc gọi tắt.
        // Supervisor vào thẳng phòng ConfBridge với user profile riêng (App\Services\SupervisorConferenceResolver).
        $conferenceResolver = app(SupervisorConferenceResolver::class);
        $conferenceRoom = $conferenceResolver->findRoomOf($agentExt);
        if ($conferenceRoom !== null) {
            $profile = $conferenceResolver->profileFor($actionType);
            if ($profile === null) {
                return response()->json([
                    'code' => 400,
                    'status' => 'error',
                    'client_request_id' => $clientRequestId,
                    'message' => 'Không hỗ trợ nhắc thoại khi Agent đang trong cuộc hội nghị. Vui lòng chọn Nghe ngầm hoặc Tham gia.',
                ], 400);
            }
            $data = "ConfBridge {$conferenceRoom} ({$profile})";
            $originateFields = [
                'Channel' => $channel,
                'Context' => SupervisorConferenceResolver::CONFERENCE_CONTEXT,
                'Exten' => $conferenceRoom,
                'Priority' => 1,
                'Variable' => "CONF_USER_PROFILE={$profile}",
            ];
        }

        try {
            // Lấy cấu hình AMI động từ hệ thống
            $options = AsteriskAmiService::getAmiOptions();
            if (empty($options['host']) || empty($options['username']) || empty($options['secret'])) {
                \Log::error('[supervisorAction] Thiếu cấu hình AMI (AMI_HOST, AMI_USER, AMI_PASS) trong biến môi trường');

                return response()->json([
                    'code' => 500,
                    'status' => 'error',
                    'client_request_id' => $clientRequestId,
                    'message' => self::PBX_UNAVAILABLE,
                ], 500);
            }

            $originateMsg = AmiAction::make('Originate', [
                ...$originateFields,
                'CallerID' => $callerId,
                'Async' => 'true',
                'ActionID' => $actionId,
                'Timeout' => self::RING_TIMEOUT_MS,
            ]);

            $client = AsteriskAmiService::createClient();
            $client->open();
            try {
                $res = $client->send($originateMsg);
            } finally {
                $client->close();
            }

            // Kiểm tra phản hồi trực tiếp từ AMI thay vì mặc định thành công
            $isSuccess = $res->isSuccess();
            $amiMessage = $res->getMessage();

            if (! $isSuccess) {
                \Log::warning("[supervisorAction] AMI từ chối Originate ChanSpy: ClientReqID={$clientRequestId}, ActionID={$actionId}, supervisor={$supervisorExt}, agent={$agentExt}, message={$amiMessage}");

                return response()->json([
                    'code' => 400,
                    'status' => 'error',
                    'client_request_id' => $clientRequestId,
                    'action_id' => $actionId,
                    'message' => 'Tổng đài không gọi được tới máy nhánh của bạn. Kiểm tra Softphone đã online rồi thử lại.',
                ], 400);
            }

            // Ghi log có cấu trúc bao gồm cả client_request_id và AMI ActionID
            \Log::info("[supervisorAction] Originate ChanSpy accepted: ClientReqID={$clientRequestId}, ActionID={$actionId}, mode={$actionType}, supervisor={$supervisorExt}, agent={$agentExt}, channel={$channel}, data={$data}");

            // Lưu marker ngắn hạn vào Cache với TTL từ config (mặc định 60s)
            $ttl = (int) config('callcenter.supervisor_marker_ttl', 60);
            $expiresAt = date('Y-m-d H:i:s', time() + $ttl);
            $markerData = [
                'client_request_id' => $clientRequestId,
                'action_id' => $actionId,
                'supervisor_ext' => $supervisorExt,
                'agent_ext' => $agentExt,
                'action_type' => $actionType,
                'status' => 'accepted',
                'created_at' => date('Y-m-d H:i:s'),
                'expires_at' => $expiresAt,
            ];

            try {
                \Cache::put("sup_marker_{$clientRequestId}", $markerData, $ttl);
            } catch (\Throwable $cacheEx) {
                \Log::debug('[supervisorAction] Cache put marker notice: '.$cacheEx->getMessage());
            }

            return response()->json([
                'code' => 200,
                'status' => 'accepted',
                'accepted' => true,
                'client_request_id' => $clientRequestId,
                'action_id' => $actionId,
                'supervisor_ext' => $supervisorExt,
                'agent_ext' => $agentExt,
                'action_type' => $actionType,
                'expires_at' => $expiresAt,
                'message' => 'Tổng đài đã tiếp nhận yêu cầu và đang kết nối tới máy nhánh Supervisor.',
                'data' => [
                    'accepted' => true,
                    'client_request_id' => $clientRequestId,
                    'action_id' => $actionId,
                    'supervisor_ext' => $supervisorExt,
                    'agent_ext' => $agentExt,
                    'action_type' => $actionType,
                    'expires_at' => $expiresAt,
                    'channel' => $channel,
                    'data' => $data,
                ],
            ], 200);
        } catch (\Exception $e) {
            \Log::error("[supervisorAction] Lỗi kết nối tổng đài AMI: ClientReqID={$clientRequestId}, ActionID={$actionId}, error=".$e->getMessage());

            return response()->json([
                'code' => 500,
                'status' => 'error',
                'client_request_id' => $clientRequestId,
                'action_id' => $actionId,
                'message' => self::PBX_UNAVAILABLE,
            ], 500);
        }
    }

    /**
     * Mã cuộc gọi thật (Linkedid) của chủ trì hội nghị từ kênh đang nói chuyện trên tổng đài.
     * Không đọc được hoặc không xác định (nhiều cuộc cùng lúc) thì giữ mã Softphone gửi lên.
     */
    private function resolveConferenceCallId(string $agentExt, string $appCallId): string
    {
        try {
            $live = \App\Services\LiveCallResolver::resolveByExtension($agentExt);
        } catch (\Throwable $e) {
            \Log::warning("[startConferenceCall] Không tra được mã cuộc gọi thật của máy {$agentExt}: ".$e->getMessage());

            return $appCallId;
        }

        if (($live['status'] ?? '') === \App\Services\LiveCallResolver::STATUS_RESOLVED) {
            if ($appCallId !== '' && $appCallId !== $live['linkedid']) {
                \Log::info("[startConferenceCall] Mã Softphone gửi {$appCallId} khác mã cuộc gọi thật {$live['linkedid']} của máy {$agentExt}: dùng mã thật");
            }

            return (string) $live['linkedid'];
        }

        \Log::warning("[startConferenceCall] Giữ mã Softphone gửi '{$appCallId}' cho máy {$agentExt} (".($live['status'] ?? 'unknown').')');

        return $appCallId;
    }

    /**
     * 15. Kích hoạt cuộc gọi Hội nghị 3 bên Server-side Asterisk ConfBridge
     * Endpoint: POST /api/v1/calls/conference-start
     */
    public function startConferenceCall(Request $request)
    {
        $agentExt = trim($request->input('agent_ext', ''));
        $targetExt = trim($request->input('target_ext', ''));
        $callUniqueId = trim($request->input('call_uniqueid', $request->input('call_id', '')));
        $customerPhone = trim($request->input('customer_phone', $request->input('phone', '')));
        // Ticket gốc (cuộc gọi bấm từ Ticket): lưu vào phiên để Agent nhận Wrap-up tự gán; mã Ticket Freshdesk chỉ là số
        $ticketId = $this->stringInput($request, 'ticket_id', '');

        if (empty($agentExt) || empty($targetExt)) {
            return response()->json([
                'code' => 400,
                'message' => self::INVALID_REQUEST,
            ], 400);
        }

        // Số máy ghép thẳng vào lệnh AMI: chỉ nhận chữ số (chặn chèn lệnh)
        if (! preg_match('/^\d{3,6}$/', $agentExt) || ! preg_match('/^\d{3,6}$/', $targetExt)) {
            return response()->json(['code' => 400, 'message' => 'Số máy nhánh không hợp lệ.'], 400);
        }
        if ($ticketId !== '' && ! preg_match('/^\d{1,20}$/', $ticketId)) {
            return response()->json(['code' => 400, 'message' => 'Mã Ticket không hợp lệ.'], 400);
        }

        if ($denied = $this->ownExtensionDenied($request, $agentExt, 'startConferenceCall')) {
            return $denied;
        }

        // Nghiệp vụ chỉ cho mời Agent trong hệ thống: máy đích phải đang gán cho Agent của tenant
        // (không mời hàng đợi hay số khác)
        $isTenantAgent = FreshdeskConfig::where('groupId', (int) $request->input('groupId'))
            ->where('extension', $targetExt)->exists();
        if (! $isTenantAgent) {
            \Log::warning("[startConferenceCall] Từ chối mời {$targetExt}: không phải máy nhánh của Agent trong tenant");

            return response()->json([
                'code' => 403,
                'message' => "Chỉ mời được Agent trong hệ thống. Máy {$targetExt} không gán cho Agent nào.",
            ], 403);
        }

        // Hội nghị tối đa 3 bên: phòng của agent đã có agent khác thì từ chối mời thêm
        $existingRoomId = 'conf_'.$agentExt;
        $roomInfo = AsteriskAmiService::getConfbridgeMembers($existingRoomId);
        if (! empty($roomInfo['success'])) {
            $otherAgents = array_filter($roomInfo['agents'] ?? [], function ($m) use ($agentExt) {
                return (string) ($m['extension'] ?? '') !== $agentExt;
            });
            if (! empty($otherAgents)) {
                $busyExt = (string) (reset($otherAgents)['extension'] ?? '');
                \Log::warning("[startConferenceCall] Từ chối mời {$targetExt}: phòng {$existingRoomId} đang hội nghị với {$busyExt}");

                return response()->json([
                    'code' => 409,
                    'message' => "Đang trong hội nghị với máy nhánh {$busyExt}. Bấm Ngắt Ext {$busyExt} trước khi mời máy nhánh khác.",
                ], 409);
            }
        }

        // Giai đoạn mời (Softphone mới): Softphone tự gọi máy được mời bằng đường thứ 2, khách được giữ máy.
        // Chỉ tạo phiên để máy được mời nhận ra lời mời; vào phòng khi máy đó nghe (conference-merge).
        if ($this->stringInput($request, 'phase', '') === 'invite') {
            // Mã khách của phiên là Linkedid thật của chủ trì: Softphone chỉ có mã chặng, có thể là chặng đổ chuông của máy khác
            $callUniqueId = $this->resolveConferenceCallId($agentExt, $callUniqueId);
            $session = CallFlowService::createConferenceSession(
                $callUniqueId !== '' ? $callUniqueId : ('conf_'.time().'_'.$agentExt),
                $existingRoomId, $agentExt, $targetExt, $customerPhone, $callUniqueId ?: null, $ticketId ?: null, true
            );

            return response()->json([
                'code' => 200,
                'message' => "Đang mời máy nhánh {$targetExt} vào hội nghị",
                'data' => ['session_id' => $session->id, 'room_id' => $existingRoomId, 'phase' => 'invite'],
            ], 200);
        }

        $amiOptions = AsteriskAmiService::getAmiOptions();
        if ($amiOptions === null) {
            \Log::error('[startConferenceCall] Thiếu cấu hình AMI (AMI_HOST, AMI_USER, AMI_PASS) trong biến môi trường');

            return response()->json([
                'code' => 500,
                'message' => self::PBX_UNAVAILABLE,
            ], 500);
        }
        $amiHost = $amiOptions['host'];
        $amiPort = $amiOptions['port'];
        $amiUser = $amiOptions['username'];
        $amiPass = $amiOptions['secret'];

        try {
            // Mở kết nối Socket TCP trực tiếp tới Asterisk AMI (siêu tốc, triệt tiêu kẹt PAMI loop)
            $fp = @fsockopen($amiHost, $amiPort, $errno, $errstr, 4);
            if (! $fp) {
                \Log::error("[startConferenceCall] Không thể kết nối AMI: {$errstr} ({$errno})");

                return response()->json([
                    'code' => 500,
                    'message' => self::PBX_UNAVAILABLE,
                ], 500);
            }
            stream_set_timeout($fp, 4);

            // 1. Đăng nhập với Events: off để chống spam event làm nghẽn socket
            // Mọi lệnh AMI dựng qua AmiAction (lọc CR/LF trong từng trường, chống chèn lệnh)
            fwrite($fp, AmiAction::make('Login', ['Username' => $amiUser, 'Secret' => $amiPass, 'Events' => 'off'])->serialize());
            $loginRes = '';
            while (! feof($fp)) {
                $line = fgets($fp, 512);
                $loginRes .= $line;
                if (trim($line) === '') {
                    break;
                }
            }
            if (strpos($loginRes, 'Success') === false) {
                fclose($fp);
                \Log::error('[startConferenceCall] Đăng nhập AMI thất bại: '.trim($loginRes));

                // Không trả 401: app coi 401 là token hết hạn, làm mới token rồi gửi lại cùng yêu cầu (T8)
                return response()->json([
                    'code' => 503,
                    'message' => self::PBX_UNAVAILABLE,
                ], 503);
            }

            // 2. Quét danh sách kênh thoại đang hoạt động bằng CoreShowChannels chuẩn
            fwrite($fp, AmiAction::make('CoreShowChannels', ['ActionID' => 'conf_scan'])->serialize());
            $agentChannel = '';
            $agentLinkedId = '';
            $customerChannel = '';
            $currentBlock = [];
            $allActiveChannels = [];

            while (! feof($fp)) {
                $line = fgets($fp, 512);
                if ($line === false) {
                    break;
                }
                $trimmed = trim($line);

                if ($trimmed === '') {
                    $ch = $currentBlock['Channel'] ?? '';
                    $bridge = $currentBlock['BridgedChannel'] ?? '';
                    $bridgeId = $currentBlock['BridgeId'] ?? '';
                    $uniqueId = $currentBlock['Uniqueid'] ?? '';
                    if (! empty($ch)) {
                        $allActiveChannels[] = [
                            'channel' => $ch,
                            'bridge' => $bridge,
                            'bridgeId' => $bridgeId,
                            'uniqueid' => $uniqueId,
                        ];
                        if (strpos($ch, "PJSIP/{$agentExt}-") !== false) {
                            $agentChannel = $ch;
                            $agentLinkedId = (string) ($currentBlock['Linkedid'] ?? '');
                            if (empty($callUniqueId) && ! empty($uniqueId)) {
                                $callUniqueId = $uniqueId;
                            }
                            if (! empty($bridge) && $bridge !== '(None)') {
                                $customerChannel = $bridge;
                            }
                        }
                    }
                    $currentBlock = [];
                } else {
                    $parts = explode(':', $trimmed, 2);
                    if (count($parts) === 2) {
                        $currentBlock[trim($parts[0])] = trim($parts[1]);
                    }
                }

                if (strpos($trimmed, 'CoreShowChannelsComplete') !== false) {
                    break;
                }
            }

            // Nếu chưa tìm thấy customerChannel qua BridgedChannel, tìm kênh khác trong cùng bridge
            if (! empty($agentChannel) && empty($customerChannel)) {
                $agentBridgeId = '';
                foreach ($allActiveChannels as $c) {
                    if ($c['channel'] === $agentChannel) {
                        $agentBridgeId = $c['bridgeId'];
                        break;
                    }
                }
                foreach ($allActiveChannels as $c) {
                    if ($c['channel'] !== $agentChannel && strpos($c['channel'], "PJSIP/{$agentExt}-") === false) {
                        if (! empty($agentBridgeId) && $c['bridgeId'] === $agentBridgeId) {
                            $customerChannel = $c['channel'];
                            break;
                        } elseif (empty($customerChannel)) {
                            $customerChannel = $c['channel'];
                        }
                    }
                }
            }

            if (empty($agentChannel)) {
                fwrite($fp, AmiAction::make('Logoff')->serialize());
                fclose($fp);

                return response()->json([
                    'code' => 404,
                    'message' => "Không tìm thấy cuộc gọi đang đàm thoại của máy nhánh {$agentExt} trên tổng đài",
                ], 404);
            }

            $roomId = 'conf_'.$agentExt;

            // Gán profile ConfBridge riêng cho kênh khách (marked user): khách rời phòng -> hội nghị kết thúc cho các agent
            $customerConfProfile = trim((string) config('call_center.conference_customer_profile', ''));
            if (! empty($customerChannel) && $customerConfProfile !== '') {
                fwrite($fp, AmiAction::make('Setvar', ['Channel' => $customerChannel, 'Variable' => 'CONF_USER_PROFILE', 'Value' => $customerConfProfile])->serialize());
                while (! feof($fp)) {
                    $line = fgets($fp, 512);
                    if (trim($line) === '') {
                        break;
                    }
                }
            }

            // 3. Chuyển kênh Agent (và kênh Khách hàng) vào phòng họp ConfBridge bằng Action Redirect
            $hasCustomer = ! empty($customerChannel);
            $redirectCmd = AmiAction::make('Redirect', [
                'Channel' => $agentChannel,
                'Exten' => $roomId,
                'Context' => 'custom-confbridge',
                'Priority' => 1,
                'ExtraChannel' => $hasCustomer ? $customerChannel : null,
                'ExtraExten' => $hasCustomer ? $roomId : null,
                'ExtraContext' => $hasCustomer ? 'custom-confbridge' : null,
                'ExtraPriority' => $hasCustomer ? 1 : null,
            ]);
            fwrite($fp, $redirectCmd->serialize());
            while (! feof($fp)) {
                $line = fgets($fp, 512);
                if (trim($line) === '') {
                    break;
                }
            }

            // 4. Mời máy nhánh chuyên viên (target_ext) vào cùng phòng họp bằng Action Originate
            $originateCmd = AmiAction::make('Originate', [
                'Channel' => "PJSIP/{$targetExt}",
                'Exten' => $roomId,
                'Context' => 'custom-confbridge',
                'Priority' => 1,
                'CallerID' => "Hoi nghi: {$agentExt} <{$agentExt}>",
                'Async' => 'true',
                'Timeout' => self::RING_TIMEOUT_MS,
            ]);
            fwrite($fp, $originateCmd->serialize());
            while (! feof($fp)) {
                $line = fgets($fp, 512);
                if (trim($line) === '') {
                    break;
                }
            }

            // Đóng kết nối AMI sạch sẽ
            fwrite($fp, AmiAction::make('Logoff')->serialize());
            fclose($fp);

            \Log::info("[startConferenceCall] ConfBridge kích hoạt thành công: room={$roomId}, agent={$agentChannel}, customer={$customerChannel}, target={$targetExt}");

            // 5. CHỈ TẠO PHIÊN DB KHI HỘI NGHỊ KHỞI TẠO THÀNH CÔNG
            $finalUniqueId = ! empty($callUniqueId) ? $callUniqueId : ('conf_'.time().'_'.$agentExt);
            $session = CallFlowService::createConferenceSession($finalUniqueId, $roomId, $agentExt, $targetExt, $customerPhone, $agentLinkedId ?: null, $ticketId ?: null);

            return response()->json([
                'code' => 200,
                'message' => "Đã chuyển cuộc gọi vào phòng hội nghị {$roomId} và đang mời máy nhánh {$targetExt}",
                'data' => [
                    'session_id' => $session->id,
                    'room_id' => $roomId,
                    'call_uniqueid' => $finalUniqueId,
                    'agent_ext' => $agentExt,
                    'target_ext' => $targetExt,
                    'agent_channel' => $agentChannel,
                    'customer_channel' => $customerChannel,
                    'call_context' => CallFlowService::formatCallContext($session),
                ],
            ], 200);
        } catch (\Exception $e) {
            \Log::error('[startConferenceCall] Lỗi: '.$e->getMessage());

            return response()->json([
                'code' => 500,
                'message' => 'Không tạo được hội nghị do tổng đài không phản hồi. Vui lòng thử lại.',
            ], 500);
        }
    }

    /**
     * 16. Kết thúc hoặc giải phóng máy nhánh khỏi cuộc gọi Hội nghị ConfBridge
     * Endpoint: POST /api/v1/calls/conference-end
     */
    public function endConferenceCall(Request $request)
    {
        $action = trim($request->input('action', ''));
        $sessionId = $request->input('session_id', $request->input('conference_session_id', null));
        $roomId = trim($request->input('room_id', ''));
        $agentExt = trim($request->input('agent_ext', $request->input('extension', '')));
        $targetExt = trim($request->input('target_ext', ''));
        $leavingExt = trim($request->input('leaving_ext', ''));

        // Phân biệt 2 tình huống:
        // A. NÚT "DỪNG HỘI NGHỊ" (Chỉ loại Agent được mời, giữ Agent ban đầu với khách và không cấp popup)
        if ($action === 'stop_conference' || (! empty($targetExt) && ! empty($agentExt) && $action !== 'leave')) {
            if ($denied = $this->ownExtensionDenied($request, $agentExt, 'endConferenceCall')) {
                return $denied;
            }
            $sessionRef = ! empty($sessionId) ? $sessionId : (! empty($roomId) ? $roomId : "conf_{$agentExt}");
            if (! CallFlowService::isConferenceController($sessionRef, $agentExt)) {
                \Log::warning("[endConferenceCall] Từ chối: máy {$agentExt} không phải chủ trì phiên hội nghị {$sessionRef}");

                return response()->json(['code' => 403, 'message' => self::CONFERENCE_NOT_CONTROLLER], 403);
            }
            $res = CallFlowService::stopConferenceKeepInitialAgent($sessionRef, $agentExt, $targetExt);

            return response()->json([
                'code' => 200,
                'message' => "Đã dừng hội nghị với máy nhánh {$targetExt}. Agent {$agentExt} tiếp tục nói chuyện với khách hàng.",
                'data' => [
                    'show_wrapup' => false,
                    'action' => 'stop_conference',
                    'agent_ext' => $agentExt,
                    'target_ext' => $targetExt,
                ],
            ], 200);
        }

        // B. LUỒNG AGENT RỜI PHÒNG (Gác máy / rời phiên)
        $targetLeavingExt = ! empty($leavingExt) ? $leavingExt : $agentExt;
        if (empty($targetLeavingExt)) {
            return response()->json([
                'code' => 400,
                'message' => self::INVALID_REQUEST,
            ], 400);
        }
        if ($denied = $this->ownExtensionDenied($request, $targetLeavingExt, 'endConferenceCall')) {
            return $denied;
        }

        $sessionRef = ! empty($sessionId) ? $sessionId : (! empty($roomId) ? $roomId : "conf_{$targetLeavingExt}");
        if (! $this->canLeaveConference($request, $sessionRef, $targetLeavingExt)) {
            return $this->conferenceNotParticipantResponse($sessionRef, $targetLeavingExt);
        }
        $leaveResult = CallFlowService::handleConferenceLeave($sessionRef, $targetLeavingExt);

        return response()->json([
            'code' => 200,
            'message' => $leaveResult['is_last_agent'] ? "Agent {$targetLeavingExt} là người rời cuối cùng" : "Agent {$targetLeavingExt} đã rời phòng",
            'data' => $leaveResult,
        ], 200);
    }

    /**
     * 16.1. Endpoint riêng cho Agent rời phiên hội nghị
     * Endpoint: POST /api/v1/calls/conference-leave
     */
    public function leaveConferenceCall(Request $request)
    {
        $sessionId = $request->input('session_id', $request->input('conference_session_id', null));
        $roomId = trim($request->input('room_id', ''));
        $leavingExt = trim($request->input('leaving_ext', $request->input('agent_ext', $request->input('extension', ''))));

        if (empty($leavingExt)) {
            return response()->json([
                'code' => 400,
                'message' => self::INVALID_REQUEST,
            ], 400);
        }
        if ($denied = $this->ownExtensionDenied($request, $leavingExt, 'leaveConferenceCall')) {
            return $denied;
        }

        // Máy được mời (B) không biết mã phòng: Softphone gửi máy đã gọi tới (chủ trì) và lúc bắt đầu cuộc gọi nội bộ
        $invitedBy = $this->stringInput($request, 'invited_by', '');
        if (empty($sessionId) && $roomId === '' && $invitedBy !== '') {
            $participantSession = $this->findInvitedConferenceSession($leavingExt, $invitedBy, (int) $request->input('call_started_at', 0));
            if (! $participantSession) {
                return response()->json([
                    'code' => 200,
                    'message' => 'Cuộc gọi nội bộ không thuộc phiên hội nghị nào',
                    'data' => ['is_conference_participant' => false, 'show_wrapup' => false],
                ], 200);
            }
            $sessionId = $participantSession->id;
        }

        $sessionRef = ! empty($sessionId) ? $sessionId : (! empty($roomId) ? $roomId : "conf_{$leavingExt}");
        if (! $this->canLeaveConference($request, $sessionRef, $leavingExt)) {
            return $this->conferenceNotParticipantResponse($sessionRef, $leavingExt);
        }
        $leaveResult = CallFlowService::handleConferenceLeave($sessionRef, $leavingExt);

        return response()->json([
            'code' => 200,
            'message' => $leaveResult['is_last_agent'] ? "Agent {$leavingExt} là người rời cuối cùng" : "Agent {$leavingExt} đã rời phòng",
            'data' => $leaveResult + ['is_conference_participant' => ! empty($leaveResult['success'])],
        ], 200);
    }

    /**
     * Máy được mời đã nghe cuộc gọi mời (đường thứ 2 của chủ trì): đưa máy đó, chủ trì (đường 1) và khách vào phòng conf_{chủ trì}.
     * Máy được mời vào trước; Agent + khách vào sau (khách marked, Agent end_marked). Lỗi ở bước sau thì ngắt máy được mời,
     * Agent và khách vẫn ở cuộc gọi 2 bên như cũ (Softphone bỏ giữ máy).
     * Endpoint: POST /api/v1/calls/conference-merge
     */
    public function mergeConferenceCall(Request $request)
    {
        $agentExt = $this->stringInput($request, 'agent_ext', '');
        $targetExt = $this->stringInput($request, 'target_ext', '');
        if (! preg_match('/^\d{3,6}$/', $agentExt) || ! preg_match('/^\d{3,6}$/', $targetExt)) {
            return response()->json(['code' => 400, 'message' => 'Số máy nhánh không hợp lệ.'], 400);
        }
        if ($denied = $this->ownExtensionDenied($request, $agentExt, 'mergeConferenceCall')) {
            return $denied;
        }

        $channels = AsteriskAmiService::listActiveChannels();
        if ($channels === null) {
            return response()->json(['code' => 503, 'message' => self::PBX_UNAVAILABLE], 503);
        }
        $plan = ConferenceMergePlan::fromChannels($channels, $agentExt, $targetExt);
        if (! $plan['ok']) {
            \Log::warning("[mergeConferenceCall] Không gộp được hội nghị {$agentExt} + {$targetExt}: {$plan['reason']}");
            $messages = [
                ConferenceMergePlan::REASON_TARGET_NOT_CONNECTED => "Máy nhánh {$targetExt} không còn trong cuộc gọi mời.",
                ConferenceMergePlan::REASON_CUSTOMER_NOT_FOUND => 'Không tìm thấy cuộc gọi của khách hàng trên tổng đài.',
                ConferenceMergePlan::REASON_AMBIGUOUS => 'Máy nhánh của bạn đang có nhiều cuộc gọi, không gộp hội nghị tự động được.',
            ];

            return response()->json([
                'code' => 409,
                'message' => $messages[$plan['reason']] ?? self::INVALID_REQUEST,
                'data' => ['reason' => $plan['reason']],
            ], 409);
        }

        $roomId = 'conf_'.$agentExt;
        $customerProfile = trim((string) config('call_center.conference_customer_profile', ''));
        if ($customerProfile !== '') {
            AsteriskAmiService::setChannelVariable((string) $plan['customer_channel'], 'CONF_USER_PROFILE', $customerProfile);
        }

        $target = AsteriskAmiService::redirectToConference((string) $plan['target_channel'], null, $roomId);
        if (! $target['success']) {
            return response()->json(['code' => 502, 'message' => "Chưa đưa được máy nhánh {$targetExt} vào hội nghị."], 502);
        }
        $hostAndCustomer = AsteriskAmiService::redirectToConference((string) $plan['host_channel'], (string) $plan['customer_channel'], $roomId);
        if (! $hostAndCustomer['success']) {
            AsteriskAmiService::kickConfbridgeChannel($roomId, (string) $plan['target_channel']);

            return response()->json(['code' => 502, 'message' => 'Chưa đưa được cuộc gọi của bạn và khách vào hội nghị.'], 502);
        }

        $sessionId = (int) $request->input('session_id', 0);
        $session = $sessionId > 0 ? CallFlowService::markConferenceMerged($sessionId, $agentExt) : null;

        return response()->json([
            'code' => 200,
            'message' => "Đã gộp hội nghị 3 bên với máy nhánh {$targetExt}.",
            'data' => ['session_id' => $session?->id ?? ($sessionId ?: null), 'room_id' => $roomId],
        ], 200);
    }

    /**
     * Lời mời hội nghị không thành (máy được mời từ chối / bận / không nghe, Agent hủy mời): ghi phiên, chủ trì giữ Wrap-up.
     * Không gửi lệnh tổng đài (cuộc gọi chưa vào phòng). Endpoint: POST /api/v1/calls/conference-cancel
     */
    public function cancelConferenceInvite(Request $request)
    {
        $agentExt = $this->stringInput($request, 'agent_ext', '');
        $sessionId = (int) $request->input('session_id', 0);
        if (! preg_match('/^\d{3,6}$/', $agentExt) || $sessionId <= 0) {
            return response()->json(['code' => 400, 'message' => self::INVALID_REQUEST], 400);
        }
        if ($denied = $this->ownExtensionDenied($request, $agentExt, 'cancelConferenceInvite')) {
            return $denied;
        }
        $session = CallFlowService::markConferenceInviteEnded($sessionId, $agentExt);

        return response()->json([
            'code' => 200,
            'message' => 'Đã ghi nhận lời mời hội nghị không thành.',
            'data' => ['session_id' => $session?->id],
        ], 200);
    }

    /**
     * Phiên hội nghị đang mở mà máy này là máy được mời bởi đúng máy đã gọi tới (chủ trì), tạo quanh lúc cuộc gọi bắt đầu
     * (lệnh mời gửi sau khi tạo phiên vài giây; Agent có thể nghe máy muộn tới hết thời gian đổ chuông)
     */
    private function findInvitedConferenceSession(string $leavingExt, string $invitedBy, int $callStartedAt): ?CallFlowSession
    {
        $session = CallFlowService::findActiveConferenceForParticipant($leavingExt);
        if (! $session || trim((string) $session->from_extension) !== $invitedBy
            || ! in_array($leavingExt, [trim((string) $session->to_extension), trim((string) $session->target_extension)], true)) {
            return null;
        }
        if ($callStartedAt > 0 && abs(strtotime((string) $session->created_at) - $callStartedAt) > self::CONFERENCE_INVITE_MATCH_SECONDS) {
            return null;
        }

        return $session;
    }

    /**
     * 16.2. Ghi nhận luồng xử lý chuyển máy / tham vấn từ CTI Softphone
     * Endpoint: POST /api/v1/calls/flow-record
     */
    public function recordFlowAction(Request $request)
    {
        $tenant = CurrentTenant::group();
        if (! $tenant) {
            return response()->json([
                'code' => 401,
                'message' => self::SESSION_INVALID,
            ], 401);
        }

        $allowedFlowTypes = [
            CallFlowSession::FLOW_NORMAL,
            CallFlowSession::FLOW_INTERNAL,
            CallFlowSession::FLOW_CONSULTATION,
            CallFlowSession::FLOW_BLIND_TRANSFER,
            CallFlowSession::FLOW_ATTENDED_TRANSFER,
            CallFlowSession::FLOW_CONFERENCE,
        ];

        $allowedStatuses = [
            CallFlowSession::STATUS_INITIATED,
            CallFlowSession::STATUS_RINGING,
            CallFlowSession::STATUS_CONSULTING,
            CallFlowSession::STATUS_ACTIVE,
            CallFlowSession::STATUS_COMPLETED,
            CallFlowSession::STATUS_CANCELLED,
            CallFlowSession::STATUS_FAILED,
            CallFlowSession::STATUS_ENDED,
        ];

        $flowType = trim((string) $request->input('flow_type', 'normal'));
        $callId = trim((string) $request->input('call_uniqueid', $request->input('call_id', '')));
        $fromExt = trim((string) $request->input('from_ext', $request->input('from_extension', '')));
        $toExt = trim((string) $request->input('to_ext', $request->input('to_extension', '')));
        $phone = trim((string) $request->input('customer_phone', $request->input('phone', '')));
        $status = trim((string) $request->input('status', $request->input('flow_status', 'completed')));

        $rootCallId = trim((string) $request->input('root_call_id', $callId));
        $currentLegId = trim((string) $request->input('current_leg_id', $request->input('leg_id', '')));
        $customerCallId = trim((string) $request->input('customer_call_id', ''));
        $clientOwnerExt = trim((string) $request->input('current_owner_extension', ''));
        $ticketId = trim((string) $request->input('ticket_id', ''));
        $answered = $request->has('answered') ? (bool) $request->input('answered') : true;

        if (empty($flowType) || ! in_array($flowType, $allowedFlowTypes)) {
            return response()->json([
                'code' => 400,
                'message' => self::INVALID_REQUEST,
            ], 400);
        }

        if (! in_array($status, $allowedStatuses)) {
            return response()->json([
                'code' => 400,
                'message' => self::INVALID_REQUEST,
            ], 400);
        }

        if ((empty($callId) && empty($rootCallId)) || empty($fromExt)) {
            return response()->json([
                'code' => 400,
                'message' => self::INVALID_REQUEST,
            ], 400);
        }

        // Backend kiểm soát an toàn Owner: Không tin tưởng mù quáng frontend
        // Chỉ khi transfer thực sự 'completed', owner mới chuyển sang toExt
        $safeOwnerExt = $fromExt;
        if (($flowType === CallFlowSession::FLOW_BLIND_TRANSFER || $flowType === CallFlowSession::FLOW_ATTENDED_TRANSFER) && $status === CallFlowSession::STATUS_COMPLETED && ! empty($toExt)) {
            $safeOwnerExt = $toExt;
        } elseif (! empty($clientOwnerExt) && ($clientOwnerExt === $fromExt || ($clientOwnerExt === $toExt && $status === CallFlowSession::STATUS_COMPLETED))) {
            $safeOwnerExt = $clientOwnerExt;
        }

        $session = CallFlowService::recordFlow($flowType, $callId ?: $rootCallId, $fromExt, $toExt, $phone, $status, [
            'tenant_id' => (int) $tenant->id,
            'root_call_id' => $rootCallId,
            'current_leg_id' => $currentLegId,
            'customer_call_id' => $customerCallId,
            'current_owner_extension' => $safeOwnerExt,
            'ticket_id' => $ticketId,
            'answered' => $answered,
        ]);

        return response()->json([
            'code' => 200,
            'message' => 'Ghi nhận luồng xử lý thành công',
            'data' => [
                'flow_id' => $session->id,
                'flow_type' => $session->flow_type,
                'flow_status' => $session->flow_status,
                'current_owner_extension' => $session->current_owner_extension,
                'status' => $session->status,
                'call_context' => CallFlowService::formatCallContext($session),
            ],
        ], 200);
    }

    /**
     * 16.3. Backend quyết định quyền mở Popup Wrap-up (Gán Ticket)
     * Endpoint: POST /api/v1/calls/check-wrapup
     */
    public function checkWrapup(Request $request)
    {
        $tenant = CurrentTenant::group();
        if (! $tenant) {
            return response()->json([
                'code' => 401,
                'message' => self::SESSION_INVALID,
                'data' => [
                    'show_wrapup' => false,
                    'reason' => 'UNAUTHORIZED_TENANT',
                ],
            ], 401);
        }

        $rootCallId = trim((string) $request->input('root_call_id', $request->input('call_uniqueid', $request->input('call_id', ''))));
        $legId = trim((string) $request->input('leg_id', $request->input('current_leg_id', '')));
        $agentExt = trim((string) $request->input('agent_extension', $request->input('extension', '')));
        $answered = $request->has('answered') ? (bool) $request->input('answered') : false;
        $wrapupTrigger = trim((string) $request->input('wrapup_trigger', 'customer_hangup'));
        $localFlowType = trim((string) $request->input('local_flow_type', 'normal'));
        $customerPhone = trim((string) $request->input('customer_phone', $request->input('phone', '')));
        $callStartTime = (int) $request->input('call_start_time', 0);
        $callEndTime = (int) $request->input('call_end_time', 0);

        if (empty($agentExt)) {
            return response()->json([
                'code' => 400,
                'message' => self::INVALID_REQUEST,
                'data' => [
                    'show_wrapup' => false,
                    'reason' => 'MISSING_AGENT_EXTENSION',
                ],
            ], 400);
        }

        // CHẶN BẢO VỆ SỚM: Tác vụ giám sát của Supervisor tuyệt đối không mở popup Wrap-up và không ghi DB
        if ($localFlowType === 'supervisor_monitoring') {
            return response()->json([
                'code' => 200,
                'message' => 'Không mở popup: SUPERVISOR_MONITORING_CALL',
                'data' => [
                    'show_wrapup' => false,
                    'reason' => 'SUPERVISOR_MONITORING_CALL',
                    'flow_type' => 'supervisor_monitoring',
                    'call_context' => null,
                    'existing_ticket' => null,
                ],
            ], 200);
        }

        // HẠN CHẾ TÌM CDR ±180 GIÂY:
        // Khi UI đã gửi root_call_id/linkedid hợp lệ: Tuyệt đối không quét CDR theo số điện thoại và thời gian
        $hasValidCanonicalId = (! empty($rootCallId) && ! CallFlowService::isPlaceholderCallId($rootCallId) && $this->isAsteriskCanonicalId($rootCallId)) ||
            (! empty($legId) && ! CallFlowService::isPlaceholderCallId($legId) && $this->isAsteriskCanonicalId($legId));

        if (! $hasValidCanonicalId && ! empty($customerPhone)) {
            $cleanPhone = preg_replace('/\D/', '', (string) $customerPhone);
            $searchStart = ($callStartTime > 0) ? date('Y-m-d H:i:s', $callStartTime - 180) : date('Y-m-d H:i:s', strtotime('-15 minutes'));
            $searchEnd = ($callEndTime > 0) ? date('Y-m-d H:i:s', $callEndTime + 180) : date('Y-m-d H:i:s', time() + 60);

            $cdrCandidate = null;
            $connections = ['asteriskcdrdb', 'pbx01'];

            foreach ($connections as $conn) {
                try {
                    $tableName = ($conn === 'pbx01') ? 'asteriskcdrdb.cdr' : 'cdr';
                    $foundCdrs = DB::connection($conn)->table($tableName)
                        ->whereBetween('calldate', [$searchStart, $searchEnd])
                        ->where('src', 'not like', 'conf_%')
                        ->where('dst', 'not like', 'conf_%')
                        ->where(function ($q) use ($agentExt, $customerPhone, $cleanPhone) {
                            $q->where(function ($sub) use ($agentExt, $customerPhone, $cleanPhone) {
                                // Cuộc gọi ra qua trung kế: src là số hotline hiển thị (DID), máy nhánh nằm ở cnum / channel
                                $sub->where(function ($a) use ($agentExt) {
                                    $a->where('src', $agentExt)
                                        ->orWhere('cnum', $agentExt)
                                        ->orWhere('channel', 'like', "%/{$agentExt}-%");
                                })
                                    ->where(function ($p) use ($customerPhone, $cleanPhone) {
                                        $p->where('dst', $customerPhone);
                                        if (strlen($cleanPhone) >= 9) {
                                            $p->orWhere('dst', 'like', "%{$cleanPhone}%");
                                        }
                                    });
                            })->orWhere(function ($sub) use ($agentExt, $customerPhone, $cleanPhone) {
                                $sub->where(function ($p) use ($customerPhone, $cleanPhone) {
                                    $p->where('src', $customerPhone);
                                    if (strlen($cleanPhone) >= 9) {
                                        $p->orWhere('src', 'like', "%{$cleanPhone}%");
                                    }
                                })
                                    ->where(function ($a) use ($agentExt) {
                                        $a->where('dst', $agentExt)
                                            ->orWhere('dstchannel', 'like', "%/{$agentExt}-%")
                                            ->orWhere('channel', 'like', "%/{$agentExt}-%");
                                    });
                            });
                        })
                        ->select('uniqueid', 'linkedid', 'calldate', 'billsec', 'disposition', 'dstchannel', 'channel')
                        ->orderBy('calldate', 'desc')
                        ->get();

                    if ($foundCdrs->isNotEmpty()) {
                        // Sắp xếp ưu tiên: disposition=ANSWERED, thời gian gần nhất, billsec>0, đúng extension
                        // (thời gian xếp trước billsec để không lấy nhầm cuộc trước đó dài hơn của cùng số khách)
                        $baseTs = $callStartTime > 0 ? $callStartTime : time();
                        $sortedCdrs = $foundCdrs->sort(function ($a, $b) use ($agentExt, $baseTs) {
                            $aAns = (strtoupper($a->disposition ?? '') === 'ANSWERED') ? 1 : 0;
                            $bAns = (strtoupper($b->disposition ?? '') === 'ANSWERED') ? 1 : 0;
                            if ($aAns !== $bAns) {
                                return $bAns <=> $aAns;
                            }
                            $aTs = ! empty($a->calldate) ? strtotime($a->calldate) : 0;
                            $bTs = ! empty($b->calldate) ? strtotime($b->calldate) : 0;
                            $aDiff = abs($aTs - $baseTs);
                            $bDiff = abs($bTs - $baseTs);
                            if ($aDiff !== $bDiff) {
                                return $aDiff <=> $bDiff;
                            }
                            $aBill = (int) ($a->billsec ?? 0);
                            $bBill = (int) ($b->billsec ?? 0);
                            if ($aBill !== $bBill) {
                                return $bBill <=> $aBill;
                            }
                            $aExt = (strpos($a->dstchannel ?? '', "/{$agentExt}-") !== false || strpos($a->channel ?? '', "/{$agentExt}-") !== false || ($a->dst ?? '') === $agentExt) ? 1 : 0;
                            $bExt = (strpos($b->dstchannel ?? '', "/{$agentExt}-") !== false || strpos($b->channel ?? '', "/{$agentExt}-") !== false || ($b->dst ?? '') === $agentExt) ? 1 : 0;

                            return $bExt <=> $aExt;
                        });

                        $best = $sortedCdrs->first();
                        if ($best) {
                            $cdrCandidate = trim((string) ($best->linkedid ?: $best->uniqueid));
                            break;
                        }
                    }
                } catch (\Throwable $cdrErr) {
                    \Log::debug("[CallTicketController@checkWrapup] Lỗi tìm CDR {$conn}: ".$cdrErr->getMessage());
                }
            }

            if ($cdrCandidate) {
                \Log::info("[CallTicketController@checkWrapup] Đã tự động tìm thấy CDR duy nhất cho máy {$agentExt}: {$cdrCandidate}");
                $rootCallId = $cdrCandidate;
            }
        }

        try {
            $decision = CallFlowService::decideWrapup([
                'tenant_id' => (int) $tenant->id,
                'root_call_id' => $rootCallId,
                'leg_id' => $legId,
                'agent_extension' => $agentExt,
                'answered' => $answered,
                'wrapup_trigger' => $wrapupTrigger,
                'local_flow_type' => $localFlowType,
                'customer_phone' => $customerPhone,
                'call_start_time' => $callStartTime,
            ]);

            return response()->json([
                'code' => 200,
                'message' => $decision['show_wrapup'] ? 'Cấp quyền mở popup Wrap-up Ticket' : 'Không mở popup: '.$decision['reason'],
                'data' => $decision,
            ], 200);
        } catch (\Throwable $e) {
            \Log::error('[CallTicketController@checkWrapup] Lỗi thực thi decideWrapup: '.$e->getMessage()."\n".$e->getTraceAsString());

            return response()->json([
                'code' => 500,
                'message' => 'Không kiểm tra được bước xử lý sau cuộc gọi. Cuộc gọi vẫn được lưu ở tab Lịch sử cuộc gọi.',
                'data' => [
                    'show_wrapup' => false,
                    'reason' => 'SERVER_ERROR',
                ],
            ], 500);
        }
    }

    /**
     * 16.4. Tra cứu ngữ cảnh cuộc gọi chuyển tiếp (Blind Transfer / Attended Transfer / Consultation / Conference)
     * Endpoint: POST /api/v1/calls/resolve-context
     */
    public function resolveContextAction(Request $request)
    {
        $tenant = CurrentTenant::group();
        if (! $tenant) {
            return response()->json([
                'code' => 401,
                'message' => self::SESSION_INVALID,
                'data' => [
                    'success' => false,
                    'code' => 'UNAUTHORIZED_TENANT',
                    'call_context' => null,
                ],
            ], 401);
        }

        $targetExt = trim((string) $request->input('target_extension', $request->input('to_ext', $request->input('extension', ''))));
        $sourceExt = trim((string) $request->input('source_extension', $request->input('from_ext', '')));
        $legId = trim((string) $request->input('leg_id', $request->input('current_leg_id', '')));
        $callId = trim((string) $request->input('call_uniqueid', $request->input('call_id', $request->input('root_call_id', ''))));

        if (empty($targetExt)) {
            return response()->json([
                'code' => 400,
                'message' => self::INVALID_REQUEST,
                'data' => [
                    'success' => false,
                    'code' => 'MISSING_TARGET_EXTENSION',
                    'call_context' => null,
                ],
            ], 400);
        }

        $result = CallFlowService::resolveContext($targetExt, $legId, $sourceExt, $callId, (int) $tenant->id);

        $httpCode = $result['success'] ? 200 : ($result['code'] === 'AMBIGUOUS_CONTEXT' ? 409 : 200);

        return response()->json([
            'code' => $result['success'] ? 200 : ($result['code'] === 'AMBIGUOUS_CONTEXT' ? 409 : 404),
            'message' => $result['message'],
            'data' => $result,
        ], $httpCode);
    }

    /**
     * BIỂU ĐỒ TƯƠNG QUAN HIỆU SUẤT CUỘC GỌI & NHÂN SỰ TRỰC TUYẾN (WORKFORCE TIMELINE)
     * Tài liệu thiết kế: DOC 31
     * Endpoint: POST /api/v1/calls/workforce-timeline
     */
    public function getWorkforceTimeline(Request $request)
    {
        $startDate = $request->input('start_date', date('Y-m-d 00:00:00'));
        $endDate = $request->input('end_date', date('Y-m-d 23:59:59'));
        $groupId = $request->input('group_id', 'all');
        $agentExt = $request->input('agent_extension', 'all');
        $granularity = $request->input('granularity');

        // Khoảng ngày nhận từ client: sai định dạng làm strtotime trả false (vòng tạo khung chạy từ 1970),
        // khoảng quá dài tạo hàng triệu khung và nạp toàn bộ CDR vào bộ nhớ
        $rangeError = $this->validateWorkforceRange($startDate, $endDate);
        if ($rangeError !== null) {
            return response()->json(['code' => 400, 'status' => 'error', 'message' => $rangeError], 400);
        }

        if (empty($granularity)) {
            $isSameDay = substr($startDate, 0, 10) === substr($endDate, 0, 10);
            $granularity = $isSameDay ? 'hourly' : 'daily';
        }

        try {
            if (! CurrentTenant::group()) {
                return response()->json(['code' => 401, 'status' => 'error', 'message' => self::SESSION_INVALID], 401);
            }

            // 1. Lấy danh sách Group active động từ hệ thống
            $groupsQuery = FreshdeskGroup::where('status', 'active')->orderBy('group_name', 'ASC');
            $groupsList = $groupsQuery->get(['group_id', 'group_name', 'agent_ids']);

            // 2. Lấy ánh xạ nhân sự từ freshdesk_config & users
            $agentConfigs = FreshdeskConfig::whereNotNull('extension')
                ->where('extension', '!=', '')
                ->get()
                ->keyBy('fd_userId');

            $systemAgentMap = [];
            foreach ($agentConfigs as $fc) {
                $ext = trim((string) $fc->extension);
                $name = trim((string) $fc->fd_name);
                if ($ext) {
                    $systemAgentMap[$ext] = $name ?: "Nhân viên máy {$ext}";
                }
            }

            try {
                $dbUsers = \DB::table('users')->where('status', 'active')->whereNotNull('extension')->where('extension', '!=', '')->get();
                foreach ($dbUsers as $u) {
                    $ext = trim((string) $u->extension);
                    $uName = trim(($u->firstName ?? '').' '.($u->lastName ?? ''));
                    if (empty($uName)) {
                        $uName = trim((string) ($u->userCode ?? ''));
                    }
                    if ($ext && empty($systemAgentMap[$ext])) {
                        $systemAgentMap[$ext] = $uName ?: "Nhân viên máy {$ext}";
                    }
                }
            } catch (\Exception $uErr) {
                \Log::warning('[getWorkforceTimeline] Lỗi truy vấn Users: '.$uErr->getMessage());
            }

            // 3. Nếu có lọc theo Group thì thu hẹp danh sách máy nhánh mục tiêu
            $targetExtensions = null;
            if (! empty($groupId) && $groupId !== 'all') {
                // Nhóm không tồn tại / đã ngừng: không có máy nhánh nào (không trả dữ liệu toàn hệ thống)
                $targetExtensions = [];
                $selectedGrp = $groupsList->firstWhere('group_id', $groupId);
                if ($selectedGrp) {
                    $agentIds = is_array($selectedGrp->agent_ids) ? $selectedGrp->agent_ids : (json_decode($selectedGrp->agent_ids, true) ?: []);
                    $targetExtensions = [];
                    foreach ($agentIds as $aId) {
                        if (isset($agentConfigs[$aId])) {
                            $ext = trim((string) $agentConfigs[$aId]->extension);
                            if ($ext) {
                                $targetExtensions[$ext] = true;
                            }
                        }
                    }
                }
            }

            // 4. Query dữ liệu cuộc gọi CDR trong khoảng thời gian
            $cdrRows = collect([]);
            try {
                $cdrQuery = \DB::connection('asteriskcdrdb')->table('cdr')
                    ->whereBetween('calldate', [$startDate, $endDate])
                    ->select('src', 'dst', 'channel', 'dstchannel', 'disposition', 'billsec', 'duration', 'calldate', 'uniqueid', 'linkedid', 'lastapp', 'dcontext');

                $cdrRows = $cdrQuery->orderBy('calldate', 'ASC')->get();
            } catch (\Exception $cdrErr) {
                \Log::warning('[getWorkforceTimeline] Lỗi truy vấn CDR: '.$cdrErr->getMessage());
            }

            // 4.1. Tổng hợp các CDR raw legs thành phiên cuộc gọi nghiệp vụ độc lập
            $callSessions = [];
            try {
                $aggregator = app(WorkforceCallSessionAggregator::class);
                $callSessions = $aggregator->aggregate($cdrRows, array_keys($systemAgentMap));
            } catch (\Exception $aggErr) {
                \Log::warning('[getWorkforceTimeline] Lỗi tổng hợp phiên CDR: '.$aggErr->getMessage());
            }

            // 5. Chuẩn bị các khe thời gian (time slots)
            $timelineBins = [];
            $isSameDay = substr($startDate, 0, 10) === substr($endDate, 0, 10);

            if ($granularity === 'hourly') {
                $startHour = 8;
                $endHour = 18;
                foreach ($cdrRows as $r) {
                    $h = (int) date('H', strtotime($r->calldate));
                    if ($h < $startHour && $h >= 6) {
                        $startHour = $h;
                    }
                    if ($h > $endHour && $h <= 22) {
                        $endHour = $h;
                    }
                }

                if ($isSameDay) {
                    for ($h = $startHour; $h <= $endHour; $h++) {
                        $slotKey = sprintf('%02d:00', $h);
                        $timelineBins[$slotKey] = [
                            'slot_key' => $slotKey,
                            'time_slot' => $slotKey,
                            'full_date' => substr($startDate, 0, 10),
                            'date_display' => date('d/m', strtotime(substr($startDate, 0, 10))),
                            'day' => date('d', strtotime(substr($startDate, 0, 10))),
                            'month' => date('m', strtotime(substr($startDate, 0, 10))),
                            'is_new_day' => ($h === $startHour),
                            'answered' => 0,
                            'missed' => 0,
                            'total' => 0,
                            'connection_rate' => 0.0,
                            'agents_online_count' => 0,
                            'agents_detail' => [],
                        ];
                    }
                } else {
                    // Chuỗi thời gian liên tục nhiều ngày theo giờ (Hỗ trợ Zoom & Pan phong cách TradingView)
                    $startTs = strtotime(substr($startDate, 0, 10));
                    $endTs = strtotime(substr($endDate, 0, 10));
                    for ($ts = $startTs; $ts <= $endTs; $ts += 86400) {
                        $curDate = date('Y-m-d', $ts);
                        $isFirstHour = true;
                        for ($h = $startHour; $h <= $endHour; $h++) {
                            $slotKey = sprintf('%s %02d:00', $curDate, $h);
                            $timelineBins[$slotKey] = [
                                'slot_key' => $slotKey,
                                'time_slot' => sprintf('%02d:00', $h),
                                'full_date' => $curDate,
                                'date_display' => date('d/m', $ts),
                                'day' => date('d', $ts),
                                'month' => date('m', $ts),
                                'is_new_day' => $isFirstHour,
                                'answered' => 0,
                                'missed' => 0,
                                'total' => 0,
                                'connection_rate' => 0.0,
                                'agents_online_count' => 0,
                                'agents_detail' => [],
                            ];
                            $isFirstHour = false;
                        }
                    }
                }
            } else {
                $startTs = strtotime(substr($startDate, 0, 10));
                $endTs = strtotime(substr($endDate, 0, 10));
                for ($ts = $startTs; $ts <= $endTs; $ts += 86400) {
                    $slotKey = date('Y-m-d', $ts);
                    $displaySlot = date('d/m', $ts);
                    $timelineBins[$slotKey] = [
                        'slot_key' => $slotKey,
                        'time_slot' => $displaySlot,
                        'full_date' => $slotKey,
                        'date_display' => $displaySlot,
                        'day' => date('d', $ts),
                        'month' => date('m', $ts),
                        'is_new_day' => true,
                        'answered' => 0,
                        'missed' => 0,
                        'total' => 0,
                        'connection_rate' => 0.0,
                        'agents_online_count' => 0,
                        'agents_detail' => [],
                    ];
                }
            }

            // 6. Điền dữ liệu cuộc gọi theo phiên vào các khe thời gian
            // Thành công / nhỡ / tỷ lệ kết nối chỉ tính cuộc khách gọi vào (khớp thẻ hàng đợi; gồm cả gọi thẳng máy nhánh).
            // Cuộc gọi ra đếm riêng (khối lượng việc của Agent); cuộc gọi nội bộ giữa các máy nhánh không tính.
            $agentPerSlot = [];
            $totalAnswered = 0;
            $totalMissed = 0;
            $totalOutbound = 0;
            $totalOutboundAnswered = 0;

            foreach ($callSessions as $session) {
                $sessionAgents = $session['agents'];
                $direction = $session['direction'] ?? 'inbound';
                if ($direction === 'internal') {
                    continue;
                }
                $isOutbound = $direction === 'outbound';

                // Áp dụng bộ lọc Group ở cấp phiên
                if ($targetExtensions !== null) {
                    $hasGroupAgent = false;
                    foreach ($sessionAgents as $ag) {
                        if (isset($targetExtensions[$ag])) {
                            $hasGroupAgent = true;
                            break;
                        }
                    }
                    if (! $hasGroupAgent) {
                        continue;
                    }
                }

                // Áp dụng bộ lọc Agent ở cấp phiên
                if (! empty($agentExt) && $agentExt !== 'all') {
                    if (! in_array($agentExt, $sessionAgents, true)) {
                        continue;
                    }
                }

                $calldate = $session['start_time'];
                if ($granularity === 'hourly') {
                    $slotKey = $isSameDay
                        ? sprintf('%02d:00', (int) date('H', strtotime($calldate)))
                        : date('Y-m-d H:00', strtotime($calldate));
                } else {
                    $slotKey = date('Y-m-d', strtotime($calldate));
                }

                if (! isset($timelineBins[$slotKey])) {
                    $cTs = strtotime($calldate);
                    $timelineBins[$slotKey] = [
                        'slot_key' => $slotKey,
                        'time_slot' => ($granularity === 'hourly') ? sprintf('%02d:00', (int) date('H', $cTs)) : date('d/m', $cTs),
                        'full_date' => date('Y-m-d', $cTs),
                        'date_display' => date('d/m', $cTs),
                        'day' => date('d', $cTs),
                        'month' => date('m', $cTs),
                        'is_new_day' => false,
                        'answered' => 0,
                        'missed' => 0,
                        'total' => 0,
                        'connection_rate' => 0.0,
                        'agents_online_count' => 0,
                        'agents_detail' => [],
                    ];
                }

                // Cập nhật số phiên cho slot: gọi ra đếm riêng, gọi vào tính thành công / nhỡ
                if ($isOutbound) {
                    $timelineBins[$slotKey]['outbound_total'] = ($timelineBins[$slotKey]['outbound_total'] ?? 0) + 1;
                    $totalOutbound++;
                    if ($session['is_answered']) {
                        $timelineBins[$slotKey]['outbound_answered'] = ($timelineBins[$slotKey]['outbound_answered'] ?? 0) + 1;
                        $totalOutboundAnswered++;
                    }
                } elseif ($session['is_answered']) {
                    $timelineBins[$slotKey]['answered']++;
                    $totalAnswered++;
                } elseif ($session['is_missed']) {
                    $timelineBins[$slotKey]['missed']++;
                    $totalMissed++;
                }

                // Ghi nhận các agent tham gia xử lý cuộc gọi trong slot
                foreach ($sessionAgents as $agExt) {
                    if ($targetExtensions !== null && ! isset($targetExtensions[$agExt])) {
                        continue;
                    }
                    if (! empty($agentExt) && $agentExt !== 'all' && $agExt !== $agentExt) {
                        continue;
                    }

                    if (! isset($agentPerSlot[$slotKey])) {
                        $agentPerSlot[$slotKey] = [];
                    }
                    if (! isset($agentPerSlot[$slotKey][$agExt])) {
                        $agentPerSlot[$slotKey][$agExt] = [
                            'extension' => (string) $agExt,
                            'name' => $systemAgentMap[$agExt] ?? "Máy {$agExt}",
                            'is_online' => true,
                            'answered' => 0,
                            'missed' => 0,
                            'outbound' => 0,
                            'outbound_answered' => 0,
                        ];
                    }

                    if ($isOutbound) {
                        $agentPerSlot[$slotKey][$agExt]['outbound']++;
                        if ($session['is_answered']) {
                            $agentPerSlot[$slotKey][$agExt]['outbound_answered']++;
                        }
                    } elseif ($session['is_answered']) {
                        $agentPerSlot[$slotKey][$agExt]['answered']++;
                    } elseif ($session['is_missed']) {
                        $agentPerSlot[$slotKey][$agExt]['missed']++;
                    }
                }
            }

            // Sắp xếp thứ tự thời gian tăng dần
            ksort($timelineBins);

            // 7. Tổng hợp số agent và chi tiết cho từng slot
            $timelineList = [];
            $sumAgents = 0;
            $slotWithAgents = 0;

            foreach ($timelineBins as $slotKey => &$bin) {
                $tot = $bin['answered'] + $bin['missed'];
                $bin['total'] = $tot;
                $bin['outbound_total'] = $bin['outbound_total'] ?? 0;
                $bin['outbound_answered'] = $bin['outbound_answered'] ?? 0;
                $bin['connection_rate'] = $tot > 0 ? round(($bin['answered'] / $tot) * 100, 1) : 0.0;

                $agentsDetail = isset($agentPerSlot[$slotKey]) ? array_values($agentPerSlot[$slotKey]) : [];
                $agentCount = count($agentsDetail);

                $bin['agents_online_count'] = $agentCount;
                $bin['agents_detail'] = $agentsDetail;

                if ($agentCount > 0) {
                    $sumAgents += $agentCount;
                    $slotWithAgents++;
                }

                $timelineList[] = $bin;
            }
            unset($bin);

            $avgAgents = $slotWithAgents > 0 ? round($sumAgents / $slotWithAgents, 1) : 0.0;
            $totalCalls = $totalAnswered + $totalMissed;

            // Danh sách agents dùng cho dropdown lọc agent trên giao diện
            $agentsForFilter = [];
            foreach ($systemAgentMap as $ext => $name) {
                if ($targetExtensions !== null && ! isset($targetExtensions[$ext])) {
                    continue;
                }
                $agentsForFilter[] = [
                    'extension' => (string) $ext,
                    'name' => $name,
                ];
            }

            return response()->json([
                'code' => 200,
                'message' => 'Thành công',
                'data' => [
                    'granularity' => $granularity,
                    'date_range' => [
                        'start_date' => $startDate,
                        'end_date' => $endDate,
                    ],
                    'group_id' => $groupId,
                    'summary' => [
                        'total_calls' => $totalCalls,
                        'total_answered' => $totalAnswered,
                        'total_missed' => $totalMissed,
                        'total_outbound' => $totalOutbound,
                        'total_outbound_answered' => $totalOutboundAnswered,
                        'avg_agents_online' => $avgAgents,
                    ],
                    'timeline' => $timelineList,
                    'groups' => $groupsList->map(function ($g) {
                        return [
                            'group_id' => (string) $g->group_id,
                            'group_name' => $g->group_name,
                        ];
                    }),
                    'agents' => $agentsForFilter,
                ],
            ], 200);

        } catch (\Exception $e) {
            \Log::error('[getWorkforceTimeline] Lỗi: '.$e->getMessage().' tại dòng '.$e->getLine());

            return response()->json([
                'code' => 500,
                'message' => 'Không tải được báo cáo. Vui lòng thử lại.',
            ], 500);
        }
    }

    /**
     * "Đã nhận X cuộc gọi" trên thẻ nhân viên màn Giám sát: số cuộc nhận qua hàng đợi trong khoảng đang lọc (queue_log).
     * Bộ đếm CallsTaken của tổng đài tính từ lúc máy đăng nhập hàng đợi (có thể nhiều ngày) nên chỉ dùng khi không đọc được queue_log;
     * trước đây lấy số lớn hơn của hai nguồn làm con số không đổi theo bộ lọc.
     */
    public static function agentCallsTakenInRange(bool $queueLogLoaded, int $queueLogCount, int $amiCallsTaken): int
    {
        return $queueLogLoaded ? $queueLogCount : $amiCallsTaken;
    }

    /**
     * BÁO CÁO GIÁM SÁT TRỰC TIẾP & WALLBOARD (SERVER-SIDE METADATA AGGREGATION)
     * API gom toàn bộ dữ liệu: Bento KPI, Danh sách Hàng đợi và Lưới nhân sự đang trực
     * Endpoint: POST /api/v1/monitoring/live-wallboard
     */
    public function getLiveWallboardMetadata(Request $request)
    {
        try {
            $group = CurrentTenant::group();
            if (! $group) {
                return response()->json([
                    'code' => 400,
                    'message' => self::SESSION_INVALID,
                ], 400);
            }

            // 1. Xác định khoảng thời gian lọc (Mặc định: Hôm nay)
            $now = new \DateTime;
            $tfKey = $request->input('timeframe') ?: '';
            $tfLabel = 'Hôm nay';

            if ($tfKey === '3hours') {
                $threeHoursAgo = (clone $now)->modify('-3 hours');
                $startDate = $threeHoursAgo->format('Y-m-d H:i:s');
                $endDate = $now->format('Y-m-d H:i:s');
                $tfLabel = '3 giờ qua';
            } elseif ($tfKey === 'week') {
                $monday = (clone $now)->modify('monday this week');
                $startDate = $monday->format('Y-m-d 00:00:00');
                $endDate = $now->format('Y-m-d 23:59:59');
                $tfLabel = 'Tuần này';
            } elseif ($tfKey === 'month') {
                $startDate = $now->format('Y-m-01 00:00:00');
                $endDate = $now->format('Y-m-d 23:59:59');
                $tfLabel = 'Tháng này';
            } elseif ($tfKey === 'today') {
                $startDate = $now->format('Y-m-d 00:00:00');
                $endDate = $now->format('Y-m-d 23:59:59');
                $tfLabel = 'Hôm nay';
            } else {
                $todayStart = $now->format('Y-m-d 00:00:00');
                $todayEnd = $now->format('Y-m-d 23:59:59');
                $startDate = $request->input('startDate') ?: $request->input('start_date') ?: $todayStart;
                $endDate = $request->input('endDate') ?: $request->input('end_date') ?: $todayEnd;
                $tfKey = 'custom';
                $tfLabel = 'Hôm nay';
            }

            // 2. Nạp danh mục Tên nhân viên từ FreshdeskConfig và bảng users của đúng tenant hiện tại
            $agentNameMap = [];
            // Agent của tenant đã gán máy nhánh (không tính tài khoản đã xóa): Agent không còn trong hàng đợi nào hiển thị Ngoại tuyến
            $configuredAgentNames = [];
            try {
                $fdConfigs = FreshdeskConfig::where('groupId', $group->id)
                    ->whereNotNull('extension')
                    ->where('extension', '!=', '')
                    ->get();
                foreach ($fdConfigs as $fc) {
                    $ext = trim((string) $fc->extension);
                    if ($ext) {
                        $agentNameMap[$ext] = trim((string) $fc->fd_name);
                        if (strtolower((string) $fc->status) !== 'trash') {
                            $configuredAgentNames[$ext] = $agentNameMap[$ext];
                        }
                    }
                }
            } catch (\Exception $e) {
            }

            try {
                $dbUsers = DB::table('users')->where('groupId', $group->id)->get();
                foreach ($dbUsers as $u) {
                    $ext = trim((string) ($u->extension ?: $u->userCode));
                    $name = trim((string) ($u->name ?: ($u->lastName.' '.$u->firstName)));
                    if ($ext && ! empty($name) && empty($agentNameMap[$ext])) {
                        $agentNameMap[$ext] = $name;
                    }
                }
            } catch (\Exception $e) {
            }

            // 3. Lấy trạng thái thời gian thực từ Asterisk AMI bằng 1 lượt gọi AMI QueueStatus
            $pbxConnected = false;
            $pbxError = '';
            $amiQueues = [];
            $amiMembers = [];

            try {
                $amiResult = AsteriskAmiService::getQueueStatus($group->connector_server);
                if (! empty($amiResult['success'])) {
                    $pbxConnected = true;
                    $amiQueues = $amiResult['queues'] ?? [];
                    $amiMembers = $amiResult['members'] ?? [];
                }
            } catch (\Throwable $amiErr) {
                $pbxConnected = false;
                $pbxError = $amiErr->getMessage();
                \Log::warning('[getLiveWallboardMetadata] Lỗi kết nối Asterisk AMI: '.$pbxError);
            }

            // 2.1. Cấu hình ngưỡng cảnh báo & ngưỡng SLA từ cấu hình hệ thống
            $defaultAlertRanges = [
                'success' => [
                    ['min' => 90, 'max' => 100, 'color' => '#10b981', 'label' => '≥90%', 'status' => 'good'],
                    ['min' => 80, 'max' => 89.99, 'color' => '#eab308', 'label' => '80-<90%', 'status' => 'warning'],
                    ['min' => 70, 'max' => 79.99, 'color' => '#f97316', 'label' => '70-<80%', 'status' => 'danger'],
                    ['min' => 0, 'max' => 69.99, 'color' => '#ef4444', 'label' => '<70%', 'status' => 'danger'],
                ],
                'sla' => [
                    ['min' => 90, 'max' => 100, 'color' => '#10b981', 'label' => '≥90%', 'status' => 'good'],
                    ['min' => 80, 'max' => 89.99, 'color' => '#eab308', 'label' => '80-<90%', 'status' => 'warning'],
                    ['min' => 70, 'max' => 79.99, 'color' => '#f97316', 'label' => '70-<80%', 'status' => 'danger'],
                    ['min' => 0, 'max' => 69.99, 'color' => '#ef4444', 'label' => '<70%', 'status' => 'danger'],
                ],
                'hold_time' => [
                    ['min' => 0, 'max' => 14.99, 'color' => '#10b981', 'label' => '<15s', 'status' => 'good'],
                    ['min' => 15, 'max' => 29.99, 'color' => '#f97316', 'label' => '15-<30s', 'status' => 'warning'],
                    ['min' => 30, 'max' => 60, 'color' => '#b45309', 'label' => '30-60s', 'status' => 'danger'],
                    ['min' => 60.01, 'max' => 999999, 'color' => '#ef4444', 'label' => '>60s', 'status' => 'danger'],
                ],
                'waiting_alert' => [
                    'trigger_count' => 1,
                    'wave_animation' => true,
                    'wave_color' => '#ef4444',
                ],
            ];

            $slaThresholdSec = 20;
            $customConfig = [];
            if (! empty($group->config_dashboard)) {
                $decoded = is_string($group->config_dashboard) ? json_decode($group->config_dashboard, true) : $group->config_dashboard;
                if (is_array($decoded)) {
                    if (isset($decoded['sla_threshold_seconds']) && is_numeric($decoded['sla_threshold_seconds'])) {
                        $slaThresholdSec = (int) $decoded['sla_threshold_seconds'];
                    }
                    if (isset($decoded['monitoring_alert_ranges']) && is_array($decoded['monitoring_alert_ranges'])) {
                        $customConfig = $decoded['monitoring_alert_ranges'];
                    }
                }
            }
            $alertRanges = array_merge($defaultAlertRanges, $customConfig);

            $resolveStatus = function ($val, $type) use ($alertRanges) {
                $ranges = $alertRanges[$type] ?? ($type === 'success' ? ($alertRanges['sla'] ?? []) : []);
                foreach ($ranges as $r) {
                    if ($val >= $r['min'] && $val <= $r['max']) {
                        return $r['status'] ?? 'good';
                    }
                }

                return 'good';
            };

            // Nếu PBX mất kết nối, báo lỗi rõ ràng để Frontend hiển thị trạng thái ngắt kết nối
            if (! $pbxConnected) {
                \Log::warning('[getLiveWallboardMetadata] Không kết nối được tổng đài: '.$pbxError);

                return response()->json([
                    'code' => 200,
                    'message' => 'Không kết nối được tổng đài, số liệu trực tiếp có thể chưa đầy đủ.',
                    'data' => [
                        'pbx_connected' => false,
                        // Chi tiết (địa chỉ tổng đài, lỗi socket) đã ghi log ở trên, không trả cho trình duyệt
                        'pbx_error' => 'Không thể kết nối tổng đài',
                        'data_source' => 'asterisk_ami',
                        'timestamp' => 0,
                        'timeframe' => [
                            'key' => $tfKey,
                            'label' => $tfLabel,
                            'start' => $startDate,
                            'end' => $endDate,
                        ],
                        'bento' => [
                            'active_calls' => 0,
                            'waiting_calls' => 0,
                            'total_received' => 0,
                            'total_answered' => 0,
                            'total_abandoned' => 0,
                            'success_rate' => 0.0,
                            'sla_percentage' => 0.0,
                            'sla_rate' => 0.0,
                            'total_wait_sec' => 0,
                            'asa_seconds' => 0,
                            'asa_formatted' => '00m 00s',
                            'total_talk_sec' => 0,
                            'aht_seconds' => 0,
                            'aht_formatted' => '00m 00s',
                            'available_agents' => 0,
                            'total_agents' => 0,
                            'in_call_agents' => 0,
                            'ringing_agents' => 0,
                            'paused_agents' => 0,
                            'offline_agents' => 0,
                            'success_status' => 'good',
                            'asa_status' => 'good',
                        ],
                        'agent_summary' => [
                            'total' => 0,
                            'available' => 0,
                            'in_call' => 0,
                            'ringing' => 0,
                            'paused' => 0,
                            'offline' => 0,
                        ],
                        'queues' => [],
                        'agents' => [],
                        'alert_ranges' => $alertRanges,
                    ],
                ], 200);
            }

            // 4. Lấy danh mục Queue thực tế từ FreePBX queues_config và Asterisk AMI (Loại bỏ 'default')
            $freePbxQueues = [];
            try {
                $qConfigs = DB::connection('pbx01')->table('queues_config')->select('extension', 'descr')->get();
                foreach ($qConfigs as $qc) {
                    $qExt = trim((string) $qc->extension);
                    if ($qExt !== '' && strtolower($qExt) !== 'default') {
                        $freePbxQueues[$qExt] = trim((string) ($qc->descr ?: "Hàng đợi {$qExt}"));
                    }
                }
            } catch (\Exception $e) {
                \Log::debug('[getLiveWallboardMetadata] Không thể đọc queues_config từ pbx01: '.$e->getMessage());
            }

            // Giao hai danh sách: FreePBX queues_config và AMI QueueStatus
            // Loại bỏ hoàn toàn queue hệ thống 'default', không phụ thuộc group_hotline
            $activeBusinessQueues = [];
            if (! empty($freePbxQueues)) {
                foreach ($freePbxQueues as $qId => $qDescr) {
                    if (isset($amiQueues[$qId]) || empty($amiQueues)) {
                        $activeBusinessQueues[$qId] = $qDescr;
                    } elseif (! empty($freePbxQueues)) {
                        $activeBusinessQueues[$qId] = $qDescr;
                    }
                }
            }
            if (empty($activeBusinessQueues)) {
                foreach ($amiQueues as $qId => $qInfo) {
                    if (strtolower($qId) !== 'default' && $qId !== '') {
                        $activeBusinessQueues[$qId] = "Hàng đợi {$qId}";
                    }
                }
            }
            $businessQueueIds = array_keys($activeBusinessQueues);

            // 5. Lấy quân số đang trực hoàn toàn từ AMI QueueMember (Một agent có thể thuộc nhiều queue)
            $tenantMembersMap = [];

            foreach ($amiMembers as $m) {
                $qId = (string) ($m['queue'] ?? '');
                // Chỉ nhận thành viên thuộc các queue nghiệp vụ của tenant
                if (isset($activeBusinessQueues[$qId])) {
                    $ext = trim((string) ($m['extension'] ?? ''));
                    if ($ext === '') {
                        continue;
                    }

                    if (! isset($tenantMembersMap[$ext])) {
                        $tenantMembersMap[$ext] = [
                            'extension' => $ext,
                            'name' => $agentNameMap[$ext] ?? "Máy nhánh {$ext}",
                            'status' => $m['status'],
                            'pause_reason' => $m['pause_reason'] ?? '',
                            'queues' => [$qId],
                            'calls_taken' => (int) ($m['calls_taken'] ?? 0),
                        ];
                    } else {
                        if (! in_array($qId, $tenantMembersMap[$ext]['queues'])) {
                            $tenantMembersMap[$ext]['queues'][] = $qId;
                        }
                        // Nếu nhân viên trực nhiều queue, chọn trạng thái bận hơn
                        if ($m['status'] === 'in_call' || ($m['status'] === 'ringing' && $tenantMembersMap[$ext]['status'] !== 'in_call')) {
                            $tenantMembersMap[$ext]['status'] = $m['status'];
                        } elseif ($m['status'] === 'paused' && $tenantMembersMap[$ext]['status'] === 'available') {
                            $tenantMembersMap[$ext]['status'] = 'paused';
                            $tenantMembersMap[$ext]['pause_reason'] = $m['pause_reason'] ?? '';
                        }
                    }
                }
            }

            // 5a. Agent đã gán máy nhánh nhưng không còn là thành viên hàng đợi nào (bấm "Rời hết"): hiển thị Ngoại tuyến
            $tenantMembersMap = \App\Services\WallboardOfflineAgents::withUnqueuedAgents($tenantMembersMap, $configuredAgentNames);

            // 5b. Nội dung lý do OTHER do Agent nhập (tổng đài chỉ biết mã OTHER) lấy từ dòng trạng thái đang mở trong agent_status_logs
            try {
                $otherNotes = DB::table('agent_status_logs')
                    ->where('tenant_id', $group->id)
                    ->whereNull('ended_at')
                    ->where('reason_name', self::AUX_REASON_OTHER)
                    ->whereNotNull('reason_note')
                    ->pluck('reason_note', 'extension');
                foreach ($tenantMembersMap as $ext => $member) {
                    $isOtherPause = strtoupper((string) $member['pause_reason']) === self::AUX_REASON_OTHER;
                    $tenantMembersMap[$ext]['pause_note'] = ($isOtherPause && isset($otherNotes[$ext])) ? (string) $otherNotes[$ext] : '';
                }
            } catch (\Exception $e) {
                \Log::debug('[CallTicketController@getLiveWallboardMetadata] Lỗi đọc nội dung lý do OTHER: '.$e->getMessage());
            }

            // 5c. Giữ máy: tổng đài vẫn báo InUse khi WebRTC giữ máy, nên lấy ON_HOLD từ dòng trạng thái đang mở Softphone đã ghi (chỉ áp dụng khi AMI báo đang gọi)
            try {
                $holdExts = DB::table('agent_status_logs')
                    ->where('tenant_id', $group->id)
                    ->whereNull('ended_at')
                    ->where('status', 'ON_HOLD')
                    ->pluck('extension')
                    ->all();
                $holdMap = array_flip(array_map('strval', $holdExts));
                foreach ($tenantMembersMap as $ext => $member) {
                    $tenantMembersMap[$ext]['on_hold'] = $member['status'] === 'in_call' && isset($holdMap[(string) $ext]);
                }
            } catch (\Exception $e) {
                \Log::debug('[CallTicketController@getLiveWallboardMetadata] Lỗi đọc trạng thái giữ máy: '.$e->getMessage());
            }

            // 5d. Tham vấn / hội nghị: đọc kênh đang mở trên tổng đài, chỉ hỏi khi có máy đang gọi
            $hasBusyMember = false;
            foreach ($tenantMembersMap as $member) {
                $hasBusyMember = $hasBusyMember || $member['status'] === 'in_call';
            }
            $callModes = $hasBusyMember ? AsteriskAmiService::getAgentCallModes($group->connector_server) : [];
            foreach ($tenantMembersMap as $ext => $member) {
                $mode = ($member['status'] === 'in_call') ? ($callModes[(string) $ext] ?? null) : null;
                $tenantMembersMap[$ext]['call_mode'] = $mode['mode'] ?? '';
                $tenantMembersMap[$ext]['call_peer'] = $mode['peer'] ?? '';
            }

            // 7. Chuyển KPI lịch sử sang bảng queue_log (Bỏ suy luận CDR không chuẩn xác)
            $queueLogStats = [];
            $agentCallsTakenMap = [];
            $queueLogLoaded = false;
            $queueLogConn = null;
            $maxQueueLogId = 0;
            $lastQueueEventAt = '';

            $possibleConns = array_values(array_filter([$group->connector_server, 'voice_server_1', 'pbx01', 'asteriskcdrdb']));
            foreach ($possibleConns as $conn) {
                try {
                    $testCheck = DB::connection($conn)->table('queue_log')->limit(1)->first();
                    $queueLogConn = $conn;
                    break;
                } catch (\Exception $e) {
                }
            }

            if ($queueLogConn && ! empty($businessQueueIds)) {
                try {
                    $rawLogs = DB::connection($queueLogConn)->table('queue_log')
                        ->whereIn('queuename', $businessQueueIds)
                        ->whereBetween('time', [$startDate, $endDate])
                        ->whereIn('event', ['ENTERQUEUE', 'CONNECT', 'COMPLETEAGENT', 'COMPLETECALLER', 'TRANSFER', 'ABANDON', 'EXITWITHTIMEOUT', 'EXITEMPTY'])
                        ->select('id', 'time', 'queuename', 'event', 'agent', 'data1', 'data2', 'data3', 'data4')
                        ->get();
                    $queueLogLoaded = true;

                    foreach ($rawLogs as $row) {
                        $logId = isset($row->id) ? (int) $row->id : 0;
                        if ($logId > $maxQueueLogId) {
                            $maxQueueLogId = $logId;
                        }
                        $logTime = isset($row->time) ? (string) $row->time : '';
                        if ($logTime && $logTime > $lastQueueEventAt) {
                            $lastQueueEventAt = $logTime;
                        }

                        $qName = (string) $row->queuename;
                        $evt = strtoupper((string) $row->event);
                        $d1 = (int) $row->data1;
                        $d2 = (int) $row->data2;
                        $d3 = (int) $row->data3;
                        $d4 = (int) $row->data4;

                        if (! isset($queueLogStats[$qName])) {
                            $queueLogStats[$qName] = [
                                'received' => 0,
                                'answered' => 0,
                                'abandoned' => 0,
                                'total_talk_sec' => 0,
                                'total_wait_sec' => 0,
                                'sla_met' => 0,
                            ];
                        }

                        if ($evt === 'ENTERQUEUE') {
                            $queueLogStats[$qName]['received']++;
                        } elseif (in_array($evt, ['COMPLETEAGENT', 'COMPLETECALLER'])) {
                            $queueLogStats[$qName]['answered']++;
                            $queueLogStats[$qName]['total_wait_sec'] += $d1;
                            $queueLogStats[$qName]['total_talk_sec'] += $d2;
                            if ($d1 <= $slaThresholdSec) {
                                $queueLogStats[$qName]['sla_met']++;
                            }
                            $agentExt = AsteriskAmiService::extractExtension((string) $row->agent);
                            if ($agentExt) {
                                $agentCallsTakenMap[$agentExt] = ($agentCallsTakenMap[$agentExt] ?? 0) + 1;
                            }
                        } elseif ($evt === 'TRANSFER') {
                            $queueLogStats[$qName]['answered']++;
                            $queueLogStats[$qName]['total_wait_sec'] += $d3;
                            $queueLogStats[$qName]['total_talk_sec'] += $d4;
                            if ($d3 <= $slaThresholdSec) {
                                $queueLogStats[$qName]['sla_met']++;
                            }
                            $agentExt = AsteriskAmiService::extractExtension((string) $row->agent);
                            if ($agentExt) {
                                $agentCallsTakenMap[$agentExt] = ($agentCallsTakenMap[$agentExt] ?? 0) + 1;
                            }
                        } elseif (in_array($evt, ['ABANDON', 'EXITWITHTIMEOUT', 'EXITEMPTY'])) {
                            $queueLogStats[$qName]['abandoned']++;
                        }
                    }
                } catch (\Exception $qErr) {
                    \Log::warning("[getLiveWallboardMetadata] Lỗi truy vấn queue_log từ connection {$queueLogConn}: ".$qErr->getMessage());
                }
            }

            // 8. Hoàn thiện danh sách Agents và Bento Counters
            $finalAgentsList = [];
            $activeCallsCount = 0;
            $ringingAgentsCount = 0;
            $availableAgentsCount = 0;
            $pausedAgentsCount = 0;
            $offlineAgentsCount = 0;

            foreach ($tenantMembersMap as $ext => $agentInfo) {
                $status = $agentInfo['status'];
                if ($status === 'in_call') {
                    $activeCallsCount++;
                } elseif ($status === 'ringing') {
                    $ringingAgentsCount++;
                } elseif ($status === 'available') {
                    $availableAgentsCount++;
                } elseif ($status === 'paused') {
                    $pausedAgentsCount++;
                } else {
                    $offlineAgentsCount++;
                }

                $agentInfo['calls_taken'] = self::agentCallsTakenInRange($queueLogLoaded, (int) ($agentCallsTakenMap[$ext] ?? 0), (int) $agentInfo['calls_taken']);
                $finalAgentsList[] = $agentInfo;
            }

            $agentSummary = [
                'total' => count($finalAgentsList),
                'available' => $availableAgentsCount,
                'in_call' => $activeCallsCount,
                'ringing' => $ringingAgentsCount,
                'paused' => $pausedAgentsCount,
                'offline' => $offlineAgentsCount,
            ];

            // 9. Hoàn thiện danh sách Queues chuẩn cấu trúc Frontend
            $finalQueuesList = [];
            $totalWaitingCount = 0;
            $totalAllReceived = 0;
            $totalAllAnswered = 0;
            $totalAllAbandoned = 0;
            $totalAllSlaMet = 0;
            $totalAllWaitSec = 0;
            $totalAllTalkSec = 0;

            foreach ($businessQueueIds as $qId) {
                $qIdStr = (string) $qId;
                $qName = $activeBusinessQueues[$qIdStr] ?? "Hàng đợi {$qIdStr}";
                $stat = $queueLogStats[$qIdStr] ?? [
                    'received' => 0,
                    'answered' => 0,
                    'abandoned' => 0,
                    'total_talk_sec' => 0,
                    'total_wait_sec' => 0,
                    'sla_met' => 0,
                ];

                $wCount = isset($amiQueues[$qIdStr]) ? (int) $amiQueues[$qIdStr]['calls'] : 0;
                $totalWaitingCount += $wCount;

                $totalAllReceived += $stat['received'];
                $totalAllAnswered += $stat['answered'];
                $totalAllAbandoned += $stat['abandoned'];
                $totalAllSlaMet += $stat['sla_met'];
                $totalAllWaitSec += $stat['total_wait_sec'];
                $totalAllTalkSec += $stat['total_talk_sec'];

                $ansCount = $stat['answered'];
                $recCount = $stat['received'];
                $ahtSec = $ansCount > 0 ? (int) round($stat['total_talk_sec'] / $ansCount) : 0;
                $asaSec = $ansCount > 0 ? (int) round($stat['total_wait_sec'] / $ansCount) : 0;
                $successRate = $recCount > 0 ? round(($ansCount / $recCount) * 100, 1) : 0.0;
                $slaRate = $recCount > 0 ? round(($stat['sla_met'] / $recCount) * 100, 1) : 0.0;

                // Đếm quân số trực, sẵn sàng và đang thoại của từng queue từ danh sách thành viên AMI
                $qMembers = array_values(array_filter($finalAgentsList, function ($a) use ($qIdStr) {
                    return in_array($qIdStr, $a['queues']);
                }));
                $qTotalAgents = count($qMembers);
                $qAvailAgents = count(array_filter($qMembers, function ($a) {
                    return $a['status'] === 'available';
                }));
                $qInCallAgents = count(array_filter($qMembers, function ($a) {
                    return $a['status'] === 'in_call' || $a['status'] === 'ringing';
                }));

                $finalQueuesList[] = [
                    'queue_id' => $qIdStr,
                    'queue_name' => $qName,
                    'received' => $stat['received'],
                    'answered' => $stat['answered'],
                    'abandoned' => $stat['abandoned'],
                    'success_rate' => $successRate,
                    'sla_rate' => $slaRate,
                    'waiting_now' => $wCount,
                    'in_call' => $qInCallAgents,
                    'available_agents' => $qAvailAgents,
                    'total_agents' => $qTotalAgents,
                    'asa_seconds' => $asaSec,
                    'asa_formatted' => sprintf('%02dm %02ds', floor($asaSec / 60), $asaSec % 60),
                    'aht_seconds' => $ahtSec,
                    'aht_formatted' => sprintf('%02dm %02ds', floor($ahtSec / 60), $ahtSec % 60),
                    'success_status' => $resolveStatus($successRate, 'success'),
                    'asa_status' => $resolveStatus($asaSec, 'hold_time'),
                    'members' => $qMembers,
                ];
            }

            $overallSuccessRate = $totalAllReceived > 0 ? round(($totalAllAnswered / $totalAllReceived) * 100, 1) : 0.0;
            $overallSlaRate = $totalAllReceived > 0 ? round(($totalAllSlaMet / $totalAllReceived) * 100, 1) : 0.0;
            $overallAsaSec = $totalAllAnswered > 0 ? (int) round($totalAllWaitSec / $totalAllAnswered) : 0;
            $overallAhtSec = $totalAllAnswered > 0 ? (int) round($totalAllTalkSec / $totalAllAnswered) : 0;

            $bentoData = [
                'active_calls' => $activeCallsCount + $ringingAgentsCount,
                'waiting_calls' => $totalWaitingCount,
                'total_received' => $totalAllReceived,
                'total_answered' => $totalAllAnswered,
                'total_abandoned' => $totalAllAbandoned,
                'success_rate' => $overallSuccessRate,
                'sla_percentage' => $overallSlaRate,
                'sla_rate' => $overallSlaRate,
                'total_wait_sec' => $totalAllWaitSec,
                'asa_seconds' => $overallAsaSec,
                'asa_formatted' => sprintf('%02dm %02ds', floor($overallAsaSec / 60), $overallAsaSec % 60),
                'total_talk_sec' => $totalAllTalkSec,
                'aht_seconds' => $overallAhtSec,
                'aht_formatted' => sprintf('%02dm %02ds', floor($overallAhtSec / 60), $overallAhtSec % 60),
                'available_agents' => $availableAgentsCount,
                'total_agents' => count($finalAgentsList),
                'in_call_agents' => $activeCallsCount,
                'ringing_agents' => $ringingAgentsCount,
                'paused_agents' => $pausedAgentsCount,
                'offline_agents' => $offlineAgentsCount,
                'success_status' => $resolveStatus($overallSuccessRate, 'success'),
                'asa_status' => $resolveStatus($overallAsaSec, 'hold_time'),
            ];

            $actualDataRevision = "ql_{$maxQueueLogId}_{$totalAllReceived}_{$totalAllAnswered}_{$totalAllAbandoned}";
            $summaryHash = substr(hash('sha256', "{$totalAllReceived}-{$totalAllAnswered}-{$totalAllAbandoned}-{$totalWaitingCount}-{$activeCallsCount}-{$maxQueueLogId}"), 0, 32);

            return response()->json([
                'code' => 200,
                'message' => 'Thành công',
                'data' => [
                    'pbx_connected' => true,
                    'pbx_error' => '',
                    'data_source' => 'asterisk_ami',
                    'timestamp' => time(),
                    'generated_at' => (new \DateTime)->format('c'),
                    'revision' => $actualDataRevision,
                    'max_queue_log_id' => $maxQueueLogId,
                    'last_queue_event_at' => $lastQueueEventAt,
                    'summary_hash' => $summaryHash,
                    'timeframe' => [
                        'key' => $tfKey,
                        'label' => $tfLabel,
                        'start' => $startDate,
                        'end' => $endDate,
                    ],
                    'bento' => $bentoData,
                    'agent_summary' => $agentSummary,
                    'queues' => $finalQueuesList,
                    'agents' => $finalAgentsList,
                    'alert_ranges' => $alertRanges,
                ],
            ], 200);

        } catch (\Throwable $e) {
            \Log::error('[getLiveWallboardMetadata] Lỗi: '.$e->getMessage().' tại dòng '.$e->getLine());

            return response()->json([
                'code' => 500,
                'message' => 'Không tải được dữ liệu giám sát. Vui lòng thử lại.',
            ], 500);
        }
    }

    /**
     * CẬP NHẬT CẤU HÌNH NGƯỠNG CẢNH BÁO VÀ DẢI MÀU WALLBOARD
     * Endpoint: POST /api/v1/monitoring/update-alert-ranges
     */
    public function updateAlertRanges(Request $request)
    {
        try {
            $group = CurrentTenant::group();
            if (! $group) {
                return response()->json([
                    'code' => 400,
                    'message' => self::SESSION_INVALID,
                ], 400);
            }

            $ranges = $request->input('alert_ranges');
            if (! is_array($ranges)) {
                return response()->json([
                    'code' => 400,
                    'message' => self::INVALID_REQUEST,
                ], 400);
            }

            $currentConfig = [];
            if (! empty($group->config_dashboard)) {
                $currentConfig = is_string($group->config_dashboard) ? json_decode($group->config_dashboard, true) : $group->config_dashboard;
                if (! is_array($currentConfig)) {
                    $currentConfig = [];
                }
            }

            $currentConfig['monitoring_alert_ranges'] = $ranges;
            $group->config_dashboard = json_encode($currentConfig);
            $group->save();

            return response()->json([
                'code' => 200,
                'message' => 'Cập nhật cấu hình ngưỡng cảnh báo thành công',
                'data' => $ranges,
            ], 200);
        } catch (\Exception $e) {
            \Log::error('[updateAlertRanges] Lỗi: '.$e->getMessage());

            return response()->json([
                'code' => 500,
                'message' => 'Không lưu được ngưỡng cảnh báo. Vui lòng thử lại.',
            ], 500);
        }
    }

    /**
     * BÁO CÁO LỊCH SỬ CUỘC GỌI TOÀN DIỆN & QA (SERVER-SIDE METADATA AGGREGATION)
     * API gom toàn bộ dữ liệu: CDR, Khử trùng lặp Sub-CDR LinkedID, Ánh xạ Ticket thật và Blacklist
     * Endpoint: POST /api/v1/history/call-logs-metadata
     */
    /**
     * Máy nhánh nghe máy sớm nhất trong các chặng đã trả lời của một nhóm linkedid (CDR đọc theo thứ tự mới nhất trước,
     * nên phần tử đầu danh sách là máy nghe sau cùng, vd máy được mời hội nghị).
     *
     * @param  array<int, array{agent: string, startTs: int}>  $answeredLegs
     */
    private function firstAnsweredAgent(array $answeredLegs): string
    {
        $first = null;
        foreach ($answeredLegs as $leg) {
            if ($first === null || (int) $leg['startTs'] < (int) $first['startTs']) {
                $first = $leg;
            }
        }

        return $first ? (string) $first['agent'] : '';
    }

    /**
     * Kênh chặng đổ chuông của hàng đợi tới 1 máy nhánh (Local/2001@from-queue-000005a9;2)
     */
    public static function isQueueRingChannel(string $channel): bool
    {
        return preg_match('/^Local\/\d{3,5}@'.preg_quote(self::QUEUE_DIALPLAN_CONTEXT, '/').'/i', $channel) === 1;
    }

    /**
     * Số hàng đợi (dst của chặng Queue) theo linkedid, cho cuộc vào hàng đợi chưa ai nghe
     *
     * @param  string[]  $linkedIds
     * @return array<string, string> linkedid => số hàng đợi
     */
    private function queueNumbersByLinkedId(string $connection, string $table, array $linkedIds): array
    {
        $numbers = [];
        foreach (array_chunk(array_values(array_unique($linkedIds)), 500) as $chunk) {
            try {
                $rows = DB::connection($connection)->table($table)
                    ->whereIn('linkedid', $chunk)
                    ->whereRaw('lower(lastapp) = ?', ['queue'])
                    ->get(['linkedid', 'dst']);
            } catch (\Exception $e) {
                \Log::warning('[getCallLogsMetadata] Không tra được số hàng đợi của cuộc nhỡ: '.$e->getMessage());

                continue;
            }
            foreach ($rows as $row) {
                $queue = trim((string) $row->dst);
                $lid = (string) $row->linkedid;
                if ($queue !== '' && ! isset($numbers[$lid])) {
                    $numbers[$lid] = $queue;
                }
            }
        }

        return $numbers;
    }

    /**
     * Hàng đợi cần bổ sung cuộc "chỉ có chặng Queue" (khách chờ rồi tắt máy, chưa máy nào được đổ chuông) vào Lịch sử.
     * Chỉ khi danh sách máy nhánh gửi lên bao phủ mọi máy của hàng đợi (xem toàn bộ); Agent chỉ xem máy mình thì không thấy cuộc không đổ tới máy mình.
     * Cùng phạm vi hàng đợi với Báo cáo (CallReportService::getScopeQueues).
     *
     * @param  string[]  $requestedExts
     * @return string[] số hàng đợi, rỗng nếu không bổ sung
     */
    private function queueOnlyScope(Group $group, array $requestedExts): array
    {
        $requested = array_values(array_filter(array_map(fn ($e) => trim((string) $e), $requestedExts), 'strlen'));
        if (! $requested) {
            return [];
        }
        try {
            $hotlineExts = [];
            $hotlines = \App\Services\MitekNative\SharedTables::table('group_hotline')->where('groupId', $group->id)->where('status', 'publish')->pluck('extensions');
            foreach ($hotlines as $list) {
                foreach (explode(',', (string) $list) as $ext) {
                    if (trim($ext) !== '') {
                        $hotlineExts[trim($ext)] = true;
                    }
                }
            }
            if (! $hotlineExts || array_diff(array_keys($hotlineExts), $requested)) {
                return [];
            }

            return (new CallReportService($group))->getScopeQueues();
        } catch (\Exception $e) {
            \Log::warning('[getCallLogsMetadata] Không xác định được hàng đợi để bổ sung cuộc chỉ có chặng Queue: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Thêm các chặng Queue của cuộc chưa có chặng nào trong kết quả đã lọc máy nhánh (cuộc chưa đổ chuông tới máy nào),
     * kể cả cuộc mà CDR chỉ còn chặng phát bản ghi âm sau khi hết giờ chờ (HistoryQueueLegs)
     *
     * @param  \Illuminate\Support\Collection  $rows
     * @param  string[]  $queueNumbers
     * @return \Illuminate\Support\Collection
     */
    private function withQueueOnlyCdrLegs($rows, string $connection, string $table, $startDate, $endDate, array $queueNumbers, int $limit)
    {
        $knownIds = array_flip($rows->map(fn ($r) => (string) ($r->linkedid ?: $r->uniqueid))->filter()->unique()->all());
        try {
            $candidates = DB::connection($connection)->table($table)
                ->whereBetween('calldate', [$startDate, $endDate])
                ->whereIn('dst', $queueNumbers)
                ->whereRaw('lower(lastapp) = ?', ['queue'])
                ->whereRaw('length(src) > 4')
                ->orderBy('calldate', 'DESC')
                ->limit($limit)
                ->get()
                ->concat(HistoryQueueLegs::missedWithoutQueueLeg($connection, $table, (string) $startDate, (string) $endDate, $queueNumbers, $limit))
                ->filter(fn ($leg) => ! isset($knownIds[(string) ($leg->linkedid ?: $leg->uniqueid)]));

            // Cuộc đã có máy nghe (máy ngoài danh sách lọc): chặng Dial bị lọc nên chỉ còn chặng Queue, không phải cuộc nhỡ
            $answeredIds = [];
            $candidateIds = $candidates->map(fn ($leg) => (string) ($leg->linkedid ?: $leg->uniqueid))->unique()->values()->all();
            foreach (array_chunk($candidateIds, 500) as $chunk) {
                foreach (DB::connection($connection)->table($table)
                    ->whereIn('linkedid', $chunk)
                    ->where('disposition', 'ANSWERED')
                    ->where('billsec', '>', 0)
                    ->whereRaw('lower(lastapp) = ?', ['dial'])
                    ->pluck('linkedid') as $answeredId) {
                    $answeredIds[(string) $answeredId] = true;
                }
            }
            $legs = $candidates->filter(fn ($leg) => ! isset($answeredIds[(string) ($leg->linkedid ?: $leg->uniqueid)]));
        } catch (\Exception $e) {
            \Log::warning('[getCallLogsMetadata] Không lấy được cuộc chỉ có chặng Queue: '.$e->getMessage());

            return $rows;
        }

        return $rows->concat($legs)->sortByDesc('calldate')->values();
    }

    public function getCallLogsMetadata(Request $request)
    {
        try {
            $group = CurrentTenant::group();
            if (! $group) {
                return response()->json([
                    'code' => 400,
                    'message' => self::SESSION_INVALID,
                ], 400);
            }

            // 1. Xác định khoảng thời gian lọc (Mặc định: Hôm nay)
            $now = new \DateTime;
            $todayStart = $now->format('Y-m-d 00:00:00');
            $todayEnd = $now->format('Y-m-d 23:59:59');

            $startDate = $request->input('startDate') ?: $request->input('start_date') ?: $todayStart;
            $endDate = $request->input('endDate') ?: $request->input('end_date') ?: $todayEnd;
            // Khung giờ tùy chọn lặp lại mỗi ngày trong kỳ, cùng quy tắc với Báo cáo hiệu suất (ReportTimeWindow):
            // time_to <= time_from là khung qua đêm thuộc ngày bắt đầu nên khoảng đọc CDR kéo dài sang sáng hôm sau của ngày cuối
            $timeWindow = null;
            $queryEndDate = $endDate;
            $timeFrom = trim((string) $request->input('time_from', ''));
            $timeTo = trim((string) $request->input('time_to', ''));
            if ($timeFrom !== '' || $timeTo !== '') {
                try {
                    $timeWindow = \App\Services\ReportTimeWindow::parse(substr((string) $startDate, 0, 10), substr((string) $endDate, 0, 10), $timeFrom, $timeTo);
                } catch (\InvalidArgumentException $e) {
                    return response()->json(['code' => 400, 'message' => $e->getMessage()], 400);
                }
                $queryEndDate = date('Y-m-d H:i:s', max($timeWindow->fetchEndTs(), (int) strtotime((string) $endDate)));
            }
            // Xuất file theo từng ngày (complete_edges): đọc rộng thêm 6 giờ hai đầu để dựng đủ chặng của cuộc vắt qua nửa đêm,
            // rồi chỉ giữ cuộc có giờ bắt đầu nằm trong [startDate, endDate] nên mỗi cuộc chỉ xuất hiện ở đúng một ngày
            $readStartDate = $startDate;
            $startBoundTs = null;
            $endBoundTs = null;
            if ($request->boolean('complete_edges')) {
                $startBoundTs = strtotime((string) $startDate);
                $endBoundTs = strtotime((string) $endDate);
                if ($startBoundTs === false || $endBoundTs === false) {
                    return response()->json(['code' => 400, 'message' => 'Khoảng ngày không hợp lệ'], 400);
                }
                $edgeSpan = \App\Services\CallReportService::CALL_EDGE_SPAN_SECONDS;
                $readStartDate = date('Y-m-d H:i:s', $startBoundTs - $edgeSpan);
                $queryEndDate = date('Y-m-d H:i:s', max((int) strtotime((string) $queryEndDate), $endBoundTs) + $edgeSpan);
            }
            // history.view_own (finding T11): tài khoản không có history.view_all chỉ xem cuộc gọi của chính Agent của token.
            // "Của Agent" tính theo phiên Hotdesk (agent_status_logs): chặng ở máy nhánh mà Agent đang giữ vào lúc gọi, nên Agent
            // dùng nhiều máy nhánh vẫn thấy đủ, và cuộc gọi của Agent khác trên máy nhánh này lúc khác không lẫn vào.
            // Agent lấy từ token; máy nhánh / Agent / cột lọc client gửi bị thay hết, không tin giá trị client.
            $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);
            $ownLegCheck = null;
            if (OwnCallScope::isOwnOnly($claims)) {
                $identity = OwnCallScope::identity($claims);
                $ownResolver = new HotdeskAgentResolver($group->id, $readStartDate, $queryEndDate, []);
                $ownExtensions = array_values(array_unique(array_filter([...$ownResolver->extensionsOf($identity['fd_user_id']), $identity['extension']], 'strlen')));
                if ($identity['fd_user_id'] === '' || $ownExtensions === []) {
                    return response()->json(['code' => 403, 'message' => 'Tài khoản chưa được gán máy nhánh nên chưa có lịch sử cuộc gọi.'], 403);
                }
                $ownLegCheck = $this->legHeldByAgentCheck($ownResolver, $identity['fd_user_id'], $identity['extension']);
                $request->merge(['extensions' => $ownExtensions, 'agent_id' => '', 'ext_filter' => '']);
            }
            $filterDirection = $request->input('direction') ?: 'all';
            $filterStatus = $request->input('status') ?: 'all';
            $filterKeyword = trim((string) ($request->input('search') ?: $request->input('keyword') ?: ''));
            // Lọc theo cột Agent (fd_user_id chọn từ danh sách, theo phiên Hotdesk lúc gọi) và cột Máy nhánh (đúng số)
            $filterAgentId = trim((string) $request->input('agent_id', ''));
            $filterAgentId = preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $filterAgentId) ? $filterAgentId : '';
            $filterExt = substr(preg_replace('/\D/', '', (string) $request->input('ext_filter', '')), 0, 10);

            // Phân trang Server-side
            $page = max(1, (int) ($request->input('page') ?: 1));
            $perPage = max(5, min(200, (int) ($request->input('per_page') ?: ($request->input('limit') ?: 25))));
            $isExport = (bool) ($request->input('export') || $request->input('is_export'));

            // 2. Nạp danh mục nhân viên & máy nhánh từ FreshdeskConfig và bảng users
            $groupExtensions = [];
            $hotline = \App\Services\MitekNative\SharedTables::table('group_hotline')
                ->where('groupId', $group->id)
                ->where('status', 'publish')
                ->first();
            if ($hotline && ! empty($hotline->extensions)) {
                $groupExtensions = array_values(array_filter(array_map('trim', explode(',', $hotline->extensions))));
            }

            $agentNameMap = [];
            try {
                $fdConfigs = FreshdeskConfig::whereNotNull('extension')->get();
                foreach ($fdConfigs as $fc) {
                    $ext = trim((string) $fc->extension);
                    if ($ext) {
                        $agentNameMap[$ext] = trim((string) $fc->fd_name);
                        if (! in_array($ext, $groupExtensions)) {
                            $groupExtensions[] = $ext;
                        }
                    }
                }
            } catch (\Exception $e) {
            }

            try {
                $dbUsers = DB::table('users')->where('groupId', $group->id)->get();
                foreach ($dbUsers as $u) {
                    $ext = trim((string) ($u->extension ?: $u->userCode));
                    $name = trim((string) ($u->name ?: ($u->lastName.' '.$u->firstName)));
                    if ($ext && ! empty($name) && empty($agentNameMap[$ext])) {
                        $agentNameMap[$ext] = $name;
                    }
                }
            } catch (\Exception $e) {
            }

            // Tên Agent theo phiên Hotdesk tại thời điểm cuộc gọi (máy nhánh có thể đổi người dùng theo thời gian)
            $agentResolver = new HotdeskAgentResolver(
                $group->id,
                $readStartDate,
                $queryEndDate,
                FreshdeskConfig::where('groupId', $group->id)->pluck('fd_name', 'fd_userId')->toArray()
            );

            // 3. Truy vấn bảng CDR trong khoảng thời gian (Hỗ trợ truy vấn dải ngày rộng)
            $connections = ['asteriskcdrdb', 'pbx01'];
            $cdrRows = collect([]);
            $rawLimit = min(self::HISTORY_EXPORT_RAW_LIMIT, max(500, (int) ($request->input('raw_limit') ?: ($isExport ? self::HISTORY_EXPORT_RAW_LIMIT : self::HISTORY_VIEW_RAW_LIMIT))));
            $isCdrTruncated = false;
            $requestedExts = $request->input('extensions');
            // Cuộc chỉ có chặng Queue (chưa đổ chuông máy nào) là của hàng đợi chứ không của một Agent: không thêm cho tài khoản chỉ xem cuộc của mình
            $queueOnlyNumbers = $ownLegCheck !== null ? [] : $this->queueOnlyScope($group, is_array($requestedExts) ? $requestedExts : []);

            foreach ($connections as $conn) {
                try {
                    $tableName = ($conn === 'pbx01') ? 'asteriskcdrdb.cdr' : 'cdr';
                    $found = DB::connection($conn)->table($tableName)
                        ->whereBetween('calldate', [$readStartDate, $queryEndDate])
                        ->where('src', 'not like', 'conf_%')
                        ->where('dst', 'not like', 'conf_%');

                    // Lọc theo extensions nếu có
                    $filterExts = $request->input('extensions');
                    if (! empty($filterExts) && is_array($filterExts)) {
                        $found->where(function ($q) use ($filterExts) {
                            $q->whereIn('src', $filterExts)->orWhereIn('dst', $filterExts);
                            // Cuộc gọi ra qua trunk (src = số hotline) và leg chuyển máy (dst rỗng): máy lẻ chỉ có trong channel/dstchannel
                            foreach ($filterExts as $fExt) {
                                $fExt = preg_replace('/\D/', '', (string) $fExt);
                                if ($fExt === '') {
                                    continue;
                                }
                                $q->orWhere('channel', 'like', "%/{$fExt}-%")
                                    ->orWhere('dstchannel', 'like', "%/{$fExt}-%");
                            }
                        });
                    }

                    $cdrRows = $found->orderBy('calldate', 'DESC')->limit($rawLimit)->get();
                    $isCdrTruncated = $cdrRows->count() >= $rawLimit;
                    if ($queueOnlyNumbers) {
                        $cdrRows = $this->withQueueOnlyCdrLegs($cdrRows, $conn, $tableName, $readStartDate, $queryEndDate, $queueOnlyNumbers, $rawLimit);
                    }
                    if ($cdrRows->isNotEmpty()) {
                        break;
                    }
                } catch (\Exception $cdrErr) {
                    \Log::debug("[getCallLogsMetadata] Lỗi truy vấn CDR {$conn}: ".$cdrErr->getMessage());
                }
            }

            // Tổng đài tự nhấc máy mà không ai nghe: cuộc tới hàng đợi là cuộc nhỡ, khách cúp trong IVR (DEV-02) thì không hiện
            $cdrRows = HistoryQueueLegs::relabel($cdrRows);

            // history.view_own: chỉ giữ chặng CDR mà Agent của token đang giữ máy nhánh vào lúc gọi (lọc máy nhánh ở trên chỉ thu hẹp truy vấn)
            // và bỏ lượt đổ chuông mà Agent khác đã nghe thay
            if ($ownLegCheck !== null) {
                $cdrRows = OwnCallLegs::withoutTakenByOthers($cdrRows->filter($ownLegCheck)->values(), $conn, $tableName);
            }

            // 4. Nhận diện các phiên gọi đã nhấc máy (Answered Sessions) & Khử trùng lặp Sub-CDR theo LinkedID
            $answeredSessions = [];
            $allUniqueIds = [];
            $uidToLid = [];
            $lidToUid = [];

            // Helper tập trung nhận diện CDR giám sát của Supervisor (ChanSpy / ExtenSpy / INVITE_SPY)
            $isSpyCdr = function ($c) {
                $lastApp = strtolower(trim((string) ($c->lastapp ?? '')));
                if ($lastApp === 'chanspy' || $lastApp === 'extenspy') {
                    return true;
                }
                $dcontext = strtoupper(trim((string) ($c->dcontext ?? '')));
                if (str_contains($dcontext, 'INVITE_SPY') || str_contains($dcontext, 'INVITE_SWP')) {
                    return true;
                }

                return false;
            };

            // Phân tách CDR nghiệp vụ khỏi CDR tác vụ giám sát
            // Tuyệt đối không đưa CDR ChanSpy/ExtenSpy vào lịch sử nghiệp vụ
            $businessCdrs = collect([]);
            $spyCdrs = collect([]);
            foreach ($cdrRows as $c) {
                if ($isSpyCdr($c)) {
                    $spyCdrs->push($c);
                } else {
                    $businessCdrs->push($c);
                }
            }

            // Helper trích xuất máy nhánh từ chuỗi kênh (PJSIP/2000-xxxx -> 2000, Local/2000@... -> 2000)
            $extractExt = function ($ch) {
                if (empty($ch)) {
                    return null;
                }
                if (preg_match('/(?:PJSIP|SIP|Local)\/(\d{3,5})/i', (string) $ch, $m)) {
                    return $m[1];
                }

                return null;
            };

            // Helper kiểm tra máy nhánh nội bộ hợp lệ (không nhận 's' là extension)
            $isValidLocalExt = function ($ext) {
                if (empty($ext) || $ext === 's') {
                    return false;
                }
                $clean = preg_replace('/\D/', '', (string) $ext);

                return strlen($clean) >= 3 && strlen($clean) <= 5 && ! str_starts_with($clean, '0');
            };

            // Helper nhận diện leg gọi ra qua trunk: CDR ghi src = số hotline (CID) thay vì máy lẻ,
            // máy lẻ thực hiện nằm trong channel (PJSIP/2001-xxx) và dst là số ngoài.
            // Không xét dstchannel: leg ConfBridge của cuộc gọi ra có dstchannel là máy lẻ được mời (PJSIP/2000-xxx)
            $isTrunkOutbound = function ($c) use ($extractExt) {
                $dst = trim((string) ($c->dst ?? ''));
                $isExternalDst = strlen(preg_replace('/\D/', '', $dst)) >= 9 || str_starts_with($dst, '0');

                return $isExternalDst && (bool) $extractExt($c->channel ?? '');
            };

            // Thu thập nhóm cuộc gọi ngoài (External) và cuộc gọi nội bộ (Internal) để nhận diện Tham vấn / Chuyển máy
            $externalGroups = [];
            $internalCalls = [];
            // Cuộc gọi nội bộ chưa được nghe (vd: tham vấn bị hủy / chuyển máy khi máy đích còn đổ chuông)
            $unansweredInternalCalls = [];

            foreach ($businessCdrs as $c) {
                $billsec = (int) $c->billsec;
                $duration = (int) ($c->duration ?? 0);
                $disp = strtoupper((string) $c->disposition);
                // Chặng Queue của khách ghi ANSWERED khi hàng đợi nhận cuộc (billsec = thời gian chờ): không phải Agent nghe máy, chứng cứ nghe máy là chặng Dial
                $isAns = ($disp === 'ANSWERED' && $billsec > 0 && strtolower((string) ($c->lastapp ?? '')) !== 'queue');
                $lid = trim((string) ($c->linkedid ?: $c->uniqueid));
                $uid = trim((string) $c->uniqueid);
                $src = trim((string) $c->src);
                $dst = trim((string) $c->dst);
                $cleanSrc = preg_replace('/\D/', '', $src);
                $cleanDst = preg_replace('/\D/', '', $dst);
                $calldate = (string) $c->calldate;
                $startTs = ! empty($calldate) ? strtotime($calldate) : 0;
                $endTs = $startTs + max($duration, $billsec);
                $ch = (string) ($c->channel ?? '');
                $dstCh = (string) ($c->dstchannel ?? '');
                $lastApp = strtolower((string) ($c->lastapp ?? ''));

                if ($uid) {
                    $allUniqueIds[] = $uid;
                    if ($lid) {
                        $uidToLid[$uid] = $lid;
                        $lidToUid[$lid] = $uid;
                    }
                }
                if ($lid) {
                    $allUniqueIds[] = $lid;
                }

                if ($isAns) {
                    $ansAgent = $extractExt($dstCh) ?: $extractExt($ch);
                    if (! $ansAgent && strlen($cleanDst) <= 4 && ! str_starts_with($dst, '0') && $dst !== 's') {
                        $ansAgent = $dst;
                    }
                    if (! $ansAgent && strlen($cleanSrc) <= 4 && ! str_starts_with($src, '0') && $src !== 's') {
                        $ansAgent = $src;
                    }
                    $sInfo = ['agent' => $ansAgent ?: $dst, 'billsec' => $billsec];
                    if ($lid) {
                        $answeredSessions[$lid] = $sInfo;
                    }
                    if ($uid) {
                        $answeredSessions[$uid] = $sInfo;
                    }
                }

                $isLocal = ($isValidLocalExt($src) && $isValidLocalExt($dst) && $src !== $dst);

                if ($isLocal) {
                    // Chỉ đưa cuộc gọi nội bộ hợp lệ, đã nhấc máy và có thời gian đàm thoại thực tế vào tham vấn
                    if ($isAns) {
                        $internalCalls[] = [
                            'uid' => $uid,
                            'lid' => $lid,
                            'src' => $src,
                            'dst' => $dst,
                            'startTs' => $startTs,
                            'endTs' => $endTs,
                            'billsec' => $billsec,
                            'calldate' => $calldate,
                            'lastapp' => $lastApp,
                            'isConf' => in_array($lastApp, ['confbridge', 'meetme']) || str_contains($ch, 'conf_') || str_contains($dstCh, 'conf_'),
                        ];
                    } else {
                        $unansweredInternalCalls[] = ['uid' => $uid, 'lid' => $lid, 'src' => $src, 'dst' => $dst, 'startTs' => $startTs];
                    }
                } else {
                    $isOutbound = (strlen($cleanSrc) <= 4 && (strlen($cleanDst) >= 9 || str_starts_with($dst, '0'))) || $isTrunkOutbound($c);
                    $clientPhone = $isOutbound ? $dst : $src;
                    $groupKey = ($lid && $lid !== '0') ? $lid : $uid;

                    if (! isset($externalGroups[$groupKey])) {
                        $externalGroups[$groupKey] = [
                            'lid' => $lid,
                            'clientPhone' => $clientPhone,
                            'isOutbound' => $isOutbound,
                            'startTs' => $startTs,
                            'endTs' => $endTs,
                            'agents' => [],
                            'answered_legs' => [],
                            'hasConf' => false,
                            // Chặng chuyển trực tiếp (Local/<máy đích>@from-internal-xfer-...;2): máy đích => đã nghe máy hay chưa
                            'blind_xfer_targets' => [],
                        ];
                    }

                    if ($startTs > 0) {
                        $externalGroups[$groupKey]['startTs'] = min($externalGroups[$groupKey]['startTs'], $startTs);
                    }
                    $externalGroups[$groupKey]['endTs'] = max($externalGroups[$groupKey]['endTs'], $endTs);

                    if (in_array($lastApp, ['confbridge', 'meetme']) || str_contains($ch, 'conf_') || str_contains($dstCh, 'conf_')) {
                        $externalGroups[$groupKey]['hasConf'] = true;
                    }
                    // Cuộc gọi đã vào hàng đợi / đổ tới máy nhánh (phân biệt với cuộc bị tổng đài chặn ngay từ đầu)
                    if (in_array($lastApp, ['queue', 'dial', 'confbridge', 'meetme'], true) || $extractExt($ch) || $extractExt($dstCh)) {
                        $externalGroups[$groupKey]['reachedQueue'] = true;
                    }
                    // Có chặng hàng đợi đổ chuông tới máy nhánh (Local/<máy>@from-queue): cuộc đi qua hàng đợi dù chặng Queue của khách bị bộ lọc máy nhánh loại
                    if (self::isQueueRingChannel($ch)) {
                        $externalGroups[$groupKey]['queueRung'] = true;
                    }

                    $xferPattern = '/^Local\/(\d{3,5})@'.preg_quote(CallFlowService::BLIND_TRANSFER_DIALPLAN_CONTEXT, '/').'/i';
                    if (preg_match($xferPattern, $ch, $xferMatch)) {
                        $xferTarget = $xferMatch[1];
                        $wasAnswered = $externalGroups[$groupKey]['blind_xfer_targets'][$xferTarget] ?? false;
                        $externalGroups[$groupKey]['blind_xfer_targets'][$xferTarget] = $wasAnswered || $isAns;
                    } elseif (preg_match($xferPattern, $dstCh, $xferMatch) && in_array($disp, CallFlowService::BLIND_TRANSFER_REJECTED_DISPOSITIONS, true)) {
                        // Máy đích bận: tổng đài không tạo chặng của máy đích, chỉ có dòng của máy chuyển (dstchannel) BUSY / FAILED...
                        $xferTarget = $xferMatch[1];
                        $externalGroups[$groupKey]['blind_xfer_targets'][$xferTarget] = $externalGroups[$groupKey]['blind_xfer_targets'][$xferTarget] ?? false;
                        if ($disp === 'BUSY') {
                            $externalGroups[$groupKey]['blind_xfer_busy'][$xferTarget] = true;
                        }
                    }

                    // CHỈ GHI NHẬN AGENT THỰC SỰ TRẢ LỜI (disposition = ANSWERED và billsec > 0)
                    // Tuyệt đối không thêm agent từ các leg NO ANSWER, BUSY, FAILED, CANCEL hoặc leg chỉ đổ chuông Queue
                    if ($isAns) {
                        $agentInCh = $extractExt($dstCh) ?: $extractExt($ch);
                        if (! $agentInCh && strlen($cleanDst) <= 4 && ! str_starts_with($dst, '0') && $dst !== 's') {
                            $agentInCh = $dst;
                        }
                        if ($isOutbound && ! $agentInCh && strlen($cleanSrc) <= 4 && ! str_starts_with($src, '0') && $src !== 's') {
                            $agentInCh = $src;
                        }
                        if ($agentInCh) {
                            $agentInCh = (string) $agentInCh;
                            if (! in_array($agentInCh, $externalGroups[$groupKey]['agents'])) {
                                $externalGroups[$groupKey]['agents'][] = $agentInCh;
                                $externalGroups[$groupKey]['answered_legs'][] = [
                                    'agent' => $agentInCh,
                                    'calldate' => $calldate,
                                    'startTs' => $startTs,
                                    'billsec' => $billsec,
                                    'uid' => $uid,
                                ];
                            } else {
                                // CDR đọc mới nhất trước: giữ thời điểm nghe máy sớm nhất của máy này (vd chặng Dial trước chặng hội nghị)
                                foreach ($externalGroups[$groupKey]['answered_legs'] as $legIdx => $leg) {
                                    if ($leg['agent'] === $agentInCh && $startTs > 0 && $startTs < $leg['startTs']) {
                                        $externalGroups[$groupKey]['answered_legs'][$legIdx]['startTs'] = $startTs;
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // Cuộc vào hàng đợi chưa ai nghe: số hàng đợi lấy từ chặng Queue của khách (bộ lọc máy nhánh có thể đã loại chặng này)
            $queueNumberByLid = [];
            $queueMissCandidates = [];
            foreach ($externalGroups as $gKey => $extGroup) {
                if (! empty($extGroup['queueRung']) && empty($extGroup['answered_legs'])) {
                    $queueMissCandidates[] = (string) $gKey;
                }
            }
            if ($queueMissCandidates) {
                $queueNumberByLid = $this->queueNumbersByLinkedId($conn, $tableName, $queueMissCandidates);
            }

            // Đối chiếu liên kết Tham vấn & Chuyển có tham vấn (Attended Transfer)
            $transferMetaByGroup = [];
            $consultationByUid = [];

            foreach ($externalGroups as $gKey => $ext) {
                $agents = $ext['agents'];
                $clientPhone = $ext['clientPhone'];
                $gStart = $ext['startTs'];
                $gEnd = $ext['endTs'];
                $answeredLegs = $ext['answered_legs'] ?? [];

                // Chỉ ghi nhận chuyển máy nếu có ít nhất hai extension khác nhau THỰC SỰ ANSWERED trên cùng một linkedid
                // Hội nghị (ConfBridge) có nhiều agent cùng trả lời nhưng không phải chuyển máy
                if (count($agents) >= 2 && count($answeredLegs) >= 2 && empty($ext['hasConf'])) {
                    $agentA = $agents[0];
                    $agentB = $agents[1];

                    // Tìm cuộc gọi nội bộ giữa A và B lồng thời gian (khớp cả 2 chiều A -> B hoặc B -> A)
                    $matchedInternal = null;
                    foreach ($internalCalls as $intCall) {
                        $isMatchAB = ($intCall['src'] === $agentA && $intCall['dst'] === $agentB);
                        $isMatchBA = ($intCall['src'] === $agentB && $intCall['dst'] === $agentA);
                        if ($isMatchAB || $isMatchBA) {
                            if ($intCall['startTs'] >= ($gStart - 60) && $intCall['startTs'] <= ($gEnd + 60)) {
                                $matchedInternal = $intCall;
                                break;
                            }
                        }
                    }

                    if ($matchedInternal) {
                        $transferFrom = $matchedInternal['src'];
                        $transferTo = $matchedInternal['dst'];

                        $transferMetaByGroup[$gKey] = [
                            'sub_status' => 'attended_transfer',
                            'transfer_type' => 'attended',
                            'transfer_from' => $transferFrom,
                            'transfer_to' => $transferTo,
                            'transfer_text' => "Chuyển sau tham vấn: {$transferFrom} → {$transferTo}",
                            'final_agent' => $transferTo,
                        ];

                        $consultationMeta = [
                            'call_subtype' => 'consultation',
                            'sub_status' => 'consultation',
                            'consult_from' => $transferFrom,
                            'consult_to' => $transferTo,
                            'transfer_text' => "Tham vấn: {$transferFrom} ↔ {$transferTo}",
                            'external_phone' => $clientPhone,
                        ];
                        $consultationByUid[$matchedInternal['uid']] = $consultationMeta;
                        if (! empty($matchedInternal['lid'])) {
                            $consultationByUid[$matchedInternal['lid']] = $consultationMeta;
                        }
                    } else {
                        // Sắp xếp các leg trả lời theo thời gian để xác định thứ tự chuyển máy chính xác
                        usort($answeredLegs, function ($la, $lb) {
                            return $la['startTs'] <=> $lb['startTs'];
                        });
                        $firstLeg = $answeredLegs[0];
                        $lastLeg = $answeredLegs[count($answeredLegs) - 1];

                        // CDR fallback chỉ ghi nhận chuyển trực tiếp nếu 2 leg thực sự có thứ tự agent sau tiếp nhận
                        if ($firstLeg['agent'] !== $lastLeg['agent'] && $lastLeg['startTs'] >= $firstLeg['startTs']) {
                            $transferFrom = $firstLeg['agent'];
                            $transferTo = $lastLeg['agent'];

                            $transferMetaByGroup[$gKey] = [
                                'sub_status' => 'blind_transfer',
                                'transfer_type' => 'blind',
                                'transfer_from' => $transferFrom,
                                'transfer_to' => $transferTo,
                                'transfer_text' => "Chuyển trực tiếp: {$transferFrom} → {$transferTo}",
                                'final_agent' => $transferTo,
                            ];
                        }
                    }
                } elseif (count($agents) === 1) {
                    $agentA = $agents[0];
                    foreach ($internalCalls as $intCall) {
                        if (($intCall['src'] === $agentA || $intCall['dst'] === $agentA) && ! isset($consultationByUid[$intCall['uid']])) {
                            if ($intCall['startTs'] >= ($gStart - 30) && $intCall['startTs'] <= ($gEnd + 30)) {
                                $transferFrom = $intCall['src'];
                                $transferTo = $intCall['dst'];
                                $consultationMeta = [
                                    'call_subtype' => 'consultation',
                                    'sub_status' => 'consultation',
                                    'consult_from' => $transferFrom,
                                    'consult_to' => $transferTo,
                                    'transfer_text' => "Tham vấn: {$transferFrom} ↔ {$transferTo}",
                                    'external_phone' => $clientPhone,
                                ];
                                $consultationByUid[$intCall['uid']] = $consultationMeta;
                                if (! empty($intCall['lid'])) {
                                    $consultationByUid[$intCall['lid']] = $consultationMeta;
                                }
                                break;
                            }
                        }
                    }
                }
            }

            // Tham vấn không được nghe (hủy tham vấn / hoàn tất chuyển khi máy đích còn đổ chuông):
            // máy gọi phải là Agent đã nghe cuộc gọi khách và thời điểm bắt đầu nằm trong khung giờ cuộc gọi khách
            foreach ($unansweredInternalCalls as $intCall) {
                if (isset($consultationByUid[$intCall['uid']])) {
                    continue;
                }
                foreach ($externalGroups as $ext) {
                    if (! in_array($intCall['src'], $ext['agents'], true)) {
                        continue;
                    }
                    if ($intCall['startTs'] < $ext['startTs'] || $intCall['startTs'] > $ext['endTs']) {
                        continue;
                    }
                    $consultationMeta = [
                        'call_subtype' => 'consultation',
                        'sub_status' => 'consultation',
                        'consult_from' => $intCall['src'],
                        'consult_to' => $intCall['dst'],
                        'transfer_text' => "Tham vấn: {$intCall['src']} ↔ {$intCall['dst']}",
                        'external_phone' => $ext['clientPhone'],
                    ];
                    $consultationByUid[$intCall['uid']] = $consultationMeta;
                    if (! empty($intCall['lid'])) {
                        $consultationByUid[$intCall['lid']] = $consultationMeta;
                    }
                    break;
                }
            }

            // Chặng mời hội nghị (chủ trì gọi máy được mời bằng đường 2): không phải tham vấn, ẩn khỏi danh sách
            $conferenceInviteIds = CallFlowService::conferenceInviteLegIds(array_merge($internalCalls, $unansweredInternalCalls));
            $consultationByUid = array_diff_key($consultationByUid, $conferenceInviteIds);

            $groupedLegs = [];
            foreach ($businessCdrs as $c) {
                $src = trim((string) $c->src);
                $dst = trim((string) $c->dst);
                $uid = trim((string) $c->uniqueid);
                $lid = trim((string) ($c->linkedid ?: $uid));
                if (isset($conferenceInviteIds[$uid]) || isset($conferenceInviteIds[$lid])) {
                    continue;
                }
                $isOutbound = (strlen($src) <= 4 && (strlen($dst) >= 9 || str_starts_with($dst, '0'))) || $isTrunkOutbound($c);
                $clientPhone = $isOutbound ? $dst : $src;
                $dedupeKey = ($lid && $lid !== '0') ? "{$lid}_{$clientPhone}" : $uid;

                $groupedLegs[$dedupeKey][] = $c;
            }

            $dedupedCalls = [];
            foreach ($groupedLegs as $dKey => $legs) {
                // 1. Chọn leg hiển thị (display_call_leg): Ưu tiên leg có billsec lớn nhất, hoặc leg ANSWERED
                usort($legs, function ($a, $b) {
                    $aBill = (int) ($a->billsec ?? 0);
                    $bBill = (int) ($b->billsec ?? 0);
                    if ($aBill !== $bBill) {
                        return $bBill <=> $aBill;
                    }
                    $aAns = (strtoupper($a->disposition ?? '') === 'ANSWERED') ? 1 : 0;
                    $bAns = (strtoupper($b->disposition ?? '') === 'ANSWERED') ? 1 : 0;
                    if ($aAns !== $bAns) {
                        return $bAns <=> $aAns;
                    }

                    return strcmp($a->calldate ?? '', $b->calldate ?? '');
                });

                $displayLeg = (array) $legs[0];

                // Tìm max duration trong cả phiên gọi
                $maxDur = (int) ($displayLeg['duration'] ?? 0);
                $hasDstChannel = ! empty($displayLeg['dstchannel']);
                foreach ($legs as $otherLeg) {
                    $oDur = (int) ($otherLeg->duration ?? 0);
                    if ($oDur > $maxDur) {
                        $maxDur = $oDur;
                    }
                    if (! $hasDstChannel && ! empty($otherLeg->dstchannel)) {
                        $displayLeg['dstchannel'] = $otherLeg->dstchannel;
                        $hasDstChannel = true;
                    }
                }
                $displayLeg['duration'] = $maxDur;

                // Nhóm có leg gọi ra qua trunk: giữ số khách và máy lẻ thực hiện từ leg đó
                // (leg hiển thị có thể là leg chuyển máy trunk -> máy đích với dst rỗng)
                foreach ($legs as $oLeg) {
                    if ($isTrunkOutbound($oLeg)) {
                        $displayLeg['trunk_out_customer'] = trim((string) $oLeg->dst);
                        $displayLeg['trunk_out_agent'] = $extractExt($oLeg->channel ?? '');
                        break;
                    }
                }

                // 2. Chọn recording_call_leg theo đúng chuẩn 6 bước dùng chung
                $tMetaForGroup = $transferMetaByGroup[$displayLeg['linkedid'] ?? ''] ?? null;
                $finalAgent = $tMetaForGroup['final_agent'] ?? null;
                $recLeg = $this->selectBestRecordingCdrLeg(collect($legs), $finalAgent, $displayLeg['calldate'] ?? null);

                // Chặng chưa ai nghe (billsec = 0) vẫn có tên file nhưng không có nội dung đàm thoại
                if ($recLeg && ! empty($recLeg->recordingfile) && (int) ($recLeg->billsec ?? 0) > 0) {
                    $displayLeg['recordingfile'] = $recLeg->recordingfile;
                    $displayLeg['recording_uniqueid'] = (string) $recLeg->uniqueid;
                    // Thời gian đàm thoại của chặng được ghi âm: ước lượng độ dài file khi chưa có số đo (QA 11/12/2026: cột Thời lượng ghi âm của file xuất toàn "--")
                    $displayLeg['recording_billsec'] = (int) $recLeg->billsec;
                } else {
                    $displayLeg['recordingfile'] = null;
                    $displayLeg['recording_uniqueid'] = null;
                    $displayLeg['recording_billsec'] = null;
                }

                $dedupedCalls[] = $displayLeg;
            }

            // 5. Nạp danh sách Ticket đã liên kết từ call_ticket_associations (Khớp 2 chiều uniqueid & linkedid)
            $allUniqueIds = array_values(array_unique(array_filter($allUniqueIds)));
            $ticketMap = [];
            $flowMap = [];
            if (! empty($allUniqueIds)) {
                try {
                    $rawFlowMap = CallFlowService::getFlowMapByCallIds($allUniqueIds);
                    foreach ($rawFlowMap as $cId => $fInfo) {
                        $cId = trim((string) $cId);
                        if ($cId) {
                            $flowMap[$cId] = $fInfo;
                            if (isset($uidToLid[$cId])) {
                                $flowMap[$uidToLid[$cId]] = $fInfo;
                            }
                            if (isset($lidToUid[$cId])) {
                                $flowMap[$lidToUid[$cId]] = $fInfo;
                            }
                        }
                    }
                } catch (\Exception $e) {
                    \Log::error('[getCallLogsMetadata] Lỗi lấy flow map: '.$e->getMessage());
                }

                try {
                    $assocList = CallTicketAssociation::whereIn('call_uniqueid', $allUniqueIds)->get();
                    foreach ($assocList as $asc) {
                        $info = [
                            'ticket_id' => $asc->ticket_id,
                            'ticket_subject' => $asc->ticket_subject,
                            'ticket_status' => $asc->ticket_status,
                            'is_missed_call' => (bool) $asc->is_missed_call,
                            'missed_reason' => $asc->missed_reason,
                            'recording_url' => $asc->recording_url,
                        ];
                        $cId = trim((string) $asc->call_uniqueid);
                        if ($cId) {
                            $ticketMap[$cId] = $info;
                            if (isset($uidToLid[$cId])) {
                                $ticketMap[$uidToLid[$cId]] = $info;
                            }
                            if (isset($lidToUid[$cId])) {
                                $ticketMap[$lidToUid[$cId]] = $info;
                            }
                        }
                    }
                } catch (\Exception $e) {
                    \Log::error('[getCallLogsMetadata] Lỗi lấy ticket map: '.$e->getMessage());
                }
            }

            // 6. Nạp danh sách Blacklist từ customer_blacklist
            $blacklistedPhones = [];
            $blacklistData = [];
            try {
                $blList = DB::table('customer_blacklist')->where('groupId', $group->id)->get();
                foreach ($blList as $bl) {
                    $clean = preg_replace('/\D/', '', (string) $bl->phone);
                    if ($clean) {
                        $blacklistedPhones[$clean] = (string) $bl->reason;
                    }
                    $blacklistData[] = [
                        'id' => $bl->id,
                        'phone' => $bl->phone,
                        'reason' => $bl->reason,
                        'created_at' => (string) $bl->created_at,
                    ];
                }
            } catch (\Exception $e) {
            }

            // Đàm thoại cuộc gọi vào / ra đã trả lời: cùng cách tính với Báo cáo hiệu suất (queue_log; chặng máy thật khi chuyển trực tiếp)
            $reportCallIds = [];
            foreach ($dedupedCalls as $dCall) {
                $reportCallIds[] = trim((string) ($dCall['linkedid'] ?? ($dCall['uniqueid'] ?? '')));
            }
            $reportTalkByLid = (new CallReportService($group))->talkSecondsByCallIds($reportCallIds);

            // 7. Định dạng chuẩn hóa danh sách cuộc gọi trả về cho Frontend
            $finalCalls = [];
            $totalConnected = 0;
            $totalMissed = 0;

            foreach ($dedupedCalls as $call) {
                $src = trim((string) ($call['src'] ?? ''));
                $dst = trim((string) ($call['dst'] ?? ''));
                $cleanSrc = preg_replace('/\D/', '', $src);
                $cleanDst = preg_replace('/\D/', '', $dst);
                $uid = trim((string) ($call['uniqueid'] ?? ''));
                $lid = trim((string) ($call['linkedid'] ?? $uid));
                $billsec = (int) ($call['billsec'] ?? 0);
                $disp = strtoupper((string) ($call['disposition'] ?? ''));
                $calldate = (string) ($call['calldate'] ?? '');

                $trunkOutCustomer = trim((string) ($call['trunk_out_customer'] ?? ''));
                $isLocal = $trunkOutCustomer === '' && (strlen($cleanSrc) <= 4 && ! str_starts_with($src, '0') &&
                    strlen($cleanDst) <= 4 && ! str_starts_with($dst, '0'));
                $isOutbound = ! $isLocal && ($trunkOutCustomer !== '' || (strlen($cleanSrc) <= 4 && (strlen($cleanDst) >= 9 || str_starts_with($dst, '0'))));
                $isInbound = ! $isLocal && ! $isOutbound;

                $direction = $isLocal ? 'internal' : ($isOutbound ? 'outbound' : 'inbound');
                $customerPhone = $isOutbound ? ($trunkOutCustomer ?: $dst) : $src;
                $groupKey = ($lid && $lid !== '0') ? $lid : $uid;
                // Khung giờ: tính theo giờ bắt đầu cuộc gọi (chặng sớm nhất của nhóm linkedid), cùng mốc với Báo cáo hiệu suất
                if ($timeWindow !== null) {
                    $callStartTs = (int) ($externalGroups[$groupKey]['startTs'] ?? 0) ?: (int) strtotime($calldate);
                    if (! $timeWindow->contains($callStartTs)) {
                        continue;
                    }
                } elseif ($startBoundTs !== null) {
                    $callStartTs = (int) ($externalGroups[$groupKey]['startTs'] ?? 0) ?: (int) strtotime($calldate);
                    if ($callStartTs < $startBoundTs || $callStartTs > $endBoundTs) {
                        continue;
                    }
                }
                // Cuộc gọi vào qua hàng đợi: dst là số hàng đợi (vd 20000), máy xử lý là máy nghe máy đầu tiên trong nhóm linkedid
                $firstAnsweredAgent = $this->firstAnsweredAgent($externalGroups[$groupKey]['answered_legs'] ?? []);
                $agentExt = $isOutbound ? (($call['trunk_out_agent'] ?? '') ?: $src) : ($firstAnsweredAgent ?: $dst);

                $tMeta = $transferMetaByGroup[$groupKey] ?? null;
                $cMeta = $consultationByUid[$uid] ?? ($lid ? ($consultationByUid[$lid] ?? null) : null);

                // 1. ƯU TIÊN HÀNG ĐẦU: Đọc trực tiếp từ bảng chuẩn call_flow_sessions
                $flowItem = $flowMap[$uid] ?? ($lid ? ($flowMap[$lid] ?? null) : null);
                // Phiên 'normal' (fallback do decideWrapup tạo theo linkedid) không được đè bằng chứng chuyển máy từ CDR
                if ($flowItem && $flowItem['flow_type'] === CallFlowSession::FLOW_NORMAL && $tMeta) {
                    $flowItem = null;
                }

                $callSubtype = 'normal';
                $subStatus = null;
                $transferFrom = null;
                $transferTo = null;
                $transferText = null;
                $isConference = false;

                if ($flowItem) {
                    $callSubtype = $flowItem['flow_type'];
                    $subStatus = $flowItem['flow_type'];
                    $transferFrom = $flowItem['from_extension'];
                    $transferTo = $flowItem['to_extension'];
                    $transferText = $flowItem['flow_title'];
                    $isConference = ($flowItem['flow_type'] === CallFlowSession::FLOW_CONFERENCE);
                    // Chuyển không thành công (máy đích không nghe): máy xử lý vẫn là máy chuyển
                    $isTransferFailed = ($flowItem['flow_status'] ?? null) === CallFlowSession::STATUS_FAILED;
                    if ($isTransferFailed && ! empty($flowItem['from_extension'])) {
                        $agentExt = $flowItem['from_extension'];
                    } elseif (! empty($flowItem['to_extension']) && in_array($flowItem['flow_type'], [CallFlowSession::FLOW_BLIND_TRANSFER, CallFlowSession::FLOW_ATTENDED_TRANSFER])) {
                        $agentExt = $flowItem['to_extension'];
                    }
                } elseif ($isLocal) {
                    if ($cMeta) {
                        $callSubtype = 'consultation';
                        $subStatus = 'consultation';
                        $transferFrom = $cMeta['consult_from'];
                        $transferTo = $cMeta['consult_to'];
                        $transferText = $cMeta['transfer_text'];
                        $customerName = "Tham vấn: {$transferFrom} → {$transferTo}";
                    } elseif (in_array(strtolower((string) ($call['lastapp'] ?? '')), ['confbridge', 'meetme'])) {
                        $callSubtype = 'conference';
                        $subStatus = 'conference';
                        $isConference = true;
                        $customerName = "Hội nghị: {$src} & {$dst}";
                    }
                } else {
                    if ($tMeta) {
                        $callSubtype = $tMeta['sub_status'];
                        $subStatus = $tMeta['sub_status'];
                        $transferFrom = $tMeta['transfer_from'];
                        $transferTo = $tMeta['transfer_to'];
                        $transferText = $tMeta['transfer_text'];
                        if (! empty($tMeta['final_agent'])) {
                            $agentExt = $tMeta['final_agent'];
                        }
                    } elseif (! empty($externalGroups[$groupKey]['hasConf']) || in_array(strtolower((string) ($call['lastapp'] ?? '')), ['confbridge', 'meetme'])) {
                        // Nhận diện hội nghị theo cả nhóm linkedid (leg hiển thị có thể là leg Dial ban đầu)
                        $callSubtype = 'conference';
                        $subStatus = 'conference';
                        $isConference = true;
                        // Thành viên hội nghị: máy chủ trì + các máy lẻ khác đã trả lời trên cùng linkedid
                        $confAgents = array_values(array_unique(array_filter(
                            array_merge([$agentExt], $externalGroups[$groupKey]['agents'] ?? []),
                            $isValidLocalExt
                        )));
                        if (count($confAgents) >= 2) {
                            $transferFrom = $confAgents[0];
                            $transferTo = implode(', ', array_slice($confAgents, 1));
                            $transferText = 'Hội nghị: '.implode(' + ', $confAgents);
                        }
                    } else {
                        // Không đủ bằng chứng chuyển máy: giữ nguyên normal, không tạo nhãn và thông tin chuyển giả
                        $callSubtype = 'normal';
                        $subStatus = null;
                        $transferFrom = null;
                        $transferTo = null;
                        $transferText = null;

                        // Với cuộc gọi vào bình thường, xác định agent thực sự nhấc máy
                        if ($isInbound) {
                            if ($firstAnsweredAgent !== '') {
                                $agentExt = $firstAnsweredAgent;
                            } elseif (! empty($answeredSessions[$lid]['agent'])) {
                                $agentExt = $answeredSessions[$lid]['agent'];
                            } elseif (! empty($answeredSessions[$uid]['agent'])) {
                                $agentExt = $answeredSessions[$uid]['agent'];
                            }
                        }
                    }
                }

                // Chuyển trực tiếp mà máy đích không nghe máy (theo CDR, không phụ thuộc máy chuyển đã Wrap-up hay chưa):
                // máy xử lý là máy chuyển (Agent đầu tiên nghe cuộc gọi) để Agent này gán ticket từ Lịch sử
                $blindXferTargets = ! $isLocal ? ($externalGroups[$groupKey]['blind_xfer_targets'] ?? []) : [];
                $blindXferSource = $externalGroups[$groupKey]['agents'][0] ?? null;
                if (! empty($blindXferTargets) && ! in_array(true, $blindXferTargets, true) && $blindXferSource) {
                    $callSubtype = CallFlowSession::FLOW_BLIND_TRANSFER;
                    $subStatus = CallFlowSession::FLOW_BLIND_TRANSFER;
                    $transferFrom = $blindXferSource;
                    $transferTo = implode(', ', array_keys($blindXferTargets));
                    // Mọi máy đích đều bận (tổng đài trả BUSY ngay) -> "máy bận", còn lại -> "không nghe máy"
                    $busyTargets = $externalGroups[$groupKey]['blind_xfer_busy'] ?? [];
                    $outcomeLabel = count(array_diff_key($blindXferTargets, $busyTargets)) === 0 ? 'máy bận' : 'không nghe máy';
                    $transferText = "Chuyển trực tiếp: {$transferFrom} → {$transferTo} ({$outcomeLabel})";
                    $agentExt = $blindXferSource;
                    // Giao diện ưu tiên flow_title của phiên chuyển máy: ghi đè để hiển thị đúng kết quả theo CDR
                    if ($flowItem) {
                        $flowItem['flow_title'] = $transferText;
                    }
                }

                // Cuộc gọi vào: chặng trunk được hàng đợi trả lời ngay khi khách vào hàng đợi nên billsec > 0 kể cả khi
                // không Agent nào nghe (billsec là thời gian chờ) -> chỉ tính đã nghe khi có Agent thật nghe máy trong nhóm linkedid
                $isQueueLeg = strtolower((string) ($call['lastapp'] ?? '')) === 'queue';
                $isAnswered = ($disp === 'ANSWERED' && ! $isQueueLeg) || ($isInbound ? $firstAnsweredAgent !== '' : $billsec > 0);
                // Tổng đài chặn ngay (số trong Blacklist lúc gọi -> app-blackhole), chưa vào hàng đợi: không phải đã nghe, cũng không phải nhỡ
                $isBlockedByPbx = $isInbound && $firstAnsweredAgent === ''
                    && strtolower(trim((string) ($call['dcontext'] ?? ''))) === 'app-blackhole'
                    && empty($externalGroups[$groupKey]['reachedQueue']);
                if ($isBlockedByPbx) {
                    $isAnswered = false;
                }
                $peerSession = (! $isAnswered && $isInbound) ? ($answeredSessions[$lid] ?? $answeredSessions[$uid] ?? null) : null;
                $isHandledByPeer = (bool) $peerSession;
                $isMissed = $isInbound && ! $isAnswered && ! $isHandledByPeer && ! $isBlockedByPbx;
                // Cuộc gọi vào chưa ai nghe qua hàng đợi: dst là số hàng đợi, không phải máy nhánh; bị chặn: dst = "hangup".
                // Gọi thẳng vào máy nhánh (Dial) thì giữ máy nhánh đã đổ chuông.
                $missedQueue = '';
                if ($isBlockedByPbx) {
                    $agentExt = '';
                } elseif ($isMissed && strtolower((string) ($call['lastapp'] ?? '')) === 'queue') {
                    $missedQueue = $dst;
                    $agentExt = '';
                } elseif ($isMissed && ! empty($externalGroups[$groupKey]['queueRung']) && ($queueNumberByLid[$groupKey] ?? '') !== '') {
                    // Chặng hiển thị là chặng đổ chuông của 1 máy (bộ lọc máy nhánh đã loại chặng Queue): vẫn là cuộc nhỡ của hàng đợi, không phải của máy đó
                    $missedQueue = $queueNumberByLid[$groupKey];
                    $agentExt = '';
                }

                if ($isAnswered) {
                    $totalConnected++;
                }
                if ($isMissed) {
                    $totalMissed++;
                }

                // Áp dụng bộ lọc direction
                if ($filterDirection !== 'all') {
                    if ($filterDirection === 'inbound' && ! $isInbound) {
                        continue;
                    }
                    if ($filterDirection === 'outbound' && ! $isOutbound) {
                        continue;
                    }
                    if ($filterDirection === 'internal' && ! $isLocal) {
                        continue;
                    }
                }

                // Xử lý thông tin Ticket liên kết từ CSDL (chỉ đọc, không gọi Freshdesk API chặn đồng bộ)
                $ticketInfo = $ticketMap[$uid] ?? $ticketMap[$lid] ?? null;

                // Áp dụng bộ lọc status
                if ($filterStatus !== 'all') {
                    if ($filterStatus === 'connected' && ! $isAnswered) {
                        continue;
                    }
                    if ($filterStatus === 'missed' && ! $isMissed) {
                        continue;
                    }
                    if ($filterStatus === 'unassigned' && ! empty($ticketInfo['ticket_id'])) {
                        continue;
                    }
                }

                // Áp dụng bộ lọc tìm kiếm
                $customerName = $agentNameMap[$customerPhone] ?? '';
                if ($filterKeyword) {
                    $tId = (string) ($ticketInfo['ticket_id'] ?? '');
                    $tSub = (string) ($ticketInfo['ticket_subject'] ?? '');
                    $matchKw = (str_contains(strtolower($customerPhone), strtolower($filterKeyword)) ||
                        str_contains(strtolower($customerName), strtolower($filterKeyword)) ||
                        str_contains(strtolower($agentExt), strtolower($filterKeyword)) ||
                        str_contains(strtolower($tId), strtolower($filterKeyword)) ||
                        str_contains(strtolower($tSub), strtolower($filterKeyword)));
                    if (! $matchKw) {
                        continue;
                    }
                }

                $resolvedAgentName = $agentResolver->nameAt($agentExt, strtotime($calldate));
                // Máy nhánh khớp đúng số (lọc "2000" không lẫn hàng đợi "20000")
                if ($filterExt !== '' && (string) $agentExt !== $filterExt) {
                    continue;
                }
                if ($filterAgentId !== '' && $agentResolver->idAt($agentExt, strtotime($calldate)) !== $filterAgentId) {
                    continue;
                }

                $cleanPhone = preg_replace('/\D/', '', $customerPhone);
                $isBlacklisted = isset($blacklistedPhones[$cleanPhone]);
                $blacklistReason = $blacklistedPhones[$cleanPhone] ?? '';

                $recFile = (string) ($call['recordingfile'] ?? '');
                $recUniqueId = (string) ($call['recording_uniqueid'] ?? $uid);

                // Cuộc gọi báo cáo không tính (nội bộ, chưa trả lời) giữ billsec của chặng hiển thị
                // Chưa ai nghe máy: không có thời gian đàm thoại (billsec của chặng trunk lúc này là thời gian chờ trong hàng đợi)
                $talkSec = ! $isAnswered ? 0 : ((! $isLocal && isset($reportTalkByLid[$lid])) ? $reportTalkByLid[$lid] : max((int) ($call['billsec'] ?? 0), 0));
                $callDur = (int) ($call['duration'] ?? 0);
                $callSec = max($callDur, $talkSec, 0);

                $talkDurationFormatted = sprintf('%02dm %02ds', floor($talkSec / 60), $talkSec % 60);
                $callDurationFormatted = sprintf('%02dm %02ds', floor($callSec / 60), $callSec % 60);

                // Tra cứu cache metadata ghi âm đã đo (Mục 9)
                $recMeta = null;
                if (! empty($recUniqueId)) {
                    $recMeta = \Cache::get("rec_meta_v2_{$recUniqueId}");
                }
                if (! $recMeta && ! empty($uid)) {
                    $recMeta = \Cache::get("rec_meta_v2_{$uid}");
                }
                $recDurationSeconds = ($recMeta && isset($recMeta['recording_duration_seconds'])) ? (int) $recMeta['recording_duration_seconds'] : null;
                $resolvedRecUrl = ($recMeta && ! empty($recMeta['recording_url'])) ? $recMeta['recording_url'] : ((! empty($ticketInfo['recording_url'])) ? $ticketInfo['recording_url'] : null);

                $dateParts = explode(' ', $calldate);
                $dateStr = $dateParts[0] ?? '';
                $timeStr = $dateParts[1] ?? '';
                $dateFormatted = implode('/', array_reverse(explode('-', $dateStr)));

                $finalCalls[] = [
                    'call_id' => $uid ?: $lid,
                    'call_uniqueid' => $uid ?: $lid,
                    'uniqueid' => $uid,
                    'linkedid' => $lid,
                    'display_call_leg' => $uid ?: $lid,
                    'recording_uniqueid' => $recUniqueId,
                    'recording_call_leg' => $recUniqueId,
                    'calldate' => $calldate,
                    'time_formatted' => $timeStr,
                    'date_formatted' => $dateFormatted,
                    'direction' => $direction,
                    'calltype' => $direction === 'inbound' ? 'in' : ($direction === 'outbound' ? 'out' : 'local'),
                    'src' => $src,
                    'dst' => $dst,
                    'customer_phone' => $customerPhone,
                    'customer_name' => $customerName,
                    'agent_extension' => $agentExt,
                    'agent_name' => $agentExt === '' ? '' : ($resolvedAgentName ?? "Máy nhánh {$agentExt}"),
                    'queue_number' => $missedQueue,
                    'is_blocked' => $isBlockedByPbx,
                    'billsec' => $talkSec,
                    'duration' => $callSec,
                    'talk_duration_seconds' => $talkSec,
                    'call_duration_seconds' => $callSec,
                    'recording_duration_seconds' => $recDurationSeconds,
                    // Ước lượng khi chưa đo file (null nếu cuộc gọi không có ghi âm): file xuất dùng khi recording_duration_seconds trống
                    'recording_billsec' => isset($call['recording_billsec']) ? (int) $call['recording_billsec'] : null,
                    'duration_formatted' => $talkDurationFormatted,
                    'talk_duration_formatted' => $talkDurationFormatted,
                    'call_duration_formatted' => $callDurationFormatted,
                    'callstatus' => $disp,
                    'is_answered' => $isAnswered,
                    'is_missed' => $isMissed,
                    'is_handled_by_peer' => $isHandledByPeer,
                    'peer_agent' => $peerSession['agent'] ?? '',
                    'recordingfile' => $recFile,
                    'recording_available' => ! empty($recFile),
                    'recording_url' => $resolvedRecUrl,
                    'ticket_id' => $ticketInfo['ticket_id'] ?? null,
                    'ticket_subject' => $ticketInfo['ticket_subject'] ?? null,
                    'ticket_status' => $ticketInfo['ticket_status'] ?? null,
                    'is_blacklisted' => $isBlacklisted,
                    'blacklist_reason' => $blacklistReason,
                    'channel' => (string) ($call['channel'] ?? ''),
                    'dstchannel' => (string) ($call['dstchannel'] ?? ''),
                    'lastapp' => (string) ($call['lastapp'] ?? ''),
                    'call_subtype' => $callSubtype,
                    'sub_status' => $subStatus,
                    'flow_type' => $flowItem ? $flowItem['flow_type'] : $callSubtype,
                    'flow_title' => $flowItem ? $flowItem['flow_title'] : $transferText,
                    'transfer_from' => $transferFrom,
                    'transfer_to' => $transferTo,
                    'transfer_text' => $transferText,
                    'is_conference' => $isConference,
                ];
            }

            // Nhóm chặng giữ thứ tự chặng mới nhất, còn giờ hiển thị là của chặng đàm thoại -> xếp lại theo giờ hiển thị
            $finalCalls = self::sortCallsByDisplayTimeDesc($finalCalls);
            $totalFiltered = count($finalCalls);
            $totalPages = max(1, (int) ceil($totalFiltered / $perPage));
            $offset = ($page - 1) * $perPage;
            $pagedCalls = $isExport ? $finalCalls : array_slice($finalCalls, $offset, $perPage);
            $pagedCalls = $this->attachMissedCallbackStatus($group->id, $pagedCalls);
            $fromIndex = $totalFiltered > 0 ? ($offset + 1) : 0;
            $toIndex = min($offset + count($pagedCalls), $totalFiltered);

            return response()->json([
                'code' => 200,
                'message' => 'Thành công',
                'data' => [
                    'pagination' => [
                        'current_page' => $page,
                        'per_page' => $perPage,
                        'total_records' => $totalFiltered,
                        'total_pages' => $totalPages,
                        'from' => $fromIndex,
                        'to' => $toIndex,
                    ],
                    'timeframe' => [
                        'start' => $startDate,
                        'end' => $endDate,
                    ],
                    'summary' => [
                        'total_calls' => $totalFiltered,
                        'connected_calls' => $totalConnected,
                        'missed_calls' => $totalMissed,
                    ],
                    'calls' => array_values($pagedCalls),
                    'blacklist' => $blacklistData,
                    'truncated' => $isCdrTruncated,
                    'raw_limit' => $rawLimit,
                ],
            ], 200);

        } catch (\Exception $e) {
            \Log::error('[getCallLogsMetadata] Lỗi: '.$e->getMessage().' tại dòng '.$e->getLine());

            return response()->json([
                'code' => 500,
                'message' => 'Không tải được lịch sử cuộc gọi. Vui lòng thử lại.',
            ], 500);
        }
    }

    /**
     * Lấy toàn bộ danh mục hàng đợi thực tế từ FreePBX và trạng thái tham gia (membership) của máy nhánh từ Asterisk AMI
     *
     * @param  Request  $request  [extension]
     * @return JsonResponse
     */
    public function getRuntimeQueues(Request $request)
    {
        $group = CurrentTenant::group();
        if (! $group) {
            return response()->json(['code' => 400, 'message' => self::SESSION_INVALID], 200);
        }

        $currentExt = trim((string) $request->extension);

        // 1. Lấy danh mục queue nghiệp vụ từ FreePBX queues_config (connection pbx01)
        $freePbxQueues = [];
        try {
            $qConfigs = DB::connection('pbx01')->table('queues_config')->select('extension', 'descr')->get();
            foreach ($qConfigs as $qc) {
                $qExt = trim((string) $qc->extension);
                if ($qExt !== '' && strtolower($qExt) !== 'default') {
                    $freePbxQueues[$qExt] = trim((string) ($qc->descr ?: "Hàng đợi {$qExt}"));
                }
            }
        } catch (\Exception $e) {
            \Log::debug('[CallTicketController@getRuntimeQueues] Lỗi đọc queues_config từ pbx01: '.$e->getMessage());
        }

        // 2. Lấy trạng thái từ Asterisk AMI bằng AsteriskAmiService
        $amiQueues = [];
        $pbxConnected = false;
        try {
            $amiResult = AsteriskAmiService::getQueueStatus($group->connector_server);
            if (! empty($amiResult['success'])) {
                $pbxConnected = true;
                $amiQueues = $amiResult['queues'] ?? [];
            }
        } catch (\Exception $amiErr) {
            $pbxConnected = false;
            \Log::warning('[CallTicketController@getRuntimeQueues] Lỗi kết nối AMI: '.$amiErr->getMessage());
        }

        // 3. Giao hai danh sách: FreePBX queues_config và Asterisk AMI Queues (loại bỏ default)
        $targetQueueIds = array_keys($freePbxQueues);
        if (empty($targetQueueIds) && ! empty($amiQueues)) {
            $targetQueueIds = array_keys($amiQueues);
        }

        $runtimeList = [];
        foreach ($targetQueueIds as $qId) {
            $qIdStr = trim((string) $qId);
            if ($qIdStr === '' || strtolower($qIdStr) === 'default') {
                continue;
            }

            // Chỉ lấy các queue đang được Asterisk nạp nếu AMI kết nối thành công
            if ($pbxConnected && ! empty($amiQueues) && ! isset($amiQueues[$qIdStr])) {
                continue;
            }

            $qName = isset($freePbxQueues[$qIdStr]) && ! empty($freePbxQueues[$qIdStr])
                ? $freePbxQueues[$qIdStr]
                : "Hàng đợi {$qIdStr}";

            $isSignedIn = false;
            $isPaused = false;
            $pauseReason = '';
            $waitingCount = 0;
            $agentStatus = 'offline';

            if (isset($amiQueues[$qIdStr])) {
                $qData = $amiQueues[$qIdStr];
                $waitingCount = isset($qData['calls']) ? (int) $qData['calls'] : 0;

                if (! empty($currentExt) && ! empty($qData['members']) && is_array($qData['members'])) {
                    foreach ($qData['members'] as $m) {
                        if (isset($m['extension']) && (string) $m['extension'] === $currentExt) {
                            $isSignedIn = true;
                            $isPaused = ! empty($m['paused']);
                            $pauseReason = isset($m['pause_reason']) ? (string) $m['pause_reason'] : '';
                            $agentStatus = isset($m['status']) ? (string) $m['status'] : 'available';
                            break;
                        }
                    }
                }
            }

            $runtimeList[] = [
                'queue_id' => $qIdStr,
                'name' => $qName,
                'signedIn' => $isSignedIn,
                'paused' => $isPaused,
                'reason' => $pauseReason,
                'waiting_count' => $waitingCount,
                'status' => $agentStatus,
            ];
        }

        return response()->json([
            'code' => 200,
            'message' => 'Success',
            'pbx_connected' => $pbxConnected,
            'extension' => $currentExt,
            'data' => $runtimeList,
        ], 200);
    }

    /**
     * Gắn trạng thái xử lý (Báo cáo #6, bảng callback_cases) vào từng cuộc gọi nhỡ của trang Lịch sử cuộc gọi
     * callback = null: cuộc nhỡ chưa được tác vụ nền ghi nhận (tối đa ~1 phút) hoặc lỗi đọc -> giao diện giữ nút Gọi lại như cũ
     *
     * @param  int  $tenantId
     * @return array
     */
    private function attachMissedCallbackStatus($tenantId, array $calls)
    {
        $missedCalls = [];
        foreach ($calls as $idx => $call) {
            if (! empty($call['is_missed'])) {
                $missedCalls[$idx] = [
                    'call_ids' => array_values(array_filter([(string) $call['call_id'], (string) $call['linkedid']])),
                    'phone_key' => CallReportService::phoneKey($call['customer_phone']),
                    'calldate' => (string) $call['calldate'],
                ];
            }
        }
        if (empty($missedCalls)) {
            return $calls;
        }

        try {
            $cases = CallbackCaseStore::findByMissedCalls($tenantId, $missedCalls);
        } catch (\Throwable $e) {
            \Log::warning('[CallTicketController@attachMissedCallbackStatus] Lỗi đọc callback_cases: '.$e->getMessage());
            $cases = [];
        }

        foreach ($missedCalls as $idx => $missed) {
            $case = $cases[$idx] ?? null;
            $calls[$idx]['callback'] = $case === null ? null : [
                'case_id' => $case['case_id'],
                'status' => $case['status'],
                'callback_count' => $case['callback_count'],
                'last_callback_at' => $case['last_callback_at'],
                'completed_at' => $case['completed_at'],
                'completed_by' => $case['completed_by'],
                'resolution' => $case['resolution'],
                'owner_name' => $case['owner_name'],
            ];
        }

        return $calls;
    }

    /**
     * Mã trạng thái thiết bị Asterisk coi là ngoại tuyến (UNKNOWN / INVALID / UNAVAILABLE)
     */
    const DEVICE_OFFLINE_CODES = [0, 4, 5];

    /**
     * Thứ tự hiển thị trạng thái trong danh sách chuyển máy (rảnh lên đầu)
     */
    const TRANSFER_STATUS_ORDER = ['available' => 0, 'ringing' => 1, 'in_call' => 2, 'paused' => 3];

    /**
     * Danh sách Agent đang online trong các hàng đợi nghiệp vụ để chọn khi chuyển máy / hội nghị
     * Endpoint: POST /api/v1/calls/transfer-agents
     *
     * @param  Request  $request  [extension (máy của người đang chuyển, bị loại khỏi danh sách)]
     * @return JsonResponse
     */
    public function getTransferAgents(Request $request)
    {
        $group = CurrentTenant::group();
        if (! $group) {
            return response()->json(['code' => 400, 'message' => self::SESSION_INVALID], 200);
        }

        try {
            $amiResult = AsteriskAmiService::getQueueStatus($group->connector_server);
        } catch (\Throwable $amiErr) {
            \Log::warning('[CallTicketController@getTransferAgents] Lỗi kết nối AMI: '.$amiErr->getMessage());

            return response()->json(['code' => 503, 'message' => 'Không kết nối được tổng đài', 'pbx_connected' => false, 'data' => []], 200);
        }

        $businessQueues = $this->getBusinessQueueNames(array_keys($amiResult['queues'] ?? []));
        $agents = $this->collectOnlineQueueAgents($amiResult['members'] ?? [], $businessQueues, trim((string) $request->input('extension')));
        $agents = $this->attachTransferAgentDetails($group->id, $agents);

        uasort($agents, function ($a, $b) {
            $order = self::TRANSFER_STATUS_ORDER[$a['status']] <=> self::TRANSFER_STATUS_ORDER[$b['status']];

            return $order !== 0 ? $order : strcmp($a['extension'], $b['extension']);
        });

        return response()->json([
            'code' => 200,
            'message' => 'Success',
            'pbx_connected' => true,
            'data' => array_values($agents),
        ], 200);
    }

    /**
     * Hàng đợi nghiệp vụ: lấy từ FreePBX queues_config, không có thì dùng hàng đợi AMI đang nạp (bỏ 'default')
     *
     * @return array [queue_id => tên hàng đợi]
     */
    private function getBusinessQueueNames(array $amiQueueIds)
    {
        $queues = [];
        try {
            $rows = DB::connection('pbx01')->table('queues_config')->select('extension', 'descr')->get();
            foreach ($rows as $row) {
                $qId = trim((string) $row->extension);
                if ($qId !== '' && strtolower($qId) !== 'default') {
                    $queues[$qId] = trim((string) ($row->descr ?: "Hàng đợi {$qId}"));
                }
            }
        } catch (\Exception $e) {
            \Log::debug('[CallTicketController@getBusinessQueueNames] Lỗi đọc queues_config từ pbx01: '.$e->getMessage());
        }
        if (! empty($queues)) {
            return $queues;
        }
        foreach ($amiQueueIds as $qId) {
            $qId = trim((string) $qId);
            if ($qId !== '' && strtolower($qId) !== 'default') {
                $queues[$qId] = "Hàng đợi {$qId}";
            }
        }

        return $queues;
    }

    /**
     * Gom thành viên hàng đợi đang online theo máy nhánh (một Agent có thể ở nhiều hàng đợi, lấy trạng thái bận hơn)
     *
     * @param  string  $excludeExt
     * @return array [extension => agent]
     */
    private function collectOnlineQueueAgents(array $amiMembers, array $businessQueues, $excludeExt)
    {
        $agents = [];
        foreach ($amiMembers as $m) {
            $qId = (string) ($m['queue'] ?? '');
            $ext = trim((string) ($m['extension'] ?? ''));
            $isOffline = in_array((int) ($m['raw_status'] ?? 0), self::DEVICE_OFFLINE_CODES, true);
            if ($ext === '' || $ext === $excludeExt || $isOffline || ! isset($businessQueues[$qId])) {
                continue;
            }

            $status = (string) ($m['status'] ?? 'available');
            if (! isset(self::TRANSFER_STATUS_ORDER[$status])) {
                continue;
            }

            if (! isset($agents[$ext])) {
                $agents[$ext] = [
                    'extension' => $ext,
                    'status' => $status,
                    'pause_reason' => (string) ($m['pause_reason'] ?? ''),
                    'queues' => [['queue_id' => $qId, 'name' => $businessQueues[$qId]]],
                ];

                continue;
            }

            $agents[$ext]['queues'][] = ['queue_id' => $qId, 'name' => $businessQueues[$qId]];
            if (self::TRANSFER_STATUS_ORDER[$status] > self::TRANSFER_STATUS_ORDER[$agents[$ext]['status']]) {
                $agents[$ext]['status'] = $status;
                $agents[$ext]['pause_reason'] = (string) ($m['pause_reason'] ?? '');
            }
        }

        return $agents;
    }

    /**
     * Gắn tên Agent (FreshdeskConfig, dự phòng bảng users) và nội dung lý do OTHER đang mở
     *
     * @param  int  $groupId
     * @return array
     */
    private function attachTransferAgentDetails($groupId, array $agents)
    {
        if (empty($agents)) {
            return $agents;
        }
        $exts = array_map('strval', array_keys($agents));

        $names = [];
        try {
            $names = FreshdeskConfig::where('groupId', $groupId)->whereIn('extension', $exts)->pluck('fd_name', 'extension')->toArray();
            // Bảng users chỉ có firstName / lastName (không có cột name)
            $userRows = DB::table('users')->where('groupId', $groupId)->whereIn('extension', $exts)->get(['extension', 'firstName', 'lastName']);
            foreach ($userRows as $u) {
                $fullName = trim($u->lastName.' '.$u->firstName);
                if ($fullName !== '' && empty($names[$u->extension])) {
                    $names[$u->extension] = $fullName;
                }
            }
        } catch (\Exception $e) {
            \Log::warning('[CallTicketController@attachTransferAgentDetails] Lỗi đọc tên Agent: '.$e->getMessage());
        }

        $otherNotes = [];
        try {
            $otherNotes = DB::table('agent_status_logs')
                ->where('tenant_id', $groupId)
                ->whereNull('ended_at')
                ->where('reason_name', self::AUX_REASON_OTHER)
                ->whereNotNull('reason_note')
                ->whereIn('extension', $exts)
                ->pluck('reason_note', 'extension')
                ->toArray();
        } catch (\Exception $e) {
            \Log::debug('[CallTicketController@attachTransferAgentDetails] Lỗi đọc nội dung lý do OTHER: '.$e->getMessage());
        }

        foreach ($agents as $ext => $agent) {
            $isOther = strtoupper($agent['pause_reason']) === self::AUX_REASON_OTHER;
            $agents[$ext]['name'] = trim((string) ($names[$ext] ?? ''));
            $agents[$ext]['pause_note'] = ($agent['status'] === 'paused' && $isOther) ? (string) ($otherNotes[$ext] ?? '') : '';
        }

        return $agents;
    }

    /**
     * 7 trạng thái Agent hợp lệ ghi vào agent_status_logs (tài liệu kiến trúc Agent Status - mục 3.1)
     */
    const AGENT_STATUSES = ['AVAILABLE', 'RINGING', 'IN_CALL', 'ON_HOLD', 'UNAVAILABLE', 'OFFLINE', 'DISCONNECTED'];

    /**
     * Mã lý do tạm nghỉ bắt buộc Agent nhập nội dung cụ thể (comment #2 tài liệu kiến trúc Agent Status)
     */
    const AUX_REASON_OTHER = 'OTHER';

    /** Mỗi Agent một khóa khi ghi agent_status_logs (NamedLock) */
    const AGENT_STATUS_LOCK = 'cti_agent_status_';

    /**
     * Thời gian lưu thông tin nơi đang giữ Softphone và lần cuối mỗi phiên Softphone còn hoạt động (phút - Laravel 5.4)
     */
    const SOFTPHONE_SESSION_CACHE_MINUTES = 10080;

    /**
     * Khoảng cách tối thiểu giữa hai lần ghi last_seen_at vào agent_status_logs (giây); Softphone báo 30 giây một lần
     * nên mốc trong CSDL chậm tối đa khoảng 1,5 phút so với lần báo cuối
     */
    const SOFTPHONE_SEEN_DB_SECONDS = 60;

    /**
     * Nơi giữ Softphone hỏi lại mỗi 30 giây, kèm cờ đang có cuộc gọi / Wrap-up (busy).
     * Quá số giây này không hỏi lại thì cờ busy hết hiệu lực (nơi khác bấm giành được).
     * Không dùng để tự chuyển Softphone: Chrome giãn / tạm dừng bộ hẹn giờ của cửa sổ bị ẩn, nơi đang dùng thật có thể im lặng nhiều phút.
     */
    const SOFTPHONE_OWNER_STALE_SECONDS = 150;

    /**
     * Tenant của token (không có thì từ chối) và kiểm tra Agent thuộc tenant đó
     *
     * @param  string  $fdUserId
     * @return array [Group|null, string|null] - [tenant, thông báo lỗi]
     */
    private function resolveAgentTenant($fdUserId)
    {
        if ($fdUserId === '') {
            return [null, 'fd_user_id không hợp lệ'];
        }

        $group = CurrentTenant::group();
        if (! $group) {
            return [null, self::SESSION_INVALID];
        }

        $belongsToTenant = FreshdeskConfig::where('groupId', $group->id)->where('fd_userId', $fdUserId)->exists();
        if (! $belongsToTenant) {
            return [null, 'Agent không thuộc tenant'];
        }

        return [$group, null];
    }

    /**
     * Agent có quyền quản trị CTI (vai trò cti_admin hoặc vai trò được cấp quyền admin.manage_users / tab.settings)
     *
     * @param  int  $groupId
     * @param  string  $fdUserId
     * @return bool
     */
    private function agentHasAdminPermission($groupId, $fdUserId)
    {
        $roleCode = FreshdeskConfig::where('groupId', $groupId)->where('fd_userId', $fdUserId)->exists()
            ? CtiUserRole::roleOf((int) $groupId, (string) $fdUserId)
            : '';
        if ($roleCode === 'cti_admin') {
            return true;
        }
        $role = CtiRole::findForTenant((int) $groupId, (string) $roleCode);
        $permissions = ($role && is_array($role->permissions)) ? $role->permissions : [];

        return in_array('admin.manage_users', $permissions, true) || in_array('tab.settings', $permissions, true);
    }

    /**
     * Mã lý do tạm nghỉ theo danh mục cti_aux_reasons của tenant (bảng riêng, thay cho reason_list của Mitek)
     *
     * @param  int  $groupId
     * @return array [mã viết hoa => reason_enabled]
     */
    private function getTenantReasonCodes($groupId)
    {
        $codes = [];
        $rows = DB::table('cti_aux_reasons')->where('tenant_id', $groupId)->orderBy('sort_order')->orderBy('id')->get(['reason_code', 'enabled']);
        foreach ($rows as $row) {
            $code = strtoupper(trim((string) $row->reason_code));
            if ($code !== '' && ! isset($codes[$code])) {
                $codes[$code] = (int) $row->enabled === 1;
            }
        }

        return $codes;
    }

    /**
     * Danh mục lý do tạm nghỉ của tenant kèm tên hiển thị (dùng chung cho Softphone, Giám sát, Quản trị)
     * Endpoint: POST /api/v1/agent-status/reasons
     *
     * @return JsonResponse
     */
    public function getAuxReasons()
    {
        $group = CurrentTenant::group();
        if (! $group) {
            return response()->json(['code' => 403, 'message' => self::SESSION_INVALID], 403);
        }

        try {
            $labels = DB::table('cti_aux_reasons')->where('tenant_id', $group->id)->pluck('display_name', 'reason_code');
            $data = [];
            foreach ($this->getTenantReasonCodes($group->id) as $code => $isEnabled) {
                $data[] = [
                    'reason_code' => $code,
                    'display_name' => isset($labels[$code]) ? (string) $labels[$code] : '',
                    'enabled' => $isEnabled,
                ];
            }

            return response()->json(['code' => 200, 'message' => 'Success', 'data' => $data], 200);
        } catch (\Exception $e) {
            \Log::error('[CallTicketController@getAuxReasons] Lỗi đọc danh mục lý do: '.$e->getMessage());

            return response()->json(['code' => 500, 'message' => 'Lỗi máy chủ khi đọc danh mục lý do'], 500);
        }
    }

    /**
     * Lưu tên hiển thị lý do tạm nghỉ (tên rỗng = xóa, hiển thị nguyên mã); chỉ quản trị CTI
     * Endpoint: POST /api/v1/agent-status/reasons/labels
     *
     * @param  Request  $request  [fd_user_id, labels[{reason_code, display_name}]]
     * @return JsonResponse
     */
    public function saveAuxReasonLabels(Request $request)
    {
        $fdUserId = trim((string) $request->input('fd_user_id'));
        [$group, $authError] = $this->resolveAgentTenant($fdUserId);
        if (! $group) {
            return response()->json(['code' => 403, 'message' => $authError], 403);
        }
        if (! $this->agentHasAdminPermission($group->id, $fdUserId)) {
            return response()->json(['code' => 403, 'message' => 'Không có quyền quản trị lý do tạm nghỉ'], 403);
        }

        $labels = $request->input('labels');
        if (! is_array($labels) || count($labels) > 100) {
            return response()->json(['code' => 400, 'message' => 'Danh sách tên hiển thị không hợp lệ'], 400);
        }

        $validCodes = $this->getTenantReasonCodes($group->id);
        $normalized = [];
        foreach ($labels as $item) {
            if (! is_array($item) || ! is_scalar($item['reason_code'] ?? '') || ! is_scalar($item['display_name'] ?? '')) {
                return response()->json(['code' => 400, 'message' => 'Dữ liệu tên hiển thị không hợp lệ'], 400);
            }
            $code = strtoupper(trim((string) ($item['reason_code'] ?? '')));
            if ($code === '' || mb_strlen($code) > 64 || ! isset($validCodes[$code])) {
                return response()->json(['code' => 400, 'message' => "Mã lý do {$code} không thuộc danh mục"], 400);
            }
            $name = trim(preg_replace('/\s+/u', ' ', (string) ($item['display_name'] ?? '')));
            if (mb_strlen($name) > 128) {
                return response()->json(['code' => 400, 'message' => "Tên hiển thị của {$code} tối đa 128 ký tự"], 400);
            }
            $normalized[$code] = $name;
        }

        try {
            DB::transaction(function () use ($group, $fdUserId, $normalized) {
                $now = Carbon::now()->format('Y-m-d H:i:s');
                foreach ($normalized as $code => $name) {
                    // Mã đã được kiểm tra thuộc danh mục nên dòng luôn tồn tại; tên rỗng = bỏ tên hiển thị (hiển thị nguyên mã)
                    DB::table('cti_aux_reasons')->where('tenant_id', $group->id)->where('reason_code', $code)
                        ->update(['display_name' => $name === '' ? null : $name, 'updated_by' => $fdUserId, 'updated_at' => $now]);
                }
            });

            return response()->json(['code' => 200, 'message' => 'Đã lưu tên hiển thị lý do tạm nghỉ', 'data' => ['saved' => count($normalized)]], 200);
        } catch (\Exception $e) {
            \Log::error('[CallTicketController@saveAuxReasonLabels] Lỗi lưu tên hiển thị: '.$e->getMessage());

            return response()->json(['code' => 500, 'message' => 'Lỗi máy chủ khi lưu tên hiển thị'], 500);
        }
    }

    /**
     * Ghi lịch sử biến động trạng thái Agent (CTI Softphone gọi mỗi khi trạng thái thay đổi)
     * Endpoint: POST /api/v1/agent-status/log
     *
     * @param  Request  $request  [fd_user_id, agent_name, extension, hotdesk_session_key, status, reason_name, reason_note, call_id, occurred_at]
     * @return JsonResponse
     */
    public function logAgentStatus(Request $request)
    {
        $fdUserId = trim((string) $request->input('fd_user_id'));
        [$group, $authError] = $this->resolveAgentTenant($fdUserId);
        if (! $group) {
            return response()->json(['code' => 403, 'message' => $authError], 403);
        }

        $status = strtoupper(trim((string) $request->input('status')));
        $extension = trim((string) $request->input('extension'));
        $sessionKey = trim((string) $request->input('hotdesk_session_key'));
        if (! in_array($status, self::AGENT_STATUSES, true) || $extension === '' || $sessionKey === ''
            || strlen($extension) > 32 || strlen($sessionKey) > 64) {
            return response()->json(['code' => 400, 'message' => self::INVALID_REQUEST], 400);
        }

        // Lý do chỉ có nghĩa khi Tạm nghỉ; OTHER bắt buộc kèm nội dung (đã chuẩn hóa khoảng trắng, tối đa 255 ký tự)
        $reasonName = $status === 'UNAVAILABLE' ? mb_substr(trim((string) $request->input('reason_name')), 0, 128) : '';
        $reasonNote = '';
        if ($reasonName !== '' && strtoupper($reasonName) === self::AUX_REASON_OTHER) {
            $reasonNote = trim(preg_replace('/\s+/u', ' ', (string) $request->input('reason_note')));
            if ($reasonNote === '' || mb_strlen($reasonNote) > 255) {
                return response()->json(['code' => 400, 'message' => 'Lý do khác bắt buộc nhập nội dung (tối đa 255 ký tự)'], 400);
            }
        }
        $callId = mb_substr(trim((string) $request->input('call_id')), 0, 64);
        $agentName = mb_substr(trim((string) $request->input('agent_name')), 0, 128);
        $occurredAt = $this->resolveStatusOccurredAt($request->input('occurred_at'));

        // Softphone của tài khoản đã được mở ở nơi khác (trình duyệt / máy khác) -> phiên cũ không được ghi nữa
        $owner = \Cache::get($this->softphoneOwnerCacheKey($group->id, $fdUserId));
        if (is_array($owner) && $owner['session_key'] !== $sessionKey) {
            return response()->json(['code' => 409, 'message' => 'Softphone của tài khoản đang hoạt động ở nơi khác'], 409);
        }
        $this->markSoftphoneSessionSeen($group->id, $fdUserId, $sessionKey);

        try {
            $result = NamedLock::run(self::AGENT_STATUS_LOCK, $group->id.':'.$fdUserId, fn () => DB::transaction(function () use ($group, $fdUserId, $agentName, $extension, $sessionKey, $status, $reasonName, $reasonNote, $callId, $occurredAt) {
                // Tìm dòng đang mở bằng câu đọc thường, chỉ khóa theo khóa chính: khóa theo điều kiện lọc có thể quét và chờ dòng của Agent khác
                $openRows = DB::table('agent_status_logs')
                    ->whereIn('id', $this->openStatusRowIds($group->id, $fdUserId))
                    ->whereNull('ended_at')
                    ->orderBy('id', 'desc')
                    ->lockForUpdate()
                    ->get();

                // Trạng thái không đổi -> không sinh dòng trùng; chỉ cập nhật mã cuộc gọi khi Softphone có mã chuẩn muộn hơn
                $latest = $openRows->first();
                if ($latest && $latest->status === $status && (string) $latest->reason_name === $reasonName
                    && (string) $latest->reason_note === $reasonNote && $latest->extension === $extension
                    && $latest->hotdesk_session_key === $sessionKey) {
                    if ($callId !== '' && (string) $latest->call_id !== $callId) {
                        DB::table('agent_status_logs')->where('id', $latest->id)->update(['call_id' => $callId]);
                    }

                    return ['id' => $latest->id, 'changed' => false];
                }
                // Đã OFFLINE (không còn trạng thái mở) -> không ghi thêm mốc OFFLINE trùng
                if (! $latest && $status === 'OFFLINE') {
                    return ['id' => null, 'changed' => false];
                }

                $startedAt = $occurredAt->copy();
                foreach ($openRows as $row) {
                    $rowStartedAt = Carbon::parse($row->started_at);
                    // Khác phiên Hotdesk: đóng tại lần cuối phiên đó còn hoạt động (Softphone báo định kỳ);
                    // không có dữ liệu hoạt động (Agent đóng trình duyệt đột ngột, phiên cũ) thì không suy diễn, đóng tại thời điểm bắt đầu
                    $rowEndedAt = $row->hotdesk_session_key === $sessionKey
                        ? $occurredAt->copy()
                        : $this->resolveSessionLastSeen($group->id, $fdUserId, $row->hotdesk_session_key, $rowStartedAt, $occurredAt, $row->last_seen_at ?? null);
                    if ($rowEndedAt->lt($rowStartedAt)) {
                        $rowEndedAt = $rowStartedAt->copy();
                    }
                    if ($startedAt->lt($rowEndedAt)) {
                        $startedAt = $rowEndedAt->copy();
                    }
                    DB::table('agent_status_logs')->where('id', $row->id)->update([
                        'ended_at' => $rowEndedAt->format('Y-m-d H:i:s'),
                        'duration_seconds' => (int) $rowEndedAt->diffInSeconds($rowStartedAt, true),
                    ]);
                }

                // OFFLINE chỉ là mốc kết thúc phiên, không tính thời lượng
                $isOffline = $status === 'OFFLINE';
                $newId = DB::table('agent_status_logs')->insertGetId([
                    'tenant_id' => $group->id,
                    'fd_user_id' => $fdUserId,
                    'agent_name' => $agentName !== '' ? $agentName : null,
                    'extension' => $extension,
                    'hotdesk_session_key' => $sessionKey,
                    'status' => $status,
                    'reason_name' => $reasonName !== '' ? $reasonName : null,
                    'reason_note' => $reasonNote !== '' ? $reasonNote : null,
                    'call_id' => $callId !== '' ? $callId : null,
                    'started_at' => $startedAt->format('Y-m-d H:i:s'),
                    'ended_at' => $isOffline ? $startedAt->format('Y-m-d H:i:s') : null,
                    'duration_seconds' => $isOffline ? 0 : null,
                ]);

                return ['id' => $newId, 'changed' => true];
            }));

            // Nơi đang giữ Softphone ghi OFFLINE = phiên Hotdesk của nó kết thúc, Softphone sẽ đổi sang mã phiên mới:
            // bỏ cờ "bận" của mã cũ để mã mới giành lại được ngay. Nếu không, trình duyệt chưa gửi previous_session_key
            // (JS cũ còn trong bộ nhớ đệm, vừa tải lại trang) bị mã cũ của chính nó chặn -> tự nhường, hủy đăng ký SIP
            // (QA 29/11/2026 13:34). Nơi khác vẫn không giành được khi nơi giữ đang gọi thật vì chỉ OFFLINE mới bỏ cờ.
            if ($status === 'OFFLINE') {
                $this->releaseSoftphoneBusyOnOffline($group->id, $fdUserId, $sessionKey);
            }

            return response()->json(['code' => 200, 'message' => 'Success', 'data' => $result], 200);
        } catch (\Exception $e) {
            \Log::error('[CallTicketController@logAgentStatus] Lỗi ghi agent_status_logs: '.$e->getMessage(), [
                'tenant_id' => $group->id,
                'fd_user_id' => $fdUserId,
                'status' => $status,
            ]);

            return response()->json(['code' => 500, 'message' => 'Lỗi máy chủ khi ghi trạng thái Agent'], 500);
        }
    }

    /**
     * Thời điểm đổi trạng thái do Softphone gửi (dùng khi ghi bù sau mất kết nối); ngoài khoảng hợp lệ thì lấy giờ máy chủ
     *
     * @param  mixed  $rawOccurredAt
     * @return Carbon
     */
    private function resolveStatusOccurredAt($rawOccurredAt)
    {
        $now = Carbon::now();
        if (empty($rawOccurredAt)) {
            return $now;
        }

        try {
            $parsed = Carbon::parse((string) $rawOccurredAt)->setTimezone(config('app.timezone'));
        } catch (\Exception $e) {
            \Log::debug('[CallTicketController@logAgentStatus] occurred_at không hợp lệ: '.$e->getMessage());

            return $now;
        }

        if ($parsed->gt($now) || $parsed->lt($now->copy()->subHours(12))) {
            return $now;
        }

        return $parsed;
    }

    /**
     * Mỗi tài khoản chỉ một nơi (trình duyệt / máy) giữ Softphone: đăng ký SIP, nhận cuộc gọi, ghi trạng thái.
     * Softphone hỏi định kỳ; claim = true để giành quyền (mở mới, bấm "Dùng Softphone ở đây", đổi mã phiên).
     * Nơi đang giữ có cuộc gọi / Wrap-up (busy, còn hỏi trong SOFTPHONE_OWNER_STALE_SECONDS) thì không bị giành.
     * Không có claim thì không bao giờ chuyển quyền giữ (trừ khi chưa ai giữ); peek = true thì chỉ xem, không bao giờ nhận quyền
     * (nơi đã nhường hỏi để ẩn / hiện nút "Dùng Softphone ở đây" theo việc nơi đang giữ có cuộc gọi hay không).
     * previous_session_key: mã cũ của chính nơi này khi nó tự đổi mã phiên; khớp mã đang giữ thì chuyển quyền ngay.
     * Endpoint: POST /api/v1/agent-status/session-check
     *
     * @param  Request  $request  [fd_user_id, hotdesk_session_key, claim, busy, peek, previous_session_key]
     * @return JsonResponse
     */
    public function checkSoftphoneSession(Request $request)
    {
        $fdUserId = trim((string) $request->input('fd_user_id'));
        [$group, $authError] = $this->resolveAgentTenant($fdUserId);
        if (! $group) {
            return response()->json(['code' => 403, 'message' => $authError], 403);
        }

        $sessionKey = trim((string) $request->input('hotdesk_session_key'));
        if ($sessionKey === '' || strlen($sessionKey) > 64) {
            return response()->json(['code' => 400, 'message' => 'Mã phiên Softphone không hợp lệ'], 400);
        }
        $claim = filter_var($request->input('claim'), FILTER_VALIDATE_BOOLEAN);
        $busy = filter_var($request->input('busy'), FILTER_VALIDATE_BOOLEAN);
        $peek = filter_var($request->input('peek'), FILTER_VALIDATE_BOOLEAN);

        $previousKey = trim((string) $request->input('previous_session_key'));

        $now = time();
        $ownerCacheKey = $this->softphoneOwnerCacheKey($group->id, $fdUserId);
        $owner = \Cache::get($ownerCacheKey);
        $isOwner = is_array($owner) && $owner['session_key'] === $sessionKey;
        // Cùng một nơi tự đổi mã phiên (ghi OFFLINE, đổi máy nhánh) và gửi kèm mã cũ đang giữ: chuyển quyền sang mã mới ngay,
        // không xét "bận". Nếu xét, trạng thái bận của chính mã cũ (vừa có cuộc gọi) làm nơi này tự nhường và hủy đăng ký SIP.
        if (! $isOwner && ! $peek && $previousKey !== '' && strlen($previousKey) <= 64
            && is_array($owner) && hash_equals((string) $owner['session_key'], $previousKey)) {
            $isOwner = true;
        }
        $ownerAlive = is_array($owner) && ($now - (int) $owner['seen_at']) <= self::SOFTPHONE_OWNER_STALE_SECONDS;
        $ownerBusy = ! $isOwner && $ownerAlive && ! empty($owner['busy']);
        if (! $isOwner && ! $peek && ($claim || ! is_array($owner))) {
            $isOwner = ! $ownerBusy;
        }

        // Ghi nhật ký khi chủ Softphone đổi hoặc yêu cầu giành quyền bị từ chối, để truy được nơi nào giành lại và lúc nào
        // (một nơi cũ còn mở vẫn gửi tín hiệu sẽ lộ ra ở đây vì giành lại mỗi 30 giây)
        $previousOwnerKey = is_array($owner) ? (string) ($owner['session_key'] ?? '') : '';
        if ($isOwner && $previousOwnerKey !== $sessionKey) {
            \Log::info("[SoftphoneSession] Đổi chủ tài khoản {$fdUserId} (tenant {$group->id}): ".($previousOwnerKey !== '' ? $previousOwnerKey : 'chưa có').' -> '.$sessionKey.' (claim='.(int) $claim.', peek='.(int) $peek.', busy='.(int) $busy.', mã cũ gửi kèm='.($previousKey !== '' ? $previousKey : 'không').')');
        } elseif (! $isOwner && $claim) {
            \Log::info("[SoftphoneSession] Từ chối giành quyền của {$sessionKey} (tài khoản {$fdUserId}, tenant {$group->id}): chủ hiện tại {$previousOwnerKey}, chủ ".($ownerBusy ? 'đang bận' : 'không bận').', peek='.(int) $peek);
        }
        if ($isOwner) {
            \Cache::put($ownerCacheKey, ['session_key' => $sessionKey, 'busy' => $busy, 'seen_at' => $now], self::SOFTPHONE_SESSION_CACHE_MINUTES * 60);
        }
        $this->markSoftphoneSessionSeen($group->id, $fdUserId, $sessionKey);

        return response()->json([
            'code' => 200,
            'message' => 'Success',
            'data' => ['is_owner' => $isOwner, 'owner_busy' => $ownerBusy],
        ], 200);
    }

    private function releaseSoftphoneBusyOnOffline($tenantId, string $fdUserId, string $sessionKey): void
    {
        $ownerCacheKey = $this->softphoneOwnerCacheKey($tenantId, $fdUserId);
        $owner = \Cache::get($ownerCacheKey);
        if (! is_array($owner) || $owner['session_key'] !== $sessionKey || empty($owner['busy'])) {
            return;
        }
        \Cache::put($ownerCacheKey, ['session_key' => $sessionKey, 'busy' => false, 'seen_at' => time()], self::SOFTPHONE_SESSION_CACHE_MINUTES * 60);
    }

    private function softphoneOwnerCacheKey($tenantId, $fdUserId)
    {
        return 'cti_softphone_owner:'.$tenantId.':'.$fdUserId;
    }

    private function softphoneSeenCacheKey($tenantId, $fdUserId, $sessionKey)
    {
        return 'cti_softphone_seen:'.$tenantId.':'.$fdUserId.':'.substr(hash('sha256', (string) $sessionKey), 0, 32);
    }

    private function markSoftphoneSessionSeen($tenantId, $fdUserId, $sessionKey)
    {
        $cacheKey = $this->softphoneSeenCacheKey($tenantId, $fdUserId, $sessionKey);
        \Cache::put($cacheKey, time(), self::SOFTPHONE_SESSION_CACHE_MINUTES * 60);
        $this->persistSoftphoneSeen($tenantId, $fdUserId, $sessionKey, $cacheKey);
    }

    /**
     * Ghi mốc "còn hoạt động" lên các dòng trạng thái đang mở của phiên (tối đa mỗi SOFTPHONE_SEEN_DB_SECONDS giây một lần).
     * Cache là file trong container nên mất khi tạo lại container; mốc trong CSDL thì còn, dùng để đóng dòng bị kẹt đúng giờ.
     * Lỗi ghi không được làm hỏng nhịp báo của Softphone.
     */
    private function persistSoftphoneSeen($tenantId, $fdUserId, $sessionKey, string $cacheKey): void
    {
        try {
            if (! \Cache::add($cacheKey.':db', 1, self::SOFTPHONE_SEEN_DB_SECONDS)) {
                return;
            }
            $updated = DB::table('agent_status_logs')
                ->whereIn('id', $this->openStatusRowIds($tenantId, $fdUserId))
                ->where('hotdesk_session_key', $sessionKey)
                ->whereNull('ended_at')
                ->update(['last_seen_at' => Carbon::now()->format('Y-m-d H:i:s')]);
            // Chưa có dòng mở (vừa ghi trạng thái đầu tiên của phiên): không giữ giới hạn, lần báo sau ghi ngay
            if ($updated === 0) {
                \Cache::forget($cacheKey.':db');
            }
        } catch (\Throwable $e) {
            \Log::warning('[CallTicketController@persistSoftphoneSeen] Không ghi được last_seen_at: '.$e->getMessage());
        }
    }

    /**
     * Mã các dòng trạng thái đang mở của Agent, đọc không khóa
     *
     * @return list<int>
     */
    private function openStatusRowIds($tenantId, $fdUserId): array
    {
        return DB::table('agent_status_logs')
            ->where('tenant_id', $tenantId)
            ->where('fd_user_id', $fdUserId)
            ->whereNull('ended_at')
            ->pluck('id')
            ->all();
    }

    /**
     * Lần cuối một phiên Softphone còn hoạt động (lấy mốc muộn hơn giữa cache và cột last_seen_at của dòng),
     * giới hạn trong [bắt đầu dòng trạng thái, thời điểm ghi mới]
     *
     * @param  string|null  $rowLastSeenAt  Cột last_seen_at của dòng đang đóng
     * @return Carbon
     */
    private function resolveSessionLastSeen($tenantId, $fdUserId, $sessionKey, Carbon $rowStartedAt, Carbon $occurredAt, $rowLastSeenAt = null)
    {
        $seenAt = \Cache::get($this->softphoneSeenCacheKey($tenantId, $fdUserId, $sessionKey));
        $lastSeen = empty($seenAt) ? null : Carbon::createFromTimestamp((int) $seenAt)->setTimezone(config('app.timezone'));
        if (! empty($rowLastSeenAt)) {
            $stored = Carbon::parse($rowLastSeenAt);
            $lastSeen = $lastSeen && $lastSeen->gt($stored) ? $lastSeen : $stored;
        }
        if (! $lastSeen) {
            return $rowStartedAt->copy();
        }
        if ($lastSeen->lt($rowStartedAt)) {
            return $rowStartedAt->copy();
        }

        return $lastSeen->gt($occurredAt) ? $occurredAt->copy() : $lastSeen;
    }

    /**
     * Tạm nghỉ / Sẵn sàng máy nhánh của Agent trên các hàng đợi qua AMI QueuePause, gửi đúng mã lý do
     * (thay cho pauseQueuev2 của micti vốn gán cứng lý do 'ACW')
     * Endpoint: POST /api/v1/agent-status/queue-pause
     *
     * @param  Request  $request  [fd_user_id, extension, queues[], paused, reason]
     * @return JsonResponse
     */
    public function queuePauseAgent(Request $request)
    {
        $fdUserId = trim((string) $request->input('fd_user_id'));
        [$group, $authError] = $this->resolveAgentTenant($fdUserId);
        if (! $group) {
            return response()->json(['code' => 403, 'message' => $authError], 403);
        }

        // Chỉ được thao tác trên máy nhánh đang gán cho chính Agent
        $extension = trim((string) $request->input('extension'));
        $agentExtension = (string) FreshdeskConfig::where('groupId', $group->id)->where('fd_userId', $fdUserId)->value('extension');
        if ($extension === '' || ! preg_match('/^[0-9]{2,10}$/', $extension) || $extension !== $agentExtension) {
            return response()->json(['code' => 403, 'message' => 'Máy nhánh không thuộc Agent'], 403);
        }

        $rawQueues = array_filter((array) $request->input('queues', []), 'is_scalar');
        $queues = array_values(array_unique(array_filter(array_map(function ($q) {
            return trim((string) $q);
        }, $rawQueues), function ($q) {
            return preg_match('/^[0-9]{1,10}$/', $q) === 1;
        })));
        if (empty($queues) || count($queues) > 20) {
            return response()->json(['code' => 400, 'message' => 'Danh sách hàng đợi không hợp lệ'], 400);
        }

        $paused = filter_var($request->input('paused'), FILTER_VALIDATE_BOOLEAN);
        $reason = '';
        if ($paused) {
            // Lý do phải thuộc danh mục cti_aux_reasons đang bật của tenant
            $reason = strtoupper(trim((string) $request->input('reason')));
            $isValidReason = $reason !== '' && DB::table('cti_aux_reasons')
                ->where('tenant_id', $group->id)
                ->where('enabled', 1)
                ->whereRaw('UPPER(reason_code) = ?', [$reason])
                ->exists();
            if (! $isValidReason) {
                return response()->json(['code' => 400, 'message' => 'Lý do tạm nghỉ không thuộc danh mục'], 400);
            }
        }

        $interface = 'Local/'.$extension.'@from-queue/n';
        $results = [];
        $allSuccess = true;
        foreach ($queues as $queue) {
            try {
                $res = AsteriskAmiService::queuePause($interface, $queue, $paused, $reason, $group->connector_server);
            } catch (\Exception $e) {
                \Log::error('[CallTicketController@queuePauseAgent] Lỗi AMI QueuePause: '.$e->getMessage(), [
                    'extension' => $extension,
                    'queue' => $queue,
                ]);
                $res = ['success' => false, 'message' => 'Lỗi kết nối tổng đài'];
            }
            $allSuccess = $allSuccess && $res['success'];
            $results[] = ['queue' => $queue, 'success' => $res['success'], 'message' => $res['message']];
        }

        return response()->json([
            'code' => $allSuccess ? 200 : 502,
            'message' => $allSuccess ? 'Success' : 'Tổng đài không thực hiện được lệnh trên một số hàng đợi',
            'data' => $results,
        ], $allSuccess ? 200 : 502);
    }

    /**
     * Danh sách nội dung lý do OTHER Agent đã nhập trước đó (chỉ trả cho chính Agent đó - comment #2)
     * Endpoint: POST /api/v1/agent-status/other-notes
     *
     * @param  Request  $request  [fd_user_id]
     * @return JsonResponse
     */
    public function getAgentOtherNotes(Request $request)
    {
        $fdUserId = trim((string) $request->input('fd_user_id'));
        [$group, $authError] = $this->resolveAgentTenant($fdUserId);
        if (! $group) {
            return response()->json(['code' => 403, 'message' => $authError], 403);
        }

        try {
            $notes = DB::table('agent_status_logs')
                ->select('reason_note')
                ->where('tenant_id', $group->id)
                ->where('fd_user_id', $fdUserId)
                ->where('reason_name', self::AUX_REASON_OTHER)
                ->whereNotNull('reason_note')
                ->where('reason_note', '<>', '')
                ->groupBy('reason_note')
                ->orderByRaw('MAX(started_at) DESC')
                ->limit(20)
                ->pluck('reason_note');

            return response()->json(['code' => 200, 'message' => 'Success', 'data' => $notes], 200);
        } catch (\Exception $e) {
            \Log::error('[CallTicketController@getAgentOtherNotes] Lỗi đọc agent_status_logs: '.$e->getMessage());

            return response()->json(['code' => 500, 'message' => 'Lỗi máy chủ khi đọc lý do khác'], 500);
        }
    }

    /**
     * Số ngày tối đa của một kỳ báo cáo trạng thái Agent
     */
    const AGENT_REPORT_MAX_MONTHS = 3;

    const AGENT_REPORT_MAX_DAYS = self::AGENT_REPORT_MAX_MONTHS * 31;

    /**
     * Số dòng tối đa của một trang và của một lần xuất file (vượt quá thì báo truncated)
     */
    const AGENT_REPORT_MAX_PER_PAGE = 200;

    const AGENT_REPORT_EXPORT_LIMIT = 10000;

    /**
     * Biểu thức tính số giây của một khoảng trạng thái nằm trong kỳ báo cáo (cắt phần ngoài kỳ, trạng thái đang mở tính tới hiện tại)
     * Bindings theo thứ tự: [start, now, end]
     */
    const AGENT_REPORT_CLIP_SQL = 'GREATEST(0, TIMESTAMPDIFF(SECOND, GREATEST(started_at, ?), LEAST(COALESCE(ended_at, ?), ?)))';

    /**
     * Kỳ báo cáo theo ngày (from, to dạng Y-m-d) kèm khung giờ tùy chọn (time_from, time_to dạng HH:MM, lặp lại mỗi ngày)
     * start/end: khoảng đọc dữ liệu (khung qua đêm của ngày cuối kéo sang sáng hôm sau)
     *
     * @return array|string ['start' => 'Y-m-d H:i:s', 'end' => ..., 'now' => ..., 'window' => ReportTimeWindow] hoặc thông báo lỗi
     */
    private function resolveAgentReportRange(Request $request)
    {
        try {
            $window = ReportTimeWindow::parse($request->input('from'), $request->input('to'), $request->input('time_from'), $request->input('time_to'));
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
        if (intdiv($window->dayEndTs() - $window->dayStartTs(), 86400) > self::AGENT_REPORT_MAX_DAYS) {
            return 'Kỳ báo cáo không hợp lệ (tối đa '.self::AGENT_REPORT_MAX_MONTHS.' tháng)';
        }

        return [
            'start' => date('Y-m-d H:i:s', $window->fetchStartTs()),
            'end' => date('Y-m-d H:i:s', $window->fetchEndTs()),
            'now' => Carbon::now()->format('Y-m-d H:i:s'),
            'window' => $window,
        ];
    }

    /**
     * Áp điều kiện "khoảng trạng thái giao với kỳ báo cáo" lên truy vấn agent_status_logs
     *
     * @param  Builder  $query
     * @return Builder
     */
    private function applyAgentReportOverlap($query, array $range)
    {
        return $query->where('started_at', '<=', $range['end'])
            ->where(function ($q) use ($range) {
                $q->whereNull('ended_at')->orWhere('ended_at', '>=', $range['start']);
            });
    }

    /**
     * Thông tin phân trang của báo cáo trạng thái Agent; khi xuất file (export) lấy tối đa AGENT_REPORT_EXPORT_LIMIT dòng
     *
     * @param  Request  $request  [page, per_page, export]
     * @param  int  $total
     * @return array ['pagination' => [...], 'offset' => int, 'truncated' => bool]
     */
    private function resolveAgentReportPage(Request $request, $total)
    {
        $isExport = (bool) $request->input('export');
        $perPage = $isExport ? self::AGENT_REPORT_EXPORT_LIMIT : max(1, min(self::AGENT_REPORT_MAX_PER_PAGE, (int) $request->input('per_page', 25)));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, (int) $request->input('page', 1)), $totalPages);

        return [
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages],
            'offset' => ($page - 1) * $perPage,
            'truncated' => $isExport && $total > $perPage,
        ];
    }

    /**
     * Báo cáo #4 - Cấp 1: Tổng thời gian theo trạng thái / lý do tạm nghỉ của từng Agent trong kỳ
     * Endpoint: POST /api/v1/agent-status/report-summary
     *
     * @param  Request  $request  [from, to, group_id, page, per_page, export]
     * @return JsonResponse
     */
    public function getAgentStatusReportSummary(Request $request)
    {
        $group = CurrentTenant::group();
        if (! $group) {
            return response()->json(['code' => 403, 'message' => self::SESSION_INVALID], 403);
        }
        $range = $this->resolveAgentReportRange($request);
        if (is_string($range)) {
            return response()->json(['code' => 400, 'message' => $range], 400);
        }

        try {
            // Lọc theo Nhóm Freshdesk (freshdesk_groups.agent_ids)
            $groupAgentIds = null;
            $groupId = trim((string) $request->input('group_id'));
            if ($groupId !== '') {
                $agentIdsJson = FreshdeskGroup::where('group_id', $groupId)->value('agent_ids');
                $decoded = is_array($agentIdsJson) ? $agentIdsJson : json_decode((string) $agentIdsJson, true);
                $groupAgentIds = array_map('strval', is_array($decoded) ? $decoded : []);
            }

            // Bộ lọc Agent (fd_user_id chọn từ danh sách) / Máy nhánh (đúng số) trên thanh lọc chung của Tab Báo cáo
            $filterAgentId = trim((string) $request->input('agent_id', ''));
            $filterAgentId = preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $filterAgentId) ? $filterAgentId : '';
            $filterExt = substr(preg_replace('/\D/', '', (string) $request->input('ext_filter', '')), 0, 10);

            $baseQuery = function () use ($group, $range, $groupAgentIds, $filterAgentId, $filterExt) {
                $query = DB::table('agent_status_logs')->where('tenant_id', $group->id)->where('status', '<>', 'OFFLINE');
                if (is_array($groupAgentIds)) {
                    $query->whereIn('fd_user_id', $groupAgentIds);
                }
                if ($filterAgentId !== '') {
                    $query->where('fd_user_id', $filterAgentId);
                }
                // Lọc máy nhánh: chỉ tính thời gian trạng thái trên đúng máy nhánh đó
                if ($filterExt !== '') {
                    $query->where('extension', $filterExt);
                }

                return $this->applyAgentReportOverlap($query, $range);
            };

            if ($range['window']->hasWindow()) {
                // Khung giờ: cắt từng khoảng trạng thái theo khung giờ của từng ngày
                $statusRows = $baseQuery()->get(['fd_user_id', 'agent_name', 'extension', 'hotdesk_session_key', 'status', 'reason_name', 'started_at', 'ended_at']);
                [$durationRows, $metaRows] = AgentStatusWindowReport::summaryRows($statusRows, $range['window'], strtotime($range['now']));
            } else {
                $durationRows = $baseQuery()
                    ->selectRaw("fd_user_id, status, COALESCE(reason_name, '') AS reason_name, SUM(".self::AGENT_REPORT_CLIP_SQL.') AS seconds', [$range['start'], $range['now'], $range['end']])
                    ->groupBy('fd_user_id', 'status', DB::raw("COALESCE(reason_name, '')"))
                    ->get();

                $metaRows = $baseQuery()
                    ->selectRaw('fd_user_id, MAX(agent_name) AS agent_name, COUNT(DISTINCT hotdesk_session_key) AS sessions, GROUP_CONCAT(DISTINCT extension) AS extensions')
                    ->groupBy('fd_user_id')
                    ->get()
                    ->keyBy('fd_user_id');
            }

            $fdNames = FreshdeskConfig::where('groupId', $group->id)->pluck('fd_name', 'fd_userId');

            $agents = [];
            $reasonCodesInData = [];
            foreach ($durationRows as $row) {
                $id = (string) $row->fd_user_id;
                if (! isset($agents[$id])) {
                    $meta = $metaRows->get($id);
                    $agents[$id] = [
                        'fd_user_id' => $id,
                        'agent_name' => ($meta && $meta->agent_name) ? $meta->agent_name : (string) ($fdNames[$id] ?? $id),
                        'extensions' => ($meta && $meta->extensions) ? explode(',', $meta->extensions) : [],
                        'sessions' => $meta ? (int) $meta->sessions : 0,
                        'total_seconds' => 0,
                        'by_status' => [],
                        'by_reason' => [],
                    ];
                }
                $seconds = (int) $row->seconds;
                $status = (string) $row->status;
                $agents[$id]['total_seconds'] += $seconds;
                $agents[$id]['by_status'][$status] = ($agents[$id]['by_status'][$status] ?? 0) + $seconds;
                $reason = AuxReasonDefaults::reportKey((string) $row->reason_name);
                if ($status === 'UNAVAILABLE' && $reason !== '') {
                    $agents[$id]['by_reason'][$reason] = ($agents[$id]['by_reason'][$reason] ?? 0) + $seconds;
                    $reasonCodesInData[$reason] = true;
                }
            }

            // Cột lý do: danh mục cti_aux_reasons của tenant + mã phát sinh trong dữ liệu (đã bị xóa khỏi danh mục)
            $labels = DB::table('cti_aux_reasons')->where('tenant_id', $group->id)->pluck('display_name', 'reason_code');
            $reasonColumns = [];
            foreach (array_keys($this->getTenantReasonCodes($group->id) + $reasonCodesInData) as $code) {
                $reasonColumns[] = ['reason_code' => $code, 'display_name' => (string) ($labels[$code] ?? '')];
            }

            $agentList = array_values($agents);
            usort($agentList, function ($a, $b) {
                return strcasecmp($a['agent_name'], $b['agent_name']);
            });
            $paging = $this->resolveAgentReportPage($request, count($agentList));

            return response()->json([
                'code' => 200,
                'message' => 'Success',
                'data' => [
                    'range' => ['start' => $range['start'], 'end' => $range['end']],
                    'reasons' => $reasonColumns,
                    'agents' => array_slice($agentList, $paging['offset'], $paging['pagination']['per_page']),
                    'pagination' => $paging['pagination'],
                    'truncated' => $paging['truncated'],
                ],
            ], 200);
        } catch (\Exception $e) {
            \Log::error('[CallTicketController@getAgentStatusReportSummary] Lỗi tổng hợp báo cáo trạng thái: '.$e->getMessage());

            return response()->json(['code' => 500, 'message' => 'Lỗi máy chủ khi tổng hợp báo cáo trạng thái'], 500);
        }
    }

    /**
     * Báo cáo #4 - Cấp Ngày: thời gian làm việc của một Agent theo từng ngày trong kỳ (giữa Tổng quan và Phiên)
     * Endpoint: POST /api/v1/agent-status/report-days
     *
     * @param  Request  $request  [fd_user_id, from, to, time_from, time_to, page, per_page, export]
     * @return JsonResponse
     */
    public function getAgentStatusReportDays(Request $request)
    {
        $fdUserId = trim((string) $request->input('fd_user_id'));
        [$group, $authError] = $this->resolveAgentTenant($fdUserId);
        if (! $group) {
            return response()->json(['code' => 403, 'message' => $authError], 403);
        }
        $range = $this->resolveAgentReportRange($request);
        if (is_string($range)) {
            return response()->json(['code' => 400, 'message' => $range], 400);
        }

        try {
            $query = DB::table('agent_status_logs')
                ->where('tenant_id', $group->id)
                ->where('fd_user_id', $fdUserId)
                ->where('status', '<>', 'OFFLINE');
            $statusRows = $this->applyAgentReportOverlap($query, $range)
                ->get(['hotdesk_session_key', 'extension', 'status', 'reason_name', 'started_at', 'ended_at']);
            $days = AgentStatusDayReport::dayRows($statusRows, $range['window'], strtotime($range['now']));
            $paging = $this->resolveAgentReportPage($request, count($days));

            return response()->json([
                'code' => 200,
                'message' => 'Success',
                'data' => array_slice($days, $paging['offset'], $paging['pagination']['per_page']),
                'pagination' => $paging['pagination'],
                'truncated' => $paging['truncated'],
            ], 200);
        } catch (\Exception $e) {
            \Log::error('[CallTicketController@getAgentStatusReportDays] Lỗi tổng hợp thời gian theo ngày: '.$e->getMessage());

            return response()->json(['code' => 500, 'message' => 'Lỗi máy chủ khi tổng hợp thời gian theo ngày'], 500);
        }
    }

    /**
     * Báo cáo #4 - Cấp 2: Các phiên Hotdesk của một Agent trong kỳ, kèm thời gian theo trạng thái
     * Endpoint: POST /api/v1/agent-status/report-sessions
     *
     * @param  Request  $request  [fd_user_id, from, to, page, per_page, export]
     * @return JsonResponse
     */
    public function getAgentStatusReportSessions(Request $request)
    {
        $fdUserId = trim((string) $request->input('fd_user_id'));
        [$group, $authError] = $this->resolveAgentTenant($fdUserId);
        if (! $group) {
            return response()->json(['code' => 403, 'message' => $authError], 403);
        }
        $range = $this->resolveAgentReportRange($request);
        if (is_string($range)) {
            return response()->json(['code' => 400, 'message' => $range], 400);
        }

        try {
            $query = DB::table('agent_status_logs')->where('tenant_id', $group->id)->where('fd_user_id', $fdUserId);
            if ($range['window']->hasWindow()) {
                $statusRows = $this->applyAgentReportOverlap($query, $range)
                    ->get(['hotdesk_session_key', 'extension', 'status', 'started_at', 'ended_at']);
                $rows = AgentStatusWindowReport::sessionRows($statusRows, $range['window'], strtotime($range['now']));
            } else {
                $rows = $this->applyAgentReportOverlap($query, $range)
                    ->selectRaw(
                        'hotdesk_session_key, status, MAX(extension) AS extension, MIN(started_at) AS first_start, MAX(COALESCE(ended_at, ?)) AS last_end, '
                        .'SUM(CASE WHEN ended_at IS NULL THEN 1 ELSE 0 END) AS open_rows, SUM('.self::AGENT_REPORT_CLIP_SQL.') AS seconds',
                        [$range['now'], $range['start'], $range['now'], $range['end']]
                    )
                    ->groupBy('hotdesk_session_key', 'status')
                    ->get();
            }

            $sessions = [];
            $hasWorkRows = [];
            foreach ($rows as $row) {
                $key = (string) $row->hotdesk_session_key;
                if (! isset($sessions[$key])) {
                    $sessions[$key] = [
                        'hotdesk_session_key' => $key,
                        'extension' => (string) $row->extension,
                        'started_at' => (string) $row->first_start,
                        'ended_at' => (string) $row->last_end,
                        'is_open' => false,
                        'total_seconds' => 0,
                        'by_status' => [],
                    ];
                }
                if ((string) $row->status !== 'OFFLINE') {
                    $hasWorkRows[$key] = true;
                }
                if ((string) $row->first_start < $sessions[$key]['started_at']) {
                    $sessions[$key]['started_at'] = (string) $row->first_start;
                }
                if ((string) $row->last_end > $sessions[$key]['ended_at']) {
                    $sessions[$key]['ended_at'] = (string) $row->last_end;
                }
                $sessions[$key]['is_open'] = $sessions[$key]['is_open'] || (int) $row->open_rows > 0;
                if ((string) $row->status !== 'OFFLINE') {
                    $seconds = (int) $row->seconds;
                    $sessions[$key]['total_seconds'] += $seconds;
                    $sessions[$key]['by_status'][(string) $row->status] = $seconds;
                }
            }

            // Chỉ giữ phiên có trạng thái làm việc trong kỳ (khớp số phiên ở Tổng quan); mốc bắt đầu / kết thúc cắt theo kỳ báo cáo
            $sessionList = [];
            foreach ($sessions as $key => $session) {
                if (empty($hasWorkRows[$key])) {
                    continue;
                }
                $session['started_at'] = max($session['started_at'], $range['start']);
                $session['ended_at'] = min($session['ended_at'], $range['end']);
                $sessionList[] = $session;
            }
            usort($sessionList, function ($a, $b) {
                return strcmp($b['started_at'], $a['started_at']);
            });
            $paging = $this->resolveAgentReportPage($request, count($sessionList));

            return response()->json([
                'code' => 200,
                'message' => 'Success',
                'data' => array_slice($sessionList, $paging['offset'], $paging['pagination']['per_page']),
                'pagination' => $paging['pagination'],
                'truncated' => $paging['truncated'],
            ], 200);
        } catch (\Exception $e) {
            \Log::error('[CallTicketController@getAgentStatusReportSessions] Lỗi đọc phiên Hotdesk: '.$e->getMessage());

            return response()->json(['code' => 500, 'message' => 'Lỗi máy chủ khi đọc phiên làm việc'], 500);
        }
    }

    /**
     * Báo cáo #4 - Cấp 3: Từng khoảng trạng thái trong một phiên Hotdesk của Agent
     * Endpoint: POST /api/v1/agent-status/report-intervals
     *
     * @param  Request  $request  [fd_user_id, hotdesk_session_key, page, per_page, export; khi lọc khung giờ: from, to, time_from, time_to]
     * @return JsonResponse
     */
    public function getAgentStatusReportIntervals(Request $request)
    {
        $fdUserId = trim((string) $request->input('fd_user_id'));
        [$group, $authError] = $this->resolveAgentTenant($fdUserId);
        if (! $group) {
            return response()->json(['code' => 403, 'message' => $authError], 403);
        }
        $sessionKey = trim((string) $request->input('hotdesk_session_key'));
        if ($sessionKey === '' || strlen($sessionKey) > 64) {
            return response()->json(['code' => 400, 'message' => 'Mã phiên không hợp lệ'], 400);
        }
        $hasWindow = trim((string) $request->input('time_from')) !== '' || trim((string) $request->input('time_to')) !== '';
        $range = $hasWindow ? $this->resolveAgentReportRange($request) : null;
        if (is_string($range)) {
            return response()->json(['code' => 400, 'message' => $range], 400);
        }

        try {
            $now = Carbon::now();
            $query = DB::table('agent_status_logs')
                ->where('tenant_id', $group->id)
                ->where('fd_user_id', $fdUserId)
                ->where('hotdesk_session_key', $sessionKey);
            if ($range !== null) {
                // Khung giờ: chỉ khoảng giao khung giờ, mốc và thời lượng cắt theo khung giờ; phân trang sau khi lọc
                $statusRows = $query->orderBy('started_at')->orderBy('id')
                    ->get(['id', 'extension', 'status', 'reason_name', 'reason_note', 'call_id', 'started_at', 'ended_at']);
                $clipped = AgentStatusWindowReport::intervalRows($statusRows, $range['window'], $now->getTimestamp());
                $paging = $this->resolveAgentReportPage($request, count($clipped));
                $data = array_slice($clipped, $paging['offset'], $paging['pagination']['per_page']);

                return response()->json(['code' => 200, 'message' => 'Success', 'data' => $data, 'pagination' => $paging['pagination'], 'truncated' => $paging['truncated']], 200);
            }
            $paging = $this->resolveAgentReportPage($request, (clone $query)->count());
            $rows = $query
                ->orderBy('started_at')
                ->orderBy('id')
                ->offset($paging['offset'])
                ->limit($paging['pagination']['per_page'])
                ->get(['id', 'extension', 'status', 'reason_name', 'reason_note', 'call_id', 'started_at', 'ended_at', 'duration_seconds']);

            $data = [];
            foreach ($rows as $row) {
                $isOpen = $row->ended_at === null;
                $data[] = [
                    'id' => (int) $row->id,
                    'extension' => (string) $row->extension,
                    'status' => (string) $row->status,
                    'reason_name' => (string) $row->reason_name,
                    'reason_note' => (string) $row->reason_note,
                    'call_id' => (string) $row->call_id,
                    'started_at' => (string) $row->started_at,
                    'ended_at' => $isOpen ? '' : (string) $row->ended_at,
                    'is_open' => $isOpen,
                    'duration_seconds' => $isOpen
                        ? (int) Carbon::parse($row->started_at)->diffInSeconds($now, true)
                        : (int) $row->duration_seconds,
                ];
            }

            return response()->json(['code' => 200, 'message' => 'Success', 'data' => $data, 'pagination' => $paging['pagination'], 'truncated' => $paging['truncated']], 200);
        } catch (\Exception $e) {
            \Log::error('[CallTicketController@getAgentStatusReportIntervals] Lỗi đọc khoảng trạng thái: '.$e->getMessage());

            return response()->json(['code' => 500, 'message' => 'Lỗi máy chủ khi đọc chi tiết trạng thái'], 500);
        }
    }
}
