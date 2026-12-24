<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\RecordingName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RecordingNameTest extends TestCase
{
    #[Test]
    #[DataProvider('recordings')]
    public function reads_the_call_id_and_the_day_folder(string $recording, ?string $callId, ?string $folder): void
    {
        $this->assertSame($callId, RecordingName::callId($recording));
        $this->assertSame($folder, RecordingName::dateFolder($recording));
    }

    /** @return array<string, array{0: string, 1: ?string, 2: ?string}> */
    public static function recordings(): array
    {
        return [
            'tên của tổng đài' => ['20261224-235950-1795000001.11-in-2999-0901234567.wav', '1795000001.11', '2026/12/24/'],
            'URL đầy đủ' => ['http://10.0.0.5:8443/2026/12/24/20261224-101500-1795000001.11-out-0901234567-2999.wav', '1795000001.11', '2026/12/24/'],
            'FreePBX đời cũ' => ['external-2000-0901234567-20261224-101500-1795000001.11.wav', '1795000001.11', '2026/12/24/'],
            'số máy giống ngày tháng' => ['out-20260101-2999-20261224-101500-1795000001.11.wav', '1795000001.11', '2026/12/24/'],
            'không có ngày giờ' => ['q-5000-0901234567-1795000001.7.wav', '1795000001.7', null],
            'ngày không hợp lệ' => ['20261399-101500-1795000001.7-in-2999.wav', '1795000001.7', null],
            'không có mã cuộc gọi' => ['0901234567.wav', null, null],
            'rỗng' => ['', null, null],
        ];
    }
}
