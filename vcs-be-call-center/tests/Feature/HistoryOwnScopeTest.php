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
 */
final class HistoryOwnScopeTest extends TestCase
{
    use HistoryEndpointFixture;
    use RefreshDatabase;

    private const AGENT_A = 1;

    /** Mã cuộc gọi dạng tổng đài (số.số), để route ghi âm không chặn vì sai định dạng */
    private const CALL_A = '1796020001.101';

    private const CALL_B = '1796020002.102';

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
