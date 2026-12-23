<?php

declare(strict_types=1);

namespace App\Services\MitekNative;

use App\Models\UserCtiLog;
use App\Services\CtiAuth\CurrentTenant;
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

        $group = \App\Services\MitekNative\SharedTables::table('groups')->select('connector_server', 'mifone_config')->where('id', $config->groupId)->first();
        $hotline = \App\Services\MitekNative\SharedTables::table('group_hotline')->selectRaw('queue_config, extensions, queues')->where('groupId', $config->groupId)->first();

        // Lỗi cấu hình SIP không được chặn đăng nhập CTI: Agent vẫn vào được app (kể cả màn quản trị), chỉ Softphone báo thiếu cấu hình
        $sip = null;
        $sipError = null;
        if ($config->device === 'webrtc' && ! empty($config->extension)) {
            $resolved = $this->sipConfig($group, (string) $config->extension);
            if (isset($resolved['error'])) {
                $sipError = $resolved['error'];
                Log::warning('[LoginConfig] Không dựng được cấu hình SIP WebRTC', ['fd_email' => $config->fd_email, 'extension' => $config->extension, 'ly_do' => $sipError]);
            } else {
                $sip = $resolved['sip'];
            }
        }

        $lists = (empty($config->extension) && $config->type === 'hotdesk')
            ? $this->hotdeskLists((int) $config->groupId, $hotline)
            : ['list_extension' => [], 'list_extension_fixed' => [], 'list_extension_webrtc' => []];

        if (! empty($config->extension)) {
            UserCtiLog::create(['extension' => $config->extension, 'fd_email' => $config->fd_email, 'type' => 'login']);
        }

        return [200, ['success' => [
            // `data`: chuỗi mã hóa kiểu mibe cho client cũ. App mới đọc đối tượng `sip` (không cần khóa chung)
            'data' => $sip === null ? null : $this->legacySipString($sip),
            'sip' => $sip,
            'sip_error' => $sipError,
            'user' => [
                'extension' => $config->extension,
                'queues' => $hotline->queues ?? null,
                'queue_config' => $hotline->queue_config ?? null,
                'groupId' => $config->groupId,
                'agentid' => $config->extension.'0',
                // Khoá tenant không được gửi ra client (finding S1); app chỉ cần trường này khác rỗng
                'secret' => $group === null ? null : CurrentTenant::publicReference((int) $config->groupId),
                'connector_server' => $group->connector_server ?? null,
                'type' => $config->type,
                'device' => $config->device,
                ...$lists,
                'list_did' => $this->outboundDids(),
            ],
        ]]];
    }

    /**
     * Cấu hình SIP WebRTC của máy nhánh: domain, proxy, cổng WSS của tenant, mật khẩu máy nhánh đọc từ DB tổng đài,
     * và TURN (nếu máy chủ CTI có cấu hình).
     *
     * @return array{sip?: array<string, mixed>, error?: string}
     */
    private function sipConfig(?object $group, string $extension): array
    {
        $mifone = json_decode((string) ($group->mifone_config ?? ''), true);
        $mifone = is_array($mifone) ? $mifone : [];
        if (empty($mifone['domain']) || empty($mifone['port']) || empty($mifone['proxy'])) {
            return ['error' => \App\Services\PbxAdmin\TenantConfigService::SIP_MISSING];
        }
        $password = DB::connection((string) config('mibe.pbx_connection'))->table('sip')
            ->where('id', $extension)->where('keyword', 'secret')->value('data');
        if ($password === null) {
            return ['error' => 'Không tồn tại máy nhánh.'];
        }

        $turnUrl = (string) config('mibe.sip_turn_url');

        return ['sip' => [
            'domain' => (string) $mifone['domain'],
            'proxy' => (string) $mifone['proxy'],
            'port_wss' => (string) ($mifone['port_wss'] ?? ''),
            'extension' => $extension,
            'password' => (string) $password,
            'turn' => $turnUrl === '' ? null : [
                'urls' => $turnUrl,
                'username' => (string) config('mibe.sip_turn_username'),
                'credential' => (string) config('mibe.sip_turn_password'),
            ],
        ]];
    }

    /**
     * Chuỗi mã hóa cho client cũ (kiểu mibe): từng giá trị base64, nối bằng khóa, rồi base64 ba lần.
     * Chỉ dựng khi máy chủ có đủ khóa chung và TURN; thiếu thì null (app mới dùng đối tượng `sip`).
     *
     * @param  array<string, mixed>  $sip
     */
    private function legacySipString(array $sip): ?string
    {
        $key = (string) config('mibe.sip_config_key');
        if ($key === '' || $sip['turn'] === null) {
            return null;
        }
        $parts = [
            $sip['domain'], $sip['port_wss'], $sip['proxy'], $sip['extension'], $sip['password'],
            $sip['turn']['urls'], $sip['turn']['username'], $sip['turn']['credential'],
        ];
        $joined = implode($key, array_map(static fn ($v): string => base64_encode((string) $v), $parts));

        return base64_encode(base64_encode(base64_encode($joined)));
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
