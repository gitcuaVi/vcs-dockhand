<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Kho lưu file ghi âm OGG (disk `recordings` trong config/filesystems.php).
 *
 * Thư mục local `storage/app/private/recordings` luôn là nơi làm việc: sox chuyển đổi tại đây, các chỗ khác đọc file tại đây.
 * Thư mục nằm ngoài public/ nên web server không trả thẳng file (finding A2 vòng 3).
 * - RECORDING_DISK_DRIVER=local (mặc định): disk trỏ đúng thư mục đó, mọi hàm dưới đây không làm gì thêm.
 * - RECORDING_DISK_DRIVER=s3: file sau chuyển đổi được đẩy lên bucket; máy nào thiếu file thì kéo về từ bucket.
 *   Trong bucket file nằm theo ngày gọi: <prefix>/<năm>/<tháng>/<ngày>/<tên file>. Ngày suy ra từ tên file nên không cần lưu thêm.
 *   Bucket đã có đúng file thì bản trên máy chủ bị xóa ngay khi dùng xong (RECORDING_LOCAL_KEEP_DAYS=0).
 * Link nghe lại lưu vào DB / Private Note:
 * - RECORDING_S3_PUBLIC_LINK=true: link thẳng của kho (bucket phải cho đọc công khai từng file, xem vcs-rustfs).
 * - Còn lại, hoặc file chưa lên được kho: https://<APP_URL>/uploads/recordings/<tên file> (RecordingFileController).
 */
class RecordingStorage
{
    public const DISK = 'recordings';

    /** Tên file hợp lệ luôn kết thúc bằng mã kiểm tra 20 ký tự hex (RecordingConverter::LINK_TAG_LENGTH) */
    public const FILENAME_PATTERN = '/^recording-[A-Za-z0-9_\-]+-[0-9a-f]{20}\.ogg$/';

    private const SECONDS_PER_DAY = 86400;

    /** Chờ kho trả lời khi kiểm tra trước lúc đẩy hàng loạt (giây) */
    private const PROBE_SECONDS = 5;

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

    /** Số byte của file trên kho, null nếu kho không có. */
    public function sizeOf(string $filename): ?int
    {
        $key = $this->locate($filename);

        return $key === null ? null : $this->disk()->size($key);
    }

    /**
     * Kho đã có file này và không ngắn hơn bản ở local. Bản trên kho có thể dài hơn: lệnh cti:recordings-archive thay bản chuyển đổi
     * lúc cuộc gọi chưa xong bằng bản đầy đủ, không được đẩy bản ngắn đè lại.
     */
    public function isStored(string $filename, string $localPath): bool
    {
        $size = $this->sizeOf($filename);

        return $size !== null && $size >= filesize($localPath);
    }

    /** Ném lỗi khi kho không trả lời trong vài giây, sai khóa truy cập hoặc không có bucket. */
    public function assertReachable(): void
    {
        $disk = $this->disk();
        if (! $disk instanceof AwsS3V3Adapter) {
            $disk->exists('kiem-tra-ket-noi');

            return;
        }
        $disk->getClient()->headBucket([
            'Bucket' => config('filesystems.disks.'.self::DISK.'.bucket'),
            '@http' => ['connect_timeout' => self::PROBE_SECONDS, 'timeout' => self::PROBE_SECONDS],
            '@retries' => 0,
        ]);
    }

    /**
     * Tên mọi file ghi âm đang nằm trên kho ngoài (kho local thì rỗng: đó chính là thư mục làm việc).
     * Đọc lần lượt từng trang, không giữ cả danh sách trong bộ nhớ.
     *
     * @return iterable<int, string>
     */
    public function filenames(): iterable
    {
        if ($this->isLocal()) {
            return;
        }
        $disk = $this->disk();
        if (! $disk instanceof FilesystemAdapter) {
            throw new RuntimeException('Kho ghi âm không hỗ trợ liệt kê file');
        }
        foreach ($disk->getDriver()->listContents('', true) as $item) {
            $name = basename($item->path());
            if ($item->isFile() && str_starts_with($name, 'recording-') && str_ends_with($name, '.ogg')) {
                yield $name;
            }
        }
    }

    /** Số ngày giữ thêm bản trên máy chủ sau khi kho đã có file; 0 = xóa ngay khi dùng xong. */
    public function localKeepDays(): int
    {
        return max(0, (int) config('filesystems.disks.'.self::DISK.'.local_keep_days', 0));
    }

    /**
     * Cuộc gọi đã quá thời hạn lưu ghi âm (RECORDING_RETENTION_DAYS). Mã cuộc gọi không chứa thời điểm gọi thì không xét.
     */
    public function isExpired(string $filename): bool
    {
        $days = (int) config('filesystems.disks.'.self::DISK.'.retention_days', 0);

        return $days > 0
            && preg_match(self::CALL_TIME_PATTERN, $filename, $m) === 1
            && (int) $m[1] < time() - $days * self::SECONDS_PER_DAY;
    }

    /**
     * Xóa bản trên máy chủ khi request / lệnh hiện tại chạy xong (lúc đó đã đọc thời lượng, đính kèm vào Note, trả file).
     * Không làm gì khi kho là thư mục local hoặc có đặt số ngày giữ thêm.
     */
    public function discardLocalCopyAfterUse(string $filename, string $localPath): void
    {
        if ($this->isLocal() || $this->localKeepDays() > 0) {
            return;
        }
        app()->terminating(fn () => $this->discardLocalCopy($filename, $localPath));
    }

    /** Xóa bản trên máy chủ; kho chưa có đúng file này (hoặc kho lỗi) thì giữ lại cho lệnh cti:recordings-sync đẩy tiếp. */
    public function discardLocalCopy(string $filename, string $localPath): bool
    {
        if ($this->isLocal() || ! is_file($localPath)) {
            return false;
        }
        try {
            return $this->isStored($filename, $localPath) && unlink($localPath);
        } catch (Throwable $e) {
            Log::warning("[RecordingStorage] Chưa xóa bản trên máy chủ của {$filename}: ".$e->getMessage());

            return false;
        }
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
     * Đẩy file vừa chuyển đổi lên kho (không làm gì khi kho là thư mục local, hoặc kho đã có bản không ngắn hơn).
     * Lỗi không chặn luồng xử lý (file vẫn có ở local), chỉ ghi log.
     */
    public function publish(string $localPath, string $filename): void
    {
        if ($this->isLocal()) {
            return;
        }
        try {
            if ($this->isStored($filename, $localPath)) {
                return;
            }
            $this->store($localPath, $filename);
            Log::info("[RecordingStorage] Đã đẩy lên kho ghi âm: {$this->key($filename)}");
        } catch (Throwable $e) {
            Log::error("[RecordingStorage] Không đẩy được {$filename} lên kho ghi âm: ".$e->getMessage());
        }
    }

    /** Ghi file lên kho, thay bản cũ nếu có. Ném lỗi khi kho lỗi. */
    public function store(string $localPath, string $filename): void
    {
        $stream = fopen($localPath, 'rb');
        try {
            $this->disk()->writeStream($this->key($filename), $stream, ['ContentType' => 'audio/ogg']);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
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
