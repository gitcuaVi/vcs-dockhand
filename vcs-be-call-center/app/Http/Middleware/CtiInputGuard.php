<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\RespondsWithCtiError;
use App\Services\CtiAuth\CtiInputRules;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chặn tham số sai định dạng và gỡ bỏ Freshdesk API key do client tự gửi lên
 * (backend chỉ dùng key trong DB).
 */
final class CtiInputGuard
{
    use RespondsWithCtiError;

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $routeParams = ($route !== null && ! is_string($route)) ? $route->parameters() : [];
        $input = [...$routeParams, ...$request->all()];

        $violation = CtiInputRules::firstViolation($input, (array) config('cti_auth.allowed_custom_domains', []));
        if ($violation !== null) {
            return $this->rejectOrPass($request, $next, 400, "Tham số '{$violation}' không hợp lệ.");
        }

        $this->removeClientCredentials($request);

        return $next($request);
    }

    private function removeClientCredentials(Request $request): void
    {
        foreach (CtiInputRules::CLIENT_CREDENTIAL_KEYS as $key) {
            $request->query->remove($key);
            $request->request->remove($key);
            if ($request->isJson()) {
                $request->json()->remove($key);
            }
        }
    }
}
