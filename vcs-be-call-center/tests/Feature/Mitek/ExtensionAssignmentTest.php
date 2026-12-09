<?php

declare(strict_types=1);

namespace Tests\Feature\Mitek;

use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

final class ExtensionAssignmentTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent();
        DB::table('freshdesk_config')->insert([
            'fd_userId' => '1002', 'fd_email' => 'b@example.test', 'fd_name' => 'Agent B',
            'extension' => '2001', 'groupId' => 1, 'status' => 'active', 'type' => 'hotdesk', 'device' => 'webrtc',
        ]);
        // Agent tenant khác dùng trùng số máy nhánh: không được tính là trùng
        DB::table('freshdesk_config')->insert([
            'fd_userId' => '9001', 'fd_email' => 'other@example.test', 'fd_name' => 'Other',
            'extension' => '3000', 'groupId' => 2, 'status' => 'active',
        ]);
        // Máy nhánh được chọn phải nằm trong danh sách máy nhánh của tenant (finding T3)
        Schema::create('group_hotline', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            $t->text('extensions')->nullable();
        });
        DB::table('group_hotline')->insert(['groupId' => 1, 'extensions' => '2000,2001,3000']);
        Http::fake(['http://micti:3001/*' => Http::response('ok', 200)]);
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $role = 'cti_agent'): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => $role])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }

    private function extensionOf(string $fdUserId): ?string
    {
        return DB::table('freshdesk_config')->where('fd_userId', $fdUserId)->value('extension');
    }

    #[Test]
    public function hotdesk_change_saves_and_reloads_micti(): void
    {
        $this->postJson('/api/v1/updateUserCTI', ['fd_email' => 'agent@example.test', 'fd_userid' => '1001', 'extension' => '3000', 'device' => 'webrtc'], $this->headers())
            ->assertOk()->assertExactJson(['code' => 200, 'message' => 'Success']);

        $this->assertSame('3000', $this->extensionOf('1001'));
        Http::assertSent(fn (ClientRequest $r): bool => $r->url() === 'http://micti:3001/reload-config');
    }

    #[Test]
    public function hotdesk_change_to_extension_held_by_colleague_is_rejected_with_holder_name(): void
    {
        $this->postJson('/api/v1/updateUserCTI', ['fd_email' => 'agent@example.test', 'fd_userid' => '1001', 'extension' => '2001', 'device' => 'webrtc'], $this->headers())
            ->assertStatus(406)
            ->assertExactJson(['code' => 406, 'error_code' => 'extension_in_use', 'message' => 'Máy nhánh 2001 đang được gán cho Agent B.', 'agent_name' => 'Agent B']);

        $this->assertSame('2000', $this->extensionOf('1001'));
        Http::assertNothingSent();
    }

    #[Test]
    public function hotdesk_change_validates_required_fields_like_mibe(): void
    {
        $this->postJson('/api/v1/updateUserCTI', ['fd_email' => 'agent@example.test', 'fd_userid' => '1001', 'extension' => '3000'], $this->headers())
            ->assertStatus(406)->assertJsonPath('message', 'Chưa chọn loại thiết bị (WebRTC / Softphone).');
    }

    #[Test]
    public function hotdesk_change_cannot_touch_agent_of_another_tenant(): void
    {
        $this->postJson('/api/v1/updateUserCTI', ['fd_email' => 'other@example.test', 'fd_userid' => '9001', 'extension' => '3100', 'device' => 'webrtc'], $this->headers())
            ->assertStatus(406);

        $this->assertSame('3000', $this->extensionOf('9001'));
    }

    #[Test]
    public function admin_assignment_requires_manage_users_permission(): void
    {
        $this->postJson('/api/v1/integration/freshdesk/updateUserFreshdesk', ['fd_userId' => '1002', 'extension' => '3000'], $this->headers('cti_agent'))
            ->assertForbidden();
    }

    #[Test]
    public function admin_assignment_rejects_duplicate_and_saves_otherwise(): void
    {
        $body = ['fd_userId' => '1002', 'extension' => '2000', 'status' => 'active', 'type' => 'null', 'device' => 'webrtc'];
        $this->postJson('/api/v1/integration/freshdesk/updateUserFreshdesk', $body, $this->headers('cti_admin'))
            ->assertStatus(406)->assertJsonPath('message', 'Máy nhánh 2000 đang được gán cho Agent A');

        $body['extension'] = '3000';
        $this->postJson('/api/v1/integration/freshdesk/updateUserFreshdesk', $body, $this->headers('cti_admin'))
            ->assertOk()->assertExactJson(['code' => 200, 'message' => 'Update success']);

        $row = DB::table('freshdesk_config')->where('fd_userId', '1002')->first();
        $this->assertSame('3000', $row->extension);
        $this->assertNull($row->type, 'Chuỗi "null" ghi thành NULL như mibe');
    }

    #[Test]
    public function removing_extension_writes_logout_log(): void
    {
        $this->postJson('/api/v1/integration/freshdesk/updateUserFreshdesk', ['fd_userId' => '1002', 'extension' => '', 'status' => 'active'], $this->headers('cti_admin'))
            ->assertOk();

        $this->assertDatabaseHas('user_cti_logs', ['extension' => '2001', 'fd_email' => 'b@example.test', 'type' => 'logout', 'created_by' => 0]);
    }
}
