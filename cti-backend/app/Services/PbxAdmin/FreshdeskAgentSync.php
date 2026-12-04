<?php

declare(strict_types=1);

namespace App\Services\PbxAdmin;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Đồng bộ Agent từ Freshdesk vào freshdesk_config (thay chức năng đồng bộ của mife, tài liệu 38).
 * - Lấy mọi trang /api/v2/agents (mife chỉ lấy trang đầu).
 * - Agent đã có (theo fd_userId + tenant): cập nhật tên, email, loại; giữ nguyên trạng thái, máy nhánh.
 * - Agent mới: thêm với status active; loại / thiết bị / máy nhánh để admin gán sau.
 * - Không xóa Agent không còn trên Freshdesk, chỉ báo số lượng.
 */
final class FreshdeskAgentSync
{
    private const PER_PAGE = 100;

    private const MAX_PAGES = 50;

    private const TIMEOUT_SECONDS = 30;

    /**
     * @return array{added: int, updated: int, unchanged: int, skipped: array<int, string>, missing_on_freshdesk: int, total_freshdesk: int}
     */
    public function sync(int $tenantId): array
    {
        $agents = $this->fetchAgents($this->credentials($tenantId));
        $existing = DB::table('freshdesk_config')->where('groupId', $tenantId)->get()->keyBy('fd_userId');
        $result = ['added' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => [], 'missing_on_freshdesk' => 0, 'total_freshdesk' => count($agents)];
        $now = now()->format('Y-m-d H:i:s');

        DB::transaction(function () use ($agents, $existing, $tenantId, $now, &$result): void {
            foreach ($agents as $agent) {
                $outcome = $this->upsert($agent, $existing, $tenantId, $now);
                if (str_starts_with($outcome, 'skip:')) {
                    $result['skipped'][] = substr($outcome, 5);
                } else {
                    $result[$outcome]++;
                }
            }
        });

        $freshdeskIds = array_map(static fn (array $a): string => $a['id'], $agents);
        $result['missing_on_freshdesk'] = $existing->keys()->map(static fn ($k): string => (string) $k)
            ->diff($freshdeskIds)->count();
        Log::info('[FreshdeskAgentSync] Đồng bộ Agent', ['tenant' => $tenantId] + array_diff_key($result, ['skipped' => 1]) + ['skipped' => count($result['skipped'])]);

        return $result;
    }

    /**
     * @param  array{id: string, name: string, email: string, type: ?string}  $agent
     * @param  \Illuminate\Support\Collection<string, object>  $existing
     */
    private function upsert(array $agent, $existing, int $tenantId, string $now): string
    {
        $row = $existing->get($agent['id']);
        if ($row !== null) {
            $changes = array_filter([
                'fd_name' => $agent['name'] !== $row->fd_name ? $agent['name'] : null,
                'fd_email' => $agent['email'] !== $row->fd_email ? $agent['email'] : null,
                'fd_userType' => $agent['type'] !== $row->fd_userType ? $agent['type'] : null,
            ], static fn ($v): bool => $v !== null);
            if ($changes === []) {
                return 'unchanged';
            }
            DB::table('freshdesk_config')->where('id', $row->id)->update($changes + ['updated_at' => $now]);

            return 'updated';
        }

        $emailTaken = DB::table('freshdesk_config')->where('groupId', $tenantId)->where('fd_email', $agent['email'])->exists();
        if ($emailTaken) {
            return "skip:{$agent['email']} (email đã thuộc Agent khác)";
        }
        DB::table('freshdesk_config')->insert([
            'fd_userId' => $agent['id'], 'fd_email' => $agent['email'], 'fd_name' => $agent['name'],
            'fd_userType' => $agent['type'], 'groupId' => $tenantId, 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return 'added';
    }

    /**
     * @return array{domain: string, api_key: string}
     */
    private function credentials(int $tenantId): array
    {
        $config = json_decode((string) \App\Services\MitekNative\SharedTables::table('groups')->where('id', $tenantId)->value('config'), true);
        $config = is_array($config) ? $config : [];
        $domain = $config['domain'] ?? ($config['freshdesk']['domain'] ?? '');
        $apiKey = $config['api_key'] ?? ($config['freshdesk']['api_key'] ?? '');
        if ($domain === '' || $apiKey === '') {
            throw new RuntimeException(TenantConfigService::FRESHDESK_MISSING);
        }

        return ['domain' => (string) preg_replace('#^https?://#', '', rtrim((string) $domain, '/')), 'api_key' => trim((string) $apiKey)];
    }

    /**
     * @param  array{domain: string, api_key: string}  $creds
     * @return array<int, array{id: string, name: string, email: string, type: ?string}>
     */
    private function fetchAgents(array $creds): array
    {
        $agents = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            try {
                $response = Http::timeout(self::TIMEOUT_SECONDS)->withBasicAuth($creds['api_key'], 'X')->acceptJson()
                    ->get("https://{$creds['domain']}/api/v2/agents", ['per_page' => self::PER_PAGE, 'page' => $page]);
            } catch (Throwable $e) {
                Log::warning("[FreshdeskAgentSync] Không kết nối được {$creds['domain']}: ".$e->getMessage());
                throw new RuntimeException('Không kết nối được Freshdesk. Kiểm tra tên miền Freshdesk rồi thử lại.');
            }
            if (! $response->successful() || ! is_array($response->json())) {
                throw new RuntimeException("Freshdesk trả lỗi HTTP {$response->status()} khi lấy danh sách Agent.");
            }
            $items = $response->json();
            foreach ($items as $item) {
                $email = trim((string) ($item['contact']['email'] ?? ''));
                if (! isset($item['id']) || $email === '') {
                    continue;
                }
                $name = trim((string) ($item['contact']['name'] ?? '')) ?: strstr($email, '@', true);
                $agents[] = ['id' => (string) $item['id'], 'name' => mb_substr((string) $name, 0, 100), 'email' => mb_substr($email, 0, 100), 'type' => isset($item['type']) ? (string) $item['type'] : null];
            }
            if (count($items) < self::PER_PAGE) {
                break;
            }
        }

        return $agents;
    }
}
