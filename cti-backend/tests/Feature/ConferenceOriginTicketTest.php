<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CallFlowService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Hội nghị bắt đầu từ cuộc gọi bấm từ Ticket: phiên hội nghị giữ Ticket gốc để Agent nhận Wrap-up
 * (chủ trì hoặc máy được mời) tự gán vào Ticket đó qua call_context.ticket_id / existing_ticket.
 */
final class ConferenceOriginTicketTest extends TestCase
{
    use RefreshDatabase;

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

    #[Test]
    public function conference_session_keeps_origin_ticket_for_wrapup_owner(): void
    {
        $session = CallFlowService::createConferenceSession('1796205011.4902', 'conf_2002', '2002', '2001', '0365186563', '1796205011.4902', '20183');

        $this->assertSame('20183', CallFlowService::formatCallContext($session)['ticket_id']);
        $this->assertSame('20183', CallFlowService::findExistingTicketForSession($session)['id']);
    }

    #[Test]
    public function pending_invite_keeps_wrapup_with_host_until_merged(): void
    {
        // Đang mời (máy được mời chưa nghe): cuộc gọi kết thúc lúc này thì chủ trì nhận Wrap-up như cuộc gọi thường
        $invite = CallFlowService::createConferenceSession('1796205011.4902', 'conf_2002', '2002', '2001', '0365186563', '1796205011.4902', '20183', true);
        $this->assertSame('ringing', $invite->flow_status);
        $this->assertSame('2002', $invite->ticket_granted_agent);

        // Máy được mời nghe, đã vào phòng: Wrap-up theo lượt rời phòng
        $merged = CallFlowService::markConferenceMerged((int) $invite->id, '2002');
        $this->assertSame('active', $merged->flow_status);
        $this->assertNull($merged->ticket_granted_agent);
        $this->assertSame('20183', $merged->ticket_id);
    }

    #[Test]
    public function rejected_invite_is_cancelled_and_host_keeps_wrapup(): void
    {
        $invite = CallFlowService::createConferenceSession('1796205011.4902', 'conf_2002', '2002', '2001', '0365186563', null, null, true);

        $this->assertNull(CallFlowService::markConferenceInviteEnded((int) $invite->id, '2001'), 'Chỉ chủ trì được hủy lời mời của mình');
        $ended = CallFlowService::markConferenceInviteEnded((int) $invite->id, '2002');

        $this->assertSame('cancelled', $ended->flow_status);
        $this->assertSame('completed', $ended->status);
        $this->assertSame('2002', $ended->ticket_granted_agent);
        $this->assertSame('Mời hội nghị: 2002 → 2001 (không tham gia)', CallFlowService::getFlowMapByCallIds(['1796205011.4902'])['1796205011.4902']['flow_title']);
    }

    #[Test]
    public function wrapup_after_rejected_invite_keeps_not_joined_label(): void
    {
        // Thử thật 03/12 10:21: 2002 từ chối -> cancelled; khách gác máy -> cấp Wrap-up cho 2000 từng ghi đè thành 'ended'
        // nên Lịch sử lại hiện "Hội nghị 3 bên"
        config(['database.connections.asteriskcdrdb' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        Schema::connection('asteriskcdrdb')->create('cdr', function (Blueprint $t): void {
            foreach (['uniqueid', 'linkedid', 'src', 'dst', 'channel', 'dstchannel', 'disposition', 'calldate'] as $col) {
                $t->string($col)->nullable();
            }
            $t->integer('billsec')->default(0);
        });
        $invite = CallFlowService::createConferenceSession('1796268072.5150', 'conf_2000', '2000', '2002', '0967424722', '1796268072.5150', '20195', true);
        CallFlowService::markConferenceInviteEnded((int) $invite->id, '2000');

        $decision = CallFlowService::decideWrapup(['root_call_id' => '1796268072.5150', 'agent_extension' => '2000', 'answered' => true]);

        $this->assertTrue($decision['show_wrapup']);
        $this->assertSame('2000', $decision['owner_extension']);
        $this->assertSame('cancelled', $invite->fresh()->flow_status);
        $this->assertSame('Mời hội nghị: 2000 → 2002 (không tham gia)', CallFlowService::getFlowMapByCallIds(['1796268072.5150'])['1796268072.5150']['flow_title']);
    }

    #[Test]
    public function invite_legs_are_recognised_but_real_consultation_is_not(): void
    {
        // Thử thật 03/12 10:11: phiên mời tạo 10:11:30, 2000 gọi 2002 lúc 10:11:31 -> chặng mời, không phải tham vấn
        $invite = CallFlowService::createConferenceSession('1796267452.5119', 'conf_2000', '2000', '2002', '0967424722', null, null, true);
        $createdAt = strtotime((string) $invite->created_at);
        $legs = [
            ['uid' => '1796267491.5123', 'lid' => '1796267491.5123', 'src' => '2000', 'dst' => '2002', 'startTs' => $createdAt + 1],
            ['uid' => '1796267600.5130', 'lid' => '1796267600.5130', 'src' => '2000', 'dst' => '2002', 'startTs' => $createdAt + 120],
            ['uid' => '1796267492.5125', 'lid' => '1796267492.5125', 'src' => '2000', 'dst' => '2001', 'startTs' => $createdAt + 2],
        ];

        $ids = CallFlowService::conferenceInviteLegIds($legs);

        $this->assertSame(['1796267491.5123' => true], $ids, 'Chỉ chặng 2000 -> 2002 ngay sau lúc mời; tham vấn sau đó 2 phút / máy khác giữ nguyên');
    }

    #[Test]
    public function conference_without_origin_ticket_has_no_ticket(): void
    {
        $session = CallFlowService::createConferenceSession('1796205099.4910', 'conf_2003', '2003', '2001', '0365186563');

        $this->assertNull(CallFlowService::formatCallContext($session)['ticket_id']);
        $this->assertNull(CallFlowService::findExistingTicketForSession($session));
    }
}
