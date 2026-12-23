<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\CtiAuth;
use App\Models\CallFlowSession;
use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\CtiAuth\CurrentTenant;
use App\Services\RecordingConverter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\Support\FakesDatabaseLocks;
use Tests\TestCase;

/**
 * Finding review DH01 vòng 2: P1 (gán Ticket vào cuộc gọi của tenant khác), A3 / N13 (nhận diện số của tenant khi tải ghi âm).
 * Tenant 1: Admin 1001 máy 2000. Tenant 2: Admin 2001 máy 3000, hotline 02873000593 (dạng JSON), DID 0900111222.
 */
final class ReviewDh01RoundTwoFixesTest extends TestCase
{
    use CreatesMitekTables;
    use FakesDatabaseLocks;
    use RefreshDatabase;

    private const DOMAIN = 'demo.freshdesk.com';

    /** @var array<int, string> */
    private array $createdFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->registerDatabaseLocks();
        Schema::table('groups', function (Blueprint $t): void {
            $t->text('config')->nullable();
            $t->text('did')->nullable();
        });
        $this->seedTenantAndAgent('cti_admin');
        $freshdesk = json_encode(['domain' => self::DOMAIN, 'api_key' => 'khoa-thu-nghiem']);
        DB::table('groups')->whereIn('id', [1, 2])->update(['config' => $freshdesk]);
        Schema::create('group_hotline', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            foreach (['extensions', 'queues', 'queue_config', 'hotline_number', 'fixed_number'] as $c) {
                $t->text($c)->nullable();
            }
        });
        DB::table('group_hotline')->insert([
            ['groupId' => 1, 'extensions' => '2000,2001,2002', 'queues' => '5000', 'queue_config' => '{}', 'hotline_number' => '[]', 'fixed_number' => '[]'],
            ['groupId' => 2, 'extensions' => '3000', 'queues' => '6000', 'queue_config' => '{}', 'hotline_number' => '["02873000593"]', 'fixed_number' => '["19006720"]'],
        ]);
        DB::table('groups')->where('id', 2)->update(['did' => '0900111222']);
        DB::table('freshdesk_config')->insert([
            'fd_userId' => '2001', 'fd_email' => 'admin2@example.test', 'fd_name' => 'Admin T2', 'extension' => '3000',
            'groupId' => 2, 'status' => 'active', 'type' => 'hotdesk', 'device' => 'webrtc',
        ]);
        DB::table('cti_user_roles')->insert(['tenant_id' => 2, 'fd_user_id' => '2001', 'role_code' => 'cti_admin']);
        DB::table('cti_roles')->insert([
            'tenant_id' => 0, 'role_code' => 'cti_admin', 'role_name' => 'Admin',
            'permissions' => json_encode(['admin.manage_users', 'tab.history', 'reports.view']),
        ]);

        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(0);
            $t->string('call_uniqueid', 64)->unique();
            foreach (['ticket_id', 'previous_ticket_id', 'ticket_subject', 'contact_id', 'contact_name', 'customer_phone', 'direction',
                'agent_extension', 'agent_name', 'recording_url', 'missed_reason', 'status', 'reassign_reason', 'reassigned_by', 'freshdesk_note_id'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('duration_seconds')->default(0);
            $t->boolean('is_missed_call')->default(false);
            $t->timestamps();
        });

        config(['database.connections.asteriskcdrdb' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        Schema::connection('asteriskcdrdb')->create('cdr', function (Blueprint $t): void {
            foreach (['uniqueid', 'linkedid', 'src', 'dst', 'cnum', 'channel', 'dstchannel', 'recordingfile', 'disposition', 'lastapp', 'dcontext'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('calldate')->nullable();
            $t->integer('billsec')->default(0);
        });
        Http::fake(['*' => Http::response(['description' => 'not found'], 404)]);

        Schema::create('call_flow_sessions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->string('root_call_id', 64)->nullable();
            foreach (['flow_type', 'flow_status', 'status', 'source_extension', 'from_extension', 'target_extension', 'to_extension', 'current_owner_extension', 'room_id'] as $c) {
                $t->string($c)->nullable();
            }
            $t->text('left_agents')->nullable();
            $t->string('ticket_granted_agent')->nullable();
            $t->unsignedTinyInteger('wrapup_processed')->default(0);
            $t->dateTime('ended_at')->nullable();
            $t->timestamps();
        });
        // Không có tổng đài thật: lệnh AMI thất bại ngay thay vì chờ timeout
        config(['ami.host' => '', 'ami.username' => '', 'ami.secret' => '']);
    }

    private function conferenceSession(string $host, string $guest, string $room): int
    {
        return (int) DB::table('call_flow_sessions')->insertGetId([
            'tenant_id' => 1, 'root_call_id' => '9999000009.1', 'flow_type' => CallFlowSession::FLOW_CONFERENCE,
            'flow_status' => 'active', 'status' => CallFlowSession::STATUS_ACTIVE,
            'source_extension' => $host, 'from_extension' => $host, 'current_owner_extension' => $host,
            'target_extension' => $guest, 'to_extension' => $guest, 'room_id' => $room,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->createdFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /**
     * @return array<string, string>
     */
    private function headers(int $tenant): array
    {
        $identity = $tenant === 1
            ? ['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_admin']
            : ['sub' => 2, 'gid' => 2, 'em' => 'admin2@example.test', 'uid' => '2001', 'role' => 'cti_admin'];

        return ['Authorization' => 'Bearer '.CtiAuthConfig::tokenService()->issueAccess($identity)['access_token']];
    }

    private function cdr(string $uniqueId, array $leg): void
    {
        DB::connection('asteriskcdrdb')->table('cdr')->insert(['uniqueid' => $uniqueId, 'linkedid' => $uniqueId] + $leg);
    }

    private function makeRecording(string $callId): void
    {
        $converter = new RecordingConverter;
        $path = $converter->getStorageDir().DIRECTORY_SEPARATOR.$converter->oggFilename($callId);
        exec(sprintf('sox -n -r 8000 -c 1 %s trim 0 0.5 2>&1', escapeshellarg($path)));
        if (! is_file($path)) {
            file_put_contents($path, 'OggS');
        }
        $this->createdFiles[] = $path;
    }

    /**
     * @return array<string, mixed>
     */
    private function assignBody(string $callId): array
    {
        return ['call_uniqueid' => $callId, 'ticket_id' => '777', 'customer_phone' => '0901234567', 'agent_extension' => '2000'];
    }

    // ---------- P1: không gán Ticket vào cuộc gọi của tenant khác ----------

    #[Test]
    public function p1_assign_ticket_rejects_call_of_another_tenant(): void
    {
        $this->cdr('9999000001.1', ['src' => '0901234567', 'dst' => '3000', 'dstchannel' => 'PJSIP/3000-0001']);

        $this->postJson('/api/v1/calls/assign-ticket', $this->assignBody('9999000001.1'), $this->headers(1))
            ->assertStatus(404)
            ->assertJsonPath('status', 'call_not_found');

        $this->assertSame(0, DB::table('call_ticket_associations')->count());
    }

    #[Test]
    public function p1_create_ticket_and_assign_rejects_call_of_another_tenant(): void
    {
        $this->cdr('9999000002.1', ['src' => '0901234567', 'dst' => '3000', 'dstchannel' => 'PJSIP/3000-0002']);
        $body = $this->assignBody('9999000002.1') + ['subject' => 'Thu nghiem'];
        unset($body['ticket_id']);

        $this->postJson('/api/v1/calls/create-ticket-and-assign', $body, $this->headers(1))
            ->assertStatus(404)
            ->assertJsonPath('status', 'call_not_found');

        $this->assertSame(0, DB::table('call_ticket_associations')->count());
    }

    #[Test]
    public function p1_assign_ticket_rejects_call_already_linked_by_another_tenant(): void
    {
        DB::table('call_ticket_associations')->insert([
            'tenant_id' => 2, 'call_uniqueid' => '9999000003.1', 'ticket_id' => '55', 'customer_phone' => '0909', 'status' => 'assigned',
        ]);

        $this->postJson('/api/v1/calls/assign-ticket', $this->assignBody('9999000003.1'), $this->headers(1))
            ->assertStatus(404)
            ->assertJsonPath('status', 'call_not_found');

        $this->assertSame('55', DB::table('call_ticket_associations')->where('call_uniqueid', '9999000003.1')->value('ticket_id'));
    }

    #[Test]
    public function p1_assign_ticket_accepts_own_tenant_call(): void
    {
        $this->cdr('9999000004.1', ['src' => '0901234567', 'dst' => '5000', 'dstchannel' => 'PJSIP/2000-0004']);

        $response = $this->postJson('/api/v1/calls/assign-ticket', $this->assignBody('9999000004.1'), $this->headers(1));

        $response->assertJsonMissing(['status' => 'call_not_found']);
    }

    #[Test]
    public function p1_assign_ticket_accepts_call_not_yet_written_to_cdr(): void
    {
        // Cuộc gọi đang diễn ra: tổng đài chỉ ghi CDR khi kết thúc, chưa có gì để đối chiếu thì không chặn Agent
        $response = $this->postJson('/api/v1/calls/assign-ticket', $this->assignBody('9999000005.1'), $this->headers(1));

        $response->assertJsonMissing(['status' => 'call_not_found']);
    }

    // ---------- B2: chỉ chủ trì mới dừng hội nghị và loại thành viên khỏi phiên ----------

    #[Test]
    public function b2_cannot_stop_conference_of_another_host_by_session_id(): void
    {
        $sessionId = $this->conferenceSession('3000', '3001', 'conf_3000');

        $this->postJson('/api/v1/calls/conference-end', [
            'action' => 'stop_conference', 'agent_ext' => '2000', 'target_ext' => '3001', 'session_id' => $sessionId,
        ], $this->headers(1))->assertStatus(403);

        $this->assertNull(DB::table('call_flow_sessions')->where('id', $sessionId)->value('left_agents'));
    }

    #[Test]
    public function b2_cannot_stop_conference_of_another_host_by_room_id(): void
    {
        $sessionId = $this->conferenceSession('3000', '3001', 'conf_3000');

        $this->postJson('/api/v1/calls/conference-end', [
            'action' => 'stop_conference', 'agent_ext' => '2000', 'target_ext' => '3001', 'room_id' => 'conf_3000',
        ], $this->headers(1))->assertStatus(403);

        $this->assertNull(DB::table('call_flow_sessions')->where('id', $sessionId)->value('left_agents'));
    }

    #[Test]
    public function b2_cannot_leave_conference_session_of_others_by_either_endpoint(): void
    {
        $sessionId = $this->conferenceSession('3000', '3001', 'conf_3000');

        $this->postJson('/api/v1/calls/conference-leave', ['session_id' => $sessionId, 'leaving_ext' => '2000'], $this->headers(1))
            ->assertStatus(403);
        $this->postJson('/api/v1/calls/conference-leave', ['room_id' => 'conf_3000', 'leaving_ext' => '2000'], $this->headers(1))
            ->assertStatus(403);
        $this->postJson('/api/v1/calls/conference-end', ['action' => 'leave', 'room_id' => 'conf_3000', 'leaving_ext' => '2000'], $this->headers(1))
            ->assertStatus(403);

        $this->assertNull(DB::table('call_flow_sessions')->where('id', $sessionId)->value('left_agents'));
    }

    #[Test]
    public function b2_host_and_invited_agent_can_still_leave_their_conference(): void
    {
        $hostSession = $this->conferenceSession('2000', '2001', 'conf_2000');
        $invitedSession = $this->conferenceSession('2001', '2000', 'conf_2001');

        $this->postJson('/api/v1/calls/conference-leave', ['session_id' => $hostSession, 'leaving_ext' => '2000'], $this->headers(1))->assertOk();
        $this->postJson('/api/v1/calls/conference-leave', ['session_id' => $invitedSession, 'leaving_ext' => '2000'], $this->headers(1))->assertOk();
    }

    #[Test]
    public function b2_agent_who_already_left_can_still_complete_leave_flow(): void
    {
        $sessionId = $this->conferenceSession('2001', '2002', 'conf_2001');
        DB::table('call_flow_sessions')->where('id', $sessionId)->update(['left_agents' => json_encode([['extension' => '2000', 'left_at' => '2026-12-08 10:00:00']])]);

        $this->postJson('/api/v1/calls/conference-leave', ['session_id' => $sessionId, 'leaving_ext' => '2000'], $this->headers(1))->assertOk();
    }

    #[Test]
    public function b2_supervisor_with_monitoring_tab_can_leave_conference_they_joined(): void
    {
        $sessionId = $this->conferenceSession('2001', '2002', 'conf_2001');

        $this->postJson('/api/v1/calls/conference-leave', ['session_id' => $sessionId, 'leaving_ext' => '2000'], $this->supervisorHeaders())->assertOk();
    }

    #[Test]
    public function b2_host_can_still_stop_own_conference(): void
    {
        $sessionId = $this->conferenceSession('2000', '2001', 'conf_2000');

        $this->postJson('/api/v1/calls/conference-end', [
            'action' => 'stop_conference', 'agent_ext' => '2000', 'target_ext' => '2001', 'session_id' => $sessionId,
        ], $this->headers(1))->assertOk();

        $this->assertStringContainsString('host_stopped_conference', (string) DB::table('call_flow_sessions')->where('id', $sessionId)->value('left_agents'));
    }

    // ---------- T2: Blacklist chỉ cho tài khoản có quyền xem Lịch sử cuộc gọi (Admin, Supervisor) ----------

    /**
     * @return array<string, string>
     */
    private function agentHeaders(): array
    {
        $identity = ['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_agent'];

        return ['Authorization' => 'Bearer '.CtiAuthConfig::tokenService()->issueAccess($identity)['access_token']];
    }

    #[Test]
    public function t2_agent_cannot_use_blacklist_endpoints(): void
    {
        foreach (['addBlacklist', 'removeBlacklist', 'getBlacklist'] as $endpoint) {
            $this->postJson('/api/v1/call/'.$endpoint, ['phone' => '0909000111', 'reason' => 'Thu nghiem'], $this->agentHeaders())
                ->assertStatus(403);
        }
    }

    #[Test]
    public function t2_admin_with_history_permission_passes_permission_check(): void
    {
        foreach (['addBlacklist', 'removeBlacklist', 'getBlacklist'] as $endpoint) {
            $response = $this->postJson('/api/v1/call/'.$endpoint, ['phone' => '0909000111', 'reason' => 'Thu nghiem'], $this->headers(1));

            $this->assertNotSame(403, $response->status(), "{$endpoint} không được chặn quyền với Admin");
        }
    }

    // ---------- T11: Agent chỉ gán / tạo / gỡ Ticket trên cuộc gọi của chính máy mình ----------

    /**
     * @return array<string, string>
     */
    private function supervisorHeaders(): array
    {
        $identity = ['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_supervisor'];

        return ['Authorization' => 'Bearer '.CtiAuthConfig::tokenService()->issueAccess($identity)['access_token']];
    }

    private function linkedCall(string $callId, string $agentExtension, string $ticketId = '123'): void
    {
        DB::table('call_ticket_associations')->insert([
            'tenant_id' => 1, 'call_uniqueid' => $callId, 'ticket_id' => $ticketId, 'customer_phone' => '0909',
            'agent_extension' => $agentExtension, 'status' => 'assigned',
        ]);
    }

    #[Test]
    public function t11_agent_cannot_assign_call_of_another_agent(): void
    {
        $this->cdr('9999000011.1', ['src' => '0901234567', 'dst' => '2001', 'dstchannel' => 'PJSIP/2001-0011']);

        $this->postJson('/api/v1/calls/assign-ticket', $this->assignBody('9999000011.1'), $this->agentHeaders())
            ->assertStatus(404)
            ->assertJsonPath('status', 'call_not_found');
    }

    #[Test]
    public function t11_agent_cannot_create_ticket_for_call_of_another_agent(): void
    {
        $this->cdr('9999000012.1', ['src' => '0901234567', 'dst' => '2001', 'dstchannel' => 'PJSIP/2001-0012']);
        $body = $this->assignBody('9999000012.1') + ['subject' => 'Thu nghiem'];
        unset($body['ticket_id']);

        $this->postJson('/api/v1/calls/create-ticket-and-assign', $body, $this->agentHeaders())
            ->assertStatus(404)
            ->assertJsonPath('status', 'call_not_found');
    }

    #[Test]
    public function t11_agent_can_assign_own_call_including_invited_leg(): void
    {
        $this->cdr('9999000013.1', ['src' => '0901234567', 'dst' => '2001', 'dstchannel' => 'PJSIP/2001-0013']);
        DB::connection('asteriskcdrdb')->table('cdr')->insert([
            'uniqueid' => '9999000013.2', 'linkedid' => '9999000013.1', 'src' => '2001', 'dst' => '2000', 'dstchannel' => 'PJSIP/2000-0014',
        ]);

        $this->postJson('/api/v1/calls/assign-ticket', $this->assignBody('9999000013.1'), $this->agentHeaders())
            ->assertJsonMissing(['status' => 'call_not_found']);
    }

    #[Test]
    public function t11_agent_can_assign_call_not_yet_in_cdr(): void
    {
        $this->postJson('/api/v1/calls/assign-ticket', $this->assignBody('9999000015.1'), $this->agentHeaders())
            ->assertJsonMissing(['status' => 'call_not_found']);
    }

    #[Test]
    public function t11_supervisor_can_assign_call_of_any_agent_in_tenant(): void
    {
        $this->cdr('9999000016.1', ['src' => '0901234567', 'dst' => '2001', 'dstchannel' => 'PJSIP/2001-0016']);

        $this->postJson('/api/v1/calls/assign-ticket', $this->assignBody('9999000016.1'), $this->supervisorHeaders())
            ->assertJsonMissing(['status' => 'call_not_found']);
    }

    #[Test]
    public function t11_agent_cannot_unlink_call_of_another_agent(): void
    {
        $this->linkedCall('9999000017.1', '2001');

        $this->postJson('/api/v1/calls/unlink-ticket', ['call_uniqueid' => '9999000017.1'], $this->agentHeaders())
            ->assertStatus(404)
            ->assertJsonPath('status', 'call_not_found');

        $this->assertSame('123', DB::table('call_ticket_associations')->where('call_uniqueid', '9999000017.1')->value('ticket_id'));
    }

    #[Test]
    public function t11_agent_can_unlink_own_call_and_supervisor_can_unlink_any(): void
    {
        $this->linkedCall('9999000018.1', '2000');
        $this->linkedCall('9999000019.1', '2001');

        $this->postJson('/api/v1/calls/unlink-ticket', ['call_uniqueid' => '9999000018.1'], $this->agentHeaders())->assertOk();
        $this->postJson('/api/v1/calls/unlink-ticket', ['call_uniqueid' => '9999000019.1'], $this->supervisorHeaders())->assertOk();

        $this->assertNull(DB::table('call_ticket_associations')->where('call_uniqueid', '9999000018.1')->value('ticket_id'));
        $this->assertNull(DB::table('call_ticket_associations')->where('call_uniqueid', '9999000019.1')->value('ticket_id'));
    }

    // ---------- T11 (vòng 3): gán / tạo / gỡ Ticket trên cuộc của người khác cần history.view_all và history.manage_ticket ----------

    /**
     * Ma trận quyền riêng của tenant 1 cho Supervisor (không có tab.history)
     *
     * @param  array<int, string>  $permissions
     * @return array<string, string>
     */
    private function supervisorWithPermissions(array $permissions): array
    {
        DB::table('cti_roles')->insert([
            'tenant_id' => 1, 'role_code' => 'cti_supervisor', 'role_name' => 'Supervisor', 'permissions' => json_encode($permissions),
        ]);

        return $this->supervisorHeaders();
    }

    /**
     * Gán, tạo rồi gỡ Ticket trên cuộc gọi của máy $extension; trả `status` của từng thao tác (gỡ thành công thì null)
     *
     * @param  array<string, string>  $headers
     * @return array<string, string|null>
     */
    private function ticketActionsOnCallOf(string $extension, array $headers): array
    {
        $this->cdr('9999000020.1', ['src' => '0901234567', 'dst' => $extension, 'dstchannel' => "PJSIP/{$extension}-0020"]);
        $this->linkedCall('9999000021.1', $extension);
        $assign = $this->assignBody('9999000020.1');
        $create = array_diff_key($assign, ['ticket_id' => '']) + ['subject' => 'Thu nghiem'];

        return [
            'assign' => $this->postJson('/api/v1/calls/assign-ticket', $assign, $headers)->json('status'),
            'create' => $this->postJson('/api/v1/calls/create-ticket-and-assign', $create, $headers)->json('status'),
            'unlink' => $this->postJson('/api/v1/calls/unlink-ticket', ['call_uniqueid' => '9999000021.1'], $headers)->json('status'),
        ];
    }

    private function linkedTicketOf(string $callId): ?string
    {
        return DB::table('call_ticket_associations')->where('call_uniqueid', $callId)->value('ticket_id');
    }

    /** @return array<string, array{0: array<int, string>}> */
    public static function permissionsThatCannotManageOthersTickets(): array
    {
        return [
            'chỉ xem mọi cuộc' => [['history.view_all']],
            'quản lý Ticket nhưng chỉ xem cuộc của mình' => [['history.view_own', 'history.manage_ticket']],
            'xem báo cáo' => [['reports.view']],
        ];
    }

    /** @param  array<int, string>  $permissions */
    #[Test]
    #[DataProvider('permissionsThatCannotManageOthersTickets')]
    public function t11_tickets_of_another_agents_call_need_both_history_permissions(array $permissions): void
    {
        $statuses = $this->ticketActionsOnCallOf('2001', $this->supervisorWithPermissions($permissions));

        $this->assertSame(['assign' => 'call_not_found', 'create' => 'call_not_found', 'unlink' => 'call_not_found'], $statuses);
        $this->assertSame('123', $this->linkedTicketOf('9999000021.1'), 'Liên kết của Agent khác phải còn nguyên');
    }

    #[Test]
    public function t11_losing_manage_ticket_still_leaves_own_calls_manageable(): void
    {
        $statuses = $this->ticketActionsOnCallOf('2000', $this->supervisorWithPermissions(['history.view_all']));

        $this->assertNotContains('call_not_found', $statuses);
        $this->assertNull($this->linkedTicketOf('9999000021.1'));
    }

    /** @return array<string, array{0: array<int, string>}> */
    public static function permissionsThatManageEveryTicket(): array
    {
        return [
            'hai quyền riêng, không có tab.history' => [['history.view_all', 'history.manage_ticket']],
            'vai trò cũ chỉ có tab.history' => [['tab.history']],
        ];
    }

    /** @param  array<int, string>  $permissions */
    #[Test]
    #[DataProvider('permissionsThatManageEveryTicket')]
    public function t11_both_history_permissions_or_tab_history_manage_tickets_of_any_call(array $permissions): void
    {
        $statuses = $this->ticketActionsOnCallOf('2001', $this->supervisorWithPermissions($permissions));

        $this->assertNotContains('call_not_found', $statuses);
        $this->assertNull($this->linkedTicketOf('9999000021.1'));
    }

    // ---------- T11: giám sát theo từng hành động (spy / whisper / barge), kế thừa từ tab.monitoring như FE ----------

    private const MONITORING_DENIED = 'Tài khoản không có quyền thực hiện thao tác giám sát này.';

    /**
     * Ma trận quyền riêng của tenant 1 cho vai trò cti_agent (token dùng vai trò này, đã có quyền xem giám sát)
     *
     * @param  array<int, string>  $permissions
     * @return array<string, string>
     */
    private function agentRoleWithPermissions(array $permissions): array
    {
        DB::table('cti_roles')->insert([
            'tenant_id' => 1, 'role_code' => 'cti_agent', 'role_name' => 'Agent', 'permissions' => json_encode($permissions),
        ]);
        $this->addAgentToTenantOne();

        return $this->agentHeaders();
    }

    /**
     * @return array<string, string>
     */
    private function monitoringBody(string $action): array
    {
        return ['supervisor_ext' => '2000', 'agent_ext' => '2001', 'action_type' => $action];
    }

    #[Test]
    public function t11_monitoring_view_alone_is_not_enough_for_spy_whisper_barge(): void
    {
        $headers = $this->agentRoleWithPermissions(['monitoring.view']);

        foreach (['spy', 'whisper', 'barge'] as $action) {
            $this->postJson('/api/v1/calls/supervisor-action', $this->monitoringBody($action), $headers)
                ->assertStatus(403)
                ->assertJsonPath('message', self::MONITORING_DENIED);
        }
    }

    #[Test]
    public function t11_explicit_action_permission_allows_only_that_action(): void
    {
        $headers = $this->agentRoleWithPermissions(['monitoring.view', 'monitoring.spy']);

        $spy = $this->postJson('/api/v1/calls/supervisor-action', $this->monitoringBody('spy'), $headers);
        $this->assertNotSame(self::MONITORING_DENIED, $spy->json('message'));

        $this->postJson('/api/v1/calls/supervisor-action', $this->monitoringBody('whisper'), $headers)
            ->assertStatus(403)
            ->assertJsonPath('message', self::MONITORING_DENIED);
    }

    #[Test]
    public function t11_tab_monitoring_inherits_all_monitoring_actions_like_frontend(): void
    {
        $this->addAgentToTenantOne();

        foreach (['spy', 'whisper', 'barge', 'eavesDropCall'] as $action) {
            $response = $this->postJson('/api/v1/calls/supervisor-action', $this->monitoringBody($action), $this->supervisorHeaders());

            $this->assertNotSame(self::MONITORING_DENIED, $response->json('message'), "{$action} không được chặn với Supervisor");
        }
    }

    // ---------- T11: handle-missed-call (tạo Ticket cuộc nhỡ) không dành cho Agent ----------

    #[Test]
    public function t11_agent_cannot_call_handle_missed_call(): void
    {
        $this->postJson('/api/v1/calls/handle-missed-call', ['call_uniqueid' => '9999000010.1', 'customer_phone' => '0909000111'], $this->agentHeaders())
            ->assertStatus(403);
    }

    #[Test]
    public function t11_admin_passes_permission_check_for_handle_missed_call(): void
    {
        $response = $this->postJson('/api/v1/calls/handle-missed-call', ['call_uniqueid' => '9999000010.1', 'customer_phone' => '0909000111'], $this->headers(1));

        $this->assertNotSame(403, $response->status());
    }

    // ---------- T3: updateUserCTI chỉ đổi máy của chính mình, máy phải thuộc tenant ----------

    private function addAgentToTenantOne(): void
    {
        DB::table('freshdesk_config')->insert([
            'fd_userId' => '1002', 'fd_email' => 'agent-b@example.test', 'fd_name' => 'Agent B', 'extension' => '2001',
            'groupId' => 1, 'status' => 'active', 'type' => 'hotdesk', 'device' => 'webrtc',
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function hotdeskBody(string $email, string $userId, string $extension): array
    {
        return ['fd_email' => $email, 'fd_userid' => $userId, 'extension' => $extension, 'device' => 'webrtc'];
    }

    #[Test]
    public function t3_cannot_change_extension_of_another_agent_in_same_tenant(): void
    {
        $this->addAgentToTenantOne();

        $this->postJson('/api/v1/updateUserCTI', $this->hotdeskBody('agent-b@example.test', '1002', '2002'), $this->headers(1))
            ->assertStatus(403);

        $this->assertSame('2001', DB::table('freshdesk_config')->where('fd_userId', '1002')->value('extension'));
    }

    #[Test]
    public function t3_cannot_take_extension_outside_own_tenant(): void
    {
        $this->postJson('/api/v1/updateUserCTI', $this->hotdeskBody('agent@example.test', '1001', '3000'), $this->headers(1))
            ->assertStatus(406);
        $this->postJson('/api/v1/updateUserCTI', $this->hotdeskBody('agent@example.test', '1001', '9999'), $this->headers(1))
            ->assertStatus(406);

        $this->assertSame('2000', DB::table('freshdesk_config')->where('fd_userId', '1001')->value('extension'));
    }

    #[Test]
    public function t3_agent_can_still_switch_to_free_extension_of_own_tenant(): void
    {
        $this->postJson('/api/v1/updateUserCTI', $this->hotdeskBody('agent@example.test', '1001', '2002'), $this->headers(1))
            ->assertOk();

        $this->assertSame('2002', DB::table('freshdesk_config')->where('fd_userId', '1001')->value('extension'));
    }

    // ---------- N4: tenant của request lấy từ token, không phải tenant đầu tiên ----------

    #[Test]
    public function n4_tenant_of_the_request_is_the_one_of_the_token_not_the_first_tenant(): void
    {
        $this->app['request']->attributes->set(CtiAuth::CLAIMS_ATTRIBUTE, ['gid' => 2]);

        $this->assertSame(2, (int) CurrentTenant::group()?->id);
    }

    #[Test]
    public function n4_without_claims_there_is_no_tenant(): void
    {
        $this->assertNull(CurrentTenant::group());
    }

    // ---------- A3 / N13: số hotline, số cố định, DID của tenant ----------

    #[Test]
    public function n13_recording_of_inbound_call_matched_by_hotline_number_stored_as_json(): void
    {
        $this->cdr('9999000006.1', ['src' => '0901234567', 'dst' => '02873000593']);
        $this->makeRecording('9999000006.1');

        $this->getJson('/api/v1/calls/9999000006.1/recording', $this->headers(2))->assertOk();
        $this->getJson('/api/v1/calls/9999000006.1/recording', $this->headers(1))->assertStatus(404);
    }

    #[Test]
    public function n13_recording_matched_by_fixed_number_stored_as_json(): void
    {
        $this->cdr('9999000007.1', ['src' => '0901234567', 'dst' => '19006720']);
        $this->makeRecording('9999000007.1');

        $this->getJson('/api/v1/calls/9999000007.1/recording', $this->headers(2))->assertOk();
    }

    #[Test]
    public function n13_recording_matched_by_tenant_did(): void
    {
        $this->cdr('9999000008.1', ['src' => '0901234567', 'dst' => '0900111222']);
        $this->makeRecording('9999000008.1');

        $this->getJson('/api/v1/calls/9999000008.1/recording', $this->headers(2))->assertOk();
        $this->getJson('/api/v1/calls/9999000008.1/recording', $this->headers(1))->assertStatus(404);
    }
}
