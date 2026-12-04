<?php

declare(strict_types=1);

namespace App\Services\Freshdesk;

use RuntimeException;

/** Freshdesk trả 429 (hoặc đang trong thời gian chờ của lần 429 trước): chờ retryAfter giây rồi mới gọi lại */
final class FreshdeskRateLimited extends RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct("HTTP 429 — vượt hạn mức gọi API của tài khoản Freshdesk, thử lại sau {$retryAfter} giây");
    }
}
