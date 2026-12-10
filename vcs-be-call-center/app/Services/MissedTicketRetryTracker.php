<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Thử lại tạo Ticket cuộc gọi nhỡ khi Freshdesk lỗi và ghi log cảnh báo riêng (kênh missed_ticket_alerts).
 *
 * - Lần đầu lỗi: ghi WARNING "lần 1/6", lệnh calls:sync-missed-tickets thử lại sau.
 * - Thử lại tối đa MAX_RETRIES lần, mỗi lần cách lần trước ít nhất RETRY_INTERVAL_SECONDS (~25 phút cho 5 lần).
 * - Thử lại được: ghi INFO "đã tạo được Ticket #X sau N lần".
 * - Hết lượt: ghi ERROR "CẦN TẠO TICKET THỦ CÔNG" một lần duy nhất.
 * - Chỉ xét cuộc nhỡ trong LOOKBACK_SECONDS gần nhất (không thử lại hàng loạt cuộc cũ).
 *
 * Số lần thử lưu cache (mất khi tạo lại container): khi đó cuộc đang dở được tính lại từ lần 1, không bị bỏ sót.
 */
final class MissedTicketRetryTracker
{
    public const MAX_RETRIES = 5;

    public const RETRY_INTERVAL_SECONDS = 300;

    public const LOOKBACK_SECONDS = 7200;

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
     * Đến lượt thử lại chưa: còn lượt và đã cách lần trước đủ khoảng chờ
     */
    public static function isDue(int $attempts, int $lastAttemptTs, int $now): bool
    {
        return $attempts < self::maxAttempts() && ($now - $lastAttemptTs) >= self::RETRY_INTERVAL_SECONDS;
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
     * Ghi nhận 1 lần tạo Ticket lỗi; hết lượt thì cảnh báo cần xử lý tay (1 lần)
     *
     * @param  array  $call  call_uniqueid, customer_phone, call_time, queue
     * @param  int  $previousAttempts  số lần đã thử trước lần này (cuộc mới = 0)
     */
    public function recordFailure(array $call, int $previousAttempts, string $detail, int $now): void
    {
        $callId = (string) $call['call_uniqueid'];
        $attempts = $previousAttempts + 1;
        $alerted = $this->state($callId, $now)['alerted'];
        $context = self::context($call, $attempts, $detail);

        if (self::isExhausted($attempts)) {
            if (! $alerted) {
                self::logManualAlert($callId, $attempts, $context);
            }
            $alerted = true;
        } else {
            $next = date('H:i', $now + self::RETRY_INTERVAL_SECONDS);
            Log::channel(self::LOG_CHANNEL)->warning(
                "Tạo Ticket cuộc nhỡ {$callId} lỗi (lần {$attempts}/".self::maxAttempts()."), thử lại sau {$next}",
                $context
            );
        }

        Cache::put(self::CACHE_PREFIX.$callId, ['attempts' => $attempts, 'last' => $now, 'alerted' => $alerted], self::CACHE_TTL_SECONDS);
    }

    /**
     * Thử lại thành công (đã có Ticket / được gộp / không còn cần Ticket): ghi INFO và xóa trạng thái
     */
    public function recordRecovered(array $call, int $previousAttempts, ?string $ticketId): void
    {
        $callId = (string) $call['call_uniqueid'];
        $context = self::context($call, $previousAttempts + 1, '');
        $ticketText = $ticketId ? "Ticket #{$ticketId}" : 'xử lý xong (không cần Ticket mới)';
        Log::channel(self::LOG_CHANNEL)->info("Cuộc nhỡ {$callId} đã {$ticketText} ở lần thử thứ ".($previousAttempts + 1), $context);
        Cache::forget(self::CACHE_PREFIX.$callId);
    }

    /**
     * Cuộc đã hết lượt nhưng chưa cảnh báo (vd: trạng thái cũ trước khi có cảnh báo): cảnh báo 1 lần
     */
    public function markExhaustedAlert(array $call, int $attempts, int $lastAttemptTs): void
    {
        $callId = (string) $call['call_uniqueid'];
        if ($this->state($callId, $lastAttemptTs)['alerted']) {
            return;
        }
        self::logManualAlert($callId, $attempts, self::context($call, $attempts, ''));
        Cache::put(self::CACHE_PREFIX.$callId, ['attempts' => $attempts, 'last' => $lastAttemptTs, 'alerted' => true], self::CACHE_TTL_SECONDS);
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

        Log::channel(self::LOG_CHANNEL)->error(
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

        Log::channel(self::LOG_CHANNEL)->error(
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
        Log::channel(self::LOG_CHANNEL)->error(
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
