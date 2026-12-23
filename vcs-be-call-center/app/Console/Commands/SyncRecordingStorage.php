<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\RecordingConverter;
use App\Services\RecordingStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Kho ghi âm là S3: thư mục trên máy chủ app chỉ là nơi làm việc tạm.
 * - File chưa có trên kho (lần đẩy trước lỗi): đẩy lại.
 * - File kho đã có đủ và quá local_keep_days ngày: xóa bản trên máy chủ. Chưa chắc kho có file thì giữ lại.
 *   Bình thường bản này đã bị xóa ngay khi dùng xong (RecordingStorage::discardLocalCopyAfterUse), lệnh dọn phần còn sót.
 * - File đã quá thời hạn lưu mà kho không còn: xóa, không đẩy lại (nếu không link cũ sẽ sống lại).
 * Kho là thư mục local thì không làm gì.
 */
final class SyncRecordingStorage extends Command
{
    protected $signature = 'cti:recordings-sync';

    protected $description = 'Đẩy lại file ghi âm chưa lên kho S3 và xóa bản trên máy chủ khi kho đã có';

    private const SECONDS_PER_DAY = 86400;

    /** File vừa tạo có thể đang được dùng để đính kèm Note hoặc trả cho trình duyệt */
    private const MIN_AGE_SECONDS = 600;

    public function handle(RecordingStorage $storage, RecordingConverter $converter): int
    {
        if ($storage->isLocal()) {
            return self::SUCCESS;
        }
        $removeBefore = time() - max($storage->localKeepDays() * self::SECONDS_PER_DAY, self::MIN_AGE_SECONDS);
        $pushed = $removed = $failed = 0;

        foreach (glob($converter->getStorageDir().DIRECTORY_SEPARATOR.'recording-*.ogg') ?: [] as $path) {
            $name = basename($path);
            try {
                if (! $storage->isStored($name, $path)) {
                    if ($storage->isExpired($name)) {
                        unlink($path);
                        $removed++;

                        continue;
                    }
                    $storage->publish($path, $name);
                    if (! $storage->isStored($name, $path)) {
                        $failed++;

                        continue;
                    }
                    $pushed++;
                }
                if (filemtime($path) < $removeBefore && unlink($path)) {
                    $removed++;
                }
            } catch (Throwable $e) {
                $failed++;
                Log::error("[SyncRecordingStorage] {$name}: ".$e->getMessage());
            }
        }

        $summary = "Đẩy lại: {$pushed}, xóa bản trên máy chủ: {$removed}, lỗi: {$failed}";
        $this->info($summary);
        if ($pushed + $removed + $failed > 0) {
            Log::info("[SyncRecordingStorage] {$summary}");
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
