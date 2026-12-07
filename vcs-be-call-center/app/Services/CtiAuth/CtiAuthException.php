<?php

declare(strict_types=1);

namespace App\Services\CtiAuth;

use RuntimeException;
use Throwable;

/**
 * Lỗi xác thực/cấu hình CTI mang theo HTTP status để middleware/controller trả về đúng mã.
 */
class CtiAuthException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $httpStatus = 401,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }
}
