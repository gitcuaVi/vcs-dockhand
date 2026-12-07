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
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kiểm tra access token CTI và khoá tenant theo token:
 * secret/groupId client gửi lên (body, query, header X-Secret, tham số URL) đều bị ghi đè
 * bằng giá trị lấy từ DB theo groupId trong token.
 */
final class CtiAuth
{
    use RespondsWithCtiError;

    public const CLAIMS_ATTRIBUTE = 'cti_claims';

    public const TENANT_ROUTE_PARAMS = ['secret', 'groupId'];

    /** Header riêng mang token CTI cho route Mitek jwt.auth (header Authorization đã chứa token Mitek). */
    public const CTI_TOKEN_HEADER = 'X-CTI-Authorization';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return $next($request);
        }

        $token = $this->bearerToken($request);
        if ($token === null) {
            return $this->rejectOrPass($request, $next, 401, 'Thiếu token xác thực CTI.');
        }

        try {
            $claims = CtiAuthConfig::tokenService()->verify($token, CtiTokenService::TYPE_ACCESS);
            $secret = $this->tenantSecret((int) $claims['gid']);
        } catch (CtiAuthException $e) {
            return $this->rejectOrPass($request, $next, $e->getHttpStatus(), $e->getMessage());
        }

        $this->bindTenant($request, $claims, $secret);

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

    private function tenantSecret(int $groupId): string
    {
        $secret = Cache::remember(
            'cti_auth:group_secret:'.$groupId,
            CtiAuthConfig::cacheSeconds(),
            static fn () => Group::query()->where('id', $groupId)->value('secret'),
        );
        if (empty($secret)) {
            throw new CtiAuthException('Tenant của token không tồn tại.', 401);
        }

        return (string) $secret;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function bindTenant(Request $request, array $claims, string $secret): void
    {
        $groupId = (int) $claims['gid'];
        $request->merge(['secret' => $secret, 'groupId' => $groupId]);
        $request->query->set('secret', $secret);
        $request->query->set('groupId', $groupId);
        $request->headers->set('X-Secret', $secret);

        $route = $request->route();
        if ($route !== null && ! is_string($route)) {
            $values = ['secret' => $secret, 'groupId' => $groupId];
            foreach (self::TENANT_ROUTE_PARAMS as $name) {
                if (in_array($name, $route->parameterNames(), true)) {
                    $route->setParameter($name, $values[$name]);
                }
            }
        }

        $request->attributes->set(self::CLAIMS_ATTRIBUTE, $claims);
    }
}
