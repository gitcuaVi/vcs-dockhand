<?php

declare(strict_types=1);

namespace App\Services\Freshdesk;

use Illuminate\Support\Facades\DB;

/**
 * Đọc / ghi 3 bảng bản sao Freshdesk (migration 2026_11_30_000001, ADR-0020):
 * - cti_fd_open_tickets: chỉ Ticket đang mở; Ticket Resolved / Closed / xóa / spam thì xóa dòng.
 * - cti_fd_contact_phones: mỗi số điện thoại của Contact một dòng (phone, mobile, other_phone_numbers).
 * - cti_fd_sync_state: mốc đồng bộ và tiến độ nạp dần theo scope.
 * Thời gian lưu theo UTC như Freshdesk trả.
 */
final class FreshdeskMirror
{
    /** Mã trạng thái hệ thống của Freshdesk: 4 = Resolved, 5 = Closed */
    public const CLOSED_STATUSES = [4, 5];

    private const TICKETS = 'cti_fd_open_tickets';

    private const PHONES = 'cti_fd_contact_phones';

    private const STATE = 'cti_fd_sync_state';

    private const SUBJECT_MAX = 255;

    /** Khóa so khớp số: chỉ chữ số, 84xxx đổi về 0xxx để 0365…, 84365…, +84365… là một */
    public static function phoneKey(?string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $phone);
        if (str_starts_with($digits, '0084')) {
            $digits = '0'.substr($digits, 4);
        } elseif (str_starts_with($digits, '84') && strlen($digits) >= 10) {
            $digits = '0'.substr($digits, 2);
        }

        return strlen($digits) > 20 ? '' : $digits;
    }

    /** ISO 8601 của Freshdesk -> Y-m-d H:i:s (UTC); null nếu rỗng / sai */
    public static function utc(?string $iso): ?string
    {
        $ts = $iso ? strtotime($iso) : false;

        return $ts ? gmdate('Y-m-d H:i:s', $ts) : null;
    }

    public static function isOpen(array $ticket): bool
    {
        $status = (int) ($ticket['status'] ?? 0);

        return $status > 0 && ! in_array($status, self::CLOSED_STATUSES, true)
            && empty($ticket['deleted']) && empty($ticket['spam']);
    }

    /**
     * Ghi một Ticket Freshdesk: đang mở thì thêm / cập nhật, còn lại thì xóa khỏi bảng
     *
     * @param  array<string, mixed>  $ticket  đối tượng Ticket của Freshdesk (danh sách, chi tiết, kết quả tạo)
     */
    public static function applyTicket(int $tenantId, array $ticket): void
    {
        if (empty($ticket['id'])) {
            return;
        }
        if (! self::isOpen($ticket) || empty($ticket['requester_id'])) {
            self::removeTicket($tenantId, $ticket['id']);

            return;
        }
        $nullableInt = static fn ($v): ?int => ($v === null || $v === '') ? null : (int) $v;
        DB::table(self::TICKETS)->upsert([[
            'tenant_id' => $tenantId,
            'ticket_id' => (int) $ticket['id'],
            'requester_id' => (int) $ticket['requester_id'],
            'subject' => mb_substr((string) ($ticket['subject'] ?? ''), 0, self::SUBJECT_MAX),
            'status' => (int) $ticket['status'],
            'priority' => $nullableInt($ticket['priority'] ?? null),
            'source' => $nullableInt($ticket['source'] ?? null),
            'type' => isset($ticket['type']) ? mb_substr((string) $ticket['type'], 0, 100) : null,
            'group_id' => $nullableInt($ticket['group_id'] ?? null),
            'responder_id' => $nullableInt($ticket['responder_id'] ?? null),
            'company_id' => $nullableInt($ticket['company_id'] ?? null),
            'due_by' => self::utc($ticket['due_by'] ?? null),
            'fd_created_at' => self::utc($ticket['created_at'] ?? null),
            'fd_updated_at' => self::utc($ticket['updated_at'] ?? null),
            'synced_at' => gmdate('Y-m-d H:i:s'),
        ]], ['tenant_id', 'ticket_id'], [
            'requester_id', 'subject', 'status', 'priority', 'source', 'type', 'group_id', 'responder_id',
            'company_id', 'due_by', 'fd_created_at', 'fd_updated_at', 'synced_at',
        ]);
    }

    public static function removeTicket(int $tenantId, int|string $ticketId): void
    {
        DB::table(self::TICKETS)->where('tenant_id', $tenantId)->where('ticket_id', (int) $ticketId)->delete();
    }

    /**
     * Ticket đang mở của khách, mới nhất trước
     *
     * @return list<object>
     */
    public static function openTicketsFor(int $tenantId, int|string $requesterId): array
    {
        return DB::table(self::TICKETS)->where('tenant_id', $tenantId)->where('requester_id', (int) $requesterId)
            ->orderByDesc('fd_created_at')->orderByDesc('ticket_id')->get()->all();
    }

    /**
     * Ghi lại toàn bộ số điện thoại của một Contact
     *
     * @param  array<string, mixed>  $contact  đối tượng Contact của Freshdesk
     */
    public static function applyContact(int $tenantId, array $contact): void
    {
        if (empty($contact['id'])) {
            return;
        }
        $contactId = (int) $contact['id'];
        $numbers = [['phone', $contact['phone'] ?? null], ['mobile', $contact['mobile'] ?? null]];
        foreach ((array) ($contact['other_phone_numbers'] ?? []) as $other) {
            $numbers[] = ['other', is_array($other) ? ($other['value'] ?? null) : $other];
        }
        $rows = [];
        $now = gmdate('Y-m-d H:i:s');
        foreach ($numbers as [$source, $number]) {
            $key = self::phoneKey(is_scalar($number) ? (string) $number : '');
            if ($key === '' || isset($rows[$key])) {
                continue;
            }
            $rows[$key] = [
                'tenant_id' => $tenantId, 'contact_id' => $contactId, 'phone_key' => $key, 'phone_source' => $source,
                'contact_name' => mb_substr((string) ($contact['name'] ?? ''), 0, 255),
                'fd_updated_at' => self::utc($contact['updated_at'] ?? null), 'synced_at' => $now,
            ];
        }
        DB::transaction(function () use ($tenantId, $contactId, $rows): void {
            DB::table(self::PHONES)->where('tenant_id', $tenantId)->where('contact_id', $contactId)->delete();
            if ($rows !== []) {
                DB::table(self::PHONES)->insert(array_values($rows));
            }
        });
    }

    /**
     * Contact có số này (Contact cập nhật gần nhất trước); nhiều Contact trùng số thì trả đủ để nơi gọi chọn
     *
     * @return list<object>
     */
    public static function contactsForPhone(int $tenantId, string $phoneKey): array
    {
        if ($phoneKey === '') {
            return [];
        }

        return DB::table(self::PHONES)->where('tenant_id', $tenantId)->where('phone_key', $phoneKey)
            ->orderByDesc('fd_updated_at')->orderByDesc('contact_id')->get()->all();
    }

    public static function state(int $tenantId, string $scope): ?object
    {
        return DB::table(self::STATE)->where('tenant_id', $tenantId)->where('scope', $scope)->first();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function saveState(int $tenantId, string $scope, array $values): void
    {
        DB::table(self::STATE)->upsert(
            [array_merge(['tenant_id' => $tenantId, 'scope' => $scope], $values)],
            ['tenant_id', 'scope'],
            array_keys($values)
        );
    }

    /**
     * Scope đang nạp dở, theo tiền tố (vd. "requester:")
     *
     * @return list<object>
     */
    public static function runningStates(int $tenantId, string $scopePrefix): array
    {
        return DB::table(self::STATE)->where('tenant_id', $tenantId)->where('status', 'running')
            ->where('scope', 'like', $scopePrefix.'%')->orderBy('last_run_at')->get()->all();
    }
}
