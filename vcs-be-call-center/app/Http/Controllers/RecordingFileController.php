<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\RecordingStorage;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * GET /uploads/recordings/{filename}: link nghe lại đã chèn trong Private Note Freshdesk.
 *
 * File có trên đĩa thì Apache trả thẳng, không vào tới đây. Request chỉ tới controller này khi máy không có file
 * (kho ghi âm là S3): chuyển hướng sang link tạm thời của bucket (hỗ trợ tua / tải từng đoạn).
 */
final class RecordingFileController extends Controller
{
    private const TEMPORARY_URL_MINUTES = 30;

    public function __construct(private readonly RecordingStorage $storage) {}

    public function show(string $filename): RedirectResponse
    {
        abort_unless(preg_match(RecordingStorage::FILENAME_PATTERN, $filename) === 1, 404);
        abort_if($this->storage->isLocal(), 404);

        try {
            $key = $this->storage->locate($filename);
            abort_if($key === null, 404);
            $url = $this->storage->disk()->temporaryUrl($key, now()->addMinutes(self::TEMPORARY_URL_MINUTES), [
                'ResponseContentType' => 'audio/ogg',
            ]);
        } catch (HttpException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            abort(503, 'Kho ghi âm tạm thời không truy cập được');
        }

        return redirect()->away($url, 302);
    }
}
