<?php

declare(strict_types=1);

namespace App\Services\Freshdesk;

use RuntimeException;

/** Tra cứu Freshdesk lỗi (không phải 429): status là mã HTTP trả về cho Softphone */
final class FreshdeskLookupFailed extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
