<?php

declare(strict_types=1);

namespace App\Services\Freshdesk;

use RuntimeException;

/** Tác vụ nền đã dùng hết ngân sách lệnh Freshdesk của phút này: dừng, phút sau chạy tiếp */
final class FreshdeskBudgetExhausted extends RuntimeException {}
