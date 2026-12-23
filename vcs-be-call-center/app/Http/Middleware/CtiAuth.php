<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\RespondsWithCtiError;
use App\Models\Group;
use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\CtiAuth\CtiAuthException;
use App\Services\CtiAuth\CtiTokenService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kiểm tra access token CTI và khoá tenant theo token:
 * - groupId client gửi lên (body, query, tham số URL) bị ghi đè bằng tenant trong token;
 * - secret client gửi lên (body, query, header X-Secret, tham số URL) bị gỡ khỏi request, kể cả khi không có token:
 *   khoá tenant không phải cách xác thực (finding S1).
 */
final class CtiAuth
{
    use RespondsWithCtiError;

    public const CLAIMS_ATTRIBUTE = 'cti_claims';

    /** Header riêng mang token CTI cho route Mitek jwt.auth (header Authorization đã chứa token Mitek). */
    public const CTI_TOKEN_HEADER = 'X-CTI-Authorization';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return $next($request);
        }
        $this->dropClientSecret($request);

        $token = $this->bearerToken($request);
        if ($token === null) {
            return $this->rejectOrPass($request, $next, 401, 'Thiếu token xác thực CTI.');
        }

        try {
            $claims = CtiAuthConfig::tokenService()->verify($token, CtiTokenService::TYPE_ACCESS);
            $this->assertTenantExists((int) $claims['gid']);
        } catch (CtiAuthException $e) {
            return $this->rejectOrPass($request, $next, $e->getHttpStatus(), $e->getMessage());
        }

        $this->bindTenant($request, $claims);

        return $next($request);
    }

    private function bearerToken(Request $request): ?string
    {
        $headerName = $request->headers->has(self::CTI_TOKEN_HEADER) ? self::CTI_TOKEN_HEADER : 'Authorization';
        $header = trim((string) $request->header($headerName, ''));
        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    private function assertTenantExists(int $groupId): void
    {
        // null không được lưu đệm: chỉ nhớ tenant đang có, tenant vừa tạo dùng được ngay
        $exists = Cache::remember(
            'cti_auth:tenant_exists:'.$groupId,
            CtiAuthConfig::cacheSeconds(),
            static fn (): ?bool => Group::query()->where('id', $groupId)->exists() ?: null,
        );
        if ($exists !== true) {
            throw new CtiAuthException('Tenant của token không tồn tại.', 401);
        }
    }

    private function dropClientSecret(Request $request): void
    {
        $request->headers->remove('X-Secret');
        $request->query->remove('secret');
        $request->request->remove('secret');
        if ($request->isJson()) {
            $request->json()->remove('secret');
        }
        $route = $request->route();
        if ($route instanceof Route) {
            $route->forgetParameter('secret');
        }
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function bindTenant(Request $request, array $claims): void
    {
        $groupId = (int) $claims['gid'];
        $request->merge(['groupId' => $groupId]);
        $request->query->set('groupId', $groupId);

        $route = $request->route();
        if ($route instanceof Route && in_array('groupId', $route->parameterNames(), true)) {
            $route->setParameter('groupId', $groupId);
        }

        $request->attributes->set(self::CLAIMS_ATTRIBUTE, $claims);
    }
}
