<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\HistoryEndpointFixture;
use Tests\TestCase;

/**
 * QA 11/12/2026: file xuất Lịch sử ghi số hotline vào cột Máy nhánh, Agent trống, Thời lượng ghi âm toàn "--".
 * File xuất lấy đúng các dòng của API Lịch sử, nên API phải trả sẵn máy nhánh thật (agent_extension), số khách (customer_phone)
 * và thời gian của chặng được ghi âm (recording_billsec) cho cuộc gọi ra qua trunk (CDR ghi src = số hotline).
 */
final class HistoryExportFieldsTest extends TestCase
{
    use HistoryEndpointFixture;
    use RefreshDatabase;

    private const HOTLINE = '02873013309';

    private const CUSTOMER = '0705688596';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHistoryFixture();
    }

    /** Cuộc gọi ra của một máy lẻ qua trunk: CDR src = hotline, channel = máy lẻ, dst = số khách */
    private function trunkCall(string $id, string $ext, string $at, string $disposition, int $billsec, ?string $recordingFile): void
    {
        DB::connection('asteriskcdrdb')->table('cdr')->insert([
            'uniqueid' => $id, 'linkedid' => $id, 'src' => self::HOTLINE, 'dst' => self::CUSTOMER, 'lastapp' => 'Dial',
            'disposition' => $disposition, 'calldate' => $at, 'billsec' => $billsec, 'duration' => max($billsec, 10),
            'channel' => "PJSIP/{$ext}-0000a1", 'dstchannel' => 'PJSIP/trunk-0000a2', 'recordingfile' => $recordingFile,
        ]);
    }

    #[Test]
    public function outbound_call_via_trunk_reports_the_real_extension_and_the_customer_number(): void
    {
        $this->trunkCall('T1', '2003', '2026-12-04 10:00:00', 'ANSWERED', 20, '2026/12/04/out-0705688596-2003-T1.wav');

        $calls = $this->history([])['calls'];

        $this->assertCount(1, $calls);
        $this->assertSame('outbound', $calls[0]['direction']);
        $this->assertSame(self::CUSTOMER, $calls[0]['customer_phone']);
        $this->assertSame('2003', $calls[0]['agent_extension'], 'cột Máy nhánh không được là số hotline');
    }

    #[Test]
    public function recorded_call_carries_the_talk_time_of_the_recorded_leg_as_an_estimate_of_the_file_length(): void
    {
        $this->trunkCall('T2', '2003', '2026-12-04 10:10:00', 'ANSWERED', 20, '2026/12/04/out-0705688596-2003-T2.wav');

        $call = $this->history([])['calls'][0];

        $this->assertSame(20, $call['recording_billsec']);
        $this->assertNull($call['recording_duration_seconds'], 'chưa đo file ghi âm');
    }

    #[Test]
    public function call_without_a_recording_has_no_recording_duration(): void
    {
        $this->trunkCall('T3', '2003', '2026-12-04 10:20:00', 'NO ANSWER', 0, null);

        $call = $this->history([])['calls'][0];

        $this->assertNull($call['recording_billsec']);
        $this->assertNull($call['recording_duration_seconds']);
    }
}
