<?php

declare(strict_types=1);

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * QA 11/12/2026: Agent tắt trình duyệt mà không bấm Offline thì dòng trạng thái Sẵn sàng không bao giờ được đóng,
 * báo cáo Thời gian làm việc tính "trực" đến hết ngày (23:59:59). Lệnh agent-status:close-stale-calls nay đóng cả
 * trạng thái trực khi phiên Softphone ngừng báo hoạt động (30 giây một lần) quá --presence-minutes.
 */
final class CloseStalePresenceStatusTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-12-11 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW));
        Schema::create('agent_status_logs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->string('fd_user_id', 64);
            $t->string('agent_name', 128)->nullable();
            $t->string('extension', 32);
            $t->string('hotdesk_session_key', 64);
            $t->string('status', 32);
            $t->string('reason_name', 128)->nullable();
            $t->string('reason_note', 255)->nullable();
            $t->string('call_id', 64)->nullable();
            $t->dateTime('started_at');
            $t->dateTime('ended_at')->nullable();
            $t->unsignedInteger('duration_seconds')->nullable();
            $t->dateTime('last_seen_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function row(string $status, string $startedAt, string $sessionKey = 'sess-1', ?string $reason = null): int
    {
        return (int) DB::table('agent_status_logs')->insertGetId([
            'tenant_id' => 1, 'fd_user_id' => '1004', 'agent_name' => 'vi.tran', 'extension' => '2004',
            'hotdesk_session_key' => $sessionKey, 'status' => $status, 'reason_name' => $reason,
            'started_at' => $startedAt, 'ended_at' => null, 'duration_seconds' => null,
        ]);
    }

    /** Phiên Softphone báo hoạt động lần cuối vào $seenAt (cùng khóa cache với CallTicketController) */
    private function seen(string $sessionKey, string $seenAt): void
    {
        Cache::put('cti_softphone_seen:1:1004:'.substr(hash('sha256', $sessionKey), 0, 32), Carbon::parse($seenAt)->getTimestamp(), 3600);
    }

    private function ended(int $id): ?string
    {
        $value = DB::table('agent_status_logs')->where('id', $id)->value('ended_at');

        return $value === null ? null : (string) $value;
    }

    #[Test]
    public function available_row_is_closed_at_last_seen_when_the_softphone_went_silent(): void
    {
        $id = $this->row('AVAILABLE', '2026-12-11 06:00:00');
        $this->seen('sess-1', '2026-12-11 08:30:00');

        Artisan::call('agent-status:close-stale-calls');

        $this->assertSame('2026-12-11 08:30:00', $this->ended($id));
        $this->assertSame(9000, (int) DB::table('agent_status_logs')->where('id', $id)->value('duration_seconds'));
    }

    #[Test]
    public function available_row_of_an_active_softphone_stays_open(): void
    {
        $id = $this->row('AVAILABLE', '2026-12-11 06:00:00');
        $this->seen('sess-1', '2026-12-11 09:59:30');

        Artisan::call('agent-status:close-stale-calls');

        $this->assertNull($this->ended($id));
    }

    #[Test]
    public function available_row_seen_within_the_presence_threshold_stays_open(): void
    {
        $id = $this->row('AVAILABLE', '2026-12-11 06:00:00');
        $this->seen('sess-1', '2026-12-11 09:50:00'); // 10 phút trước, ngưỡng mặc định 15 phút

        Artisan::call('agent-status:close-stale-calls');

        $this->assertNull($this->ended($id));
    }

    #[Test]
    public function paused_row_with_a_reason_is_closed_like_available(): void
    {
        $id = $this->row('UNAVAILABLE', '2026-12-11 07:00:00', 'sess-1', 'ACW');
        $this->seen('sess-1', '2026-12-11 07:45:00');

        Artisan::call('agent-status:close-stale-calls');

        $this->assertSame('2026-12-11 07:45:00', $this->ended($id));
    }

    #[Test]
    public function presence_row_without_activity_data_is_not_closed_early(): void
    {
        // Cache vừa bị xóa (tạo lại container): phiên đang hoạt động sẽ báo lại ngay, không đóng nhầm
        $id = $this->row('AVAILABLE', '2026-12-11 02:00:00');

        Artisan::call('agent-status:close-stale-calls');

        $this->assertNull($this->ended($id));
    }

    #[Test]
    public function presence_row_without_activity_data_older_than_a_day_is_closed_at_its_start(): void
    {
        // Dòng mở từ hôm trước, không còn dấu vết hoạt động: không suy diễn thời gian trực
        $id = $this->row('AVAILABLE', '2026-12-10 00:03:00');

        Artisan::call('agent-status:close-stale-calls');

        $this->assertSame('2026-12-10 00:03:00', $this->ended($id));
        $this->assertSame(0, (int) DB::table('agent_status_logs')->where('id', $id)->value('duration_seconds'));
    }

    #[Test]
    public function available_row_is_closed_at_stored_last_seen_when_the_cache_was_lost(): void
    {
        // Tạo lại container: cache trống nhưng mốc hoạt động còn trên dòng trạng thái
        $id = $this->row('AVAILABLE', '2026-12-11 06:00:00');
        DB::table('agent_status_logs')->where('id', $id)->update(['last_seen_at' => '2026-12-11 08:30:00']);

        Artisan::call('agent-status:close-stale-calls');

        $this->assertSame('2026-12-11 08:30:00', $this->ended($id));
        $this->assertSame(9000, (int) DB::table('agent_status_logs')->where('id', $id)->value('duration_seconds'));
    }

    #[Test]
    public function the_later_of_cache_and_stored_last_seen_wins(): void
    {
        $id = $this->row('AVAILABLE', '2026-12-11 06:00:00');
        DB::table('agent_status_logs')->where('id', $id)->update(['last_seen_at' => '2026-12-11 08:00:00']);
        $this->seen('sess-1', '2026-12-11 08:30:00');

        Artisan::call('agent-status:close-stale-calls');

        $this->assertSame('2026-12-11 08:30:00', $this->ended($id));
    }

    #[Test]
    public function stored_last_seen_within_the_threshold_keeps_the_row_open_without_cache(): void
    {
        $id = $this->row('AVAILABLE', '2026-12-11 06:00:00');
        DB::table('agent_status_logs')->where('id', $id)->update(['last_seen_at' => '2026-12-11 09:55:00']);

        Artisan::call('agent-status:close-stale-calls');

        $this->assertNull($this->ended($id));
    }

    #[Test]
    public function call_statuses_keep_their_shorter_threshold(): void
    {
        $stuck = $this->row('IN_CALL', '2026-12-11 09:00:00', 'sess-stuck');
        $this->seen('sess-stuck', '2026-12-11 09:20:00');
        $live = $this->row('IN_CALL', '2026-12-11 09:00:00', 'sess-live');
        $this->seen('sess-live', '2026-12-11 09:58:00');

        Artisan::call('agent-status:close-stale-calls');

        $this->assertSame('2026-12-11 09:20:00', $this->ended($stuck));
        $this->assertNull($this->ended($live));
    }

    #[Test]
    public function offline_markers_and_closed_rows_are_left_alone(): void
    {
        $offline = (int) DB::table('agent_status_logs')->insertGetId([
            'tenant_id' => 1, 'fd_user_id' => '1004', 'extension' => '2004', 'hotdesk_session_key' => 'sess-1', 'status' => 'OFFLINE',
            'started_at' => '2026-12-10 20:00:00', 'ended_at' => '2026-12-10 20:00:00', 'duration_seconds' => 0,
        ]);
        $closed = (int) DB::table('agent_status_logs')->insertGetId([
            'tenant_id' => 1, 'fd_user_id' => '1004', 'extension' => '2004', 'hotdesk_session_key' => 'sess-1', 'status' => 'AVAILABLE',
            'started_at' => '2026-12-10 08:00:00', 'ended_at' => '2026-12-10 12:00:00', 'duration_seconds' => 14400,
        ]);

        Artisan::call('agent-status:close-stale-calls');

        $this->assertSame('2026-12-10 20:00:00', $this->ended($offline));
        $this->assertSame('2026-12-10 12:00:00', $this->ended($closed));
    }

    #[Test]
    public function dry_run_does_not_change_anything(): void
    {
        $id = $this->row('AVAILABLE', '2026-12-11 06:00:00');
        $this->seen('sess-1', '2026-12-11 08:30:00');

        Artisan::call('agent-status:close-stale-calls', ['--dry-run' => true]);

        $this->assertNull($this->ended($id));
    }
}
