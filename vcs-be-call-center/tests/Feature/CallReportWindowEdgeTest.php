<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Group;
use App\Services\CallReportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\HistoryEndpointFixture;
use Tests\TestCase;

/**
 * Một cuộc gọi hàng đợi nhiều vòng đổ chuông (mô phỏng cuộc thật 03/12/2026 20:27:26, hết thời gian chờ sau 60 giây) có nhiều dòng cdr
 * cách nhau 20 giây. Mốc đầu / cuối của khoảng đọc rơi giữa cuộc gọi không được tách cuộc gọi thành hai bản:
 * mỗi cuộc chỉ thuộc khoảng chứa thời điểm bắt đầu và luôn đủ các chặng (lỗi gốc: báo cáo #6 "Xử lý cuộc gọi nhỡ" ghi 2 lần cùng một cuộc).
 */
final class CallReportWindowEdgeTest extends TestCase
{
    use HistoryEndpointFixture;
    use RefreshDatabase;

    private const CALL = '1796304446.5451';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHistoryFixture();
        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedBigInteger('tenant_id')->default(1);
            $t->string('call_uniqueid')->nullable();
            $t->string('ticket_id')->nullable();
        });
        $this->seedTimedOutCall();
    }

    /**
     * Khách chờ 60 giây, 3 vòng đổ chuông 2000 / 2001 (mỗi vòng 15 giây, cách nhau 20 giây), hết thời gian chờ.
     * Như cdr thật: mỗi vòng có một dòng Queue của khách (cùng uniqueid = linkedid) và một dòng Dial cho từng máy, cuối cùng là dòng Hangup.
     */
    private function seedTimedOutCall(): void
    {
        foreach (['10:00:00', '10:00:20', '10:00:40'] as $i => $time) {
            foreach (['2000', '2001'] as $ext) {
                $this->cdr(self::CALL, self::CALL, '0967424722', '5000', 'Queue', 'NO ANSWER', "2026-12-04 {$time}", 15, 'PJSIP/FPT_Trunk-0000a0', "Local/{$ext}@from-queue-0000{$i};1");
                $this->cdr(self::CALL, self::CALL.".{$i}{$ext}", '0967424722', $ext, 'Dial', 'NO ANSWER', "2026-12-04 {$time}", 0, "Local/{$ext}@from-queue-0000{$i};2", "PJSIP/{$ext}-0000a1");
            }
        }
        $this->cdr(self::CALL, self::CALL, '0967424722', 'hangup', 'Hangup', 'ANSWERED', '2026-12-04 10:01:00', 0, 'PJSIP/FPT_Trunk-0000a0', '');
        $events = [['10:00:00', 'NONE', 'DID', '02873000593'], ['10:00:00', 'NONE', 'ENTERQUEUE', '']];
        foreach (['10:00:15', '10:00:35', '10:00:55'] as $time) {
            foreach (['2000', '2001'] as $ext) {
                $events[] = [$time, $ext, 'RINGNOANSWER', '15000'];
            }
        }
        $events[] = ['10:01:00', 'NONE', 'EXITWITHTIMEOUT', '1'];
        foreach ($events as [$time, $agent, $event, $data1]) {
            DB::connection('voice_server_1')->table('queue_log')->insert([
                'time' => "2026-12-04 {$time}.000000", 'callid' => self::CALL, 'queuename' => '5000', 'agent' => $agent, 'event' => $event, 'data1' => $data1,
                'data2' => '', 'data3' => $event === 'EXITWITHTIMEOUT' ? '60' : '',
            ]);
        }
    }

    private function service(): CallReportService
    {
        return new CallReportService(Group::findOrFail(1));
    }

    /**
     * @return array<int, string>
     */
    private function callIds(string $from, string $to): array
    {
        return array_column($this->service()->fetchCalls("2026-12-04 {$from}", "2026-12-04 {$to}"), 'call_id');
    }

    #[Test]
    public function window_starting_in_the_middle_of_a_call_does_not_return_a_partial_copy(): void
    {
        // Mốc đầu 10:00:30 rơi giữa cuộc (cuộc bắt đầu 10:00:00): cuộc này thuộc khoảng trước
        $this->assertSame([], $this->callIds('10:00:30', '12:00:00'));
        $this->assertSame([], $this->callIds('10:00:01', '12:00:00'));
    }

    #[Test]
    public function window_ending_in_the_middle_of_a_call_still_returns_the_whole_call_once(): void
    {
        $calls = $this->service()->fetchCalls('2026-12-04 09:00:00', '2026-12-04 10:00:10');

        $this->assertCount(1, $calls);
        $this->assertSame(self::CALL, $calls[0]['call_id']);
        $this->assertSame(strtotime('2026-12-04 10:00:00'), $calls[0]['start_ts']);
        $this->assertSame('TIMEOUT', $calls[0]['result']);
    }

    #[Test]
    public function adjacent_windows_cutting_through_the_call_return_it_exactly_once(): void
    {
        foreach (['10:00:10', '10:00:30', '10:00:50', '10:00:59'] as $cut) {
            $before = $this->callIds('00:00:00', $cut);
            $after = $this->callIds($cut, '23:59:59');

            $this->assertSame([self::CALL], array_merge($before, $after), "cắt tại {$cut}");
        }
    }

    /**
     * Các câu truy vấn kiểm "cuộc đã bắt đầu trước mốc đầu" (calldate < mốc đầu) trong lúc dựng báo cáo.
     *
     * @return array<int, array{sql: string, bindings: array<int, mixed>}>
     */
    private function earlierLookups(callable $run): array
    {
        $queries = [];
        DB::connection('asteriskcdrdb')->listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, '"calldate" < ?')) {
                $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
            }
        });
        $run();

        return $queries;
    }

    #[Test]
    public function the_lookup_of_calls_started_before_the_window_reads_only_calls_of_the_window(): void
    {
        // N10: 40 cuộc của người khác trong 6 giờ trước kỳ không được nạp vào bộ nhớ
        foreach (range(1, 40) as $i) {
            $this->cdr("1796300000.{$i}", "1796300000.{$i}", '0911111111', '5000', 'Queue', 'NO ANSWER', '2026-12-04 08:30:00', 0, 'PJSIP/T-0001', 'Local/2000@x');
        }

        $queries = $this->earlierLookups(fn () => $this->callIds('10:00:30', '12:00:00'));

        $this->assertNotEmpty($queries);
        foreach ($queries as $query) {
            $this->assertStringContainsString('"linkedid" in', $query['sql'], 'Phải lọc theo mã cuộc gọi của kỳ báo cáo');
            $this->assertNotContains('1796300000.1', $query['bindings']);
        }
    }

    #[Test]
    public function the_lookup_is_split_into_chunks_for_a_large_window(): void
    {
        $rows = [];
        foreach (range(1, 1100) as $i) {
            $rows[] = [
                'uniqueid' => "1796310000.{$i}", 'linkedid' => "1796310000.{$i}", 'src' => '0922222222', 'dst' => '5000', 'lastapp' => 'Queue',
                'disposition' => 'NO ANSWER', 'calldate' => '2026-12-04 11:00:00', 'billsec' => 0, 'duration' => 15, 'channel' => 'PJSIP/T-0002', 'dstchannel' => 'Local/2000@x',
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::connection('asteriskcdrdb')->table('cdr')->insert($chunk);
        }

        $queries = $this->earlierLookups(fn () => $this->callIds('10:00:30', '12:00:00'));

        $this->assertGreaterThanOrEqual(3, count($queries), '1100 cuộc chia thành ít nhất 3 đợt (500/đợt)');
    }

    #[Test]
    public function call_starting_exactly_at_the_window_start_is_included(): void
    {
        $this->assertSame([self::CALL], $this->callIds('10:00:00', '10:00:00'));
    }
}
