<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Kho lưu file ghi âm OGG (disk `recordings` trong config/filesystems.php).
 *
 * Thư mục local `public/uploads/recordings` luôn là nơi làm việc: sox chuyển đổi tại đây, các chỗ khác đọc file tại đây.
 * - RECORDING_DISK_DRIVER=local (mặc định): disk trỏ đúng thư mục đó, mọi hàm dưới đây không làm gì thêm.
 * - RECORDING_DISK_DRIVER=s3: file sau chuyển đổi được đẩy lên bucket; máy nào thiếu file thì kéo về từ bucket.
 * Link nghe lại luôn là https://<APP_URL>/uploads/recordings/<tên file> (đã chèn vào Private Note, không đổi được),
 * nên đổi kho lưu trữ hay đổi server không làm hỏng link cũ.
 */
class RecordingStorage
{
    public const DISK = 'recordings';

    public const FILENAME_PATTERN = '/^recording-[A-Za-z0-9_\-]+\.ogg$/';

    public function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /** Disk đang trỏ thẳng vào thư mục làm việc local (cấu hình mặc định). */
    public function isLocal(): bool
    {
        return config('filesystems.disks.'.self::DISK.'.driver') === 'local';
    }

    /**
     * Đẩy file vừa chuyển đổi lên kho (không làm gì khi kho là thư mục local).
     * Lỗi không chặn luồng xử lý (file vẫn có ở local), chỉ ghi log.
     */
    public function publish(string $localPath, string $filename): void
    {
        if ($this->isLocal()) {
            return;
        }
        try {
            $stream = fopen($localPath, 'rb');
            $this->disk()->writeStream($filename, $stream, ['ContentType' => 'audio/ogg']);
            if (is_resource($stream)) {
                fclose($stream);
            }
        } catch (Throwable $e) {
            Log::error("[RecordingStorage] Không đẩy được {$filename} lên kho ghi âm: ".$e->getMessage());
        }
    }

    /**
     * Máy này chưa có file ở thư mục làm việc nhưng kho có: kéo về. Trả true nếu sau đó file có ở local.
     */
    public function pullIfMissing(string $filename, string $localPath): bool
    {
        if (is_file($localPath) && filesize($localPath) > 0) {
            return true;
        }
        if ($this->isLocal()) {
            return false;
        }
        try {
            if (! $this->disk()->exists($filename)) {
                return false;
            }
            $tmp = $localPath.'.part'.getmypid();
            $in = $this->disk()->readStream($filename);
            $out = fopen($tmp, 'wb');
            stream_copy_to_stream($in, $out);
            fclose($out);
            if (is_resource($in)) {
                fclose($in);
            }

            return filesize($tmp) > 0 && rename($tmp, $localPath);
        } catch (Throwable $e) {
            Log::warning("[RecordingStorage] Không kéo được {$filename} từ kho ghi âm: ".$e->getMessage());

            return false;
        }
    }
}
