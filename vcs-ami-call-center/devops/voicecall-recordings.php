<?php

declare(strict_types=1);

/*
 * Danh sách file ghi âm (bảng asteriskcdrdb.recording_archive) và dọn file WAV cũ trên máy chủ tổng đài.
 * start.sh tạo bảng và đặt lịch chạy trong /etc/cron.d/voicecall-recordings.
 *
 * scan  (mỗi phút): ghi file đã ghi âm xong vào bảng với status = 'pending'. CTI đọc bảng, đẩy bản OGG lên S3 rồi đổi thành
 *                   'stored' (lệnh cti:recordings-archive). File không còn trên đĩa thì bỏ khỏi bảng.
 * clean (mỗi giờ, khi RECORDING_WAV_KEEP_DAYS > 0): xóa file quá số ngày giữ. Chỉ xóa file mà S3 đã có và kích thước không
 *                   đổi từ lúc đẩy, hoặc file không có tiếng. File còn lại giữ nguyên và ghi cảnh báo.
 *
 * Xem trước, không xóa gì: php /usr/local/bin/voicecall-recordings.php clean --days=10 --dry-run
 */

const MONITOR_DIR = '/var/spool/asterisk/monitor/';
const DAY_FOLDER = '[0-9][0-9][0-9][0-9]/[0-9][0-9]/[0-9][0-9]/';

/** .wav (không nén) hoặc .WAV (nén GSM), tùy mục Call Recording Format của FreePBX */
const WAV_FILES = '*.[wW][aA][vV]';

/** File không đổi trong từng này giây thì coi như đã ghi âm xong */
const SETTLED_SECONDS = 120;

/** File chỉ có phần đầu, không có tiếng (.wav: 44 byte, .WAV: 60 byte): cuộc gọi không ai nghe máy */
const EMPTY_WAV_BYTES = 60;

const SECONDS_PER_DAY = 86400;
const BYTES_PER_MB = 1048576;

/** Tài khoản chỉ dùng được bảng recording_archive. start.sh tạo mật khẩu mới mỗi lần khởi động và ghi vào DB_KEY_FILE */
const DB_DSN = 'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=asteriskcdrdb;charset=utf8mb4';
const DB_USER = 'voicecall_recordings';
const DB_KEY_FILE = '/run/voicecall-recordings.key';

function connect(): PDO
{
    $key = is_readable(DB_KEY_FILE) ? trim((string) file_get_contents(DB_KEY_FILE)) : '';
    if ($key === '') {
        throw new RuntimeException('cannot read '.DB_KEY_FILE.' (written by start.sh, readable by root only)');
    }

    return new PDO(DB_DSN, DB_USER, $key, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

/**
 * File ghi âm chính trên đĩa (không kể file tiếng riêng từng bên _in / _out).
 *
 * @return array<string, array{bytes: int, mtime: int}> đường dẫn tính từ MONITOR_DIR => kích thước và giờ sửa cuối
 */
function recordingsOnDisk(): array
{
    $recordings = [];
    foreach (['', DAY_FOLDER] as $folder) {
        foreach (glob(MONITOR_DIR.$folder.WAV_FILES, GLOB_NOSORT) ?: [] as $file) {
            $stat = preg_match('/_(in|out)\.wav$/i', $file) === 1 ? false : @stat($file);
            if ($stat !== false) {
                $recordings[substr($file, strlen(MONITOR_DIR))] = ['bytes' => $stat['size'], 'mtime' => $stat['mtime']];
            }
        }
    }

    return $recordings;
}

/**
 * Mã đặt tên bản trên S3: mã cuộc gọi nằm trong tên file (CTI đọc cùng cách, xem App\Services\RecordingName).
 * File phòng hội nghị (confbridge-<phòng>-<giờ bắt đầu>.wav) không có mã cuộc gọi: dùng giờ bắt đầu và tên phòng.
 */
function callIdOf(string $path): ?string
{
    $name = basename($path);
    if (preg_match('/^confbridge-(.+)-(\d{10})\.wav$/i', $name, $m) === 1) {
        return "{$m[2]}.0-{$m[1]}";
    }

    return preg_match('/\d{9,12}\.\d+/', $name, $m) === 1 ? $m[0] : null;
}

/** Ghi file mới xong, hoặc file có kích thước đổi so với lần trước, vào bảng; bỏ dòng của file không còn trên đĩa */
function scan(PDO $database): void
{
    $known = $database->query('SELECT path, wav_bytes FROM recording_archive')->fetchAll(PDO::FETCH_KEY_PAIR);
    $recordings = recordingsOnDisk();
    $settledBefore = time() - SETTLED_SECONDS;
    $save = $database->prepare(
        "INSERT INTO recording_archive (path, call_id, wav_bytes) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE wav_bytes = VALUES(wav_bytes), status = 'pending', attempts = 0, retry_at = NULL"
    );
    $forget = $database->prepare('DELETE FROM recording_archive WHERE path = ?');

    $database->beginTransaction();
    foreach ($recordings as $path => $file) {
        $isListed = isset($known[$path]) && (int) $known[$path] === $file['bytes'];
        $callId = callIdOf($path);
        if ($isListed || $callId === null || $file['bytes'] <= EMPTY_WAV_BYTES || $file['mtime'] > $settledBefore) {
            continue;
        }
        $save->execute([$path, $callId, $file['bytes']]);
    }
    foreach (array_keys(array_diff_key($known, $recordings)) as $path) {
        $forget->execute([$path]);
    }
    $database->commit();
}

/** Xóa file ghi âm cũ hơn $days ngày; $dryRun: chỉ đếm */
function clean(PDO $database, int $days, bool $dryRun): void
{
    $archived = $database->query("SELECT path, wav_bytes FROM recording_archive WHERE status IN ('stored', 'expired')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $before = time() - $days * SECONDS_PER_DAY;
    $deleted = $kept = $failed = ['files' => 0, 'bytes' => 0];

    foreach (recordingsOnDisk() as $path => $file) {
        if ($file['mtime'] >= $before) {
            continue;
        }
        $files = filesOfRecording($path);
        $size = array_sum(array_map('filesize', $files));
        $isArchived = isset($archived[$path]) && (int) $archived[$path] === $file['bytes'];
        $isSilent = $size <= EMPTY_WAV_BYTES * count($files);
        if (! $isArchived && ! $isSilent) {
            $kept = ['files' => $kept['files'] + 1, 'bytes' => $kept['bytes'] + $size];
        } elseif ($dryRun || deleteAll($files)) {
            $deleted = ['files' => $deleted['files'] + 1, 'bytes' => $deleted['bytes'] + $size];
        } else {
            $failed = ['files' => $failed['files'] + 1, 'bytes' => $failed['bytes'] + $size];
        }
    }

    report($dryRun ? 'Would delete' : 'Deleted', $deleted, "older than {$days} days");
    report('WARNING: kept', $kept, "older than {$days} days because S3 does not have them yet (see cti:recordings-archive on the CTI server)");
    report('ERROR: could not delete', $failed, 'check file permissions and disk state');
}

/**
 * File tiếng riêng từng bên (nếu có) rồi tới file chính: xóa dở giữa chừng thì file chính vẫn còn để lượt sau xóa tiếp.
 *
 * @return array<int, string>
 */
function filesOfRecording(string $path): array
{
    $extension = '.'.pathinfo($path, PATHINFO_EXTENSION);
    $base = MONITOR_DIR.substr($path, 0, -strlen($extension));

    return array_values(array_filter(["{$base}_in{$extension}", "{$base}_out{$extension}", $base.$extension], 'is_file'));
}

/** @param array<int, string> $files */
function deleteAll(array $files): bool
{
    foreach ($files as $file) {
        if (! @unlink($file)) {
            return false;
        }
    }

    return true;
}

/** @param array{files: int, bytes: int} $count */
function report(string $action, array $count, string $detail): void
{
    if ($count['files'] > 0) {
        printf("[Recordings] %s %d recordings (%.1f MB) %s\n", $action, $count['files'], $count['bytes'] / BYTES_PER_MB, $detail);
    }
}

/** @param array<int, string> $arguments */
function main(array $arguments): int
{
    $command = $arguments[1] ?? '';
    $days = 0;
    foreach (array_slice($arguments, 2) as $argument) {
        $days = preg_match('/^--days=(\d{1,4})$/', $argument, $m) === 1 ? (int) $m[1] : $days;
    }
    if ($command !== 'scan' && ($command !== 'clean' || $days < 1)) {
        fwrite(STDERR, "Usage: voicecall-recordings.php scan | clean --days=N [--dry-run]   (N >= 1)\n");

        return 1;
    }

    $lock = fopen("/run/voicecall-recordings-{$command}.lock", 'c');
    if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
        return 0; // lượt trước chưa chạy xong
    }
    try {
        $database = connect();
        $command === 'scan' ? scan($database) : clean($database, $days, in_array('--dry-run', $arguments, true));
    } catch (Throwable $e) {
        echo "[Recordings] ERROR: {$command} failed: {$e->getMessage()}\n";

        return 1;
    }

    return 0;
}

exit(main($argv));
