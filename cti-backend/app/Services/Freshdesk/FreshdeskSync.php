<?php

declare(strict_types=1);

namespace App\Services\Freshdesk;

use Illuminate\Support\Facades\Log;

/**
 * Giữ 3 bảng bản sao Freshdesk khớp với Freshdesk (ADR-0020).
 *
 * - syncTicketChanges: Ticket cả tài khoản thay đổi từ mốc lần trước (GET /tickets?updated_since, order_by=updated_at asc).
 *   Đóng / Resolved thì xóa khỏi bảng, mở / mới / đổi tiêu đề thì cập nhật. Thường 1 lệnh mỗi phút.
 * - syncRemovedTickets: Ticket bị xóa / đánh spam (filter=deleted / spam) - danh sách thường không trả các Ticket này.
 * - syncContactChanges: Contact thay đổi (_updated_since) để giữ bảng số điện thoại -> Contact.
 * - backfillRequester: nạp lần đầu toàn bộ Ticket của một khách (theo trang, mới nhất trước), nạp dần ở nền.
 * - preloadOpenTickets: nạp sẵn mọi Ticket đang mở của tài khoản (tìm kiếm theo trạng thái, chia khoảng ngày tạo).
 *
 * Lần đầu chạy, các mốc bắt đầu từ thời điểm hiện tại: dữ liệu cũ do nạp dần / nạp sẵn đảm nhận.
 */
final class FreshdeskSync
{
    public const PAGE_SIZE = 100;

    /** Freshdesk chặn đọc quá trang 300 của API danh sách ("You cannot access tickets beyond the 300th page") */
    public const LIST_MAX_PAGES = 300;

    /** Mỗi lần hỏi lùi mốc lại để không sót bản ghi cập nhật cùng giây / lệch giờ giữa hai hệ thống */
    public const OVERLAP_SECONDS = 120;

    public const SCOPE_TICKETS = 'tickets';

    public const SCOPE_DELETED = 'tickets_deleted';

    public const SCOPE_SPAM = 'tickets_spam';

    public const SCOPE_CONTACTS = 'contacts';

    public const SCOPE_PRELOAD = 'preload';

    public const REQUESTER_PREFIX = 'requester:';

    private const SEARCH_PAGE_SIZE = 30;

    private const SEARCH_MAX_PAGES = 10;

    private const SEARCH_MAX_RESULTS = self::SEARCH_PAGE_SIZE * self::SEARCH_MAX_PAGES;

    /** Trạng thái đang mở khi tài khoản không trả danh sách trạng thái (Open, Pending) */
    private const DEFAULT_OPEN_STATUSES = [2, 3];

    public function __construct(private readonly int $tenantId, private readonly FreshdeskApi $api) {}

    public static function requesterScope(int|string $requesterId): string
    {
        return self::REQUESTER_PREFIX.(int) $requesterId;
    }

    /** Đã có đủ Ticket đang mở của khách trong bảng (nạp sẵn toàn tài khoản xong, hoặc khách đã nạp xong) */
    public function isRequesterComplete(int|string $requesterId): bool
    {
        $preload = FreshdeskMirror::state($this->tenantId, self::SCOPE_PRELOAD);
        if ($preload && $preload->status === 'done') {
            return true;
        }
        $state = FreshdeskMirror::state($this->tenantId, self::requesterScope($requesterId));

        return $state !== null && $state->status === 'done';
    }

    /**
     * Ticket thay đổi từ mốc lần trước (filter null) hoặc Ticket bị xóa / spam (filter deleted | spam)
     *
     * @return int số Ticket đã xử lý
     */
    public function syncTicketChanges(?string $filter = null, bool $background = true): int
    {
        $scope = match ($filter) {
            'deleted' => self::SCOPE_DELETED,
            'spam' => self::SCOPE_SPAM,
            default => self::SCOPE_TICKETS,
        };

        return $this->syncByCursor($scope, '/api/v2/tickets', 'updated_since', $filter === null ? [] : ['filter' => $filter], $background,
            function (array $ticket) use ($filter): void {
                if ($filter === null) {
                    FreshdeskMirror::applyTicket($this->tenantId, $ticket);
                } else {
                    FreshdeskMirror::removeTicket($this->tenantId, $ticket['id']);
                }
            }, ['order_by' => 'updated_at', 'order_type' => 'asc']);
    }

    /** @return int số Contact đã xử lý */
    public function syncContactChanges(bool $background = true): int
    {
        return $this->syncByCursor(self::SCOPE_CONTACTS, '/api/v2/contacts', '_updated_since', [], $background,
            fn (array $contact) => FreshdeskMirror::applyContact($this->tenantId, $contact), []);
    }

    /**
     * Đọc theo mốc updated_at; mốc chỉ tiến tới bản ghi đã xử lý xong nên dừng giữa chừng (hết ngân sách) không sót.
     * Danh sách Contact không sắp xếp theo updated_at: chỉ lưu mốc khi đọc xong mọi trang.
     *
     * @param  array<string, scalar>  $extraQuery
     * @param  array<string, scalar>  $orderQuery  rỗng = API không sắp xếp theo updated_at
     */
    private function syncByCursor(string $scope, string $path, string $sinceParam, array $extraQuery, bool $background, callable $apply, array $orderQuery): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $state = FreshdeskMirror::state($this->tenantId, $scope);
        if ($state === null || $state->cursor_updated_at === null) {
            FreshdeskMirror::saveState($this->tenantId, $scope, ['cursor_updated_at' => $now, 'status' => 'idle', 'last_run_at' => $now, 'last_success_at' => $now]);

            return 0;
        }

        $since = gmdate('Y-m-d\TH:i:s\Z', strtotime($state->cursor_updated_at.' UTC') - self::OVERLAP_SECONDS);
        $isOrdered = $orderQuery !== [];
        $cursor = $state->cursor_updated_at;
        $processed = 0;
        $page = 1;
        $error = null;
        try {
            while ($page <= self::LIST_MAX_PAGES) {
                $items = $this->items($this->api->get($path, array_merge([$sinceParam => $since, 'per_page' => self::PAGE_SIZE, 'page' => $page], $orderQuery, $extraQuery), $background));
                foreach ($items as $item) {
                    $apply($item);
                    $processed++;
                    $updated = FreshdeskMirror::utc($item['updated_at'] ?? null);
                    if ($isOrdered && $updated !== null && $updated > $cursor) {
                        $cursor = $updated;
                    }
                }
                if (count($items) < self::PAGE_SIZE) {
                    // Đọc hết: danh sách không sắp xếp thì mốc mới là lúc bắt đầu lần đọc này
                    if (! $isOrdered) {
                        $cursor = $now;
                    }
                    break;
                }
                $page++;
            }
        } catch (FreshdeskBudgetExhausted|FreshdeskRateLimited $e) {
            $error = $e->getMessage();
        }

        $values = [
            'cursor_updated_at' => $cursor,
            'status' => $error === null ? 'idle' : 'running',
            'last_run_at' => $now,
            'last_error' => $error,
            'items_synced' => (int) ($state->items_synced ?? 0) + $processed,
        ];
        if ($error === null) {
            $values['last_success_at'] = $now;
        }
        FreshdeskMirror::saveState($this->tenantId, $scope, $values);

        return $processed;
    }

    /**
     * Nạp toàn bộ Ticket của một khách, mới nhất trước, tiếp tục từ trang đã dừng
     *
     * @return array{done: bool, pages: int}
     */
    public function backfillRequester(int|string $requesterId, int $maxPages, bool $background): array
    {
        $scope = self::requesterScope($requesterId);
        $state = FreshdeskMirror::state($this->tenantId, $scope);
        $page = (int) ($state->next_page ?? 1) ?: 1;
        $now = gmdate('Y-m-d H:i:s');
        $read = 0;
        $loaded = 0;
        $done = false;
        $error = null;
        try {
            while ($read < $maxPages) {
                $items = $this->items($this->api->get('/api/v2/tickets', [
                    'requester_id' => (int) $requesterId,
                    'updated_since' => '2000-01-01T00:00:00Z',
                    'per_page' => self::PAGE_SIZE,
                    'page' => $page,
                    'order_by' => 'created_at',
                    'order_type' => 'desc',
                ], $background));
                $read++;
                $loaded += count($items);
                foreach ($items as $ticket) {
                    FreshdeskMirror::applyTicket($this->tenantId, $ticket);
                }
                if (count($items) < self::PAGE_SIZE || $page >= self::LIST_MAX_PAGES) {
                    $done = true;
                    if ($page >= self::LIST_MAX_PAGES && count($items) >= self::PAGE_SIZE) {
                        $error = 'Khách có hơn '.(self::LIST_MAX_PAGES * self::PAGE_SIZE).' Ticket: Freshdesk không cho đọc quá trang '.self::LIST_MAX_PAGES;
                    }
                    break;
                }
                $page++;
            }
        } catch (FreshdeskBudgetExhausted|FreshdeskRateLimited $e) {
            $error = $e->getMessage();
        }

        FreshdeskMirror::saveState($this->tenantId, $scope, [
            'status' => $done ? 'done' : 'running',
            'next_page' => $done ? null : $page,
            'last_run_at' => $now,
            'last_success_at' => $done ? $now : ($state->last_success_at ?? null),
            'last_error' => $error,
            'items_synced' => (int) ($state->items_synced ?? 0) + $loaded,
        ]);

        return ['done' => $done, 'pages' => $read];
    }

    /** Nạp tiếp các khách đang nạp dở, trong ngân sách của tác vụ nền */
    public function continueBackfills(): int
    {
        $count = 0;
        foreach (FreshdeskMirror::runningStates($this->tenantId, self::REQUESTER_PREFIX) as $state) {
            $requesterId = substr((string) $state->scope, strlen(self::REQUESTER_PREFIX));
            $result = $this->backfillRequester($requesterId, self::LIST_MAX_PAGES, true);
            $count++;
            if (! $result['done']) {
                break; // hết ngân sách phút này
            }
        }

        return $count;
    }

    /**
     * Nạp sẵn mọi Ticket đang mở của tài khoản: tìm kiếm theo trạng thái mở, chia khoảng ngày tạo sao cho mỗi khoảng
     * không quá 300 kết quả (giới hạn của API tìm kiếm). Chạy nền theo ngân sách; hết ngân sách thì gọi $waitForBudget.
     *
     * @param  callable(string): void  $log
     * @param  callable(): void  $waitForBudget
     * @return array{tickets: int, ranges: int, overflow_days: list<string>}
     */
    public function preloadOpenTickets(string $sinceDate, callable $log, callable $waitForBudget): array
    {
        $statusQuery = '('.implode(' OR ', array_map(static fn (int $s) => "status:{$s}", $this->openStatuses($waitForBudget))).')';
        $queue = [[$sinceDate, gmdate('Y-m-d', time() + 86400)]];
        $tickets = 0;
        $ranges = 0;
        $overflow = [];
        FreshdeskMirror::saveState($this->tenantId, self::SCOPE_PRELOAD, ['status' => 'running', 'last_run_at' => gmdate('Y-m-d H:i:s'), 'last_error' => null]);

        while ($queue !== []) {
            [$from, $to] = array_shift($queue);
            $query = "{$statusQuery} AND created_at:>'{$from}' AND created_at:<'{$to}'";
            $first = $this->searchPage($query, 1, $waitForBudget);
            $total = (int) ($first['total'] ?? 0);
            if ($total > self::SEARCH_MAX_RESULTS && $from !== $to) {
                // Quá 300 kết quả: chia đôi khoảng ngày (Freshdesk tính cả hai biên ngày)
                $mid = gmdate('Y-m-d', (int) ((strtotime($from.' UTC') + strtotime($to.' UTC')) / 2));
                $mid = $mid >= $to ? $from : $mid;
                $queue[] = [$from, $mid];
                $queue[] = [gmdate('Y-m-d', strtotime($mid.' UTC') + 86400), $to];
                continue;
            }
            if ($total > self::SEARCH_MAX_RESULTS) {
                $overflow[] = $from;
            }
            $ranges++;
            $results = $first['results'] ?? [];
            for ($page = 2; count($results) < min($total, self::SEARCH_MAX_RESULTS) && $page <= self::SEARCH_MAX_PAGES; $page++) {
                $results = array_merge($results, $this->searchPage($query, $page, $waitForBudget)['results'] ?? []);
            }
            foreach ($results as $ticket) {
                FreshdeskMirror::applyTicket($this->tenantId, $ticket);
                $tickets++;
            }
            $log("{$from} → {$to}: {$total} Ticket đang mở");
        }

        // Có ngày quá 300 Ticket mở: chưa chắc đủ, khách của ngày đó vẫn được nạp dần khi gọi vào
        FreshdeskMirror::saveState($this->tenantId, self::SCOPE_PRELOAD, [
            'status' => $overflow === [] ? 'done' : 'partial',
            'last_success_at' => gmdate('Y-m-d H:i:s'),
            'last_error' => $overflow === [] ? null : 'Ngày quá '.self::SEARCH_MAX_RESULTS.' Ticket mở (chưa nạp đủ): '.implode(', ', $overflow),
            'items_synced' => $tickets,
        ]);

        return ['tickets' => $tickets, 'ranges' => $ranges, 'overflow_days' => $overflow];
    }

    /**
     * Trạng thái được coi là đang mở: mọi trạng thái của tài khoản trừ Resolved / Closed
     *
     * @return list<int>
     */
    private function openStatuses(callable $waitForBudget): array
    {
        $fields = $this->withBudget(fn () => $this->api->get('/api/v2/ticket_fields', ['type' => 'default_status'], true), $waitForBudget)->json();
        $statuses = [];
        foreach (is_array($fields) ? $fields : [] as $field) {
            if (($field['name'] ?? '') === 'status' && is_array($field['choices'] ?? null)) {
                foreach (array_keys($field['choices']) as $id) {
                    if (! in_array((int) $id, FreshdeskMirror::CLOSED_STATUSES, true)) {
                        $statuses[] = (int) $id;
                    }
                }
            }
        }

        return $statuses !== [] ? $statuses : self::DEFAULT_OPEN_STATUSES;
    }

    /**
     * @return array<string, mixed>
     */
    private function searchPage(string $query, int $page, callable $waitForBudget): array
    {
        $json = $this->withBudget(fn () => $this->api->get('/api/v2/search/tickets', ['query' => '"'.$query.'"', 'page' => $page], true), $waitForBudget)->json();

        return is_array($json) ? $json : [];
    }

    private function withBudget(callable $call, callable $waitForBudget): mixed
    {
        while (true) {
            try {
                return $call();
            } catch (FreshdeskBudgetExhausted|FreshdeskRateLimited $e) {
                Log::info('[FreshdeskSync] Nạp sẵn tạm dừng: '.$e->getMessage());
                $waitForBudget();
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(\Illuminate\Http\Client\Response $response): array
    {
        $json = $response->json();
        if (! is_array($json) || ! array_is_list($json)) {
            throw new FreshdeskLookupFailed(502, 'Freshdesk trả dữ liệu không phải danh sách.');
        }

        return $json;
    }
}
