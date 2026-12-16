<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Thử lại tạo Ticket cuộc gọi nhỡ khi Freshdesk lỗi và ghi log cảnh báo riêng (kênh missed_ticket_alerts).
 *
 * - Lần đầu lỗi: ghi WARNING "lần 1/7", lệnh calls:sync-missed-tickets thử lại sau.
 * - Thử lại tối đa MAX_RETRIES lần, giãn cách tăng dần theo RetrySchedule (cùng lịch với Private Note ghi âm).
 * - Freshdesk đang giới hạn (429): hoãn tới hết thời gian chờ, không tính vào số lần thử.
 * - Thử lại được: ghi INFO "đã tạo được Ticket #X sau N lần".
 * - Hết lượt: ghi ERROR "CẦN TẠO TICKET THỦ CÔNG" một lần duy nhất.
 * - Chỉ xét cuộc nhỡ trong LOOKBACK_SECONDS gần nhất (không thử lại hàng loạt cuộc cũ).
 *
 * Trạng thái lưu ở các cột missed_ticket_* của call_ticket_associations nên không mất khi tạo lại container
 * và xem được bằng lệnh calls:retry-status. Chưa chạy migration (chưa có cột) thì dùng cache như trước: mất khi tạo lại
 * container, khi đó cuộc đang dở được tính lại từ lần 1, không bị bỏ sót.
 */
final class MissedTicketRetryTracker
{
    public const MAX_RETRIES = RetrySchedule::MAX_RETRIES;

    public const LOOKBACK_SECONDS = 7200;

    public const TABLE = 'call_ticket_associations';

    public const STATUS_PENDING = 'pending';

    public const STATUS_CREATED = 'created';

    public const STATUS_FAILED = 'failed';

    private const ERROR_MAX_LENGTH = 250;

    public const LOG_CHANNEL = 'missed_ticket_alerts';

    private const CACHE_PREFIX = 'missed_ticket_retry:';

    private const CACHE_TTL_SECONDS = 10800;

    private const TENANT_GUARD_CACHE_PREFIX = 'missed_ticket_tenant_guard:';

    private const TENANT_UNRESOLVED_CACHE_PREFIX = 'missed_ticket_tenant_unresolved:';

    /** Tổng số lần được tạo (lần đầu + số lần thử lại) */
    public static function maxAttempts(): int
    {
        return 1 + self::MAX_RETRIES;
    }

    /**
     * Đến lượt thử lại chưa: còn lượt và đã cách lần trước đủ khoảng chờ theo lịch (RetrySchedule)
     */
    public static function isDue(int $attempts, int $lastAttemptTs, int $now): bool
    {
        return $attempts < self::maxAttempts() && ($now - $lastAttemptTs) >= RetrySchedule::delayAfter($attempts - 1);
    }

    /** Đã có các cột missed_ticket_* chưa (chưa chạy migration thì dùng cache) */
    public static function columnsExist(): bool
    {
        try {
            return Schema::hasColumn(self::TABLE, 'missed_ticket_status');
        } catch (Throwable) {
            return false;
        }
    }

    public static function isExhausted(int $attempts): bool
    {
        return $attempts >= self::maxAttempts();
    }

    /**
     * Trạng thái thử lại của cuộc gọi; chưa có (cache mất / cuộc lỗi từ webhook) thì coi như đã thử 1 lần lúc $fallbackLastTs
     *
     * @return array{attempts: int, last: int, alerted: bool}
     */
    public function state(string $callId, int $fallbackLastTs): array
    {
        $state = Cache::get(self::CACHE_PREFIX.$callId);
        if (is_array($state) && isset($state['attempts'], $state['last'])) {
            return ['attempts' => (int) $state['attempts'], 'last' => (int) $state['last'], 'alerted' => ! empty($state['alerted'])];
        }

        return ['attempts' => 1, 'last' => $fallbackLastTs, 'alerted' => false];
    }

    /**
     * Trạng thái thử lại của một dòng call_ticket_associations: đọc cột missed_ticket_* nếu dòng đã được đánh dấu,
     * chưa thì như state() (cache / dòng lỗi từ trước khi có cột: coi như đã thử 1 lần lúc $fallbackLastTs).
     * "last" suy ra từ giờ hẹn để isDue() dùng chung một công thức.
     *
     * @return array{attempts: int, last: int, alerted: bool}
     */
    public function stateOfRow(object $row, int $fallbackLastTs): array
    {
        if (! isset($row->missed_ticket_status)) {
            return $this->state((string) $row->call_uniqueid, $fallbackLastTs);
        }

        $attempts = (int) ($row->missed_ticket_attempts ?? 0);
        $nextTs = empty($row->missed_ticket_next_at) ? 0 : (int) strtotime((string) $row->missed_ticket_next_at);

        return [
            'attempts' => $attempts,
            'last' => $nextTs > 0 ? $nextTs - RetrySchedule::delayAfter(max($attempts, 1) - 1) : $fallbackLastTs,
            'alerted' => $row->missed_ticket_status === self::STATUS_FAILED,
        ];
    }

    /**
     * Ghi nhận 1 lần tạo Ticket lỗi; hết lượt thì cảnh báo cần xử lý tay (1 lần)
     *
     * Freshdesk giới hạn (429, $retryAfter > 0) ở một lần THỬ LẠI: hoãn tới hết thời gian chờ và không tính lần thử.
     * Lỗi 429 ở lần tạo đầu vẫn tính là lần thứ 1 (chưa có Ticket nào), nhưng lần sau chờ ít nhất bằng Retry-After.
     *
     * @param  array  $call  call_uniqueid, customer_phone, call_time, queue (và tenant_id / process_tenant nếu có)
     * @param  int  $previousAttempts  số lần đã thử trước lần này (cuộc mới = 0)
     * @param  int  $retryAfter  giây Freshdesk yêu cầu chờ khi trả 429, 0 nếu không phải 429
     */
    public function recordFailure(array $call, int $previousAttempts, string $detail, int $now, int $retryAfter = 0): void
    {
        $callId = (string) $call['call_uniqueid'];

        if ($retryAfter > 0 && $previousAttempts >= 1) {
            $this->recordRateLimited($call, $previousAttempts, $detail, $now, $retryAfter);

            return;
        }

        $attempts = $previousAttempts + 1;
        $alerted = $this->isAlerted($call, $now);
        $context = self::context($call, $attempts, $detail);
        $nextTs = null;

        if (self::isExhausted($attempts)) {
            if (! $alerted) {
                self::logManualAlert($callId, $attempts, $context);
            }
            $alerted = true;
        } else {
            $wait = max(RetrySchedule::delayAfter($attempts - 1), $retryAfter > 0 ? RetrySchedule::rateLimitWait($retryAfter) : 0);
            $nextTs = $now + $wait;
            self::alert(
                'warning',
                "Tạo Ticket cuộc nhỡ {$callId} lỗi (lần {$attempts}/".self::maxAttempts().'), thử lại sau '.date('H:i', $nextTs),
                $context
            );
        }

        $this->store($call, $attempts, $nextTs, $alerted ? self::STATUS_FAILED : self::STATUS_PENDING, $detail, $now);
    }

    /**
     * Thử lại thành công (đã có Ticket / được gộp / không còn cần Ticket): ghi INFO và xóa trạng thái
     */
    public function recordRecovered(array $call, int $previousAttempts, ?string $ticketId): void
    {
        $callId = (string) $call['call_uniqueid'];
        $context = self::context($call, $previousAttempts + 1, '');
        $ticketText = $ticketId ? "Ticket #{$ticketId}" : 'xử lý xong (không cần Ticket mới)';
        self::alert('info', "Cuộc nhỡ {$callId} đã {$ticketText} ở lần thử thứ ".($previousAttempts + 1), $context);
        Cache::forget(self::CACHE_PREFIX.$callId);
        $this->updateRow($call, [
            'missed_ticket_status' => self::STATUS_CREATED,
            'missed_ticket_next_at' => null,
            'missed_ticket_error' => null,
        ], onlyMarked: true);
    }

    /**
     * Cuộc đã hết lượt nhưng chưa cảnh báo (vd: trạng thái cũ trước khi có cảnh báo): cảnh báo 1 lần
     */
    public function markExhaustedAlert(array $call, int $attempts, int $lastAttemptTs): void
    {
        $callId = (string) $call['call_uniqueid'];
        if ($this->isAlerted($call, $lastAttemptTs)) {
            return;
        }
        self::logManualAlert($callId, $attempts, self::context($call, $attempts, ''));
        $this->store($call, $attempts, null, self::STATUS_FAILED, '', $lastAttemptTs);
    }

    /**
     * Ghi vào kênh log cảnh báo (missed_ticket_alerts). Kênh không ghi được (ví dụ thư mục logs/alerts không có quyền ghi)
     * KHÔNG được làm hỏng luồng thử lại: lỗi ghi log chỉ chuyển sang log mặc định, trạng thái thử lại vẫn được lưu.
     *
     * @param  'info'|'warning'|'error'  $level
     * @param  array<string, mixed>  $context
     */
    private static function alert(string $level, string $message, array $context = []): void
    {
        try {
            Log::channel(self::LOG_CHANNEL)->{$level}($message, $context);
        } catch (Throwable $e) {
            try {
                Log::error('[MissedTicketRetryTracker] KHÔNG GHI ĐƯỢC log cảnh báo ('.self::LOG_CHANNEL.'): '.$e->getMessage().' | '.$message, $context);
            } catch (Throwable) {
                // Log mặc định cũng hỏng thì bỏ qua: việc thử lại quan trọng hơn bản ghi log
            }
        }
    }

    /** Freshdesk đang giới hạn: hoãn lần thử lại tới hết thời gian chờ, giữ nguyên số lần đã thử */
    private function recordRateLimited(array $call, int $attempts, string $detail, int $now, int $retryAfter): void
    {
        $callId = (string) $call['call_uniqueid'];
        $wait = RetrySchedule::rateLimitWait($retryAfter);
        self::alert(
            'info',
            "Freshdesk đang giới hạn, hoãn thử lại Ticket cuộc nhỡ {$callId} {$wait} giây (không tính lần thử)",
            self::context($call, $attempts, $detail)
        );
        $this->store($call, $attempts, $now + $wait, self::STATUS_PENDING, $detail, $now);
    }

    /** Cuộc đã được cảnh báo "cần tạo Ticket thủ công" chưa */
    private function isAlerted(array $call, int $fallbackTs): bool
    {
        if (self::columnsExist()) {
            $row = $this->rowQuery($call)->first(['missed_ticket_status']);
            if ($row !== null && $row->missed_ticket_status !== null) {
                return $row->missed_ticket_status === self::STATUS_FAILED;
            }
        }

        return $this->state((string) $call['call_uniqueid'], $fallbackTs)['alerted'];
    }

    /**
     * Lưu trạng thái sau một lần lỗi / hoãn: vào DB nếu có cột, không thì cache.
     * Cache không có giờ hẹn nên lưu "last" = giờ hẹn trừ khoảng chờ của lần này, để isDue() dùng chung công thức.
     */
    private function store(array $call, int $attempts, ?int $nextTs, string $status, string $detail, int $now): void
    {
        if (self::columnsExist()) {
            $values = [
                'missed_ticket_status' => $status,
                'missed_ticket_attempts' => $attempts,
                'missed_ticket_next_at' => $nextTs === null ? null : date('Y-m-d H:i:s', $nextTs),
            ];
            if ($detail !== '') {
                $values['missed_ticket_error'] = mb_substr($detail, 0, self::ERROR_MAX_LENGTH);
            }
            $this->updateRow($call, $values);

            return;
        }

        $last = $nextTs === null ? $now : $nextTs - RetrySchedule::delayAfter(max($attempts, 1) - 1);
        Cache::put(
            self::CACHE_PREFIX.$call['call_uniqueid'],
            ['attempts' => $attempts, 'last' => $last, 'alerted' => $status === self::STATUS_FAILED],
            self::CACHE_TTL_SECONDS
        );
    }

    /**
     * Cập nhật dòng liên kết của cuộc nhỡ. Không bao giờ ném lỗi: việc theo dõi không được làm hỏng luồng tạo Ticket.
     *
     * @param  array<string, mixed>  $values
     * @param  bool  $onlyMarked  chỉ dòng đã được đánh dấu (missed_ticket_status không rỗng)
     */
    private function updateRow(array $call, array $values, bool $onlyMarked = false): void
    {
        try {
            if (! self::columnsExist()) {
                return;
            }
            $query = $this->rowQuery($call);
            if ($onlyMarked) {
                $query->whereNotNull('missed_ticket_status');
            }
            $query->update($values);
        } catch (Throwable $e) {
            Log::warning("[MissedTicketRetryTracker] Không lưu được trạng thái thử lại cuộc nhỡ {$call['call_uniqueid']}: ".$e->getMessage());
        }
    }

    /** Dòng liên kết của cuộc nhỡ; có tenant (đa tenant hoặc dòng thử lại) thì chỉ dòng của tenant đó */
    private function rowQuery(array $call): \Illuminate\Database\Query\Builder
    {
        $query = DB::table(self::TABLE)->where('call_uniqueid', (string) $call['call_uniqueid']);
        $tenantId = (int) ($call['process_tenant'] ?? $call['tenant_id'] ?? 0);
        if ($tenantId > 0) {
            $query->where('tenant_id', $tenantId);
        }

        return $query;
    }

    /**
     * Có từ 2 tenant dùng hàng đợi: cron chưa chọn được Freshdesk theo tenant nên không tự tạo Ticket (finding N4).
     * Cảnh báo ERROR một lần cho mỗi cuộc, không ghi số khách.
     *
     * @param  array  $call  call_uniqueid, call_time, queue
     */
    public function alertMultiTenantUnsupported(array $call, int $tenantCount): void
    {
        $callId = (string) $call['call_uniqueid'];
        if (! Cache::add(self::TENANT_GUARD_CACHE_PREFIX.$callId, 1, self::CACHE_TTL_SECONDS)) {
            return;
        }

        self::alert(
            'error',
            "CHƯA HỖ TRỢ ĐA TENANT: cuộc nhỡ {$callId} không được tự tạo Ticket vì hệ thống có {$tenantCount} tenant dùng hàng đợi, cần tạo Ticket thủ công",
            array_filter([
                'ma_cuoc_goi' => $callId,
                'gio_goi' => (string) ($call['call_time'] ?? ''),
                'hang_doi' => (string) ($call['queue'] ?? ''),
            ], fn ($v) => $v !== '')
        );
    }

    /**
     * Nhiều tenant dùng hàng đợi nhưng số hàng đợi của cuộc nhỡ không khớp đúng 1 tenant: không tự tạo Ticket (finding N4).
     * Cảnh báo ERROR một lần cho mỗi cuộc, không ghi số khách.
     *
     * @param  array  $call  call_uniqueid, call_time, queue
     */
    public function alertTenantUnresolved(array $call): void
    {
        $callId = (string) $call['call_uniqueid'];
        if (! Cache::add(self::TENANT_UNRESOLVED_CACHE_PREFIX.$callId, 1, self::CACHE_TTL_SECONDS)) {
            return;
        }

        self::alert(
            'error',
            "KHÔNG XÁC ĐỊNH ĐƯỢC TENANT: cuộc nhỡ {$callId} (hàng đợi ".((string) ($call['queue'] ?? '?')).') không khớp đúng một tenant, không tự tạo Ticket, cần tạo Ticket thủ công hoặc sửa cấu hình hàng đợi / hotline của tenant',
            array_filter([
                'ma_cuoc_goi' => $callId,
                'gio_goi' => (string) ($call['call_time'] ?? ''),
                'hang_doi' => (string) ($call['queue'] ?? ''),
            ], fn ($v) => $v !== '')
        );
    }

    private static function logManualAlert(string $callId, int $attempts, array $context): void
    {
        $phone = $context['so_khach'] ?? '?';
        $time = $context['gio_goi'] ?? '?';
        // Số đã che (context): số đầy đủ xem ở màn Lịch sử theo mã cuộc gọi (bản ghi liên kết vẫn lưu số khách)
        $hint = PhoneMask::enabled() ? ' (số đầy đủ xem ở màn Lịch sử theo mã cuộc gọi)' : '';
        self::alert(
            'error',
            "CẦN TẠO TICKET THỦ CÔNG: cuộc nhỡ {$callId} số {$phone} lúc {$time} đã thử {$attempts} lần không tạo được Ticket Freshdesk{$hint}",
            $context
        );
    }

    private static function context(array $call, int $attempts, string $detail): array
    {
        return array_filter([
            'ma_cuoc_goi' => (string) ($call['call_uniqueid'] ?? ''),
            'so_khach' => PhoneMask::mask((string) ($call['customer_phone'] ?? '')),
            'gio_goi' => (string) ($call['call_time'] ?? ''),
            'hang_doi' => (string) ($call['queue'] ?? ''),
            'lan_thu' => $attempts,
            'loi' => $detail,
        ], fn ($v) => $v !== '' && $v !== null);
    }
}
