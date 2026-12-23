<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\RecordingConverter;
use App\Services\RecordingStorage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * GET /uploads/recordings/{filename}: link nghe lại của app đã chèn trong Private Note Freshdesk.
 *
 * File ghi âm nằm ngoài public/ nên mọi lượt nghe qua link này đều vào đây (finding A2 vòng 3), Apache không trả thẳng file:
 * - Kho S3 đã có file: chuyển hướng sang link thẳng của kho (RECORDING_S3_PUBLIC_LINK=true) hoặc link tạm thời có chữ ký.
 * - Kho local, file chưa lên được kho, hoặc kho đang lỗi: trả file từ thư mục làm việc (hỗ trợ tua / tải từng đoạn).
 * Chỉ nhận tên có mã kiểm tra; tên cũ recording-<mã cuộc gọi>.ogg đoán được nên không trả dù file còn tồn tại.
 */
final class RecordingFileController extends Controller
{
    private const TEMPORARY_URL_MINUTES = 30;

    public function __construct(
        private readonly RecordingStorage $storage,
        private readonly RecordingConverter $converter,
    ) {}

    public function show(string $filename): Response
    {
        abort_unless(preg_match(RecordingStorage::FILENAME_PATTERN, $filename) === 1, 404);

        $isStoreDown = false;
        try {
            $url = $this->storage->isLocal() ? null : $this->storeUrl($filename);
            if ($url !== null) {
                return redirect()->away($url, 302);
            }
        } catch (Throwable $e) {
            report($e);
            $isStoreDown = true;
        }

        $path = $this->converter->getStorageDir().DIRECTORY_SEPARATOR.$filename;
        if (is_file($path) && filesize($path) > 0) {
            // private: proxy / CDN không được giữ bản sao của file ghi âm
            return new BinaryFileResponse($path, 200, ['Content-Type' => 'audio/ogg'], false);
        }

        abort($isStoreDown ? 503 : 404, $isStoreDown ? 'Kho ghi âm tạm thời không truy cập được' : '');
    }

    /** Link nghe trên kho, null nếu kho chưa có file */
    private function storeUrl(string $filename): ?string
    {
        $key = $this->storage->locate($filename);
        if ($key === null) {
            return null;
        }

        return $this->storage->publicUrl($filename)
            ?? $this->storage->disk()->temporaryUrl($key, now()->addMinutes(self::TEMPORARY_URL_MINUTES), [
                'ResponseContentType' => 'audio/ogg',
            ]);
    }
}
