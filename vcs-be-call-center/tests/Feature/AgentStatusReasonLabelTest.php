<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\HistoryEndpointFixture;
use Tests\TestCase;

/**
 * Báo cáo thời gian làm việc: lý do tạm nghỉ là chữ có dấu (vd. "Tạm dừng") phải giữ nguyên chữ,
 * mã lý do trong danh mục (LUNCH, WC...) vẫn gộp chung không phân biệt hoa thường.
 */
final class AgentStatusReasonLabelTest extends TestCase
{
    use HistoryEndpointFixture;
    use RefreshDatabase;

    private const DAY = '2026-12-04';

    private const PAUSED = 'Tạm dừng';

    private const RANGE = ['from' => self::DAY, 'to' => self::DAY, 'time_from' => '08:00', 'time_to' => '18:00'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHistoryFixture();
        $this->unavailable(self::PAUSED, '09:00:00', '09:10:00');
        $this->unavailable('lunch', '12:00:00', '12:30:00');
        $this->unavailable('LUNCH', '13:00:00', '13:05:00');
    }

    private function unavailable(string $reason, string $from, string $to): void
    {
        DB::table('agent_status_logs')->insert([
            'tenant_id' => 1, 'fd_user_id' => '1001', 'agent_name' => 'Agent A', 'extension' => '2000', 'hotdesk_session_key' => 's1',
            'status' => 'UNAVAILABLE', 'reason_name' => $reason, 'started_at' => self::DAY.' '.$from, 'ended_at' => self::DAY.' '.$to,
        ]);
    }

    #[Test]
    public function summary_keeps_vietnamese_reason_text(): void
    {
        $data = $this->postJson('/api/v1/agent-status/report-summary', self::RANGE, $this->historyHeaders())->assertOk()->json('data');

        $this->assertSame([self::PAUSED => 600, 'LUNCH' => 2100], $data['agents'][0]['by_reason']);
        $codes = array_column($data['reasons'], 'reason_code');
        $this->assertContains(self::PAUSED, $codes);
        $this->assertSame(1, count(array_keys($codes, 'LUNCH', true)));
    }

    #[Test]
    public function day_report_uses_the_same_reason_keys_as_the_summary(): void
    {
        $days = $this->postJson('/api/v1/agent-status/report-days', ['fd_user_id' => '1001'] + self::RANGE, $this->historyHeaders())->assertOk()->json('data');

        $this->assertSame([self::PAUSED => 600, 'LUNCH' => 2100], $days[0]['by_reason']);
    }
}
