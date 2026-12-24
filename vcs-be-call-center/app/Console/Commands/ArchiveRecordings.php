<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PhoneMask;
use App\Services\RecordingArchive;
use App\Services\RecordingConverter;
use App\Services\RecordingStorage;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Đẩy mọi bản ghi âm đã xong của tổng đài lên kho S3 (lịch: mỗi phút, routes/console.php).
 *
 * Từng file trong bảng asteriskcdrdb.recording_archive: tải WAV, chuyển sang OGG, đẩy lên kho, kiểm tra kho giữ đủ rồi mới
 * đánh dấu 'stored'. Dấu này cho phép tổng đài xóa file WAV gốc khi quá RECORDING_WAV_KEEP_DAYS ngày.
 * Lỗi ở bước nào thì không đánh dấu, file được thử lại và file gốc còn nguyên. Kho là thư mục local thì không làm gì.
 */
final class ArchiveRecordings extends Command
{
    protected $signature = 'cti:recordings-archive';

    protected $description = 'Đẩy bản ghi âm đã xong của tổng đài lên kho S3 và đánh dấu để tổng đài được xóa file WAV gốc';

    private const BATCH_LIMIT = 100;

    /** Từ giây này của phút thì không nhận thêm file (mỗi lượt vẫn làm ít nhất một file), để lịch chạy nền của phút sau không bị lỡ */
    private const STOP_AT_SECOND = 45;

    /** Lỗi liên tiếp từng này file thì dừng lượt: thường là tổng đài hoặc kho đang lỗi, không phải do file */
    private const MAX_FAILURES_IN_A_ROW = 3;

    private const CONFIRM_AFTER_SECONDS = 2;

    private const ALERT_EVERY_SECONDS = 3600;

    private const MYSQL_TABLE_MISSING = 1146;

    private const MYSQL_WRITE_DENIED = [1142, 1143];

    public function __construct(
        private readonly RecordingStorage $storage,
        private readonly RecordingArchive $archive,
        private readonly RecordingConverter $converter,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if ($this->storage->isLocal()) {
            return self::SUCCESS;
        }
        try {
            $files = $this->archive->due(self::BATCH_LIMIT);
            if ($files === []) {
                return self::SUCCESS;
            }
            $this->storage->assertReachable();
            ['pushed' => $pushed, 'failed' => $failed] = $this->pushAll($files);
            $stored = $this->confirmAll($pushed);
            $failed += count($pushed) - $stored;
            $summary = "Đã đẩy: {$stored}, lỗi: {$failed}, còn chờ: ".$this->archive->pendingCount();
        } catch (Throwable $e) {
            return $this->unavailable($e);
        }
        $this->info($summary);
        Log::info("[ArchiveRecordings] {$summary}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<int, object>  $files
     * @return array{pushed: array<int, array{file: object, name: string, bytes: int}>, failed: int}
     */
    private function pushAll(array $files): array
    {
        $deadline = now()->startOfMinute()->addSeconds(self::STOP_AT_SECOND);
        $pushed = [];
        $failed = $failedInARow = 0;
        foreach ($files as $i => $file) {
            if ($failedInARow >= self::MAX_FAILURES_IN_A_ROW || ($i > 0 && now()->gte($deadline))) {
                break;
            }
            if (! $this->archive->claim($file)) {
                continue;
            }
            try {
                if ($this->storage->isExpired($this->converter->oggFilename($file->call_id))) {
                    $this->archive->markExpired($file);

                    continue;
                }
                $pushed[] = $this->push($file);
                $failedInARow = 0;
            } catch (QueryException $e) {
                throw $e;
            } catch (Throwable $e) {
                $failed++;
                $failedInARow++;
                $attempt = (int) $file->attempts + 1;
                Log::warning("[ArchiveRecordings] Cuộc {$file->call_id} chưa đẩy được lên kho (lần {$attempt}): ".PhoneMask::scrub($e->getMessage()));
            }
        }

        return ['pushed' => $pushed, 'failed' => $failed];
    }

    /** @return array{file: object, name: string, bytes: int} */
    private function push(object $file): array
    {
        $oggPath = $this->converter->convertFinishedWav($this->wavUrl((string) $file->path), (int) $file->wav_bytes);
        try {
            $bytes = (int) filesize($oggPath);
            $name = $this->nameFor($file, $bytes);
            $this->storage->store($oggPath, $name);

            return ['file' => $file, 'name' => $name, 'bytes' => $bytes];
        } finally {
            $this->converter->cleanup([$oggPath]);
        }
    }

    /**
     * Tên bản OGG trên kho. File dài nhất của cuộc gọi giữ tên theo mã cuộc gọi (tên mà Lịch sử, Báo cáo, Private Note dùng),
     * file khác của cùng cuộc gọi có thêm số dòng. Không bao giờ thay bản trên kho bằng bản ngắn hơn.
     */
    private function nameFor(object $file, int $bytes): string
    {
        $callName = $this->converter->oggFilename($file->call_id);
        if (! $this->archive->isLongestOfCall($file) || (int) $this->storage->sizeOf($callName) > $bytes) {
            return $this->converter->oggFilename("{$file->call_id}_{$file->id}");
        }
        $this->archive->takeOverName($file, $callName);

        return $callName;
    }

    /**
     * Đánh dấu các file mà kho đang giữ đủ. Kiểm tra sau khi đẩy vài giây: đúng lúc đó có người bấm Nghe thì luồng nghe có thể vừa
     * đẩy bản ngắn hơn (đoạn sau của cuộc chuyển máy) lên cùng tên. File như vậy không được đánh dấu, lượt sau đẩy lại.
     *
     * @param  array<int, array{file: object, name: string, bytes: int}>  $pushed
     */
    private function confirmAll(array $pushed): int
    {
        if ($pushed === []) {
            return 0;
        }
        Sleep::for(self::CONFIRM_AFTER_SECONDS)->seconds();
        $stored = 0;
        foreach ($pushed as ['file' => $file, 'name' => $name, 'bytes' => $bytes]) {
            if ($this->storage->sizeOf($name) === $bytes && $this->archive->markStored($file, $name)) {
                $stored++;

                continue;
            }
            Log::warning("[ArchiveRecordings] Cuộc {$file->call_id}: file trên kho hoặc trên tổng đài vừa thay đổi, lượt sau đẩy lại");
        }

        return $stored;
    }

    private function wavUrl(string $path): string
    {
        return rtrim((string) config('app.recording_url'), '/').'/'.implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** Bảng, quyền hoặc kho đang lỗi: mỗi lỗi ghi log mỗi giờ một lần, phút sau tự thử lại */
    private function unavailable(Throwable $e): int
    {
        $code = $e instanceof QueryException ? ($e->errorInfo[1] ?? null) : null;
        $reason = match (true) {
            ! $e instanceof QueryException => 'Kho S3 không truy cập được',
            $code === self::MYSQL_TABLE_MISSING => 'Tổng đài chưa có bảng asteriskcdrdb.recording_archive (cần image tổng đài mới)',
            in_array($code, self::MYSQL_WRITE_DENIED, true) => 'Tài khoản CSDL tổng đài của CTI thiếu quyền trên bảng asteriskcdrdb.recording_archive (cần SELECT, UPDATE)',
            default => 'Không dùng được bảng asteriskcdrdb.recording_archive của tổng đài',
        };
        $this->error($reason);
        if (Cache::add('recordings_archive_alert_'.md5($reason), true, self::ALERT_EVERY_SECONDS)) {
            Log::error("[ArchiveRecordings] {$reason}. Ghi âm chưa được tự đẩy lên kho, file WAV gốc vẫn được giữ. Chi tiết: ".PhoneMask::scrub($e->getMessage()));
        }

        return self::FAILURE;
    }
}
