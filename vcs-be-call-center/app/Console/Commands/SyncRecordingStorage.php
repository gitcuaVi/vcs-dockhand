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
 * Kho là thư mục local thì không làm gì.
 */
final class SyncRecordingStorage extends Command
{
    protected $signature = 'cti:recordings-sync';

    protected $description = 'Đẩy lại file ghi âm chưa lên kho S3 và xóa bản trên máy chủ khi kho đã có';

    private const SECONDS_PER_DAY = 86400;

    public function handle(RecordingStorage $storage, RecordingConverter $converter): int
    {
        if ($storage->isLocal()) {
            return self::SUCCESS;
        }
        $keepDays = max(0, (int) config('filesystems.disks.'.RecordingStorage::DISK.'.local_keep_days', 1));
        $removeBefore = time() - $keepDays * self::SECONDS_PER_DAY;
        $pushed = $removed = $failed = 0;

        foreach (glob($converter->getStorageDir().DIRECTORY_SEPARATOR.'recording-*.ogg') ?: [] as $path) {
            $name = basename($path);
            try {
                if (! $storage->isStored($name, $path)) {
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
