<?php

namespace Tests\Feature;

use App\Models\CallFlowSession;
use App\Services\CallFlowService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A (2002) tham vấn B (2000), hủy, rồi tham vấn lại trong cùng cuộc gọi: lần 2 B vẫn phải nhận ra ngữ cảnh
 * (trước đây phiên giữ ended_at của lần hủy nên resolveContext bỏ qua, B hiện "Internal" + số 2002).
 */
class ConsultationRetryContextTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT_CALL_ID = '1795943921.4100';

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

    private function consult(string $status): CallFlowSession
    {
        return CallFlowService::recordFlow(CallFlowSession::FLOW_CONSULTATION, self::ROOT_CALL_ID, '2002', '2000', '0365000063', $status, ['answered' => true]);
    }

    public function test_second_consultation_after_cancel_is_resolved_for_target(): void
    {
        $this->consult(CallFlowSession::STATUS_CONSULTING);
        $this->consult(CallFlowSession::STATUS_CANCELLED);
        $session = $this->consult(CallFlowSession::STATUS_CONSULTING);

        $this->assertNull($session->fresh()->ended_at);
        $ctx = CallFlowService::resolveContext('2000', null, '2002');
        $this->assertTrue($ctx['success']);
        $this->assertSame('0365000063', $ctx['call_context']['customer_phone']);
    }

    public function test_cancelled_consultation_is_not_resolved(): void
    {
        $this->consult(CallFlowSession::STATUS_CONSULTING);
        $this->consult(CallFlowSession::STATUS_CANCELLED);

        $this->assertFalse(CallFlowService::resolveContext('2000', null, '2002')['success']);
    }
}
