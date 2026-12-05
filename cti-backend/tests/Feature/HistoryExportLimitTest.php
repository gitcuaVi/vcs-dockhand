<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\HistoryEndpointFixture;
use Tests\TestCase;

/**
 * Lịch sử cuộc gọi: giới hạn số dòng CDR đọc mỗi lần (xem 5.000, xuất file 10.000) và cờ `truncated`
 * báo dữ liệu bị cắt để app cảnh báo thay vì xuất thiếu âm thầm.
 */
final class HistoryExportLimitTest extends TestCase
{
    use HistoryEndpointFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Dựng hàng chục nghìn dòng CDR trong SQLite :memory: cần hơn mức mặc định 128M của CLI
        ini_set('memory_limit', '1G');
        $this->setUpHistoryFixture();
    }

    /** Thêm $count cuộc gọi nhỡ vào máy 2001, mỗi cuộc một dòng CDR */
    private function seedMissedCalls(int $count): void
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'uniqueid' => "u{$i}", 'linkedid' => "u{$i}", 'src' => '0912345678', 'dst' => '2001', 'lastapp' => 'Dial',
                'disposition' => 'NO ANSWER', 'calldate' => '2026-12-04 '.gmdate('H:i:s', $i % 86400), 'billsec' => 0, 'duration' => 15,
                'channel' => 'PJSIP/FPT_Trunk-0000b0', 'dstchannel' => 'PJSIP/2001-0000b1',
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::connection('asteriskcdrdb')->table('cdr')->insert($chunk);
        }
    }

    #[Test]
    public function small_period_is_not_marked_truncated(): void
    {
        $this->seedMissedCalls(3);

        $data = $this->history(['2000', '2001'], ['export' => 1]);

        $this->assertFalse($data['truncated']);
        $this->assertSame(3, $data['pagination']['total_records']);
    }

    #[Test]
    public function normal_view_reads_5000_rows_and_reports_truncation(): void
    {
        $this->seedMissedCalls(5200);

        $data = $this->history(['2000', '2001']);

        $this->assertTrue($data['truncated']);
        $this->assertSame(5000, $data['pagination']['total_records']);
    }

    #[Test]
    public function export_reads_up_to_10000_rows(): void
    {
        $this->seedMissedCalls(5200);

        $data = $this->history(['2000', '2001'], ['export' => 1]);

        $this->assertFalse($data['truncated']);
        $this->assertSame(5200, $data['pagination']['total_records']);
        $this->assertCount(5200, $data['calls']);
    }

    #[Test]
    public function export_over_10000_rows_is_truncated_and_flagged(): void
    {
        $this->seedMissedCalls(10200);

        $data = $this->history(['2000', '2001'], ['export' => 1]);

        $this->assertTrue($data['truncated']);
        $this->assertSame(10000, $data['pagination']['total_records']);
    }
}
