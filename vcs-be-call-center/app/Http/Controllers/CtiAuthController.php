<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\Concerns\RespondsWithCtiError;
use App\Http\Middleware\CtiAppKey;
use App\Models\CtiUserRole;
use App\Models\FreshdeskConfig;
use App\Services\CtiAuth\BootstrapAdmin;
use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\CtiAuth\CtiAuthException;
use App\Services\CtiAuth\CtiTokenService;
use App\Services\CtiAuth\TenantAppKeys;
use App\Services\MitekNative\LoginConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Đăng nhập CTI.
 * - login: chỉ nhận request qua Freshdesk invokeTemplate (middleware cti.appkey). Tự dựng dữ liệu Agent
 *          (máy nhánh, hàng đợi, cấu hình SIP) giống loginCtiCustom của mibe v1.0.4, kèm token CTI.
 * - refresh: gọi thẳng từ trình duyệt bằng refresh token (header), kiểm tra lại trạng thái tài khoản.
 */
final class CtiAuthController extends Controller
{
    use RespondsWithCtiError;

    public const REFRESH_HEADER = 'X-CTI-Refresh-Token';

    private const RATE_WINDOW_SECONDS = 60;

    private const ADMIN_SEEN_DAYS = 365;

    public function __construct(
        private readonly LoginConfigService $loginConfig,
    ) {}

    public function login(Request $request): Response
    {
        $email = trim((string) $request->input('fd_email'));
        $userId = trim((string) $request->input('fd_userId'));
        if ($email === '' || $userId === '') {
            return $this->ctiError(400, 'Thiếu fd_email hoặc fd_userId.');
        }
        if ($this->tooManyLoginAttempts($email)) {
            Log::warning('[CtiAuth] ĐĂNG NHẬP BỊ GIỚI HẠN: quá nhiều lần trong 1 phút', ['fd_email' => $email, 'fd_userId' => $userId]);

            return $this->ctiError(429, 'Đăng nhập quá nhiều lần, vui lòng thử lại sau ít phút.');
        }

        try {
            $tokens = CtiAuthConfig::tokenService();
        } catch (CtiAuthException $e) {
            return $this->ctiError($e->getHttpStatus(), $e->getMessage());
        }

        // App key quyết định tenant được đăng nhập (finding A1): chỉ tìm tài khoản trong tenant đó
        $resolved = (int) $request->attributes->get(CtiAppKey::TENANT_ATTRIBUTE, TenantAppKeys::ENV_KEY);
        BootstrapAdmin::ensure($email, $userId, $resolved === TenantAppKeys::ENV_KEY ? null : $resolved);
        $tenantId = TenantAppKeys::tenantOf($resolved);

        $loginData = $this->agentLoginData($email, $userId, $tenantId);
        if ($loginData instanceof Response) {
            return $loginData;
        }
        $result = $loginData;

        $config = $this->findConfig($email, $userId, $tenantId);
        if ($config === null) {
            Log::warning('[CtiAuth] ĐĂNG NHẬP BỊ TỪ CHỐI: tài khoản chưa được cấu hình', ['fd_email' => $email, 'fd_userId' => $userId, 'groupId' => $tenantId]);

            return $this->ctiError(401, 'Tài khoản chưa được cấu hình.');
        }

        $identity = $this->identity($config);
        $result['success']['cti_auth'] = $tokens->issuePair($identity);
        Log::info('[CtiAuth] login', [
            'fd_email' => $email, 'fd_userId' => $userId, 'groupId' => $config->groupId, 'role' => $identity['role'],
            'app_key' => $resolved === TenantAppKeys::ENV_KEY ? 'env' : 'tenant',
        ]);
        $this->noteFirstAdminLogin($identity);

        return response()->json($result, 200);
    }

    /**
     * Phát hiện: tài khoản Admin đăng nhập lần đầu (hoặc lần đầu sau khi bộ nhớ đệm bị xoá) ghi cảnh báo một lần,
     * để người vận hành thấy ngay khi có Admin mới xuất hiện. Không ghi IP / trình duyệt vì mọi yêu cầu đăng nhập đi qua máy chủ
     * Freshdesk (invokeTemplate), nên các giá trị đó không phải của người dùng.
     *
     * @param  array{sub: int, gid: int, em: string, uid: string, role: string}  $identity
     */
    private function noteFirstAdminLogin(array $identity): void
    {
        if ($identity['role'] !== 'cti_admin') {
            return;
        }
        $key = 'cti_auth:admin_seen:'.$identity['gid'].':'.$identity['uid'];
        if (Cache::add($key, 1, now()->addDays(self::ADMIN_SEEN_DAYS))) {
            Log::warning('[CtiAuth] ADMIN ĐĂNG NHẬP LẦN ĐẦU (hoặc lần đầu từ khi xoá bộ nhớ đệm)', [
                'fd_email' => $identity['em'], 'fd_userId' => $identity['uid'], 'groupId' => $identity['gid'],
            ]);
        }
    }

    public function refresh(Request $request): JsonResponse
    {
        try {
            $tokens = CtiAuthConfig::tokenService();
            $claims = $tokens->verify((string) $request->header(self::REFRESH_HEADER, ''), CtiTokenService::TYPE_REFRESH);
        } catch (CtiAuthException $e) {
            return $this->ctiError($e->getHttpStatus(), $e->getMessage());
        }

        $config = FreshdeskConfig::query()->where('id', $claims['sub'])->first();
        if ($config === null
            || (int) $config->groupId !== (int) $claims['gid']
            || $config->status === FreshdeskConfig::STATUS_DISABLED) {
            return $this->ctiError(401, 'Tài khoản không còn hiệu lực, vui lòng đăng nhập lại.');
        }

        $access = $tokens->issueAccess($this->identity($config), (int) $claims['exp']);

        return response()->json(['code' => 200, 'message' => 'Thành công', 'data' => $access], 200);
    }

    /**
     * Dữ liệu Agent (máy nhánh, hàng đợi, cấu hình SIP), tự dựng theo tài liệu 37.
     * Lỗi thì trả phản hồi kiểu Mitek (ví dụ 406 "Tài khoản chưa được cấu hình") để app hiển thị như cũ.
     *
     * @return array<string, mixed>|Response
     */
    private function agentLoginData(string $email, string $userId, int $tenantId): array|Response
    {
        [$status, $body] = $this->loginConfig->build($email, $userId, $tenantId);

        return $status === 200 ? $body : response()->json($body, $status);
    }

    private function findConfig(string $email, string $userId, int $tenantId): ?FreshdeskConfig
    {
        return FreshdeskConfig::query()->where('fd_email', $email)->where('fd_userId', $userId)->where('groupId', $tenantId)->first();
    }

    /**
     * @return array{sub: int, gid: int, em: string, uid: string, role: string}
     */
    private function identity(FreshdeskConfig $config): array
    {
        return [
            'sub' => (int) $config->id,
            'gid' => (int) $config->groupId,
            'em' => (string) $config->fd_email,
            'uid' => (string) $config->fd_userId,
            'role' => CtiUserRole::roleOf((int) $config->groupId, (string) $config->fd_userId),
        ];
    }

    private function tooManyLoginAttempts(string $email): bool
    {
        $key = 'cti_auth:login_attempts:'.hash('sha256', strtolower($email)).':'.date('YmdHi');
        Cache::add($key, 0, self::RATE_WINDOW_SECONDS * 2);
        $attempts = (int) Cache::increment($key);

        return $attempts > (int) config('cti_auth.login_max_attempts', 10);
    }
}
