<?php

declare(strict_types=1);

namespace App\Services\Freshdesk;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Tra Contact + Ticket đang mở của khách theo số điện thoại cho Softphone và tab Lịch sử (ADR-0020).
 *
 * Đọc từ bản sao trong DB (cti_fd_contact_phones, cti_fd_open_tickets), do FreshdeskSync giữ khớp Freshdesk mỗi phút:
 * - Số đã biết + khách đã nạp đủ Ticket: 0 lệnh Freshdesk, dưới 0,1 giây, kể cả khách có hàng nghìn Ticket.
 * - Số chưa biết: 1 lệnh search gộp mọi dạng số (phone OR mobile), số chưa có thêm 1 lệnh lọc chính xác.
 * - Khách chưa nạp Ticket: đọc ngay 1 trang mới nhất để Agent thấy liền, phần còn lại nạp dần ở nền (loading_more).
 * Trước v0.4.9 mỗi lần tra đọc lại toàn bộ Ticket từ Freshdesk: số thử có 2.519 Ticket mở tốn ~27 lệnh, 31 giây.
 */
final class CustomerTicketLookup
{
    /** Lần đầu gặp khách: số trang Ticket đọc ngay (mới nhất trước), phần còn lại nạp ở nền */
    private const FIRST_PAGES = 1;

    private const STATUS_NAMES_TTL_SECONDS = 86400;

    private const LOCK_SECONDS = 30;

    private const LOCK_WAIT_SECONDS = 20;

    private const MIN_DIGITS = 6;

    private const MAX_DIGITS = 15;

    /**
     * Các dạng số dùng để tìm Contact: số gốc, chỉ chữ số, dạng 0xxx / 84xxx / +84xxx và dạng "+84" + số gốc app cũ từng thử.
     *
     * @return list<string>
     */
    public static function phoneVariants(string $phone): array
    {
        $raw = trim($phone);
        $digits = (string) preg_replace('/\D+/', '', $raw);
        if (strlen($digits) < self::MIN_DIGITS || strlen($digits) > self::MAX_DIGITS) {
            return [];
        }
        $variants = [$digits];
        if (preg_match('/^[0-9+ .()-]+$/', $raw) === 1) {
            $variants[] = $raw;
        }
        if (str_starts_with($digits, '0')) {
            $national = substr($digits, 1);
            array_push($variants, '84'.$national, '+84'.$national);
        } elseif (str_starts_with($digits, '84') && strlen($digits) >= 10) {
            $national = substr($digits, 2);
            array_push($variants, '0'.$national, '+84'.$national);
        }
        $variants[] = '+84'.$digits;

        return array_values(array_unique($variants));
    }

    /**
     * @param  bool  $force  nút Tải lại: hỏi Freshdesk các Ticket vừa thay đổi trước khi đọc DB
     * @return array{contact: array{id: string, name: string}|null, tickets: list<array{id: string, subject: string, status_code: int, status: string, created_at: ?string}>, loading_more: bool, truncated: bool, cached: bool, fetched_at: int}
     *
     * @throws FreshdeskRateLimited
     * @throws FreshdeskLookupFailed
     */
    public function lookup(int $tenantId, FreshdeskApi $api, string $phone, bool $force = false): array
    {
        $calledFreshdesk = false;
        $contact = $this->resolveContact($tenantId, $api, $phone, $calledFreshdesk);
        if ($contact === null) {
            return ['contact' => null, 'tickets' => [], 'loading_more' => false, 'truncated' => false, 'cached' => ! $calledFreshdesk, 'fetched_at' => time()];
        }

        $sync = new FreshdeskSync($tenantId, $api);
        if ($force) {
            $sync->syncTicketChanges(null, false);
            $calledFreshdesk = true;
        }
        $complete = $sync->isRequesterComplete($contact['id']);
        if (! $complete && FreshdeskMirror::state($tenantId, FreshdeskSync::requesterScope($contact['id'])) === null) {
            // Khách chưa từng nạp: đọc ngay trang mới nhất (khóa theo khách để nhiều Agent cùng đổ chuông chỉ đọc 1 lần)
            $this->withLock("fd:first-page:{$tenantId}:{$contact['id']}", function () use ($sync, $tenantId, $contact, &$calledFreshdesk): void {
                if (FreshdeskMirror::state($tenantId, FreshdeskSync::requesterScope($contact['id'])) === null) {
                    $sync->backfillRequester($contact['id'], self::FIRST_PAGES, false);
                    $calledFreshdesk = true;
                }
            });
            $complete = $sync->isRequesterComplete($contact['id']);
        }

        $statusNames = $this->statusNames($api);

        return [
            'contact' => $contact,
            'tickets' => array_map(static fn (object $t): array => [
                'id' => (string) $t->ticket_id,
                'subject' => $t->subject !== '' ? (string) $t->subject : 'Ticket #'.$t->ticket_id,
                'status_code' => (int) $t->status,
                // Trạng thái chưa có trong danh sách đã nạp thì hiện đúng mã, không đoán tên
                'status' => $statusNames[(string) $t->status] ?? ('Trạng thái #'.$t->status),
                'created_at' => $t->fd_created_at !== null ? gmdate('Y-m-d\TH:i:s\Z', strtotime($t->fd_created_at.' UTC')) : null,
            ], FreshdeskMirror::openTicketsFor($tenantId, $contact['id'])),
            'loading_more' => ! $complete,
            'truncated' => false,
            'cached' => ! $calledFreshdesk,
            'fetched_at' => time(),
        ];
    }

    /**
     * Contact theo số: bảng số điện thoại trước (0 lệnh), chưa có thì tìm trên Freshdesk rồi lưu lại
     *
     * @return array{id: string, name: string}|null
     */
    private function resolveContact(int $tenantId, FreshdeskApi $api, string $phone, bool &$calledFreshdesk): ?array
    {
        $key = FreshdeskMirror::phoneKey($phone);
        $known = FreshdeskMirror::contactsForPhone($tenantId, $key);
        if ($known !== []) {
            return ['id' => (string) $known[0]->contact_id, 'name' => (string) $known[0]->contact_name];
        }

        $found = null;
        $this->withLock("fd:contact-search:{$tenantId}:{$key}", function () use ($tenantId, $api, $phone, $key, &$found, &$calledFreshdesk): void {
            $known = FreshdeskMirror::contactsForPhone($tenantId, $key);
            if ($known !== []) {
                $found = ['id' => $known[0]->contact_id, 'name' => $known[0]->contact_name];

                return;
            }
            $calledFreshdesk = true;
            $contact = $this->searchContact($api, $phone);
            if ($contact !== null) {
                FreshdeskMirror::applyContact($tenantId, $contact);
                $found = ['id' => $contact['id'], 'name' => $contact['name'] ?? ''];
            }
        });

        return $found === null ? null : ['id' => (string) $found['id'], 'name' => (string) $found['name']];
    }

    /**
     * 1 lệnh search gộp mọi dạng số; không thấy thì 1 lệnh lọc chính xác (Contact vừa tạo chưa vào kết quả search)
     *
     * @return array<string, mixed>|null
     */
    private function searchContact(FreshdeskApi $api, string $phone): ?array
    {
        $clauses = [];
        foreach (self::phoneVariants($phone) as $v) {
            $clauses[] = "phone:'{$v}'";
            $clauses[] = "mobile:'{$v}'";
        }
        $found = $api->get('/api/v2/search/contacts', ['query' => '"'.implode(' OR ', $clauses).'"'])->json('results.0');
        if (is_array($found) && isset($found['id'])) {
            return $found;
        }
        $digits = (string) preg_replace('/\D+/', '', $phone);
        $exact = $api->get('/api/v2/contacts', ['phone' => $digits])->json('0');

        return is_array($exact) && isset($exact['id']) ? $exact : null;
    }

    /**
     * Tên trạng thái Ticket (nhãn phía Agent), lưu 1 ngày theo domain
     *
     * @return array<string, string>
     */
    private function statusNames(FreshdeskApi $api): array
    {
        $key = 'fd:ticket-status-names:'.$api->domain();
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $fields = $api->get('/api/v2/ticket_fields', ['type' => 'default_status'])->json();
        $names = [];
        foreach (is_array($fields) ? $fields : [] as $field) {
            if (($field['name'] ?? '') !== 'status' || ! is_array($field['choices'] ?? null)) {
                continue;
            }
            foreach ($field['choices'] as $id => $labels) {
                $names[(string) $id] = is_array($labels) ? (string) ($labels[0] ?? $id) : (string) $labels;
            }
        }
        if ($names !== []) {
            Cache::put($key, $names, self::STATUS_NAMES_TTL_SECONDS);
        }

        return $names;
    }

    private function withLock(string $key, callable $callback): void
    {
        try {
            Cache::lock($key, self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, $callback);
        } catch (LockTimeoutException) {
            throw new FreshdeskLookupFailed(503, 'Đang có lượt tra cứu khác cho số này chưa xong, vui lòng thử lại.');
        }
    }
}
