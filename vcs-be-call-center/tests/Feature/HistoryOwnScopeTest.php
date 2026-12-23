<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\HistoryEndpointFixture;
use Tests\TestCase;

/**
 * Finding T11 / T2: quyền history.view_own cho Agent xem Lịch sử cuộc gọi của chính mình.
 * Máy nhánh lấy từ token (Agent A = máy 2000, Agent B = máy 2001); tham số lọc client gửi không được mở rộng phạm vi.
 * Quyền blacklist.manage tách khỏi tab.history: người chỉ có history.view_own không chặn / gỡ chặn số.
 * Vòng 3: history.view_all xem được mọi cuộc gọi mà không cần tab.history (không kèm gán Ticket, không kèm chặn số).
 */
final class HistoryOwnScopeTest extends TestCase
{
    use HistoryEndpointFixture;
    use RefreshDatabase;

    private const AGENT_A = 1;

    /** Mã cuộc gọi dạng tổng đài (số.số), để route ghi âm không chặn vì sai định dạng */
    private const CALL_A = '1796020001.101';

    private const CALL_B = '1796020002.102';

    /** Cuộc của Agent A trên máy 2002 (phiên Hotdesk 10:00-11:00) */
    private const CALL_A_HOTDESK = '1796020003.103';

    /** Cuộc trên máy 2000 lúc 12:30: máy A được gán nhưng lúc đó Agent B giữ máy */
    private const CALL_ON_A_OLD_EXT_B_TIME = '1796020004.104';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHistoryFixture();
        // Kiểm tra cuộc gọi thuộc tenant (finding A3) đọc bảng liên kết Ticket trước khi đối chiếu CDR
        Schema::create('call_ticket_associations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(0);
            $table->string('call_uniqueid', 64)->unique();
        });
        DB::table('freshdesk_config')->insert([
            'fd_userId' => '1002', 'fd_email' => 'b@example.test', 'fd_name' => 'Agent B', 'extension' => '2001',
            'groupId' => 1, 'status' => 'active', 'type' => 'hotdesk', 'device' => 'webrtc',
        ]);
        // Cuộc gọi vào: khách -> máy 2000 (Agent A) và khách -> máy 2001 (Agent B)
        $this->inbound(self::CALL_A, '0900000001', '2000', '2026-12-04 09:00:00');
        $this->inbound(self::CALL_B, '0900000002', '2001', '2026-12-04 09:10:00');
    }

    private function inbound(string $id, string $customer, string $ext, string $at): void
    {
        $this->cdr($id, $id, $customer, $ext, 'Dial', 'ANSWERED', $at, 30, 'PJSIP/trunk-0000a1', "PJSIP/{$ext}-0000b1");
    }

    private function grant(string $role, array $permissions): void
    {
        DB::table('cti_roles')->insert(['tenant_id' => 0, 'role_code' => $role, 'permissions' => json_encode($permissions)]);
    }

    /**
     * @return array<string, string>
     */
    private function headersFor(string $role, int $sub): array
    {
        $identity = ['sub' => $sub, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => (string) (1000 + $sub), 'role' => $role];

        return ['Authorization' => 'Bearer '.CtiAuthConfig::tokenService()->issueAccess($identity)['access_token'], 'X-Secret' => 'tenant-secret-1'];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function historyAs(string $role, int $sub, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/history/call-logs-metadata', array_merge([
            'startDate' => '2026-12-04 00:00:00', 'endDate' => '2026-12-04 23:59:59', 'extensions' => [],
        ], $extra), $this->headersFor($role, $sub));
    }

    /**
     * @return array<int, string>
     */
    private function extensionsOf(\Illuminate\Testing\TestResponse $response): array
    {
        $exts = array_map(static fn (array $call): string => (string) $call['agent_extension'], (array) $response->json('data.calls'));
        sort($exts);

        return array_values(array_unique($exts));
    }

    #[Test]
    public function agent_with_view_own_sees_only_calls_of_their_own_extension(): void
    {
        $this->grant('cti_agent', ['app.cti_softphone', 'history.view_own']);

        $response = $this->historyAs('cti_agent', self::AGENT_A)->assertOk();

        $this->assertCount(1, (array) $response->json('data.calls'));
        $this->assertSame(['2000'], $this->extensionsOf($response));
    }

    /** Phiên Hotdesk: Agent giữ máy nhánh trong khoảng [from, to] (to = null: còn mở) */
    private function holdExtension(string $fdUserId, string $ext, string $from, ?string $to): void
    {
        DB::table('agent_status_logs')->insert([
            'tenant_id' => 1, 'fd_user_id' => $fdUserId, 'agent_name' => $fdUserId, 'extension' => $ext,
            'hotdesk_session_key' => "{$fdUserId}-{$ext}-{$from}", 'status' => 'AVAILABLE', 'started_at' => $from, 'ended_at' => $to,
        ]);
    }

    /** Agent A (1001) dùng máy 2000 rồi 2002; Agent B (1002) dùng máy 2000 từ 12:00. Cuộc gọi vào máy 2002 lúc 10:30 và máy 2000 lúc 12:30 */
    private function hotdeskScenario(): void
    {
        $this->grant('cti_agent', ['history.view_own']);
        $this->holdExtension('1001', '2000', '2026-12-04 08:00:00', '2026-12-04 09:30:00');
        $this->holdExtension('1001', '2002', '2026-12-04 10:00:00', '2026-12-04 11:00:00');
        $this->holdExtension('1002', '2000', '2026-12-04 12:00:00', null);
        $this->inbound(self::CALL_A_HOTDESK, '0900000003', '2002', '2026-12-04 10:30:00');
        $this->inbound(self::CALL_ON_A_OLD_EXT_B_TIME, '0900000004', '2000', '2026-12-04 12:30:00');
    }

    #[Test]
    public function history_follows_the_agent_across_every_extension_the_agent_used(): void
    {
        $this->hotdeskScenario();

        $response = $this->historyAs('cti_agent', self::AGENT_A)->assertOk();

        // Cuộc lúc 09:00 máy 2000 và 10:30 máy 2002 là của A; cuộc 12:30 máy 2000 là của B dù 2000 là máy A được gán; cuộc máy 2001 không phải
        $this->assertCount(2, (array) $response->json('data.calls'));
        $this->assertSame(['2000', '2002'], $this->extensionsOf($response));
    }

    #[Test]
    public function a_call_on_the_agents_assigned_extension_made_by_another_agent_is_not_theirs(): void
    {
        $this->hotdeskScenario();

        $phones = array_map(static fn (array $call): string => (string) $call['customer_phone'], (array) $this->historyAs('cti_agent', self::AGENT_A)->json('data.calls'));

        $this->assertNotContains('0900000004', $phones);
        $this->assertContains('0900000003', $phones);
    }

    #[Test]
    public function recording_access_follows_the_agent_not_the_current_extension(): void
    {
        $this->hotdeskScenario();
        $denials = 0;
        Log::listen(static function ($event) use (&$denials): void {
            if (str_contains((string) $event->message, 'history.view_own')) {
                $denials++;
            }
        });

        // Cuộc của A trên máy 2002 (không phải máy A đang được gán): không bị từ chối vì "không phải cuộc của tài khoản"
        $this->getJson('/api/v1/calls/'.self::CALL_A_HOTDESK.'/recording', $this->headersFor('cti_agent', self::AGENT_A));
        $this->assertSame(0, $denials);

        // Cuộc trên máy 2000 lúc B giữ máy: bị từ chối dù 2000 là máy A được gán
        $this->getJson('/api/v1/calls/'.self::CALL_ON_A_OLD_EXT_B_TIME.'/recording', $this->headersFor('cti_agent', self::AGENT_A))->assertStatus(404);
        $this->assertSame(1, $denials);
    }

    /** Chặng đổ chuông của hàng đợi tới một máy (giống HistoryQueueMissedAgentTest) */
    private function queueRing(string $linkedId, string $uniqueId, string $ext, string $at, string $disposition, int $billsec = 0): void
    {
        $this->cdr($linkedId, $uniqueId, '0967424722', $ext, 'Dial', $disposition, $at, $billsec, "Local/{$ext}@from-queue-0000{$uniqueId};2", "PJSIP/{$ext}-0000a1");
    }

    /** Chặng Queue của khách (dst = số hàng đợi, billsec = thời gian chờ) */
    private function queueLeg(string $linkedId, string $at, int $waitSeconds, string $disposition = 'NO ANSWER'): void
    {
        $this->cdr($linkedId, $linkedId, '0967424722', '5000', 'Queue', $disposition, $at, $waitSeconds, 'PJSIP/FPT_Trunk-0000a0', 'Local/2000@from-queue-1;1');
    }

    #[Test]
    public function queue_call_nobody_answered_shows_as_queue_missed_to_an_agent_whose_extension_rang(): void
    {
        $this->grant('cti_agent', ['history.view_own']);
        // Hàng đợi 5000 đổ chuông cả hai Agent (2000, 2001), không ai nghe
        $this->queueRing('Q1', 'Q1a', '2000', '2026-12-05 11:00:00', 'NO ANSWER');
        $this->queueRing('Q1', 'Q1b', '2001', '2026-12-05 11:00:00', 'NO ANSWER');
        $this->queueLeg('Q1', '2026-12-05 11:00:00', 20);

        $calls = (array) $this->historyAs('cti_agent', self::AGENT_A, ['startDate' => '2026-12-05 00:00:00', 'endDate' => '2026-12-05 23:59:59'])->assertOk()->json('data.calls');

        $this->assertCount(1, $calls);
        $this->assertTrue($calls[0]['is_missed']);
        $this->assertSame('', $calls[0]['agent_extension'], 'cuộc nhỡ của hàng đợi, không gán cho máy nhánh nào');
        $this->assertSame('5000', $calls[0]['queue_number']);
    }

    #[Test]
    public function queue_missed_calls_that_never_rang_the_agent_are_hidden(): void
    {
        $this->grant('cti_agent', ['history.view_own']);
        // Chỉ đổ chuông Agent B; một cuộc khác khách bỏ máy trước khi đổ chuông máy nào
        $this->queueRing('Q2', 'Q2a', '2001', '2026-12-05 12:00:00', 'NO ANSWER');
        $this->queueLeg('Q2', '2026-12-05 12:00:00', 20);
        $this->queueLeg('Q3', '2026-12-05 12:30:00', 15, 'ANSWERED');

        $calls = (array) $this->historyAs('cti_agent', self::AGENT_A, ['startDate' => '2026-12-05 00:00:00', 'endDate' => '2026-12-05 23:59:59'])->assertOk()->json('data.calls');

        $this->assertCount(0, $calls);
    }

    #[Test]
    public function queue_missed_call_rung_on_another_extension_of_the_agent_is_shown(): void
    {
        $this->holdExtension('1001', '2002', '2026-12-05 10:00:00', '2026-12-05 13:00:00');
        $this->grant('cti_agent', ['history.view_own']);
        $this->queueRing('Q4', 'Q4a', '2002', '2026-12-05 11:00:00', 'NO ANSWER');
        $this->queueLeg('Q4', '2026-12-05 11:00:00', 20);

        $calls = (array) $this->historyAs('cti_agent', self::AGENT_A, ['startDate' => '2026-12-05 00:00:00', 'endDate' => '2026-12-05 23:59:59'])->assertOk()->json('data.calls');

        $this->assertCount(1, $calls);
        $this->assertTrue($calls[0]['is_missed']);
    }

    #[Test]
    public function filter_options_list_every_extension_the_agent_used(): void
    {
        $this->hotdeskScenario();

        $data = (array) $this->postJson('/api/v1/calls/filter-options', [], $this->headersFor('cti_agent', self::AGENT_A))->assertOk()->json('data');

        $this->assertSame(['2000', '2002'], $data['extensions']);
    }

    #[Test]
    public function filters_sent_by_the_client_cannot_widen_the_scope(): void
    {
        $this->grant('cti_agent', ['history.view_own']);

        $response = $this->historyAs('cti_agent', self::AGENT_A, ['extensions' => ['2001'], 'ext_filter' => '2001', 'agent_id' => '1002'])->assertOk();

        $this->assertSame(['2000'], $this->extensionsOf($response), 'máy nhánh và Agent lấy từ token, không từ tham số client');
        $this->assertCount(1, (array) $response->json('data.calls'));
    }

    #[Test]
    public function full_history_permission_still_sees_every_call_of_the_tenant(): void
    {
        $response = $this->historyAs('cti_admin', self::AGENT_A)->assertOk();

        $this->assertCount(2, (array) $response->json('data.calls'));
    }

    #[Test]
    public function view_all_sees_every_call_and_every_filter_option_without_tab_history(): void
    {
        $this->grant('cti_supervisor', ['history.view_all']);

        $calls = (array) $this->historyAs('cti_supervisor', self::AGENT_A)->assertOk()->json('data.calls');
        $options = (array) $this->postJson('/api/v1/calls/filter-options', [], $this->headersFor('cti_supervisor', self::AGENT_A))->assertOk()->json('data');

        $this->assertCount(2, $calls);
        $this->assertCount(2, $options['agents']);
        $this->assertEqualsCanonicalizing(['2000', '2001'], $options['extensions']);
    }

    #[Test]
    public function view_all_is_not_refused_the_recording_of_another_agents_call(): void
    {
        $this->grant('cti_supervisor', ['history.view_all']);
        $denials = 0;
        Log::listen(static function ($event) use (&$denials): void {
            if (str_contains((string) $event->message, 'history.view_own')) {
                $denials++;
            }
        });

        // Cuộc gọi không có file ghi âm nên trả 404; điều cần kiểm là không bị từ chối vì quyền hay vì "không phải cuộc của mình"
        foreach (['/recording', '/recording/download'] as $suffix) {
            $this->getJson('/api/v1/calls/'.self::CALL_B.$suffix, $this->headersFor('cti_supervisor', self::AGENT_A))->assertStatus(404);
        }

        $this->assertSame(0, $denials);
    }

    #[Test]
    public function view_all_does_not_include_the_blacklist_or_missed_call_handling(): void
    {
        $this->grant('cti_supervisor', ['history.view_all', 'history.manage_ticket']);
        $headers = $this->headersFor('cti_supervisor', self::AGENT_A);

        $this->postJson('/api/v1/call/addBlacklist', ['phone' => '0900000009'], $headers)->assertStatus(403);
        $this->postJson('/api/v1/calls/handle-missed-call', ['call_uniqueid' => self::CALL_A, 'customer_phone' => '0900000009'], $headers)->assertStatus(403);
    }

    #[Test]
    public function agent_whose_role_has_no_history_permission_is_rejected_by_the_route(): void
    {
        $this->grant('cti_agent', ['app.cti_softphone', 'app.ticket_top_nav']);

        $this->historyAs('cti_agent', self::AGENT_A)->assertStatus(403);
    }

    #[Test]
    public function default_agent_role_can_view_its_own_history_without_any_configuration(): void
    {
        // Không có dòng cti_roles nào: dùng quyền mặc định (CtiPermissions::DEFAULTS), cũng là quyền db:seed nạp cho môi trường mới
        $response = $this->historyAs('cti_agent', self::AGENT_A)->assertOk();

        $this->assertSame(['2000'], $this->extensionsOf($response));
    }

    #[Test]
    public function view_own_without_an_assigned_extension_gets_no_history(): void
    {
        $this->grant('cti_agent', ['history.view_own']);
        DB::table('freshdesk_config')->where('id', self::AGENT_A)->update(['extension' => null]);

        $this->historyAs('cti_agent', self::AGENT_A)->assertStatus(403);
    }

    #[Test]
    public function view_own_cannot_listen_to_the_recording_of_another_agents_call(): void
    {
        $this->grant('cti_agent', ['history.view_own']);
        Log::spy();
        $deniedAsNotOwn = fn (string $message): bool => str_contains($message, 'history.view_own');

        // Cuộc gọi không có file ghi âm nên cả hai đường đều trả 404: phân biệt bằng cảnh báo "không phải cuộc gọi của máy nhánh tài khoản"
        $this->getJson('/api/v1/calls/'.self::CALL_B.'/recording', $this->headersFor('cti_agent', self::AGENT_A))->assertStatus(404);
        Log::shouldHaveReceived('warning')->withArgs($deniedAsNotOwn)->times(1);

        $this->getJson('/api/v1/calls/'.self::CALL_B.'/recording/download', $this->headersFor('cti_agent', self::AGENT_A))->assertStatus(404);
        Log::shouldHaveReceived('warning')->withArgs($deniedAsNotOwn)->times(2);

        // Cuộc gọi của chính mình không bị từ chối vì lý do này
        $this->getJson('/api/v1/calls/'.self::CALL_A.'/recording', $this->headersFor('cti_agent', self::AGENT_A));
        Log::shouldHaveReceived('warning')->withArgs($deniedAsNotOwn)->times(2);
    }

    #[Test]
    public function view_own_cannot_download_a_recording_by_an_arbitrary_url(): void
    {
        $this->grant('cti_agent', ['history.view_own']);

        $this->getJson('/api/v1/calls/download-recording?url=https://example.test/other-agent.wav', $this->headersFor('cti_agent', self::AGENT_A))
            ->assertStatus(403);
    }

    #[Test]
    public function filter_options_for_view_own_only_list_the_agent_and_their_extension(): void
    {
        $this->grant('cti_agent', ['history.view_own']);

        $data = (array) $this->postJson('/api/v1/calls/filter-options', [], $this->headersFor('cti_agent', self::AGENT_A))->assertOk()->json('data');

        $this->assertSame([['fd_user_id' => '1001', 'name' => 'Agent A']], $data['agents']);
        $this->assertSame(['2000'], $data['extensions']);
    }

    #[Test]
    public function filter_options_for_full_access_list_everyone(): void
    {
        $data = (array) $this->postJson('/api/v1/calls/filter-options', [], $this->headersFor('cti_admin', self::AGENT_A))->assertOk()->json('data');

        $this->assertCount(2, $data['agents']);
        $this->assertEqualsCanonicalizing(['2000', '2001'], $data['extensions']);
    }

    #[Test]
    public function blacklist_is_refused_to_view_own_but_allowed_to_blacklist_manage_and_legacy_history_roles(): void
    {
        $this->grant('cti_agent', ['history.view_own']);
        $this->grant('cti_supervisor', ['tab.history']);

        $this->postJson('/api/v1/call/addBlacklist', ['phone' => '0900000009'], $this->headersFor('cti_agent', self::AGENT_A))->assertStatus(403);
        $this->assertNotSame(403, $this->postJson('/api/v1/call/addBlacklist', ['phone' => '0900000009'], $this->headersFor('cti_supervisor', self::AGENT_A))->status(), 'vai trò cũ chỉ có tab.history vẫn dùng được');

        DB::table('cti_roles')->where('role_code', 'cti_agent')->update(['permissions' => json_encode(['history.view_own', 'blacklist.manage'])]);
        \Cache::flush();
        $this->assertNotSame(403, $this->postJson('/api/v1/call/addBlacklist', ['phone' => '0900000009'], $this->headersFor('cti_agent', self::AGENT_A))->status(), 'blacklist.manage cấp riêng cho một vai trò');
    }
}
