<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\CtiAuth;
use App\Services\Mibe\MictiClient;
use App\Services\PbxAdmin\FreshdeskAgentSync;
use App\Services\PbxAdmin\PbxConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Quản trị cấu hình tổng đài trong app (thay mife, tài liệu 38). Chỉ quyền tab.settings; tenant lấy từ token CTI.
 */
final class PbxAdminController extends Controller
{
    private const NUMBER_PATTERN = '/^[0-9]{2,10}$/';

    private const NAME_MAX_LENGTH = 255;

    public function __construct(
        private readonly PbxConfigService $config,
        private readonly FreshdeskAgentSync $agentSync,
    ) {}

    public function syncAgents(Request $request): JsonResponse
    {
        try {
            $result = $this->agentSync->sync($this->tenantId($request));
        } catch (RuntimeException $e) {
            return response()->json(['code' => 502, 'message' => $e->getMessage()], 502);
        }

        return response()->json([
            'code' => 200,
            'message' => "Đồng bộ xong: thêm {$result['added']}, cập nhật {$result['updated']}, bỏ qua ".count($result['skipped']).'.',
            'data' => $result,
        ]);
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json(['code' => 200, 'data' => $this->config->read($this->tenantId($request))]);
    }

    public function update(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $input = $this->input($request);
        if (is_string($input)) {
            return response()->json(['code' => 422, 'message' => $input], 422);
        }

        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);
        $actor = (string) DB::table('freshdesk_config')->where('id', (int) ($claims['sub'] ?? 0))->value('fd_name');
        $errors = $this->config->save($tenantId, $input, $actor);
        if ($errors !== []) {
            return response()->json(['code' => 422, 'message' => implode(' ', $errors), 'errors' => $errors], 422);
        }

        Log::info('[PbxAdmin] Lưu cấu hình tổng đài', ['tenant' => $tenantId, 'by' => $claims['em'] ?? null] + $input);

        $micti = MictiClient::fromConfig();
        $reloaded = $micti->restartWebhook((string) \App\Services\MitekNative\SharedTables::table('groups')->where('id', $tenantId)->value('secret'), 'PbxAdmin');
        $micti->reloadConfig('PbxAdmin');

        return response()->json([
            'code' => 200,
            'message' => $reloaded ? 'Đã lưu cấu hình tổng đài.' : 'Đã lưu, nhưng chưa báo được micti nạp lại: cuộc gọi tới máy / hàng đợi mới có thể chưa hiện trên Softphone tới khi micti khởi động lại.',
            'micti_reloaded' => $reloaded,
            'data' => $this->config->read($tenantId),
        ]);
    }

    /**
     * @return array{extensions: array<int, string>, queues: array<int, string>, webrtc: array<int, string>, softphone: array<int, string>, names: array<string, string>}|string
     */
    private function input(Request $request): array|string
    {
        $lists = [];
        foreach (['extensions', 'queues', 'webrtc', 'softphone'] as $key) {
            $raw = $request->input($key, []);
            if (! is_array($raw)) {
                return "Trường '{$key}' phải là danh sách.";
            }
            $values = array_values(array_unique(array_map(static fn ($v): string => trim((string) $v), $raw)));
            foreach ($values as $v) {
                if (preg_match(self::NUMBER_PATTERN, $v) !== 1) {
                    return "Giá trị '{$v}' trong '{$key}' không hợp lệ.";
                }
            }
            usort($values, static fn (string $a, string $b): int => (int) $a <=> (int) $b);
            $lists[$key] = $values;
        }

        $names = [];
        $rawNames = $request->input('names', []);
        if (! is_array($rawNames)) {
            return "Trường 'names' không hợp lệ.";
        }
        foreach ($rawNames as $ext => $name) {
            $ext = (string) $ext;
            if (preg_match(self::NUMBER_PATTERN, $ext) === 1 && in_array($ext, $lists['extensions'], true)) {
                $names[$ext] = mb_substr(trim(strip_tags((string) $name)), 0, self::NAME_MAX_LENGTH);
            }
        }

        return $lists + ['names' => $names];
    }

    private function tenantId(Request $request): int
    {
        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);

        return (int) ($claims['gid'] ?? 0);
    }
}
