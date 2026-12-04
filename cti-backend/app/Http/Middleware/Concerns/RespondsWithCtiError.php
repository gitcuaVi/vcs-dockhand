<?php

declare(strict_types=1);

namespace App\Http\Middleware\Concerns;

use App\Services\CtiAuth\CtiAuthConfig;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Trả lỗi JSON thống nhất cho các middleware CTI. Khi CTI_AUTH_ENFORCE=false (rollback),
 * request vẫn được cho qua và chỉ ghi cảnh báo để theo dõi.
 */
trait RespondsWithCtiError
{
    protected function ctiError(int $status, string $message): JsonResponse
    {
        return response()->json(['code' => $status, 'message' => $message], $status);
    }

    protected function rejectOrPass(Request $request, Closure $next, int $status, string $message): Response
    {
        if (! CtiAuthConfig::isEnforced()) {
            Log::warning('[CtiAuth] (không chặn) '.$message, ['path' => $request->path(), 'status' => $status]);

            return $next($request);
        }

        return $this->ctiError($status, $message);
    }
}
