<?php

declare(strict_types=1);

namespace App\Services\PbxAdmin;

use App\Models\ServerConfig;
use App\Services\Freshdesk\FreshdeskKey;
use App\Services\MissedCallTenantResolver;
use App\Services\MitekNative\SharedTables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cấu hình tenant (`groups`, `group_hotline.fixed_number`) cho tab "Tenant & Kết nối" (tài liệu 39),
 * thay các màn tenant / Freshdesk / webhook của mife. Danh mục số gọi vào / ra, context đọc từ tổng đài.
 */
final class TenantConfigService
{
    public const FRESHDESK_MISSING = 'Chưa cấu hình Freshdesk: Admin vào Cài đặt > Tenant & Kết nối để nhập domain và API key.';

    public const SIP_MISSING = 'Chưa cấu hình SIP Softphone: Admin vào Cài đặt > Tenant & Kết nối.';

    /** Sự kiện cuộc gọi micti gửi qua webhook (giá trị đang dùng trên POC, mife v1.0.4) */
    public const CALL_EVENTS = [
        'ringing_in', 'answered_in', 'hangup_in', 'completed_in', 'misscall_in',
        'ringing_out', 'answered_out', 'hangup_out', 'completed_out', 'misscall_out',
        'QueueSummary', 'extstatus', 'abandon',
    ];

    private const FRESHDESK_TIMEOUT_SECONDS = 15;

    private const MASK = '***';

    /** Finding N1: máy chủ ghi âm do người vận hành đặt (RECORDING_URL); false (CTI_RECORDING_TENANT_HOST=true) = Admin tenant tự nhập */
    private function recordingUrlLocked(): bool
    {
        return ! config('cti_auth.recording_tenant_host');
    }

    private function envRecordingUrl(): string
    {
        $url = trim((string) config('app.recording_url'));

        return $url === '' ? '' : rtrim($url, '/').'/';
    }

    /**
     * @return array<string, mixed>
     */
    public function read(int $tenantId): array
    {
        $group = SharedTables::table('groups')->where('id', $tenantId)->first();
        $hotline = SharedTables::table('group_hotline')->where('groupId', $tenantId)->orderByRaw("status = 'publish' DESC")->orderBy('id')->first();
        $sip = self::jsonArray($group->mifone_config ?? null);
        $freshdesk = self::jsonArray($group->config ?? null);
        $apiKey = FreshdeskKey::fromConfig($freshdesk);
        $webhookUrl = self::jsonArray($group->webhook_url ?? null);
        $webhookInfo = self::jsonArray($group->webhook_info ?? null);

        $data = [
            'general' => [
                'tenant_id' => $tenantId,
                'group_name' => (string) ($group->groupName ?? ''),
                'fixed_number' => array_values(array_map('strval', self::jsonArray($hotline->fixed_number ?? null))),
                'voice_mail_context' => (string) ($group->voice_mail_context ?? ''),
                'connector_server' => (string) ($group->connector_server ?? ''),
                'recording_url' => $this->recordingUrlLocked() ? $this->envRecordingUrl() : (string) ($group->recording_url ?? ''),
                'recording_url_locked' => $this->recordingUrlLocked(),
            ],
            'sip' => [
                'sip_domain' => (string) ($sip['domain'] ?? ''),
                'proxy' => (string) ($sip['proxy'] ?? ''),
                'port' => (string) ($sip['port'] ?? ''),
                'port_wss' => (string) ($sip['port_wss'] ?? ''),
                'transports' => (string) ($sip['transports'] ?? 'tcp'),
                'transports_wss' => (string) ($sip['transports_wss'] ?? 'wss'),
            ],
            'freshdesk' => [
                'freshdesk_domain' => (string) ($freshdesk['domain'] ?? ''),
                'token_hint' => $apiKey === '' ? '' : '…'.mb_substr($apiKey, -4),
            ],
            'webhook' => [
                'url' => (string) ($webhookUrl['callcenter'] ?? ''),
                'events' => array_values(array_intersect(self::CALL_EVENTS, (array) ($webhookInfo['call'] ?? []))),
                'known_events' => self::CALL_EVENTS,
            ],
            'connectors' => $this->connectors($tenantId, (string) ($group->connector_server ?? '')),
            'pbx' => $this->pbxCatalog($tenantId),
        ];
        $data['missing'] = $this->missing($data, (string) ($hotline->extensions ?? ''));

        return $data;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, string> lỗi (rỗng = đã lưu)
     */
    public function saveGeneral(int $tenantId, array $input, string $actor): array
    {
        $locked = $this->recordingUrlLocked();
        if ($locked) {
            $input['recording_url'] = ''; // finding N1: máy chủ ghi âm do người vận hành đặt (RECORDING_URL), bỏ giá trị client gửi
        }
        $currentConnector = (string) SharedTables::table('groups')->where('id', $tenantId)->value('connector_server');
        [$v, $errors] = TenantInputRules::general($input, $this->connectors($tenantId, $currentConnector));
        if ($v['groupName'] !== '' && SharedTables::table('groups')->where('groupName', $v['groupName'])->where('id', '<>', $tenantId)->exists()) {
            $errors[] = 'Tên tenant đã tồn tại.';
        }
        if ($taken = $this->fixedNumbersOfOtherTenants($tenantId, $v['fixed_number'])) {
            $errors[] = 'Số gọi vào đang thuộc tenant khác: '.implode(', ', $taken).'.';
        }
        if ($errors !== []) {
            return $errors;
        }

        $groupValues = [
            'groupName' => $v['groupName'],
            'voice_mail_context' => $v['voice_mail_context'] ?: null,
            'connector_server' => $v['connector_server'],
        ];
        // Khoá theo env: giữ cột đồng bộ với RECORDING_URL cho thành phần Mitek còn đọc; env trống thì không đụng giá trị đang lưu
        $recording = $locked ? $this->envRecordingUrl() : $v['recording_url'];
        if (! $locked || $recording !== '') {
            $groupValues['recording_url'] = $recording;
        }
        $hotlineValues = ['fixed_number' => json_encode($v['fixed_number'])];
        $this->update($tenantId, $groupValues, $actor, $hotlineValues);

        return [];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, string>
     */
    public function saveSip(int $tenantId, array $input, string $actor): array
    {
        [$sip, $errors] = TenantInputRules::sip($input);
        if ($errors !== []) {
            return $errors;
        }
        // App chỉ đọc mifone_config; webrtc_config ghi giống (POC hai cột giống hệt) cho thành phần Mitek còn đọc
        $json = json_encode($sip, JSON_UNESCAPED_SLASHES);
        $this->update($tenantId, ['mifone_config' => $json, 'webrtc_config' => $json], $actor);

        return [];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, string>
     */
    public function saveFreshdesk(int $tenantId, array $input, string $actor): array
    {
        [$fd, $errors] = TenantInputRules::freshdesk($input, (array) config('cti_auth.allowed_custom_domains', []));
        if ($errors !== []) {
            return $errors;
        }
        $config = self::jsonArray(SharedTables::table('groups')->where('id', $tenantId)->value('config'));
        // Key đang lưu có thể ở dạng mã hóa: giải mã để kiểm tra với Freshdesk; không giải mã được thì coi như chưa có key
        $token = $fd['token'] !== '' ? $fd['token'] : FreshdeskKey::fromConfig($config);
        if ($token === '') {
            return ['Chưa có API key Freshdesk: nhập API key.'];
        }
        if ($error = $this->verifyFreshdesk($fd['domain'], $token)) {
            return [$error];
        }

        $config = ['type' => 'freshdesk', 'domain' => $fd['domain'], 'api_key' => $token] + $config;
        if (FreshdeskKey::encryptionEnabled()) {
            // Mọi vị trí có key (kể cả dạng lồng cũ của Mitek) đều ở dạng mã hóa; JSON vẫn hợp lệ cho micti
            $config = FreshdeskKey::convert($config, true)['config'];
        }
        $this->update($tenantId, ['config' => json_encode($config, JSON_UNESCAPED_SLASHES)], $actor);

        return [];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, string>
     */
    public function saveWebhook(int $tenantId, array $input, string $actor): array
    {
        [$wh, $errors] = TenantInputRules::webhook($input, self::CALL_EVENTS, (array) config('cti_auth.webhook_hosts', []), (bool) config('cti_auth.webhook_strict', true));
        if ($errors !== []) {
            return $errors;
        }
        $info = self::jsonArray(SharedTables::table('groups')->where('id', $tenantId)->value('webhook_info'));
        $info['call'] = $wh['events'];
        $this->update($tenantId, [
            'webhook_url' => json_encode(['callcenter' => $wh['url']], JSON_UNESCAPED_SLASHES),
            'webhook_type' => json_encode(['callcenter' => 'default']),
            'webhook_info' => json_encode($info, JSON_UNESCAPED_SLASHES),
            'webhook_active' => $wh['url'] === '' ? 0 : 1,
        ], $actor);

        return [];
    }

    public function secret(int $tenantId): string
    {
        return (string) SharedTables::table('groups')->where('id', $tenantId)->value('secret');
    }

    /**
     * Ghi `groups` (và `group_hotline` nếu có) trong 1 transaction, kèm nhật ký data_history giống mife (che API key).
     *
     * @param  array<string, mixed>  $groupValues
     * @param  array<string, mixed>  $hotlineValues
     */
    private function update(int $tenantId, array $groupValues, string $actor, array $hotlineValues = []): void
    {
        SharedTables::transaction(function () use ($tenantId, $groupValues, $hotlineValues, $actor): void {
            $old = (array) SharedTables::table('groups')->where('id', $tenantId)->lockForUpdate()->first();
            $now = now()->format('Y-m-d H:i:s');
            SharedTables::table('groups')->where('id', $tenantId)->update($groupValues + ['updated_at' => $now, 'updated_by' => 0]);
            $changes = $this->changes($old, $groupValues);

            if ($hotlineValues !== []) {
                $hotline = SharedTables::table('group_hotline')->where('groupId', $tenantId)->lockForUpdate()->first();
                if ($hotline === null) {
                    SharedTables::table('group_hotline')->insert($hotlineValues + [
                        'groupId' => $tenantId, 'extensions' => '', 'queues' => '', 'status' => 'publish', 'hotline_number' => '[]', 'created_at' => $now,
                    ]);
                } else {
                    SharedTables::table('group_hotline')->where('id', $hotline->id)->update($hotlineValues + ['updated_at' => $now]);
                }
                $hotlineChanges = $this->changes((array) $hotline, $hotlineValues);
                $changes['old'] = [...$changes['old'], ...$hotlineChanges['old']];
                $changes['new'] = [...$changes['new'], ...$hotlineChanges['new']];
            }
            if ($changes['new'] === []) {
                return;
            }
            $fields = implode(',', array_map(static fn (array $c): string => (string) array_key_first($c), $changes['new']));
            DB::table('data_history')->insert([
                'action' => 'update', 'action_type' => 'group', 'created_by' => 0, 'groupId' => $tenantId,
                'data_change' => json_encode([$changes], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'text' => '<b>'.e($actor !== '' ? $actor : 'App CTI').' </b> đã cập nhật <i>'.e($fields).'</i> cho nhóm: <b>'.$tenantId.'</b>',
            ]);
            Log::info('[TenantConfig] Cập nhật tenant', ['tenant' => $tenantId, 'by' => $actor, 'fields' => $fields]);
        });
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return array{old: array<int, array<string, mixed>>, new: array<int, array<string, mixed>>}
     */
    private function changes(array $old, array $new): array
    {
        $result = ['old' => [], 'new' => []];
        foreach ($new as $key => $value) {
            if ((string) ($old[$key] ?? '') === (string) ($value ?? '')) {
                continue;
            }
            $result['old'][] = [$key => self::masked($key, $old[$key] ?? null)];
            $result['new'][] = [$key => self::masked($key, $value)];
        }

        return $result;
    }

    private static function masked(string $key, mixed $value): mixed
    {
        if ($key !== 'config' || ! is_string($value)) {
            return $value;
        }
        // Che key ở mọi vị trí (api_key, freshdesk.api_key, freshdesk.apiKey), dù đang ở dạng rõ hay mã hóa
        $config = FreshdeskKey::mask(self::jsonArray($value), self::MASK);

        return json_encode($config, JSON_UNESCAPED_SLASHES);
    }

    private function verifyFreshdesk(string $domain, string $token): ?string
    {
        try {
            $response = Http::timeout(self::FRESHDESK_TIMEOUT_SECONDS)->withBasicAuth($token, 'X')->acceptJson()
                ->get("https://{$domain}/api/v2/agents/me");
        } catch (Throwable $e) {
            Log::warning("[TenantConfig] Không kết nối được Freshdesk {$domain}: ".$e->getMessage());

            return 'Không kết nối được Freshdesk ('.$domain.'). Kiểm tra tên miền Freshdesk rồi thử lại.';
        }
        if ($response->successful()) {
            return null;
        }

        return match ($response->status()) {
            401 => 'API key Freshdesk không hợp lệ (Freshdesk trả 401).',
            403 => 'API key Freshdesk không đủ quyền (Freshdesk trả 403).',
            404 => 'Không tìm thấy tài khoản Freshdesk với domain này (404).',
            default => 'Freshdesk trả lỗi HTTP '.$response->status().', chưa lưu.',
        };
    }

    /**
     * @param  array<int, string>  $numbers
     * @return array<int, string>
     */
    private function fixedNumbersOfOtherTenants(int $tenantId, array $numbers): array
    {
        if ($numbers === []) {
            return [];
        }
        $others = SharedTables::table('group_hotline')->where('groupId', '<>', $tenantId)->where('status', 'publish')->pluck('fixed_number')
            ->flatMap(static fn ($raw): array => array_map('strval', self::jsonArray($raw)))->all();

        return array_values(array_intersect($numbers, $others));
    }

    /**
     * Connector server Admin của tenant được chọn (finding N2): do người vận hành cấp trong CTI_TENANT_CONNECTORS, cộng giá trị đang dùng.
     *
     * @return array<int, string>
     */
    private function connectors(int $tenantId, string $current): array
    {
        return TenantConnectorPolicy::allowedFor($tenantId, $this->knownConnectors(), $current);
    }

    /**
     * Connector có thật: kết nối voice_server_* trong config/database.php và server_configs của Mitek.
     *
     * @return array<int, string>
     */
    private function knownConnectors(): array
    {
        $names = array_values(array_filter(array_keys((array) config('database.connections')), static fn (string $n): bool => str_starts_with($n, 'voice_server')));
        try {
            $names = [...$names, ...ServerConfig::query()->pluck('connector_server')->filter()->map(static fn ($n): string => (string) $n)->all()];
        } catch (Throwable) {
            // server_configs không có ở DB mới thì chỉ dùng kết nối trong config
        }

        return array_values(array_unique($names));
    }

    /**
     * Số đang thuộc các tenant khác (số gọi vào cố định và hotline).
     *
     * @return array<int, string>
     */
    private function numbersOfOtherTenants(int $tenantId): array
    {
        $rows = SharedTables::table('group_hotline')->where('groupId', '<>', $tenantId)->where('status', 'publish')->get(['fixed_number', 'hotline_number']);
        $numbers = [];
        foreach ($rows as $row) {
            $numbers = [...$numbers, ...MissedCallTenantResolver::numbersFromColumn($row->fixed_number), ...MissedCallTenantResolver::numbersFromColumn($row->hotline_number)];
        }

        return array_values(array_unique($numbers));
    }

    /**
     * Danh mục từ tổng đài FreePBX: số gọi vào, số gọi ra (chỉ đọc). Finding N6: không trả số đang thuộc tenant khác
     * (số của tenant mình và số chưa thuộc tenant nào vẫn hiện để Admin gán). CTI_PBX_CATALOG_ALL=true quay về trả toàn bộ.
     *
     * @return array{incoming: array<int, array{did: string, description: string}>, outbound: array<int, string>, error: string}
     */
    private function pbxCatalog(int $tenantId): array
    {
        $catalog = ['incoming' => [], 'outbound' => [], 'error' => ''];
        try {
            $pbx = DB::connection((string) config('mibe.pbx_connection'));
            $catalog['incoming'] = $pbx->table('incoming')->where('extension', '<>', '')->orderBy('extension')->get(['extension', 'description'])
                ->map(static fn (object $r): array => ['did' => (string) $r->extension, 'description' => (string) $r->description])->all();
            $catalog['outbound'] = $pbx->table('outbound_routes')->where('outcid', '<>', '')->pluck('outcid')->map(static fn ($v): string => (string) $v)->unique()->values()->all();
            if (! config('cti_auth.pbx_catalog_all')) {
                $taken = $this->numbersOfOtherTenants($tenantId);
                $catalog['incoming'] = array_values(array_filter($catalog['incoming'], static fn (array $row): bool => ! in_array($row['did'], $taken, true)));
                $catalog['outbound'] = array_values(array_filter($catalog['outbound'], static fn (string $number): bool => ! in_array($number, $taken, true)));
            }
        } catch (Throwable $e) {
            Log::warning('[TenantConfig] Không đọc được danh mục tổng đài: '.$e->getMessage());
            $catalog['error'] = 'Không đọc được dữ liệu tổng đài.';
        }

        return $catalog;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function missing(array $data, string $extensions): array
    {
        $missing = [];
        if ($data['freshdesk']['freshdesk_domain'] === '' || $data['freshdesk']['token_hint'] === '') {
            $missing[] = 'Freshdesk (domain, API key)';
        }
        if ($data['sip']['sip_domain'] === '' || $data['sip']['proxy'] === '' || $data['sip']['port'] === '') {
            $missing[] = 'SIP Softphone';
        }
        if ($data['general']['connector_server'] === '') {
            $missing[] = 'Connector server';
        }
        if ($data['general']['recording_url'] === '') {
            $missing[] = 'Máy chủ ghi âm';
        }
        if ($data['webhook']['url'] === '') {
            $missing[] = 'Webhook micti';
        }
        if (trim($extensions, ', ') === '') {
            $missing[] = 'Máy nhánh của tenant (sub-tab Cấu hình tổng đài)';
        }

        return $missing;
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function jsonArray(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
