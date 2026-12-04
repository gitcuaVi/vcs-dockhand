<?php

declare(strict_types=1);

namespace App\Services\MitekNative;

use App\Models\UserCtiLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Dữ liệu đăng nhập CTI, viết lại từ mibe v1.0.4 (UsersController@loginCtiCustom).
 * Kết quả giống hệt bản gốc: máy nhánh, hàng đợi, danh sách máy nhánh hotdesk, DID gọi ra,
 * chuỗi cấu hình SIP WebRTC đã mã hóa. Ghi log `login` vào user_cti_logs khi Agent có máy nhánh.
 */
final class LoginConfigService
{
    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function build(string $email, string $userId, ?int $tenantId = null): array
    {
        // Có tenant (từ app key, finding A1): chỉ tìm tài khoản trong tenant đó
        $config = DB::table('freshdesk_config')->where('fd_email', $email)->where('fd_userId', $userId)
            ->when($tenantId !== null, fn ($q) => $q->where('groupId', $tenantId))
            ->first();
        if ($config === null || empty($config->device) || empty($config->type) || empty($config->status)) {
            return $this->error('Tài khoản chưa được cấu hình');
        }
        if (empty($config->extension) && $config->type === 'fixdesk') {
            return $this->error('Tài khoản chưa được thiết lập máy nhánh');
        }
        if ($config->status === 'disabled') {
            return $this->error('Tài khoản đã bị khóa, vui lòng liên hệ quản trị viên');
        }

        $group = \App\Services\MitekNative\SharedTables::table('groups')->select('secret', 'connector_server', 'mifone_config')->where('id', $config->groupId)->first();
        $hotline = \App\Services\MitekNative\SharedTables::table('group_hotline')->selectRaw('queue_config, extensions, queues')->where('groupId', $config->groupId)->first();

        $sipData = null;
        if ($config->device === 'webrtc' && ! empty($config->extension)) {
            $sip = $this->sipConfig($group, (string) $config->extension);
            if (isset($sip['error'])) {
                return $this->error($sip['error']);
            }
            $sipData = $sip['data'];
        }

        $lists = (empty($config->extension) && $config->type === 'hotdesk')
            ? $this->hotdeskLists((int) $config->groupId, $hotline)
            : ['list_extension' => [], 'list_extension_fixed' => [], 'list_extension_webrtc' => []];

        if (! empty($config->extension)) {
            UserCtiLog::create(['extension' => $config->extension, 'fd_email' => $config->fd_email, 'type' => 'login']);
        }

        return [200, ['success' => [
            'data' => $sipData,
            'user' => [
                'extension' => $config->extension,
                'queues' => $hotline->queues ?? null,
                'queue_config' => $hotline->queue_config ?? null,
                'groupId' => $config->groupId,
                'agentid' => $config->extension.'0',
                'secret' => $group->secret ?? null,
                'connector_server' => $group->connector_server ?? null,
                'type' => $config->type,
                'device' => $config->device,
                ...$lists,
                'list_did' => $this->outboundDids(),
            ],
        ]]];
    }

    /**
     * Chuỗi cấu hình SIP WebRTC: từng giá trị base64, nối bằng khóa, rồi base64 ba lần (giống mibe).
     *
     * @return array{data?: string, error?: string}
     */
    private function sipConfig(?object $group, string $extension): array
    {
        $mifone = json_decode((string) ($group->mifone_config ?? ''), true);
        $mifone = is_array($mifone) ? $mifone : [];
        if (empty($mifone['domain']) || empty($mifone['port']) || empty($mifone['proxy'])) {
            return ['error' => \App\Services\PbxAdmin\TenantConfigService::SIP_MISSING];
        }
        if ((string) config('mibe.sip_config_key') === '' || (string) config('mibe.sip_turn_url') === '') {
            // Thiếu biến MITEK_* thì Softphone nhận chuỗi sai và không gọi được: báo lỗi rõ thay vì trả dữ liệu hỏng
            Log::error('[LoginConfig] Thiếu MITEK_SIP_CONFIG_KEY / MITEK_TURN_* trong .env cti-backend');

            return ['error' => 'Chưa cấu hình SIP WebRTC trên máy chủ CTI'];
        }
        $password = DB::connection((string) config('mibe.pbx_connection'))->table('sip')
            ->where('id', $extension)->where('keyword', 'secret')->value('data');
        if ($password === null) {
            return ['error' => 'Không tồn tại máy nhánh.'];
        }

        $parts = [
            $mifone['domain'], $mifone['port_wss'] ?? '', $mifone['proxy'], $extension, $password,
            config('mibe.sip_turn_url'), config('mibe.sip_turn_username'), config('mibe.sip_turn_password'),
        ];
        $joined = implode((string) config('mibe.sip_config_key'), array_map(static fn ($v): string => base64_encode((string) $v), $parts));

        return ['data' => base64_encode(base64_encode(base64_encode($joined)))];
    }

    /**
     * Máy nhánh còn trống cho Agent hotdesk chưa chọn máy (giống mibe: danh sách webrtc / softphone
     * chỉ trả khi còn ít nhất một máy trống).
     *
     * @return array{list_extension: array<int, array{text: string, value: string}>, list_extension_fixed: array<int, mixed>, list_extension_webrtc: array<int, mixed>}
     */
    private function hotdeskLists(int $groupId, ?object $hotline): array
    {
        $all = explode(',', (string) ($hotline->extensions ?? ''));
        $used = DB::table('freshdesk_config')->where('groupId', $groupId)->whereNotNull('extension')->pluck('extension')
            ->map(static fn ($e): string => (string) $e)->all();
        $free = $used === [] ? $all : array_values(array_diff($all, $used));

        $result = ['list_extension' => [], 'list_extension_fixed' => [], 'list_extension_webrtc' => []];
        if ($free === []) {
            return $result;
        }
        $groupConfig = DB::table('group_config')->select('list_extension_webrtc', 'list_extension_softphone')->where('groupId', $groupId)->first();
        $result['list_extension'] = array_map(static fn ($e): array => ['text' => $e, 'value' => $e], $free);
        $result['list_extension_webrtc'] = $this->textValueList($groupConfig->list_extension_webrtc ?? null);
        $result['list_extension_fixed'] = $this->textValueList($groupConfig->list_extension_softphone ?? null);

        return $result;
    }

    /**
     * @return array<int, array{text: mixed, value: mixed}>
     */
    private function textValueList(mixed $raw): array
    {
        if (empty($raw)) {
            return [];
        }
        $items = json_decode((string) $raw);

        return is_array($items) ? array_map(static fn ($e): array => ['text' => $e, 'value' => $e], $items) : [];
    }

    /**
     * Giữ như mibe: DID gọi ra đang hoạt động (bản gốc không lọc theo tenant).
     *
     * @return array<int, array{text: mixed, value: mixed}>
     */
    private function outboundDids(): array
    {
        return DB::table('group_context_did')->where('type', 'outbound')->where('status', 'active')
            ->selectRaw('did as text, did as value')->get()->map(static fn ($r): array => (array) $r)->all();
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function error(string $info): array
    {
        return [406, ['error' => ['errors' => ['info' => $info]], 'code' => 406, 'message' => 'Invalid parameters']];
    }
}
