<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Managers\CallTicketController;
use App\Services\Ami\AmiAction;
use App\Services\Ami\AmiClient;
use App\Services\Ami\AmiMessage;
use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Giám sát Agent đang trong hội nghị: Supervisor vào thẳng phòng ConfBridge thay vì ChanSpy.
 */
final class SupervisorConferenceTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    /** @var array<int, AmiAction> */
    private array $sent = [];

    /** @var array<string, array<int, string>> phòng => danh sách kênh đang có mặt (giả lập tổng đài) */
    private array $rooms = [];

    /** Trạng thái ExtensionState máy Supervisor (0 = đã đăng ký, rảnh; 4 = chưa đăng ký) */
    private string $supervisorState = '0';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        // Supervisor 1001 giữ máy 2000; 2001, 2002 là Agent cùng tenant; 3009 là Agent tenant khác
        $this->seedTenantAndAgent('cti_supervisor');
        foreach ([['1002', '2001', 1], ['1003', '2002', 1], ['2001', '3009', 2]] as [$fdUser, $ext, $tenant]) {
            DB::table('freshdesk_config')->insert(['fd_userId' => $fdUser, 'fd_email' => "a{$fdUser}@example.test", 'fd_name' => "Agent {$ext}",
                'extension' => $ext, 'groupId' => $tenant, 'status' => 'active', 'type' => 'hotdesk', 'device' => 'webrtc']);
        }
        Schema::create('call_flow_sessions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->string('root_call_id', 64);
            $t->string('flow_type')->nullable();
            $t->string('flow_status')->nullable();
            $t->string('status')->nullable();
            foreach (['source_extension', 'from_extension', 'target_extension', 'to_extension', 'current_owner_extension', 'room_id'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('ended_at')->nullable();
            $t->timestamps();
        });
        config(['ami.host' => 'ami.test', 'ami.username' => 'u', 'ami.secret' => 's']);

        $test = $this;
        $this->app->bind(AmiClient::class, fn () => new class($test) extends AmiClient
        {
            public function __construct(private readonly SupervisorConferenceTest $test)
            {
                parent::__construct(['host' => 'x', 'port' => 1, 'username' => 'u', 'secret' => 's']);
            }

            public function open(): void {}

            public function close(): void {}

            public function send(AmiAction $action): AmiMessage
            {
                return $this->test->handleAmi($action);
            }
        });
    }

    public function handleAmi(AmiAction $action): AmiMessage
    {
        $this->sent[] = $action;
        $fields = $this->fieldsOf($action);
        if ($action->name === 'ExtensionState') {
            return new AmiMessage(['Response' => 'Success', 'Status' => $this->supervisorState]);
        }
        if ($action->name === 'ConfbridgeList') {
            $channels = $this->rooms[$fields['Conference'] ?? ''] ?? [];
            if ($channels === []) {
                return new AmiMessage(['Response' => 'Error', 'Message' => 'No active conferences.']);
            }

            return (new AmiMessage(['Response' => 'Success', 'EventList' => 'start']))->withEvents(array_map(
                static fn (string $ch): AmiMessage => new AmiMessage(['Event' => 'ConfbridgeList', 'Channel' => $ch]),
                $channels,
            ));
        }

        return new AmiMessage(['Response' => 'Success', 'Message' => 'Originate successfully queued']);
    }

    /**
     * @return array<string, string>
     */
    private function fieldsOf(AmiAction $action): array
    {
        $fields = [];
        foreach (explode("\r\n", trim($action->serialize())) as $line) {
            [$k, $v] = array_map('trim', explode(':', $line, 2) + [1 => '']);
            $fields[$k] = $v;
        }

        return $fields;
    }

    private function originate(): array
    {
        foreach ($this->sent as $action) {
            if ($action->name === 'Originate') {
                return $this->fieldsOf($action);
            }
        }
        $this->fail('Không gửi Originate');
    }

    private function callAction(string $type, mixed $supervisorExt = '2000', mixed $agentExt = '2002'): TestResponse
    {
        $token = CtiAuthConfig::tokenService()->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'a', 'uid' => '1001', 'role' => 'cti_supervisor'])['access_token'];

        return $this->postJson('/api/v1/calls/supervisor-action', ['supervisor_ext' => $supervisorExt, 'agent_ext' => $agentExt, 'action_type' => $type],
            ['Authorization' => 'Bearer '.$token]);
    }

    private function assertNoOriginate(): void
    {
        $this->assertEmpty(array_filter($this->sent, static fn (AmiAction $a): bool => $a->name === 'Originate'));
    }

    #[Test]
    public function supervisor_extension_of_another_user_is_rejected(): void
    {
        // Máy 2001 là của Agent khác: không được làm đổ chuông / mở kênh nghe ngầm tới máy đó
        $this->callAction('spy', '2001', '2002')->assertStatus(403)->assertJsonPath('code', 403);

        $this->assertNoOriginate();
    }

    #[Test]
    public function agent_extension_of_another_tenant_is_rejected(): void
    {
        $this->callAction('spy', '2000', '3009')->assertStatus(403);

        $this->assertNoOriginate();
    }

    #[Test]
    public function non_string_extension_is_bad_request_not_server_error(): void
    {
        $this->callAction('spy', ['2000'], '2002')->assertStatus(400);

        $this->assertNoOriginate();
    }

    private function openConference(): void
    {
        DB::table('call_flow_sessions')->insert(['tenant_id' => 1, 'root_call_id' => 'c1', 'flow_type' => 'conference', 'flow_status' => 'active',
            'from_extension' => '2001', 'to_extension' => '2002', 'room_id' => 'conf_2001', 'created_at' => now(), 'updated_at' => now()]);
        $this->rooms['conf_2001'] = ['PJSIP/2001-0001', 'Local/2001@from-queue-0002;2', 'PJSIP/2002-0003'];
    }

    #[Test]
    public function agent_not_in_conference_uses_chanspy_as_before(): void
    {
        $this->callAction('barge')->assertOk();

        $o = $this->originate();
        $this->assertSame('ChanSpy', $o['Application']);
        // Có "-" sau số máy: không khớp nhầm máy 5 chữ số cùng tiền tố (PJSIP/20021-...)
        $this->assertSame('PJSIP/2002-,qBE', $o['Data']);
        // Máy Supervisor đổ chuông tối đa 120 giây (Originate tính bằng mili giây)
        $this->assertSame('120000', $o['Timeout']);
    }

    #[Test]
    public function conference_invite_match_window_covers_the_whole_ring_time(): void
    {
        // Máy được mời nghe ở giây cuối của lượt đổ chuông vẫn phải khớp phiên hội nghị
        $ringSeconds = (new \ReflectionClassConstant(CallTicketController::class, 'RING_TIMEOUT_MS'))->getValue() / 1000;

        $this->assertSame(120, $ringSeconds);
        $this->assertGreaterThan($ringSeconds, CallTicketController::CONFERENCE_INVITE_MATCH_SECONDS);
    }

    #[Test]
    public function supervisor_softphone_not_registered_is_rejected_before_originate(): void
    {
        $this->supervisorState = '4';

        $this->callAction('barge')
            ->assertStatus(409)
            ->assertJsonPath('code', 409);

        foreach ($this->sent as $action) {
            $this->assertNotSame('Originate', $action->name, 'Không được gửi Originate khi máy Supervisor chưa đăng ký');
        }
    }

    #[Test]
    public function listen_in_conference_joins_room_muted_instead_of_chanspy(): void
    {
        $this->openConference();

        $this->callAction('spy')->assertOk();

        $o = $this->originate();
        $this->assertArrayNotHasKey('Application', $o);
        $this->assertSame('PJSIP/2000', $o['Channel']);
        $this->assertSame('custom-confbridge', $o['Context']);
        $this->assertSame('conf_2001', $o['Exten']);
        $this->assertSame('CONF_USER_PROFILE=conf_supervisor_listen', $o['Variable']);
    }

    #[Test]
    public function barge_in_conference_joins_room_with_silent_profile(): void
    {
        $this->openConference();

        $this->callAction('barge')->assertOk();

        $this->assertSame('CONF_USER_PROFILE=conf_silent_user', $this->originate()['Variable']);
    }

    #[Test]
    public function whisper_in_conference_is_refused_without_calling_pbx(): void
    {
        $this->openConference();

        $this->callAction('whisper')->assertStatus(400)->assertJsonPath('status', 'error');

        $this->assertEmpty(array_filter($this->sent, static fn (AmiAction $a): bool => $a->name === 'Originate'));
    }

    #[Test]
    public function stale_session_whose_agent_left_room_falls_back_to_chanspy(): void
    {
        $this->openConference();
        $this->rooms['conf_2001'] = ['PJSIP/2001-0001'];   // 2002 đã rời phòng

        $this->callAction('spy')->assertOk();

        $this->assertSame('ChanSpy', $this->originate()['Application']);
    }
}
