<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Danh sách file ghi âm đã xong của tổng đài: bảng asteriskcdrdb.recording_archive.
 *
 * Tổng đài thêm dòng 'pending' cho từng file (vcs-ami-call-center/devops/voicecall-recordings.php), CTI đẩy bản OGG lên kho S3
 * rồi đổi thành 'stored'. Tổng đài chỉ xóa file WAV gốc khi dòng của file là 'stored' hoặc 'expired' và kích thước chưa đổi.
 * Tài khoản CSDL của CTI cần quyền UPDATE trên riêng bảng này.
 */
final class RecordingArchive
{
    private const PENDING = 'pending';

    private const STORED = 'stored';

    private const EXPIRED = 'expired';

    /** Chờ trước lần thử lại thứ 1, 2, 3... (phút); lỗi nhiều hơn thì dùng phần tử cuối. Không có số lần tối đa: chưa đẩy được thì file gốc còn đó */
    private const RETRY_MINUTES = [1, 2, 4, 8, 16, 32, 60];

    /**
     * File chờ đẩy. File chưa lỗi lần nào xếp trước, để file lỗi liên tục không chặn file mới.
     *
     * @return array<int, object>
     */
    public function due(int $limit): array
    {
        return $this->table()
            ->where('status', self::PENDING)
            ->where(fn (Builder $q) => $q->whereNull('retry_at')->orWhere('retry_at', '<=', now()))
            ->orderBy('attempts')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->all();
    }

    public function pendingCount(): int
    {
        return $this->table()->where('status', self::PENDING)->count();
    }

    /** Nhận xử lý một file và hẹn sẵn lần thử sau, nên tiến trình dừng giữa chừng thì file vẫn được làm lại. False: tiến trình khác đã nhận */
    public function claim(object $file): bool
    {
        $attempts = (int) $file->attempts;
        $minutes = self::RETRY_MINUTES[min($attempts, count(self::RETRY_MINUTES) - 1)];

        return $this->table()
            ->where('id', $file->id)
            ->where('status', self::PENDING)
            ->where('attempts', $attempts)
            ->update(['attempts' => $attempts + 1, 'retry_at' => now()->addMinutes($minutes)]) === 1;
    }

    /**
     * File dài nhất trong các file cùng mã cuộc gọi. Chuyển máy trực tiếp tạo thêm một file cùng mã chỉ có đoạn sau,
     * file dài nhất mới có cả cuộc gọi.
     */
    public function isLongestOfCall(object $file): bool
    {
        return $this->othersOfCall($file)
            ->where(fn (Builder $q) => $q
                ->where('wav_bytes', '>', $file->wav_bytes)
                ->orWhere(fn (Builder $same) => $same->where('wav_bytes', $file->wav_bytes)->where('id', '<', $file->id)))
            ->doesntExist();
    }

    /** Tên OGG này sắp chứa nội dung của $file: file khác cùng cuộc gọi đang dùng tên đó phải được đẩy lại với tên riêng */
    public function takeOverName(object $file, string $oggFile): void
    {
        $this->othersOfCall($file)
            ->where('status', self::STORED)
            ->where('ogg_file', $oggFile)
            ->update(['status' => self::PENDING, 'attempts' => 0, 'retry_at' => null]);
    }

    /** Kho đã có đủ $file. File vừa ghi thêm (tổng đài đã sửa kích thước trong bảng) thì không đánh dấu, lượt sau đẩy lại */
    public function markStored(object $file, string $oggFile): bool
    {
        return $this->finish($file, self::STORED, $oggFile);
    }

    /** Cuộc gọi đã quá thời hạn lưu ghi âm: không đẩy lên kho, tổng đài được xóa file gốc */
    public function markExpired(object $file): bool
    {
        return $this->finish($file, self::EXPIRED, null);
    }

    private function finish(object $file, string $status, ?string $oggFile): bool
    {
        return $this->table()
            ->where('id', $file->id)
            ->where('wav_bytes', $file->wav_bytes)
            ->update(['status' => $status, 'ogg_file' => $oggFile, 'retry_at' => null]) === 1;
    }

    private function othersOfCall(object $file): Builder
    {
        return $this->table()->where('call_id', $file->call_id)->where('id', '<>', $file->id);
    }

    private function table(): Builder
    {
        return DB::connection('asteriskcdrdb')->table('recording_archive');
    }
}
