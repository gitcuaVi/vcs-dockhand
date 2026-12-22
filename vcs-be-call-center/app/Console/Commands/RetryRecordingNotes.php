<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Http\Controllers\Managers\CallTicketController;
use App\Services\PhoneMask;
use App\Services\RecordingNoteRetry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Thử lại Private Note ghi âm đã lỗi (finding T9, review DH01 vòng 2). Lịch: mỗi phút (routes/console.php).
 *
 * - Chỉ xét dòng mà luồng gán / tạo Ticket đã đánh dấu "pending" (RecordingNoteRetry::markPending); dữ liệu cũ không bị đụng.
 * - Tối đa RecordingNoteRetry::MAX_RETRIES lần thử lại, giãn cách tăng dần; hết lượt thì "failed" và ghi ERROR một lần.
 * - Freshdesk đang giới hạn (429): hoãn tới hết thời gian chờ, không tính vào số lần thử.
 * - Mỗi lượt xử lý tối đa BATCH_LIMIT Note; việc này dùng chung hạn mức Freshdesk với thao tác của Agent.
 */
final class RetryRecordingNotes extends Command
{
    protected $signature = 'calls:retry-recording-notes';

    protected $description = 'Thử lại Private Note ghi âm đã lỗi khi gán Ticket (tối đa 6 lần)';

    public function handle(): int
    {
        if (! RecordingNoteRetry::columnsExist()) {
            $this->warn('[RetryRecordingNotes] Chưa có cột theo dõi Note (chưa chạy migration), bỏ qua.');

            return self::SUCCESS;
        }

        $controller = app(CallTicketController::class);
        $now = time();
        $rows = RecordingNoteRetry::due($now);
        if ($rows === []) {
            return self::SUCCESS;
        }

        $created = 0;
        foreach ($rows as $row) {
            if (! RecordingNoteRetry::claim($row, $now)) {
                continue; // tiến trình khác đang xử lý dòng này
            }
            if ($this->retryRow($controller, $row, $now)) {
                $created++;
            }
        }
        $this->info('[RetryRecordingNotes] Đã tạo lại '.$created.'/'.count($rows).' Note.');

        return self::SUCCESS;
    }

    private function retryRow(CallTicketController $controller, object $row, int $now): bool
    {
        $callId = (string) $row->call_uniqueid;
        if (! empty($row->freshdesk_note_id) || empty($row->ticket_id)) {
            // Note đã có từ đường khác, hoặc Ticket đã bị gỡ khỏi cuộc gọi: không còn gì để ghi
            RecordingNoteRetry::finish((int) $row->id);

            return false;
        }

        try {
            $result = $controller->retryRecordingNote(
                (string) $row->ticket_id,
                $callId,
                RecordingNoteRetry::payloadFromRow($row),
                (int) ($row->tenant_id ?? 0)
            );
        } catch (Throwable $e) {
            return $this->failure($row, 'Lỗi hệ thống: '.PhoneMask::scrub($e->getMessage()), $now);
        }

        if ($result['note_id'] !== null) {
            RecordingNoteRetry::recordCreated($row, $result['note_id']);
            Log::info("[RetryRecordingNotes] Đã tạo Note cho cuộc gọi {$callId}, Ticket #{$row->ticket_id}, sau ".((int) $row->recording_note_attempts + 1).' lần thử lại');

            return true;
        }
        if ($result['rate_limited_for'] > 0) {
            RecordingNoteRetry::recordRateLimited($row, $result['rate_limited_for'], $now);
            Log::info("[RetryRecordingNotes] Freshdesk đang giới hạn, hoãn {$result['rate_limited_for']}s (cuộc gọi {$callId})");

            return false;
        }

        return $this->failure($row, 'Freshdesk không nhận Note (xem log [CallTicket])', $now);
    }

    private function failure(object $row, string $detail, int $now): bool
    {
        $callId = (string) $row->call_uniqueid;
        $exhausted = RecordingNoteRetry::recordFailure($row, $detail, $now);
        $attempt = (int) $row->recording_note_attempts + 1;
        if ($exhausted) {
            Log::error("[RetryRecordingNotes] CẦN GHI NOTE THỦ CÔNG: cuộc gọi {$callId}, Ticket #{$row->ticket_id} đã thử lại {$attempt} lần không tạo được Private Note ghi âm");
        } else {
            Log::warning("[RetryRecordingNotes] Chưa tạo được Note cuộc gọi {$callId} (lần thử lại {$attempt}/".RecordingNoteRetry::MAX_RETRIES.'): '.$detail);
        }

        return false;
    }
}
