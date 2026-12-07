<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Trạng thái phòng hội nghị: chỉ xem phòng của Agent trong tenant, số máy phải là chữ số.
 * Các trường hợp bị chặn trả lỗi trước khi mở kết nối AMI.
 */
final class ConferenceStatusTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent();
    }

    #[Test]
    public function requires_cti_token(): void
    {
        $this->postJson('/api/v1/calls/conference-status', ['agent_ext' => '2000', 'target_ext' => '2001'])
            ->assertStatus(401);
    }

    #[Test]
    public function rejects_ami_injection_in_extension(): void
    {
        $this->postJson('/api/v1/calls/conference-status', ['agent_ext' => "2000\r\nAction: Hangup", 'target_ext' => '2001'], $this->headers())
            ->assertStatus(400);
        $this->postJson('/api/v1/calls/conference-status', ['agent_ext' => '2000', 'target_ext' => ''], $this->headers())
            ->assertStatus(400);
    }

    #[Test]
    public function rejects_room_of_another_tenant(): void
    {
        \DB::table('freshdesk_config')->insert([
            'fd_userId' => '9001', 'fd_email' => 'other@example.test', 'fd_name' => 'Other', 'extension' => '9000', 'groupId' => 2, 'status' => 'active',
        ]);

        $this->postJson('/api/v1/calls/conference-status', ['agent_ext' => '9000', 'target_ext' => '2000'], $this->headers())
            ->assertStatus(403);
    }

    #[Test]
    public function ami_unreachable_is_reported_as_error_not_empty_room(): void
    {
        // Không có cấu hình AMI = không kết nối được tổng đài: không được trả "máy được mời không có trong phòng"
        config(['ami.host' => '', 'ami.username' => '', 'ami.secret' => '']);

        $this->postJson('/api/v1/calls/conference-status', ['agent_ext' => '2000', 'target_ext' => '2001'], $this->headers())
            ->assertStatus(503)
            ->assertJsonMissingPath('data');
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_agent'])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }
}
