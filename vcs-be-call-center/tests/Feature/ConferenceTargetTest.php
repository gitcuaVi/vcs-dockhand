<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Mời hội nghị chỉ tới máy nhánh của Agent trong tenant (không hàng đợi, không số ngoài, không chèn lệnh AMI).
 * Các trường hợp bị chặn trả lỗi trước khi mở kết nối AMI.
 */
final class ConferenceTargetTest extends TestCase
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
    public function rejects_queue_or_external_number(): void
    {
        foreach (['20000', '0912345678'] as $target) {
            $code = $target === '20000' ? 403 : 400;
            $this->postJson('/api/v1/calls/conference-start', ['agent_ext' => '2000', 'target_ext' => $target], $this->headers())
                ->assertStatus($code);
        }
    }

    #[Test]
    public function rejects_ami_injection_in_extension(): void
    {
        $this->postJson('/api/v1/calls/conference-start', ['agent_ext' => '2000', 'target_ext' => "2001\r\nAction: Hangup"], $this->headers())
            ->assertStatus(400);
    }

    #[Test]
    public function rejects_agent_extension_of_another_tenant(): void
    {
        \DB::table('freshdesk_config')->insert([
            'fd_userId' => '9001', 'fd_email' => 'other@example.test', 'fd_name' => 'Other', 'extension' => '9000', 'groupId' => 2, 'status' => 'active',
        ]);

        $this->postJson('/api/v1/calls/conference-start', ['agent_ext' => '2000', 'target_ext' => '9000'], $this->headers())
            ->assertStatus(403);
    }

    #[Test]
    public function rejects_non_numeric_ticket_id(): void
    {
        $this->postJson('/api/v1/calls/conference-start', ['agent_ext' => '2000', 'target_ext' => '2001', 'ticket_id' => "20183\r\nx"], $this->headers())
            ->assertStatus(400);
    }

    #[Test]
    public function merge_and_cancel_reject_invalid_input_before_touching_pbx(): void
    {
        $this->postJson('/api/v1/calls/conference-merge', ['agent_ext' => '2000', 'target_ext' => "2001\r\nAction: Hangup"], $this->headers())
            ->assertStatus(400);
        $this->postJson('/api/v1/calls/conference-merge', ['agent_ext' => '2000', 'target_ext' => '2001'])
            ->assertStatus(401);
        $this->postJson('/api/v1/calls/conference-cancel', ['agent_ext' => '2000'], $this->headers())
            ->assertStatus(400);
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
