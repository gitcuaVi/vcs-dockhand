<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Trạng thái thử lại Private Note ghi âm (finding T9, review DH01 vòng 2).
 *
 * - Note lỗi lúc tạo / gán Ticket: markPending() lưu trạng thái "pending" và dữ liệu cần để dựng lại Note.
 * - Lệnh calls:retry-recording-notes thử lại tối đa MAX_RETRIES lần, giãn cách theo RetrySchedule::DELAYS_SECONDS.
 * - Hết lượt vẫn lỗi: trạng thái "failed", ghi ERROR một lần để xử lý tay.
 * - Chỉ dòng được markPending() mới có trạng thái, nên dữ liệu cũ không bao giờ bị ghi Note bù.
 *
 * Mọi hàm ghi trạng thái không ném lỗi và bỏ qua khi chưa có cột (chưa chạy migration): luồng gán Ticket của Agent
 * không được hỏng vì việc theo dõi này.
 */
final class RecordingNoteRetry
{
    public const TABLE = 'call_ticket_associations';

    public const STATUS_PENDING = 'pending';

    public const STATUS_CREATED = 'created';

    public const STATUS_FAILED = 'failed';

    /** Số lần thử lại sau lần tạo Note đầu tiên bị lỗi (lịch chung: RetrySchedule) */
    public const MAX_RETRIES = RetrySchedule::MAX_RETRIES;

    /** Số dòng tối đa được kích hoạt lại trong một lần gọi rearmFailed (chống bấm nhầm hàng loạt) */
    public const REARM_LIMIT = 20;

    /** Số Note xử lý tối đa mỗi lượt chạy của lệnh */
    public const BATCH_LIMIT = 5;

    /** Thời gian giữ chỗ một dòng đang được xử lý, để hai tiến trình không cùng tạo Note */
    public const CLAIM_SECONDS = 300;

    /** Dữ liệu của yêu cầu gán Ticket mà Note cần để dựng lại nội dung */
    private const PAYLOAD_FIELDS = [
        'note_body', 'direction', 'agent_name', 'agent_extension', 'customer_phone',
        'duration_seconds', 'call_start_time', 'call_time', 'is_unanswered', 'recording_url',
    ];

    private const ERROR_MAX_LENGTH = 250;

    public static function columnsExist(): bool
    {
        try {
            return Schema::hasColumn(self::TABLE, 'recording_note_status');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Đánh dấu Note của cuộc gọi chưa tạo được, chờ lệnh thử lại.
     * Đã "pending" từ trước (Agent bấm lại) thì giữ số lần đã thử, chỉ cập nhật dữ liệu dựng Note.
     */
    public static function markPending(string $uniqueId, Request $request, ?int $tenantId = null): void
    {
        try {
            if (! self::columnsExist()) {
                return;
            }
            $row = self::findRow($uniqueId, $tenantId);
            if ($row === null || empty($row->ticket_id)) {
                return;
            }
            $payload = self::payloadOf($request, (int) ($row->tenant_id ?? 0));
            $alreadyPending = ($row->recording_note_status ?? null) === self::STATUS_PENDING;
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'recording_note_status' => self::STATUS_PENDING,
                'recording_note_attempts' => $alreadyPending ? (int) $row->recording_note_attempts : 0,
                'recording_note_next_at' => self::nextAt(0),
                'recording_note_payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'recording_note_error' => null,
            ]);
        } catch (Throwable $e) {
            Log::warning("[RecordingNoteRetry] Không đánh dấu được Note chờ thử lại cho cuộc gọi {$uniqueId}: ".PhoneMask::scrub($e->getMessage()));
        }
    }

    /** Note đã tạo được (lần đầu hoặc thử lại): xóa trạng thái chờ nếu có */
    public static function markCreated(string $uniqueId, ?int $tenantId = null): void
    {
        try {
            if (! self::columnsExist()) {
                return;
            }
            $row = self::findRow($uniqueId, $tenantId);
            if ($row === null || ! in_array($row->recording_note_status ?? null, [self::STATUS_PENDING, self::STATUS_FAILED], true)) {
                return;
            }
            self::finish((int) $row->id);
        } catch (Throwable $e) {
            Log::warning("[RecordingNoteRetry] Không xóa được trạng thái Note của cuộc gọi {$uniqueId}: ".$e->getMessage());
        }
    }

    /**
     * Các dòng đến lượt thử lại: đang "pending", còn lượt, có Ticket, chưa có Note, đã tới giờ
     *
     * @return array<int, object>
     */
    public static function due(int $now, int $limit = self::BATCH_LIMIT): array
    {
        return DB::table(self::TABLE)
            ->where('recording_note_status', self::STATUS_PENDING)
            ->where('recording_note_attempts', '<', self::MAX_RETRIES)
            ->where(static function ($query) use ($now): void {
                $query->whereNull('recording_note_next_at')->orWhere('recording_note_next_at', '<=', date('Y-m-d H:i:s', $now));
            })
            ->orderBy('recording_note_next_at')
            ->limit($limit)
            ->get()
            ->all();
    }

    /**
     * Giữ chỗ dòng trước khi gọi Freshdesk: true nếu tiến trình này là bên giữ được (so sánh số lần thử để loại tiến trình khác)
     */
    public static function claim(object $row, int $now): bool
    {
        return DB::table(self::TABLE)
            ->where('id', $row->id)
            ->where('recording_note_status', self::STATUS_PENDING)
            ->where('recording_note_attempts', (int) $row->recording_note_attempts)
            ->where(static function ($query) use ($now): void {
                $query->whereNull('recording_note_next_at')->orWhere('recording_note_next_at', '<=', date('Y-m-d H:i:s', $now));
            })
            ->update(['recording_note_next_at' => date('Y-m-d H:i:s', $now + self::CLAIM_SECONDS)]) === 1;
    }

    /** Thử lại thành công: lưu mã Note, xóa dữ liệu dựng Note */
    public static function recordCreated(object $row, string $noteId): void
    {
        DB::table(self::TABLE)->where('id', $row->id)->update([
            'freshdesk_note_id' => $noteId,
            'recording_note_status' => self::STATUS_CREATED,
            'recording_note_next_at' => null,
            'recording_note_payload' => null,
            'recording_note_error' => null,
        ]);
    }

    /** Freshdesk đang giới hạn (429): hoãn tới hết thời gian chờ, KHÔNG tính vào số lần thử */
    public static function recordRateLimited(object $row, int $waitSeconds, int $now): void
    {
        $wait = RetrySchedule::rateLimitWait($waitSeconds);
        DB::table(self::TABLE)->where('id', $row->id)->update([
            'recording_note_next_at' => date('Y-m-d H:i:s', $now + $wait),
            'recording_note_error' => 'Freshdesk giới hạn số lệnh gọi (429)',
        ]);
    }

    /**
     * Một lần thử lỗi thật: tăng số lần, hẹn lần sau; đủ MAX_RETRIES thì chuyển "failed".
     *
     * @return bool true nếu đã hết lượt
     */
    public static function recordFailure(object $row, string $detail, int $now): bool
    {
        $attempts = (int) $row->recording_note_attempts + 1;
        $exhausted = $attempts >= self::MAX_RETRIES;
        DB::table(self::TABLE)->where('id', $row->id)->update([
            'recording_note_status' => $exhausted ? self::STATUS_FAILED : self::STATUS_PENDING,
            'recording_note_attempts' => $attempts,
            'recording_note_next_at' => $exhausted ? null : self::nextAt($attempts, $now),
            'recording_note_error' => mb_substr($detail, 0, self::ERROR_MAX_LENGTH),
        ]);

        return $exhausted;
    }

    /**
     * Kích hoạt lại Note đã hết lượt (failed) của một Ticket: đặt về "pending", đủ 6 lần thử lại mới, đến giờ ngay.
     * Không gọi Freshdesk ở đây: cron calls:retry-recording-notes xử lý ở lượt kế tiếp, nên mọi rào của cron
     * (giới hạn mỗi lượt, giữ chỗ từng dòng, hoãn khi Freshdesk giới hạn) vẫn áp dụng. Giữ nguyên dữ liệu dựng Note.
     *
     * Chỉ dòng của đúng tenant và đúng Ticket; dòng đang chờ (pending) được báo lại, không bị đặt lại số lần đã thử.
     * Quá REARM_LIMIT dòng khớp thì không đổi dòng nào (too_many) để người gọi thu hẹp bằng call_uniqueid.
     *
     * @return array{available: bool, too_many: bool, rearmed: array<int, string>, already_pending: array<int, string>}
     */
    public static function rearmFailed(int $tenantId, string $ticketId, ?string $callUniqueId = null, ?int $now = null): array
    {
        $result = ['available' => self::columnsExist(), 'too_many' => false, 'rearmed' => [], 'already_pending' => []];
        if (! $result['available']) {
            return $result;
        }

        $query = DB::table(self::TABLE)
            ->where('tenant_id', $tenantId)
            ->where('ticket_id', $ticketId)
            ->whereIn('recording_note_status', [self::STATUS_PENDING, self::STATUS_FAILED]);
        if ($callUniqueId !== null) {
            $query->where('call_uniqueid', $callUniqueId);
        }
        $rows = $query->orderBy('id')->limit(self::REARM_LIMIT + 1)->get(['id', 'call_uniqueid', 'recording_note_status']);

        if ($rows->count() > self::REARM_LIMIT) {
            $result['too_many'] = true;

            return $result;
        }

        $failedIds = [];
        foreach ($rows as $row) {
            if ($row->recording_note_status === self::STATUS_FAILED) {
                $failedIds[] = (int) $row->id;
                $result['rearmed'][] = (string) $row->call_uniqueid;
            } else {
                $result['already_pending'][] = (string) $row->call_uniqueid;
            }
        }
        if ($failedIds !== []) {
            DB::table(self::TABLE)->whereIn('id', $failedIds)->where('recording_note_status', self::STATUS_FAILED)->update([
                'recording_note_status' => self::STATUS_PENDING,
                'recording_note_attempts' => 0,
                'recording_note_next_at' => date('Y-m-d H:i:s', $now ?? time()),
                'recording_note_error' => null,
            ]);
        }

        return $result;
    }

    /** Dòng không còn cần thử (Ticket đã gỡ / Note đã có từ đường khác): bỏ trạng thái chờ */
    public static function finish(int $rowId): void
    {
        DB::table(self::TABLE)->where('id', $rowId)->update([
            'recording_note_status' => self::STATUS_CREATED,
            'recording_note_next_at' => null,
            'recording_note_payload' => null,
            'recording_note_error' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function payloadFromRow(object $row): array
    {
        $payload = json_decode((string) ($row->recording_note_payload ?? ''), true);

        return is_array($payload) ? $payload : [];
    }

    /** Giờ thử lại sau $attemptsDone lần đã thử (0 = ngay sau lần tạo đầu tiên bị lỗi) */
    private static function nextAt(int $attemptsDone, ?int $now = null): string
    {
        return RetrySchedule::nextAt($attemptsDone, $now ?? time());
    }

    private static function findRow(string $uniqueId, ?int $tenantId): ?object
    {
        $query = DB::table(self::TABLE)->where('call_uniqueid', $uniqueId);
        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        return $query->first();
    }

    /**
     * @return array<string, mixed>
     */
    private static function payloadOf(Request $request, int $tenantId): array
    {
        $payload = [];
        foreach (self::PAYLOAD_FIELDS as $field) {
            $value = $request->input($field);
            if (is_scalar($value) && $value !== '') {
                $payload[$field] = $value;
            }
        }
        $payload['groupId'] = $tenantId;

        return $payload;
    }
}
