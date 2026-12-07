<?php

declare(strict_types=1);

namespace App\Services\PbxAdmin;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cấu hình tổng đài của tenant (thay mife, tài liệu 38): máy nhánh / hàng đợi (group_hotline),
 * máy nhánh WebRTC / Softphone cho Agent hotdesk (group_config), tên máy nhánh (extension_config).
 * Ghi đúng các bảng và định dạng mife dùng để micti, tổng đài và mibe đọc như cũ.
 */
final class PbxConfigService
{
    /**
     * @return array<string, mixed>
     */
    public function read(int $tenantId): array
    {
        $hotline = $this->hotline($tenantId);
        $groupConfig = DB::table('group_config')->where('groupId', $tenantId)->first();
        $names = DB::table('extension_config')->where('groupId', $tenantId)->pluck('agentName', 'extension')
            ->map(static fn ($n): string => (string) $n)->all();
        $agents = $this->agentsByExtension($tenantId);
        $otherTenants = $this->extensionsOfOtherTenants($tenantId);
        $tenantExts = self::splitList($hotline->extensions ?? null);

        $extensions = $this->pbxExtensions()->map(static fn (object $e): array => [
            'extension' => (string) $e->extension,
            'pbx_name' => (string) ($e->name ?? ''),
            'name' => $names[(string) $e->extension] ?? '',
            'assigned' => in_array((string) $e->extension, $tenantExts, true),
            'other_tenant' => in_array((string) $e->extension, $otherTenants, true),
            'agents' => $agents[(string) $e->extension] ?? [],
        ])->values()->all();
        $queues = $this->pbxQueues()->map(static fn (object $q): array => [
            'queue' => (string) $q->extension,
            'name' => (string) ($q->descr ?? ''),
        ])->values()->all();

        return [
            'extensions' => $extensions,
            'queues' => $queues,
            'tenant' => [
                'extensions' => $tenantExts,
                'queues' => self::splitList($hotline->queues ?? null),
                'webrtc' => self::jsonList($groupConfig->list_extension_webrtc ?? null),
                'softphone' => self::jsonList($groupConfig->list_extension_softphone ?? null),
                'hotlines' => self::jsonList($hotline->fixed_number ?? null),
            ],
            // Máy nhánh trong cấu hình tenant nhưng không còn trên tổng đài (hiển thị để admin gỡ)
            'missing_on_pbx' => array_values(array_diff($tenantExts, $this->pbxExtensions()->pluck('extension')->map(static fn ($e): string => (string) $e)->all())),
        ];
    }

    /** Người sửa trong các cột created_by / updated_by của Mitek: người dùng CTI không có id trong bảng users của Mitek. */
    private const APP_USER_ID = 0;

    /**
     * @param  array{extensions: array<int, string>, queues: array<int, string>, webrtc: array<int, string>, softphone: array<int, string>, names: array<string, string>}  $input
     * @param  string  $actor  Tên người sửa, ghi vào nhật ký data_history như mife
     * @return array<int, string> Lỗi kiểm tra (rỗng = đã lưu)
     */
    public function save(int $tenantId, array $input, string $actor = ''): array
    {
        $errors = $this->validate($tenantId, $input);
        if ($errors !== []) {
            return $errors;
        }
        $now = now()->format('Y-m-d H:i:s');
        $connector = (string) \App\Services\MitekNative\SharedTables::table('groups')->where('id', $tenantId)->value('connector_server');

        return \App\Services\MitekNative\SharedTables::transaction(function () use ($tenantId, $input, $now, $connector, $actor): array {
            // Kiểm tra lại máy đang dùng trong transaction (Agent có thể vừa được gán máy)
            $inUse = $this->removedInUse($tenantId, $input['extensions']);
            if ($inUse !== []) {
                return $inUse;
            }
            $old = $this->hotline($tenantId, true);
            $this->saveHotline($tenantId, $input, $now);
            $this->logHotlineHistory($tenantId, $old, $input, $actor);
            $this->saveGroupConfig($tenantId, $input, $now);
            $this->saveNames($tenantId, $input['names'], $connector, $now);

            return [];
        });
    }

    /**
     * Nhật ký giống mife (GroupsController lưu hotline): data_history action_type group_hotline,
     * data_change = [{"old":[{trường: giá trị cũ}], "new":[{trường: giá trị mới}]}], chỉ ghi khi có thay đổi.
     *
     * @param  array<string, mixed>  $input
     */
    private function logHotlineHistory(int $tenantId, ?object $old, array $input, string $actor): void
    {
        $name = $actor !== '' ? $actor : 'App CTI';
        if ($old === null) {
            DB::table('data_history')->insert([
                'action' => 'insert', 'action_type' => 'group_hotline', 'data_change' => null, 'created_by' => self::APP_USER_ID, 'groupId' => $tenantId,
                'text' => "<b>{$name} </b> đã tạo <i>group_hotline</i> cho nhóm: <b>{$tenantId}</b>",
            ]);

            return;
        }
        $change = ['old' => [], 'new' => []];
        $sorted = static function (array $list): array {
            sort($list, SORT_NUMERIC);

            return $list;
        };
        foreach (['extensions', 'queues'] as $field) {
            if ($sorted(self::splitList($old->{$field})) !== $sorted($input[$field])) {
                $change['old'][] = [$field => $old->{$field}];
                $change['new'][] = [$field => $input[$field]];
            }
        }
        if ($change['new'] === []) {
            return;
        }
        $fields = implode(',', array_map(static fn (array $c): string => (string) array_key_first($c), $change['new']));
        DB::table('data_history')->insert([
            'action' => 'update', 'action_type' => 'group_hotline', 'data_change' => json_encode([$change], JSON_UNESCAPED_UNICODE),
            'created_by' => self::APP_USER_ID, 'groupId' => $tenantId,
            'text' => "<b>{$name} </b> đã cập nhật <i>{$fields}</i> cho nhóm: <b>{$tenantId}</b>",
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, string>
     */
    private function validate(int $tenantId, array $input): array
    {
        $errors = [];
        $pbxExts = $this->pbxExtensions()->pluck('extension')->map(static fn ($e): string => (string) $e)->all();
        $pbxQueues = $this->pbxQueues()->pluck('extension')->map(static fn ($q): string => (string) $q)->all();
        if ($unknown = array_diff($input['extensions'], $pbxExts)) {
            $errors[] = 'Máy nhánh không có trên tổng đài: '.implode(', ', $unknown);
        }
        if ($unknown = array_diff($input['queues'], $pbxQueues)) {
            $errors[] = 'Hàng đợi không có trên tổng đài: '.implode(', ', $unknown);
        }
        $devices = array_unique([...$input['webrtc'], ...$input['softphone']]);
        if ($taken = array_intersect(array_unique([...$input['extensions'], ...$devices]), $this->extensionsOfOtherTenants($tenantId))) {
            $errors[] = 'Máy nhánh đang thuộc tenant khác: '.implode(', ', $taken);
        }
        // Danh sách WebRTC / Softphone không bắt buộc nằm trong máy nhánh của tenant (dữ liệu mife có máy ngoài danh sách)
        if ($unknown = array_diff($devices, $pbxExts)) {
            $errors[] = 'Máy nhánh WebRTC / Softphone không có trên tổng đài: '.implode(', ', $unknown);
        }

        return [...$errors, ...$this->removedInUse($tenantId, $input['extensions'])];
    }

    /**
     * Máy nhánh bị bỏ khỏi tenant mà vẫn đang gán cho Agent.
     *
     * @param  array<int, string>  $newExtensions
     * @return array<int, string>
     */
    private function removedInUse(int $tenantId, array $newExtensions): array
    {
        $current = self::splitList($this->hotline($tenantId, true)->extensions ?? null);
        $errors = [];
        foreach ($this->agentsByExtension($tenantId) as $ext => $agents) {
            if (in_array((string) $ext, $current, true) && ! in_array((string) $ext, $newExtensions, true)) {
                $errors[] = "Máy nhánh {$ext} đang gán cho ".implode(', ', $agents).': gỡ ở tab Nhân viên trước.';
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function saveHotline(int $tenantId, array $input, string $now): void
    {
        $values = ['extensions' => implode(',', $input['extensions']), 'queues' => implode(',', $input['queues']), 'updated_at' => $now, 'updated_by' => self::APP_USER_ID];
        $hotline = $this->hotline($tenantId, true);
        if ($hotline !== null) {
            \App\Services\MitekNative\SharedTables::table('group_hotline')->where('id', $hotline->id)->update($values);

            return;
        }
        \App\Services\MitekNative\SharedTables::table('group_hotline')->insert($values + [
            'groupId' => $tenantId, 'status' => 'publish', 'fixed_number' => '[]', 'hotline_number' => '[]', 'created_at' => $now, 'created_by' => self::APP_USER_ID,
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function saveGroupConfig(int $tenantId, array $input, string $now): void
    {
        $values = [
            'list_extension_webrtc' => json_encode(array_values($input['webrtc'])),
            'list_extension_softphone' => json_encode(array_values($input['softphone'])),
            'updated_at' => $now,
            'updated_by' => self::APP_USER_ID,
        ];
        $id = DB::table('group_config')->where('groupId', $tenantId)->lockForUpdate()->value('id');
        if ($id !== null) {
            DB::table('group_config')->where('id', $id)->update($values);

            return;
        }
        DB::table('group_config')->insert($values + ['groupId' => $tenantId, 'created_at' => $now]);
    }

    /**
     * @param  array<string, string>  $names
     */
    private function saveNames(int $tenantId, array $names, string $connector, string $now): void
    {
        foreach ($names as $ext => $name) {
            $query = DB::table('extension_config')->where('groupId', $tenantId)->where('extension', (string) $ext);
            if ($name === '') {
                $query->delete();

                continue;
            }
            if ($query->exists()) {
                $query->update(['agentName' => $name, 'updated_at' => $now]);

                continue;
            }
            DB::table('extension_config')->insert([
                'extension' => (string) $ext, 'agentName' => $name, 'groupId' => $tenantId,
                'connector_server' => $connector, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    private function hotline(int $tenantId, bool $lock = false): ?object
    {
        $query = \App\Services\MitekNative\SharedTables::table('group_hotline')->where('groupId', $tenantId)->orderByRaw("status = 'publish' DESC")->orderBy('id');

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    /**
     * @return array<string, array<int, string>> máy nhánh => tên Agent đang gán
     */
    private function agentsByExtension(int $tenantId): array
    {
        return DB::table('freshdesk_config')->where('groupId', $tenantId)->whereNotNull('extension')->where('extension', '<>', '')
            ->get(['extension', 'fd_name'])->groupBy('extension')
            ->map(static fn (Collection $rows): array => $rows->pluck('fd_name')->map(static fn ($n): string => (string) $n)->all())
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function extensionsOfOtherTenants(int $tenantId): array
    {
        return \App\Services\MitekNative\SharedTables::table('group_hotline')->where('groupId', '<>', $tenantId)->where('status', 'publish')->pluck('extensions')
            ->flatMap(static fn ($list): array => self::splitList($list))->unique()->values()->all();
    }

    private function pbxExtensions(): Collection
    {
        return DB::connection((string) config('mibe.pbx_connection'))->table('users')
            ->select('extension', 'name')->get()
            ->sortBy(static fn (object $e): int => (int) $e->extension)->values();
    }

    private function pbxQueues(): Collection
    {
        return DB::connection((string) config('mibe.pbx_connection'))->table('queues_config')
            ->select('extension', 'descr')->orderBy('extension')->get();
    }

    /**
     * @return array<int, string>
     */
    public static function splitList(mixed $raw): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $raw)), static fn (string $v): bool => $v !== ''));
    }

    /**
     * @return array<int, string>
     */
    private static function jsonList(mixed $raw): array
    {
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
    }
}
