<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Câu báo lỗi trả cho người dùng: tiếng Việt, không lộ lỗi gốc (SQL, tên bảng) hay tên tham số nội bộ.
 */
final class UserFacingMessagesTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_admin');
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $role = 'cti_admin'): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => $role])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }

    #[Test]
    public function server_error_does_not_leak_database_details(): void
    {
        Schema::drop('cti_roles');

        $response = $this->postJson('/api/v1/cti/my-permissions', ['userId' => '1001'], $this->headers())
            ->assertStatus(500)
            ->assertJsonPath('message', 'Không tải được quyền của bạn. Vui lòng tải lại trang.');

        $this->assertStringNotContainsString('SQLSTATE', (string) $response->getContent());
        $this->assertStringNotContainsString('cti_roles', (string) $response->getContent());
    }

    #[Test]
    public function missing_parameter_message_does_not_name_internal_fields(): void
    {
        $this->postJson('/api/v1/calls/supervisor-action', [], $this->headers())
            ->assertStatus(400)
            ->assertJsonPath('message', 'Dữ liệu gửi lên chưa đúng. Vui lòng tải lại trang rồi thử lại.');
    }

    #[Test]
    public function hotdesk_field_errors_are_vietnamese(): void
    {
        $this->postJson('/api/v1/updateUserCTI', ['fd_email' => 'agent@example.test', 'fd_userid' => '1001', 'extension' => '3000'], $this->headers('cti_agent'))
            ->assertStatus(406)->assertJsonPath('message', 'Chưa chọn loại thiết bị (WebRTC / Softphone).');

        $this->postJson('/api/v1/updateUserCTI', ['fd_email' => 'nobody@example.test', 'fd_userid' => '1001', 'extension' => '3000', 'device' => 'webrtc'], $this->headers('cti_agent'))
            ->assertStatus(406)->assertJsonPath('message', 'Không tìm thấy nhân viên này trong tenant.');
    }
}
