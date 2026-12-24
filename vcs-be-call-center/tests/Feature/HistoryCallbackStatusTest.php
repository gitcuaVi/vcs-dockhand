<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CallbackTracker;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakesDatabaseLocks;
use Tests\Support\HistoryEndpointFixture;
use Tests\Support\WritesQueueLog;
use Tests\TestCase;

/**
 * Tab Lịch sử: trạng thái xử lý của cuộc nhỡ (bảng callback_cases do calls:sync-callback-cases ghi) không đổi theo khoảng ngày lọc.
 * Cuộc thật UAT 24/12/2026: giờ của dòng là lúc máy bắt đầu reo (09:14:50), sau lúc khách bắt đầu gọi vì còn đoạn nghe lời chào;
 * lọc riêng ngày 24 thì đó là dòng nhỡ cũ nhất của trang và bị mất nhãn "Đã xử lý".
 */
final class HistoryCallbackStatusTest extends TestCase
{
    use FakesDatabaseLocks;
    use HistoryEndpointFixture;
    use RefreshDatabase;
    use WritesQueueLog;

    private const PHONE = '0901234567';

    private const QUEUE = '5000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHistoryFixture();
        $this->registerDatabaseLocks();
        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedBigInteger('tenant_id')->default(1);
            $t->string('call_uniqueid')->nullable();
            $t->string('ticket_id')->nullable();
        });
        Schema::create('callback_cases', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedBigInteger('tenant_id');
            foreach (['case_id', 'phone_key', 'customer_phone', 'queue', 'status', 'completed_by', 'resolution', 'ticket_id', 'owner_fd_user_id', 'owner_name', 'owner_extension'] as $column) {
                $t->string($column)->nullable();
            }
            foreach (['first_missed_at', 'last_missed_at', 'last_event_at', 'last_callback_at', 'completed_at', 'created_at', 'updated_at'] as $column) {
                $t->dateTime($column)->nullable();
            }
            foreach (['missed_count', 'inbound_count', 'callback_count'] as $column) {
                $t->integer($column)->default(0);
            }
            $t->text('missed_call_ids');
            $t->text('history');
        });
        Schema::create('callback_case_sync_state', function (Blueprint $t): void {
            $t->unsignedBigInteger('tenant_id')->primary();
            $t->dateTime('synced_until');
            $t->dateTime('updated_at');
        });
    }

    /** Khách bắt đầu gọi lúc $startedAt (nghe lời chào), máy 2000 reo từ $rangAt, không ai nghe */
    private function missedCall(string $callId, string $startedAt, string $rangAt): void
    {
        $this->cdr($callId, $callId, self::PHONE, self::QUEUE, 'Queue', 'ANSWERED', $startedAt, 40, 'PJSIP/FPT_MobiTrunk-0000001f', 'Local/2000@from-queue-00000011;1');
        $this->cdr($callId, "{$callId}1", self::PHONE, '2000', 'Dial', 'NO ANSWER', $rangAt, 0, 'Local/2000@from-queue-00000011;2', 'PJSIP/2000-0000a1');
        $this->queueEvents($callId, self::QUEUE, ['DID', 'ENTERQUEUE', 'ABANDON'], $rangAt);
    }

    private function answeredCallback(string $callId, string $at): void
    {
        $this->cdr($callId, $callId, '2000', self::PHONE, 'Dial', 'ANSWERED', $at, 6, 'PJSIP/2000-000000b1', 'PJSIP/FPT_MobiTrunk-000000b2');
    }

    /**
     * @return array<string, string|null> [giờ của dòng nhỡ => trạng thái xử lý; null: giao diện hiện nút Gọi lại cho khách]
     */
    private function missedRowStatuses(string $from, string $to): array
    {
        $statuses = [];
        foreach ($this->history(['2000', '2001'], [], $from, $to)['calls'] as $call) {
            if ($call['is_missed']) {
                $statuses[$call['calldate']] = $call['callback']['status'] ?? null;
            }
        }

        return $statuses;
    }

    #[Test]
    public function called_back_row_keeps_its_status_whatever_the_date_filter(): void
    {
        $this->missedCall('1000000001.1', '2026-12-03 08:18:24', '2026-12-03 08:18:46');
        $this->answeredCallback('1000000002.1', '2026-12-03 08:34:40');
        $this->missedCall('1000000003.1', '2026-12-04 09:14:28', '2026-12-04 09:14:50');
        $this->answeredCallback('1000000004.1', '2026-12-04 10:00:30');
        $this->missedCall('1000000005.1', '2026-12-04 10:05:02', '2026-12-04 10:05:24');
        $this->artisan('calls:sync-callback-cases')->assertSuccessful();

        $today = ['2026-12-04 10:05:24' => CallbackTracker::STATUS_NEW, '2026-12-04 09:14:50' => CallbackTracker::STATUS_DONE];

        $this->assertSame($today, $this->missedRowStatuses('2026-12-04', '2026-12-04'));
        $this->assertSame($today + ['2026-12-03 08:18:46' => CallbackTracker::STATUS_DONE], $this->missedRowStatuses('2026-12-03', '2026-12-04'));
    }

    #[Test]
    public function call_not_synced_yet_does_not_take_the_status_of_an_earlier_call(): void
    {
        $this->missedCall('1000000001.1', '2026-12-03 23:00:00', '2026-12-03 23:00:22');
        $this->answeredCallback('1000000002.1', '2026-12-03 23:10:00');
        $this->artisan('calls:sync-callback-cases')->assertSuccessful();
        $this->missedCall('1000000003.1', '2026-12-04 00:30:00', '2026-12-04 00:30:22');

        $this->assertSame(['2026-12-04 00:30:22' => null], $this->missedRowStatuses('2026-12-04', '2026-12-04'));
    }
}
