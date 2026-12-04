<?php

declare(strict_types=1);

namespace App\Services\MitekNative;

use Illuminate\Support\Facades\DB;

/**
 * Các API Mitek chỉ đọc dữ liệu tenant, viết lại từ mibe v1.0.4 (tài liệu 37 mục 3).
 * Định dạng phản hồi giữ đúng như mibe; `secret` / `groupId` đã được middleware `cti` ghi đè theo tenant trong token.
 * Đọc bằng query builder để dữ liệu trả về giống bản ghi gốc (không qua cast / hidden của model).
 */
final class TenantDirectory
{
    /**
     * GET call/getextensions (CallController@getExtensions).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function extensions(string $secret): array
    {
        $group = $this->groupBySecretExact($secret);
        if ($group === null) {
            return [404, ['code' => 404, 'message' => 'Not Found']];
        }

        $hotline = \App\Services\MitekNative\SharedTables::table('group_hotline')->where('groupId', $group->id)->first();
        $extensions = ($hotline !== null && $hotline->extensions !== null) ? explode(',', (string) $hotline->extensions) : [];
        $did = [];
        if ($hotline !== null && $hotline->fixed_number !== null) {
            $decoded = json_decode((string) $hotline->fixed_number);
            $did = (is_array($decoded) && count($decoded) > 0) ? $decoded : [];
        }

        return [200, ['code' => 200, 'message' => 'Success', 'data' => ['extension' => $extensions, 'did' => $did]]];
    }

    /**
     * GET getQueueBySecret/{secret} (GroupsController@getQueueBySecret).
     * Giữ nguyên cách mibe bỏ hàng đợi "0" bằng unset (giữ khóa mảng).
     *
     * @return array<int|string, string>
     */
    public function queues(string $secret): array
    {
        $group = $this->groupBySecretOrMd5($secret);
        if ($group === null) {
            return [];
        }
        // GROUP_CONCAT của mibe bỏ qua giá trị NULL
        $joined = \App\Services\MitekNative\SharedTables::table('group_hotline')->where('groupId', $group->id)->where('status', 'publish')->pluck('queues')
            ->reject(static fn ($q): bool => $q === null)
            ->map(static fn ($q): string => (string) $q)->implode(',');
        if ($joined === '') {
            return [];
        }
        $queues = explode(',', $joined);
        foreach ($queues as $key => $value) {
            if ($value === '0') {
                unset($queues[$key]);
            }
        }

        return $queues;
    }

    /**
     * GET getExtensionNameBySecret/{secret} (GroupsController@getExtensionNameBySecret).
     *
     * @return array<string, mixed>
     */
    public function extensionNames(string $secret): array
    {
        if ($secret === '') {
            return ['code' => 500, 'message' => 'params not valid'];
        }
        $group = $this->groupBySecretExact($secret);
        if ($group === null) {
            return ['code' => 500, 'message' => 'secret not valid'];
        }
        $rows = DB::table('extension_config')->where('groupId', $group->id)->get()->keyBy('extension');

        return ['code' => 200, 'data' => $rows];
    }

    /**
     * POST integration/freshdesk/getListUsers (IntegrationController@getListUsersFreshDesk).
     *
     * @return array<string, mixed>
     */
    public function freshdeskUsers(int $groupId): array
    {
        $list = DB::table('freshdesk_config')->where('groupId', $groupId)->where('status', '<>', 'trash')
            ->selectRaw("*,'false' as editmode")->get();
        $config = DB::table('group_config')->select('list_extension_webrtc', 'list_extension_softphone')
            ->where('groupId', $groupId)->first();
        $extension = [
            'list_extension_webrtc' => $this->decodeList($config->list_extension_webrtc ?? null),
            'list_extension_softphone' => $this->decodeList($config->list_extension_softphone ?? null),
        ];

        return ['code' => 200, 'data' => $list, 'extension' => $extension];
    }

    /**
     * GET groupBySecret/{secret} (GroupsController@getGroupBySecret).
     * Khác bản gốc có chủ đích: `token` là token CTI của chính người gọi, không cấp token Mitek
     * của tài khoản đầu tiên trong tenant (tài liệu 37 mục 3.1).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function groupInfo(string $secret, string $ctiToken): array
    {
        $group = $secret === '' ? null : \App\Services\MitekNative\SharedTables::table('groups')
            ->selectRaw("groups.id, groups.groupName, groups.secret, groups.recording_url, groups.connector_server, groups.did, groups.voice_mail_context, (SELECT GROUP_CONCAT(CONCAT_WS('##', gh.extensions, gh.queues) SEPARATOR '\$\$') FROM group_hotline gh WHERE gh.groupId = groups.id AND gh.status = 'publish') AS hl_exts_queues")
            ->where(static fn ($q) => $q->whereRaw('md5(groups.secret) = ?', [$secret])->orWhere('groups.secret', $secret))
            ->first();
        if ($group === null) {
            return [406, ['code' => 406, 'message' => 'Xác thực không thành không']];
        }

        $data = (array) $group;
        $data['user'] = DB::table('users')->selectRaw("userCode as agentId, concat_ws('', firstName, lastName) as name, extension")
            ->where('groupId', $group->id)->get()->keyBy('agentId');
        $data['token'] = $ctiToken;
        $data['queue_config'] = \App\Services\MitekNative\SharedTables::table('group_hotline')->where('groupId', $group->id)->value('queue_config');
        $data['modules'] = DB::table('user_module')->where('groupId', $group->id)->get();
        $data['list_reason'] = DB::table('reason_list')->selectRaw('upper(reason_name) as reason_name')->where('groupId', $group->id)->get();
        $data['departments'] = DB::table('departments')->where('groupId', $group->id)->where('name', '<>', 'default')->get()
            ->map(static fn ($d): array => ['id' => $d->id, 'name' => $d->name, 'agents' => $d->agents, 'data' => json_encode($d)])
            ->values();

        return [200, ['code' => 200, 'data' => $data]];
    }

    private function groupBySecretExact(string $secret): ?object
    {
        return $secret === '' ? null : \App\Services\MitekNative\SharedTables::table('groups')->select('id')->where('secret', $secret)->first();
    }

    private function groupBySecretOrMd5(string $secret): ?object
    {
        return $secret === '' ? null : \App\Services\MitekNative\SharedTables::table('groups')->select('id')
            ->where(static fn ($q) => $q->whereRaw('md5(groups.secret) = ?', [$secret])->orWhere('groups.secret', $secret))
            ->first();
    }

    /**
     * @return array<int, mixed>
     */
    private function decodeList(mixed $raw): array
    {
        if (empty($raw)) {
            return [];
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
