<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CallFlowService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Nhãn Lịch sử cuộc gọi: phiên 'normal' tạo sau (chủ phòng rời hội nghị trước) không được che nhãn hội nghị.
 */
final class CallFlowMapTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // CDR không có trong test: bước mở rộng linkedid tự bỏ qua; ghép trực tiếp theo root_call_id
        config(['database.connections.asteriskcdrdb' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        Schema::create('call_flow_sessions', function (Blueprint $t): void {
            $t->id();
            $t->string('root_call_id', 64);
            $t->string('canonical_call_uniqueid', 64)->nullable();
            $t->string('flow_type')->nullable();
            $t->string('flow_status')->nullable();
            $t->string('status')->nullable();
            foreach (['source_extension', 'from_extension', 'target_extension', 'to_extension', 'current_owner_extension', 'room_id', 'ticket_granted_agent', 'ticket_id'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamps();
        });
    }

    #[Test]
    public function conference_label_wins_over_later_normal_session_of_same_call(): void
    {
        DB::table('call_flow_sessions')->insert([
            ['id' => 209, 'root_call_id' => 'main.1', 'canonical_call_uniqueid' => 'main.1', 'flow_type' => 'conference', 'from_extension' => '2001', 'to_extension' => '2002', 'room_id' => 'conf_2001'],
            ['id' => 210, 'root_call_id' => 'main.1', 'canonical_call_uniqueid' => 'main.1', 'flow_type' => 'normal', 'from_extension' => '2001', 'to_extension' => null, 'room_id' => null],
        ]);

        $map = CallFlowService::getFlowMapByCallIds(['main.1']);

        $this->assertSame('conference', $map['main.1']['flow_type']);
        $this->assertSame('Hội nghị 3 bên: 2001 + 2002 + khách', $map['main.1']['flow_title']);
    }

    #[Test]
    public function conference_label_reaches_answered_agent_leg_of_same_linkedid(): void
    {
        // Dữ liệu thật 27/11 20:49: phiên hội nghị ghi root là leg đổ chuông phụ (2002), dòng Lịch sử là leg 2001 nghe máy
        Schema::connection('asteriskcdrdb')->create('cdr', function (Blueprint $t): void {
            $t->string('uniqueid');
            $t->string('linkedid');
        });
        DB::connection('asteriskcdrdb')->table('cdr')->insert([
            ['uniqueid' => 'q.3082', 'linkedid' => 'q.3082'],
            ['uniqueid' => 'a.3084', 'linkedid' => 'q.3082'],
            ['uniqueid' => 'r.3086', 'linkedid' => 'q.3082'],
            ['uniqueid' => 'r.3088', 'linkedid' => 'q.3082'],
        ]);
        DB::table('call_flow_sessions')->insert([
            ['id' => 209, 'root_call_id' => 'r.3088', 'canonical_call_uniqueid' => 'r.3088', 'flow_type' => 'conference', 'from_extension' => '2001', 'to_extension' => '2002', 'room_id' => 'conf_2001'],
            ['id' => 210, 'root_call_id' => 'q.3082', 'canonical_call_uniqueid' => 'q.3082', 'flow_type' => 'normal', 'from_extension' => '2001', 'to_extension' => null, 'room_id' => null],
        ]);

        $map = CallFlowService::getFlowMapByCallIds(['a.3084', 'q.3082']);

        $this->assertSame('conference', $map['a.3084']['flow_type']);
        $this->assertSame('conference', $map['q.3082']['flow_type']);
    }

    #[Test]
    public function among_same_kind_newest_session_still_wins(): void
    {
        DB::table('call_flow_sessions')->insert([
            ['id' => 1, 'root_call_id' => 'c.1', 'canonical_call_uniqueid' => 'c.1', 'flow_type' => 'normal', 'from_extension' => '2000'],
            ['id' => 2, 'root_call_id' => 'c.1', 'canonical_call_uniqueid' => 'c.1', 'flow_type' => 'normal', 'from_extension' => '2001'],
        ]);

        $this->assertSame('Cuộc gọi: 2001', CallFlowService::getFlowMapByCallIds(['c.1'])['c.1']['flow_title']);
    }
}
