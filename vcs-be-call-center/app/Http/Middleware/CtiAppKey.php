<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\RespondsWithCtiError;
use App\Services\CtiAuth\CtiAuthException;
use App\Services\CtiAuth\TenantAppKeys;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Khoá route login CTI: chỉ request đi qua Freshdesk invokeTemplate mới mang đúng
 * header X-CTI-App-Key (lấy từ secure iparam, trình duyệt không đọc được).
 * Luôn chặn, kể cả khi CTI_AUTH_ENFORCE=false, vì route này cấp token và mật khẩu SIP.
 */
final class CtiAppKey
{
    use RespondsWithCtiError;

    public const HEADER = 'X-CTI-App-Key';

    /** Kết quả TenantAppKeys::resolve() của request: tenant được phép đăng nhập (finding A1) */
    public const TENANT_ATTRIBUTE = 'cti_app_key_tenant';

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $resolved = TenantAppKeys::resolve((string) $request->header(self::HEADER, ''));
        } catch (CtiAuthException $e) {
            return $this->ctiError($e->getHttpStatus(), $e->getMessage());
        }

        if ($resolved === null) {
            return $this->ctiError(401, 'Ứng dụng không được phép gọi API này.');
        }
        $request->attributes->set(self::TENANT_ATTRIBUTE, $resolved);

        return $next($request);
    }
}
