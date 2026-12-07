<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallFlowSession;
use App\Services\CallFlowService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Thử thật 06/12/2026 15:40 và 15:46 (UAT): Agent rời hội nghị trước, Agent cuối rời sau thì Wrap-up chỉ về Agent cuối.
 * Phiên hội nghị lưu mã chặng của máy khác (…5862) nên check-wrapup của chủ trì (mã khách …5858) không tìm ra phiên,
 * Backend tạo phiên 'normal' dự phòng và mở thêm popup cho chủ trì. Phiên vừa bàn giao cho Agent khác không được sinh popup thứ hai.
 */
final class WrapupHandoffGuardTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '0967424722';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('call_flow_sessions', function (Blueprint $t): void {
            $t->id();
            $t->integer('tenant_id')->default(1);
            foreach (['root_call_id', 'canonical_call_uniqueid', 'customer_call_id', 'current_leg_id', 'customer_phone', 'flow_type',
                'flow_status', 'status', 'source_extension', 'from_extension', 'target_extension', 'to_extension',
                'current_owner_extension', 'ticket_id', 'room_id', 'ticket_granted_agent'] as $col) {
                $t->string($col)->nullable();
            }
            $t->boolean('answered')->default(false);
            $t->boolean('customer_connected')->default(true);
            $t->boolean('wrapup_processed')->default(false);
            $t->text('left_agents')->nullable();
            $t->dateTime('ended_at')->nullable();
            $t->timestamps();
        });
        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(1);
            $t->string('call_uniqueid')->nullable();
            $t->string('ticket_id')->nullable();
            $t->string('ticket_subject')->nullable();
            $t->string('status')->nullable();
        });
    }

    /** Phiên hội nghị #412 thật: chủ trì 2002, khách mời 2000 là Agent cuối nên được cấp Wrap-up */
    private function endedConference(string $storedCallId = '1796546423.5862'): CallFlowSession
    {
        return CallFlowSession::create([
            'tenant_id' => 1, 'root_call_id' => $storedCallId, 'canonical_call_uniqueid' => $storedCallId, 'customer_call_id' => $storedCallId,
            'customer_phone' => self::PHONE, 'flow_type' => CallFlowSession::FLOW_CONFERENCE,
            'flow_status' => CallFlowSession::STATUS_COMPLETED, 'status' => CallFlowSession::STATUS_COMPLETED,
            'source_extension' => '2002', 'from_extension' => '2002', 'to_extension' => '2000',
            'current_owner_extension' => '2000', 'ticket_granted_agent' => '2000',
            'wrapup_processed' => true, 'answered' => true, 'room_id' => 'conf_2002', 'ended_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function endedTransfer(string $type, string $status, string $owner): CallFlowSession
    {
        return CallFlowSession::create([
            'tenant_id' => 1, 'root_call_id' => '1796000000.1111', 'canonical_call_uniqueid' => '1796000000.1111', 'customer_call_id' => '1796000000.1111',
            'customer_phone' => self::PHONE, 'flow_type' => $type, 'flow_status' => $status, 'status' => CallFlowSession::STATUS_COMPLETED,
            'source_extension' => '2001', 'from_extension' => '2001', 'to_extension' => '2000', 'target_extension' => '2000',
            'current_owner_extension' => $owner, 'wrapup_processed' => false, 'answered' => true, 'ended_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** Máy chủ trì hỏi Wrap-up bằng mã thật của khách (…5858, chặng …5864), không trùng mã đã lưu trong phiên hội nghị */
    private function hostCheck(array $override = []): array
    {
        return CallFlowService::decideWrapup(array_merge([
            'tenant_id' => 1, 'root_call_id' => '1796546423.5858', 'leg_id' => '1796546423.5864', 'agent_extension' => '2002',
            'answered' => true, 'wrapup_trigger' => 'customer_hangup', 'local_flow_type' => 'normal',
            'customer_phone' => self::PHONE, 'call_start_time' => time() - 60,
        ], $override));
    }

    private function normalSessions(): int
    {
        return CallFlowSession::where('flow_type', CallFlowSession::FLOW_NORMAL)->count();
    }

    #[Test]
    public function host_who_left_conference_gets_no_second_wrapup(): void
    {
        $this->endedConference();

        $decision = $this->hostCheck();

        $this->assertFalse($decision['show_wrapup']);
        $this->assertSame('HANDED_OFF_TO_OTHER_AGENT', $decision['reason']);
        $this->assertSame('2000', $decision['owner_extension']);
        $this->assertSame(0, $this->normalSessions(), 'Không được sinh phiên normal dự phòng cho chủ trì');
    }

    #[Test]
    public function granted_agent_check_finds_session_and_is_not_opened_twice(): void
    {
        $this->endedConference();

        $decision = $this->hostCheck(['agent_extension' => '2000', 'leg_id' => '1796546423.5862', 'root_call_id' => '1796546423.5862']);

        $this->assertSame('2000', CallFlowSession::first()->ticket_granted_agent);
        $this->assertFalse($decision['show_wrapup'], 'Phiên đã wrap-up rồi (ALREADY_WRAPPED_UP), không mở lần hai');
    }

    #[Test]
    public function new_call_started_after_conference_ended_still_gets_wrapup(): void
    {
        $this->endedConference();

        // Cuộc gọi mới của cùng khách bắt đầu sau khi hội nghị đã kết thúc
        $decision = $this->hostCheck(['root_call_id' => '1796546900.6000', 'leg_id' => '1796546900.6001', 'call_start_time' => time() + 30]);

        $this->assertTrue($decision['show_wrapup']);
        $this->assertSame(1, $this->normalSessions());
    }

    #[Test]
    public function different_customer_still_gets_wrapup(): void
    {
        $this->endedConference();

        $decision = $this->hostCheck(['customer_phone' => '0365186563', 'root_call_id' => '1796546900.6000', 'leg_id' => '1796546900.6001']);

        $this->assertTrue($decision['show_wrapup']);
    }

    #[Test]
    public function handoff_older_than_window_does_not_block(): void
    {
        $session = $this->endedConference();
        DB::table('call_flow_sessions')->where('id', $session->id)->update([
            'updated_at' => date('Y-m-d H:i:s', time() - 3600), 'ended_at' => date('Y-m-d H:i:s', time() - 3600),
        ]);

        $decision = $this->hostCheck(['call_start_time' => 0]);

        $this->assertTrue($decision['show_wrapup']);
    }

    #[Test]
    public function transfer_source_gets_no_wrapup_after_completed_transfer(): void
    {
        foreach ([CallFlowSession::FLOW_BLIND_TRANSFER, CallFlowSession::FLOW_ATTENDED_TRANSFER] as $type) {
            CallFlowSession::query()->delete();
            $this->endedTransfer($type, CallFlowSession::STATUS_COMPLETED, '2000');

            $decision = $this->hostCheck(['agent_extension' => '2001']);

            $this->assertFalse($decision['show_wrapup'], $type);
            $this->assertSame('HANDED_OFF_TO_OTHER_AGENT', $decision['reason'], $type);
            $this->assertSame('2000', $decision['owner_extension'], $type);
        }
    }

    #[Test]
    public function transfer_target_still_gets_wrapup(): void
    {
        $this->endedTransfer(CallFlowSession::FLOW_BLIND_TRANSFER, CallFlowSession::STATUS_COMPLETED, '2000');

        $decision = $this->hostCheck(['agent_extension' => '2000']);

        $this->assertTrue($decision['show_wrapup']);
    }

    #[Test]
    public function failed_blind_transfer_keeps_wrapup_with_source(): void
    {
        // Máy đích không nghe: quyền trả về máy chuyển (owner = máy chuyển), phải có Wrap-up
        $this->endedTransfer(CallFlowSession::FLOW_BLIND_TRANSFER, CallFlowSession::STATUS_FAILED, '2001');

        $decision = $this->hostCheck(['agent_extension' => '2001']);

        $this->assertTrue($decision['show_wrapup']);
    }
}
