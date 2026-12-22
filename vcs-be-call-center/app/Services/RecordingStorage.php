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
 *   Trong bucket file nằm theo ngày gọi: <prefix>/<năm>/<tháng>/<ngày>/<tên file>. Ngày suy ra từ tên file nên không cần lưu thêm.
 * Link nghe lại lưu vào DB / Private Note:
 * - RECORDING_S3_PUBLIC_LINK=true: link thẳng của kho (bucket phải cho đọc công khai từng file, xem vcs-rustfs).
 * - Còn lại, hoặc file chưa lên được kho: https://<APP_URL>/uploads/recordings/<tên file>, app tự chuyển sang link tạm của kho.
 */
class RecordingStorage
{
    public const DISK = 'recordings';

    public const FILENAME_PATTERN = '/^recording-[A-Za-z0-9_\-]+\.ogg$/';

    /** Tên file bắt đầu bằng mã cuộc gọi của tổng đài: <giây Unix lúc bắt đầu>_<số thứ tự> */
    private const CALL_TIME_PATTERN = '/^recording-(\d{10})_\d+/';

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
     * Đường dẫn của file trong kho: <năm>/<tháng>/<ngày>/<tên file> theo giờ của ứng dụng.
     * Mã cuộc gọi không chứa thời điểm gọi thì để ở thư mục gốc.
     */
    public function key(string $filename): string
    {
        if (preg_match(self::CALL_TIME_PATTERN, $filename, $m) !== 1) {
            return $filename;
        }

        return date('Y/m/d', (int) $m[1]).'/'.$filename;
    }

    /** Đường dẫn thật của file trong kho, null nếu không có. File đẩy lên trước khi chia thư mục nằm ở thư mục gốc. */
    public function locate(string $filename): ?string
    {
        foreach (array_unique([$this->key($filename), $filename]) as $path) {
            if ($this->disk()->exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /** Kho đã có đúng file này (cùng kích thước với file ở local). */
    public function isStored(string $filename, string $localPath): bool
    {
        $key = $this->locate($filename);

        return $key !== null && $this->disk()->size($key) === filesize($localPath);
    }

    /** Link thẳng của kho để lưu lâu dài; null nếu không bật link công khai hoặc kho chưa có file. */
    public function publicUrl(string $filename): ?string
    {
        if (! $this->hasPublicLink()) {
            return null;
        }
        try {
            $key = $this->locate($filename);

            return $key === null ? null : $this->disk()->url($key);
        } catch (Throwable $e) {
            Log::warning("[RecordingStorage] Không lấy được link kho của {$filename}, dùng link của app: ".$e->getMessage());

            return null;
        }
    }

    /** Tên miền của kho khi link thẳng được bật (cho phép API tải ghi âm lấy file từ đây). */
    public function publicHost(): ?string
    {
        if (! $this->hasPublicLink()) {
            return null;
        }

        return parse_url((string) config('filesystems.disks.'.self::DISK.'.endpoint'), PHP_URL_HOST) ?: null;
    }

    private function hasPublicLink(): bool
    {
        return ! $this->isLocal() && (bool) config('filesystems.disks.'.self::DISK.'.public_link', false);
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
            $key = $this->key($filename);
            $this->disk()->writeStream($key, $stream, ['ContentType' => 'audio/ogg']);
            if (is_resource($stream)) {
                fclose($stream);
            }
            Log::info("[RecordingStorage] Đã đẩy lên kho ghi âm: {$key}");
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
            $key = $this->locate($filename);
            if ($key === null) {
                return false;
            }
            $tmp = $localPath.'.part'.getmypid();
            $in = $this->disk()->readStream($key);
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
