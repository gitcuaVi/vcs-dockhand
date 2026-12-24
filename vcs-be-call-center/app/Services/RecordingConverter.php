<?php

namespace App\Services;

use Exception;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class RecordingConverter
{
    /**
     * Thời gian timeout tối đa khi tải file ghi âm (giây)
     *
     * @var int
     */
    protected $downloadTimeout = 30;

    /** Thời gian chờ kết nối tới tổng đài khi tải file ghi âm (giây) */
    private const CONNECT_TIMEOUT = 5;

    /** Tổng đài không gửi thêm byte nào trong từng này giây thì bỏ, không chờ hết thời gian tải tối đa */
    private const STALL_TIMEOUT = 15;

    /** Thời gian tải tối đa khi đẩy kho chạy nền (giây): cuộc gọi vài giờ có file hơn trăm MB */
    private const ARCHIVE_DOWNLOAD_TIMEOUT = 120;

    /** Phần đầu file WAV do Asterisk ghi; số byte mỗi giây nằm ở vị trí 28 */
    private const WAV_HEADER_BYTES = 44;

    private const WAV_BYTE_RATE_OFFSET = 28;

    /**
     * Lấy đường dẫn thư mục làm việc của file ghi âm OGG (ngoài public/, xem config filesystems.disks.recordings.work_dir)
     *
     * @return string
     */
    public function getStorageDir()
    {
        $dir = (string) config('filesystems.disks.'.RecordingStorage::DISK.'.work_dir');
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            Log::error("[RecordingConverter] Không tạo được thư mục lưu ghi âm {$dir}: user web không có quyền ghi (cần tạo sẵn và chown www-data trong image)");
        }

        return $dir;
    }

    /**
     * Lấy URL công khai truy cập file OGG bền vững: link thẳng của kho nếu được bật và kho đã có file, không thì link của app
     *
     * @param  string  $oggFilename
     * @return string
     */
    public function getPublicUrl($oggFilename)
    {
        $storageUrl = app(RecordingStorage::class)->publicUrl($oggFilename);
        if ($storageUrl !== null) {
            return $storageUrl;
        }
        $baseUrl = rtrim(config('app.url', 'https://callcenter-api.t-plus.vn'), '/');

        return $baseUrl.'/uploads/recordings/'.ltrim($oggFilename, '/');
    }

    /** Độ dài mã kiểm tra trong tên file (hex, 80 bit) */
    public const LINK_TAG_LENGTH = 20;

    /**
     * Tên file OGG của cuộc gọi: recording-<mã cuộc gọi>-<mã kiểm tra>.ogg (finding A2).
     * Link nằm trong Private Note nên công khai; mã kiểm tra là HMAC theo khoá của server,
     * không có khoá thì không dò được link từ mã cuộc gọi.
     */
    public function oggFilename($callId): string
    {
        return self::oggFilenameForSafeId($this->sanitizeCallId($callId));
    }

    /** $secret: để trống thì dùng khoá hiện tại (RecordingLinkSecret::current, bắt buộc phải đặt) */
    public static function oggFilenameForSafeId(string $safeCallId, ?string $secret = null): string
    {
        $tag = RecordingLinkSecret::tag($safeCallId, $secret ?? RecordingLinkSecret::current());

        return "recording-{$safeCallId}-{$tag}.ogg";
    }

    /**
     * Làm sạch mã cuộc gọi để đặt tên file an toàn
     * Chỉ giữ lại các ký tự: a-z, A-Z, 0-9, '-', '_'
     *
     * @param  string  $callId
     * @return string
     */
    public function sanitizeCallId($callId)
    {
        $sanitized = preg_replace('/[^a-zA-Z0-9_\-]/', '_', (string) $callId);
        $sanitized = trim($sanitized, '_');

        return ! empty($sanitized) ? $sanitized : 'call_'.uniqid();
    }

    /**
     * Tải recording từ URL về đường dẫn file đích
     *
     * @param  string  $url
     * @param  string  $destinationPath
     * @param  int|null  $timeoutSeconds  để trống thì dùng $downloadTimeout
     * @return bool
     */
    public function downloadRecording($url, $destinationPath, ?int $timeoutSeconds = null)
    {
        $fp = fopen($destinationPath, 'w+');
        if (! $fp) {
            Log::warning("[RecordingConverter] Không thể tạo file tạm để ghi: {$destinationPath}");

            return false;
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_FILE, $fp);
        // Không đi theo chuyển hướng: máy chủ được phép có thể chuyển sang máy nội bộ (SSRF)
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
        curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1);
        curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, self::STALL_TIMEOUT);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeoutSeconds ?? $this->downloadTimeout);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $success = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        fclose($fp);

        if (! $success || $httpCode < 200 || $httpCode >= 300 || ! file_exists($destinationPath) || filesize($destinationPath) === 0) {
            // Tên file ghi âm có số điện thoại khách
            $maskedUrl = PhoneMask::scrub((string) $url);
            if ($httpCode === 404) {
                Log::warning("[RecordingConverter] WAV tải về 404 từ URL: {$maskedUrl}");
            } else {
                Log::warning("[RecordingConverter] Tải file ghi âm thất bại từ URL {$maskedUrl}: HTTP {$httpCode}, error: {$curlError}");
            }
            if (file_exists($destinationPath)) {
                @unlink($destinationPath);
            }

            return false;
        }

        return true;
    }

    /**
     * Kiểm tra proc_open() có khả dụng và không nằm trong disable_functions.
     * Image mibe khóa exec/shell_exec/system/popen... (custom.ini) để chặn lệnh shell tùy ý trong code khác;
     * bộ chuyển đổi chỉ chạy lệnh sox/ffmpeg cố định với tham số đã escapeshellarg qua proc_open.
     *
     * @return bool
     */
    public function isProcessAvailable()
    {
        if (! function_exists('proc_open')) {
            return false;
        }
        $disabled = explode(',', (string) ini_get('disable_functions'));
        $disabled = array_map('trim', array_map('strtolower', $disabled));

        return ! in_array('proc_open', $disabled, true);
    }

    /**
     * Chạy lệnh (sox/ffmpeg) qua proc_open, trả về các dòng output (stdout + stderr) và mã thoát như exec()
     *
     * @param  string  $cmd
     * @param  array  $output
     * @param  int  $exitCode
     * @return void
     */
    private function runCommand($cmd, &$output, &$exitCode)
    {
        $output = [];
        $exitCode = 1;
        $pipes = [];
        $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($process)) {
            Log::error("[RecordingConverter] Không khởi chạy được tiến trình: {$cmd}");

            return;
        }
        $text = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        $output = array_values(array_filter(preg_split('/\r?\n/', (string) $text), 'strlen'));
    }

    /**
     * Kiểm tra lệnh sox có thực thi được trong môi trường không
     *
     * @return bool
     */
    public function isSoxAvailable()
    {
        if (! $this->isProcessAvailable()) {
            return false;
        }
        $output = [];
        $exitCode = 0;
        $this->runCommand('sox --version 2>&1', $output, $exitCode);

        return $exitCode === 0;
    }

    /**
     * Kiểm tra lệnh ffmpeg có thực thi được trong môi trường không
     *
     * @return bool
     */
    public function isFfmpegAvailable()
    {
        if (! $this->isProcessAvailable()) {
            return false;
        }
        $output = [];
        $exitCode = 0;
        $this->runCommand('ffmpeg -version 2>&1', $output, $exitCode);

        return $exitCode === 0;
    }

    /**
     * Kiểm tra file OGG có tồn tại, không rỗng và nhận diện đúng định dạng Vorbis/OGG
     *
     * @param  string  $oggPath
     * @return bool
     */
    public function verifyOggFormat($oggPath)
    {
        if (! file_exists($oggPath) || filesize($oggPath) === 0) {
            return false;
        }

        if (! $this->isProcessAvailable()) {
            return true; // Fallback nếu không có exec
        }

        if ($this->isSoxAvailable()) {
            $cmd = sprintf('sox --i %s 2>&1', escapeshellarg($oggPath));
            $output = [];
            $exitCode = 0;
            $this->runCommand($cmd, $output, $exitCode);
            $outputText = strtolower(implode(' ', $output));

            return $exitCode === 0 && (strpos($outputText, 'vorbis') !== false || strpos($outputText, 'ogg') !== false);
        }

        if ($this->isFfmpegAvailable()) {
            $cmd = sprintf('ffprobe -v error -show_entries stream=codec_name -of default=noprint_wrappers=1:nokey=1 %s 2>&1', escapeshellarg($oggPath));
            $output = [];
            $exitCode = 0;
            $this->runCommand($cmd, $output, $exitCode);
            $outputText = strtolower(implode(' ', $output));

            return $exitCode === 0 && (strpos($outputText, 'vorbis') !== false || strpos($outputText, 'opus') !== false);
        }

        return true;
    }

    /**
     * Đọc thời lượng thực tế của file âm thanh (WAV/OGG) bằng SoX (giây)
     * Lệnh: sox --i -D <filepath> trả về thời lượng chính xác dạng float
     *
     * @param  string  $filePath
     * @return int|null
     */
    public function getAudioDuration($filePath)
    {
        if (empty($filePath) || ! file_exists($filePath) || filesize($filePath) === 0) {
            return null;
        }

        if (! $this->isProcessAvailable()) {
            return null;
        }

        if ($this->isSoxAvailable()) {
            $cmd = sprintf('sox --i -D %s 2>&1', escapeshellarg($filePath));
            $output = [];
            $exitCode = 0;
            $this->runCommand($cmd, $output, $exitCode);

            if ($exitCode === 0 && ! empty($output)) {
                $rawDuration = trim(implode('', $output));
                if (is_numeric($rawDuration)) {
                    $seconds = (int) round((float) $rawDuration);

                    return max($seconds, 0);
                }
            }
        } elseif ($this->isFfmpegAvailable()) {
            $cmd = sprintf('ffprobe -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 %s 2>&1', escapeshellarg($filePath));
            $output = [];
            $exitCode = 0;
            $this->runCommand($cmd, $output, $exitCode);

            if ($exitCode === 0 && ! empty($output)) {
                $rawDuration = trim(implode('', $output));
                if (is_numeric($rawDuration)) {
                    $seconds = (int) round((float) $rawDuration);

                    return max($seconds, 0);
                }
            }
        }

        return null;
    }

    /**
     * Tải file ghi âm và chuyển đổi sang OGG mono 8000Hz, lưu trữ bền vững
     *
     * @param  string  $recordingUrl
     * @param  string  $callId
     * @return array|null
     */
    public function convertToOgg($recordingUrl, $callId)
    {
        if (empty($recordingUrl)) {
            Log::warning('[RecordingConverter] Không tìm thấy URL file WAV cho cuộc gọi: '.($callId ?: 'unknown'));

            return null;
        }

        $safeCallId = $this->sanitizeCallId($callId);
        $oggFilename = self::oggFilenameForSafeId($safeCallId);
        $persistentDir = $this->getStorageDir();
        $persistentPath = $persistentDir.DIRECTORY_SEPARATOR.$oggFilename;
        $storage = app(RecordingStorage::class);
        // Kho ghi âm ngoài (S3): máy này chưa có file thì kéo về trước khi quyết định chuyển đổi lại
        if ($storage->pullIfMissing($oggFilename, $persistentPath)) {
            $storage->discardLocalCopyAfterUse($oggFilename, $persistentPath);
        }

        // Idempotency: Nếu file OGG đã tồn tại và hợp lệ trên storage bền vững, dùng luôn (chỉ chuyển đổi 1 lần)
        if (file_exists($persistentPath) && filesize($persistentPath) > 0 && $this->verifyOggFormat($persistentPath)) {
            Log::info("[RecordingConverter] Tái sử dụng OGG có sẵn cho cuộc gọi {$callId}: {$persistentPath}");
            $durSec = $this->getAudioDuration($persistentPath);

            return [
                'path' => $persistentPath,
                'filename' => $oggFilename,
                'url' => $this->getPublicUrl($oggFilename),
                'mime_type' => 'audio/ogg',
                'duration_seconds' => $durSec,
                'temp_files' => [],
            ];
        }

        // Quá thời hạn lưu và kho không còn file: không tạo lại từ WAV, nếu không link cũ trong Note sẽ sống lại (finding A2 vòng 3)
        if ($storage->isExpired($oggFilename)) {
            Log::info("[RecordingConverter] Cuộc gọi {$callId} đã quá thời hạn lưu ghi âm, không chuyển đổi lại");

            return null;
        }

        // Tiền kiểm tra proc_open() và công cụ chuyển đổi (SoX hoặc FFMpeg)
        if (! $this->isProcessAvailable()) {
            Log::error("[RecordingConverter] PHP bị chặn proc_open() (disable_functions) khi xử lý cuộc gọi {$callId}");

            return null;
        }

        if (! $this->isSoxAvailable() && ! $this->isFfmpegAvailable()) {
            Log::error("[RecordingConverter] Cả SoX và FFMpeg đều không tồn tại hoặc không thực thi được trong hệ thống khi xử lý cuộc gọi {$callId}");

            return null;
        }

        $tempDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);

        // Khóa đồng thời (Concurrency Lock) theo call_uniqueid tránh chuyển đổi lặp lại
        $lockPath = $tempDir.DIRECTORY_SEPARATOR."convert_{$safeCallId}.lock";
        $lockFp = @fopen($lockPath, 'c+');
        if ($lockFp) {
            @flock($lockFp, LOCK_EX);
        }

        // Xác định phần mở rộng file nguồn từ URL
        $urlPath = parse_url($recordingUrl, PHP_URL_PATH);
        $extension = strtolower(pathinfo($urlPath, PATHINFO_EXTENSION)) ?: 'wav';
        $safeExtension = preg_replace('/[^a-zA-Z0-9]/', '', $extension) ?: 'wav';

        $sourceFilename = "src_{$safeCallId}_".uniqid().".{$safeExtension}";
        $sourcePath = $tempDir.DIRECTORY_SEPARATOR.$sourceFilename;

        $tempOggFilename = "temp_{$safeCallId}_".uniqid().'.ogg';
        $tempOggPath = $tempDir.DIRECTORY_SEPARATOR.$tempOggFilename;

        $tempFiles = [$sourcePath, $tempOggPath];

        try {
            // Sau khi chiếm lock, kiểm tra lại xem request trước đã tạo xong OGG hợp lệ chưa
            if (file_exists($persistentPath) && filesize($persistentPath) > 0 && $this->verifyOggFormat($persistentPath)) {
                Log::info("[RecordingConverter] Tái sử dụng OGG có sẵn (sau lock) cho cuộc gọi {$callId}: {$persistentPath}");
                $durSec = $this->getAudioDuration($persistentPath);

                return [
                    'path' => $persistentPath,
                    'filename' => $oggFilename,
                    'url' => $this->getPublicUrl($oggFilename),
                    'mime_type' => 'audio/ogg',
                    'duration_seconds' => $durSec,
                    'temp_files' => [],
                ];
            }

            // 1. Tải recording từ URL về file tạm
            if (! $this->downloadRecording($recordingUrl, $sourcePath)) {
                $this->cleanup($tempFiles);

                return null;
            }

            // 2. Chạy chuyển đổi âm thanh sang OGG: Ưu tiên SoX, fallback FFMpeg
            $output = [];
            $exitCode = 1;

            if ($this->isSoxAvailable()) {
                $cmd = sprintf(
                    'sox %s -r 8000 -c 1 %s 2>&1',
                    escapeshellarg($sourcePath),
                    escapeshellarg($tempOggPath)
                );
                $this->runCommand($cmd, $output, $exitCode);

                // 3. Fallback: Nếu SoX không tự nhận diện được header (ví dụ GSM thô), xử lý đầu vào như GSM
                if ($exitCode !== 0 || ! file_exists($tempOggPath) || filesize($tempOggPath) === 0) {
                    Log::info("[RecordingConverter] Thử chuyển đổi lại cuộc gọi {$callId} với định dạng GSM (-t gsm)");
                    $cmdGsm = sprintf(
                        'sox -t gsm %s -r 8000 -c 1 %s 2>&1',
                        escapeshellarg($sourcePath),
                        escapeshellarg($tempOggPath)
                    );
                    $output = [];
                    $this->runCommand($cmdGsm, $output, $exitCode);
                }
            }

            if (($exitCode !== 0 || ! file_exists($tempOggPath) || filesize($tempOggPath) === 0) && $this->isFfmpegAvailable()) {
                Log::info("[RecordingConverter] Chuyển đổi bằng FFMpeg sang OGG mono 8000Hz cho cuộc gọi {$callId}");
                $cmdFfmpeg = sprintf(
                    'ffmpeg -y -i %s -ar 8000 -ac 1 -c:a libvorbis %s 2>&1',
                    escapeshellarg($sourcePath),
                    escapeshellarg($tempOggPath)
                );
                $output = [];
                $this->runCommand($cmdFfmpeg, $output, $exitCode);
            }

            // 4. Kiểm tra điều kiện đầu ra
            if ($exitCode !== 0 || ! file_exists($tempOggPath) || filesize($tempOggPath) === 0) {
                Log::error("[RecordingConverter] Chuyển đổi lỗi khi xử lý cuộc gọi {$callId}. Lỗi: ".implode(' ', $output));
                $this->cleanup($tempFiles);

                return null;
            }

            // 5. Kiểm tra định dạng Vorbis/OGG
            if (! $this->verifyOggFormat($tempOggPath)) {
                Log::warning("[RecordingConverter] File OGG đầu ra không hợp lệ (Vorbis/OGG check thất bại) cho cuộc gọi {$callId}.");
                $this->cleanup($tempFiles);

                return null;
            }

            // 6. Di chuyển nguyên tử sang thư mục lưu trữ chính thức
            $moved = @rename($tempOggPath, $persistentPath);
            if (! $moved) {
                if (! @copy($tempOggPath, $persistentPath)) {
                    Log::warning("[RecordingConverter] Không thể copy file OGG vào storage bền vững {$persistentPath} cho cuộc gọi {$callId}.");
                    $this->cleanup($tempFiles);

                    return null;
                }
                @unlink($tempOggPath);
            }

            // Dọn dẹp các file tạm (file nguồn tải về)
            $this->cleanup([$sourcePath]);

            // Kiểm tra file OGG bền vững tồn tại và không rỗng
            if (! file_exists($persistentPath) || filesize($persistentPath) === 0) {
                Log::warning("[RecordingConverter] File OGG trên storage bền vững rỗng hoặc không tồn tại: {$persistentPath}");

                return null;
            }

            // Đẩy lên kho ghi âm (không làm gì khi kho là thư mục local này)
            $storage->publish($persistentPath, $oggFilename);
            $storage->discardLocalCopyAfterUse($oggFilename, $persistentPath);

            $durSec = $this->getAudioDuration($persistentPath);

            return [
                'path' => $persistentPath,
                'filename' => $oggFilename,
                'url' => $this->getPublicUrl($oggFilename),
                'mime_type' => 'audio/ogg',
                'duration_seconds' => $durSec,
                'temp_files' => [],
            ];

        } catch (Exception $e) {
            Log::error("[RecordingConverter] Lỗi ngoại lệ khi chuyển đổi ghi âm cuộc gọi {$callId}: ".$e->getMessage());
            $this->cleanup($tempFiles);

            return null;
        } finally {
            if ($lockFp) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
                @unlink($lockPath);
            }
        }
    }

    /**
     * Chuyển một file WAV đã ghi xong của tổng đài sang OGG trong thư mục tạm, cho lệnh cti:recordings-archive.
     * File WAV gốc được phép xóa sau bước này nên chặt hơn convertToOgg: phải tải đủ, không đoán định dạng khi sox lỗi,
     * và bản OGG phải dài bằng bản gốc.
     *
     * @param  int  $expectedBytes  kích thước file trên tổng đài
     * @return string đường dẫn file OGG tạm, nơi gọi tự xóa
     *
     * @throws RuntimeException
     */
    public function convertFinishedWav(string $wavUrl, int $expectedBytes): string
    {
        $base = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.uniqid('archive_', true);
        $wavPath = "{$base}.wav";
        $oggPath = "{$base}.ogg";
        try {
            if (! $this->downloadRecording($wavUrl, $wavPath, self::ARCHIVE_DOWNLOAD_TIMEOUT)) {
                throw new RuntimeException('không tải được file WAV từ tổng đài');
            }
            $bytes = (int) filesize($wavPath);
            if ($bytes !== $expectedBytes) {
                throw new RuntimeException("file WAV tải về {$bytes} byte, khác {$expectedBytes} byte trên tổng đài");
            }
            $output = [];
            $exitCode = 1;
            // --ignore-length: tổng đài dừng đột ngột thì phần đầu file WAV ghi độ dài 0, sox phải đọc tới hết file
            $this->runCommand(sprintf('sox --ignore-length %s -r 8000 -c 1 %s 2>&1', escapeshellarg($wavPath), escapeshellarg($oggPath)), $output, $exitCode);
            if ($exitCode !== 0 || ! $this->verifyOggFormat($oggPath)) {
                throw new RuntimeException('sox không chuyển được sang OGG: '.implode(' ', $output));
            }
            $wavSeconds = $this->wavSeconds($wavPath);
            $oggSeconds = (int) $this->getAudioDuration($oggPath);
            if ($oggSeconds + 1 < $wavSeconds) {
                throw new RuntimeException("bản OGG chỉ có {$oggSeconds} giây, file WAV có ".round($wavSeconds, 1).' giây');
            }

            return $oggPath;
        } catch (RuntimeException $e) {
            $this->cleanup([$oggPath]);
            throw $e;
        } finally {
            $this->cleanup([$wavPath]);
        }
    }

    /** Số giây âm thanh tính theo kích thước thật của file WAV (độ dài ghi ở đầu file có thể sai) */
    private function wavSeconds(string $wavPath): float
    {
        $header = (string) file_get_contents($wavPath, false, null, 0, self::WAV_HEADER_BYTES);
        $byteRate = strlen($header) === self::WAV_HEADER_BYTES ? unpack('V', $header, self::WAV_BYTE_RATE_OFFSET)[1] : 0;
        if ($byteRate < 1) {
            throw new RuntimeException('file tải về không phải WAV');
        }

        return (filesize($wavPath) - self::WAV_HEADER_BYTES) / $byteRate;
    }

    /**
     * Dọn dẹp danh sách các file tạm thời
     */
    public function cleanup(array $filePaths)
    {
        foreach ($filePaths as $path) {
            if (! empty($path) && file_exists($path) && is_file($path)) {
                @unlink($path);
            }
        }
    }
}
