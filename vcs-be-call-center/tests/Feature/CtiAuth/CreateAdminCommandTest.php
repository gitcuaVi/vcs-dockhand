<?php

declare(strict_types=1);

namespace Tests\Feature\CtiAuth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * cti:create-admin khi hệ thống đã có tenant (finding N3): chỉ định đúng tenant, sửa được mã gõ sai, không đụng Agent khác.
 */
final class CreateAdminCommandTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const EMAIL = 'vcsadmin@viettel.com.vn';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent();
    }

    #[Test]
    public function several_tenants_need_an_explicit_choice(): void
    {
        $this->createAdmin(self::EMAIL, '5555', ['--apply' => true])->expectsOutputToContain('--tenant')->assertFailed();
        $this->assertNull($this->agent('5555'));

        $this->createAdmin(self::EMAIL, '5555', ['--tenant' => '2', '--apply' => true])->assertSuccessful();

        $this->assertSame(2, (int) $this->agent('5555')->groupId);
        $this->assertSame('cti_admin', $this->role(2, '5555'));
    }

    #[Test]
    public function unknown_tenant_is_rejected(): void
    {
        $this->createAdmin(self::EMAIL, '5555', ['--tenant' => '99', '--apply' => true])->assertFailed();

        $this->assertNull($this->agent('5555'));
    }

    #[Test]
    public function existing_agent_is_promoted_and_keeps_its_extension(): void
    {
        $this->createAdmin('AGENT@example.test', '1001', ['--tenant' => '1', '--apply' => true])->assertSuccessful();

        $this->assertSame('cti_admin', $this->role(1, '1001'));
        $this->assertSame('2000', $this->agent('1001')->extension);
        $this->assertSame(1, DB::table('freshdesk_config')->count());
    }

    #[Test]
    public function user_id_of_another_agent_is_rejected(): void
    {
        $this->createAdmin(self::EMAIL, '1001', ['--tenant' => '1', '--apply' => true])->assertFailed();

        $this->assertSame('agent@example.test', $this->agent('1001')->fd_email);
        $this->assertSame('cti_agent', $this->role(1, '1001'));
    }

    #[Test]
    public function wrong_user_id_is_only_replaced_when_asked(): void
    {
        $this->createAdmin(self::EMAIL, '5555', ['--tenant' => '1', '--apply' => true])->assertSuccessful();

        $this->createAdmin(self::EMAIL, '7777', ['--tenant' => '1', '--apply' => true])->expectsOutputToContain('--replace-id')->assertFailed();
        $this->assertNotNull($this->agent('5555'));

        $this->createAdmin(self::EMAIL, '7777', ['--tenant' => '1', '--replace-id' => true, '--apply' => true])->assertSuccessful();
        $this->assertNull($this->agent('5555'));
        $this->assertNotNull($this->agent('7777'));
        $this->assertNull($this->role(1, '5555'), 'Mã sai không được giữ quyền Admin');
        $this->assertSame('cti_admin', $this->role(1, '7777'));
    }

    #[Test]
    public function disabled_agent_is_rejected(): void
    {
        DB::table('freshdesk_config')->where('fd_userId', '1001')->update(['status' => 'disabled']);

        $this->createAdmin('agent@example.test', '1001', ['--tenant' => '1', '--apply' => true])->assertFailed();

        $this->assertSame('cti_agent', $this->role(1, '1001'));
    }

    #[Test]
    public function malformed_input_is_rejected(): void
    {
        $this->createAdmin('khong-phai-email', '5555', ['--tenant' => '1', '--apply' => true])->assertFailed();
        $this->createAdmin(self::EMAIL, 'abc', ['--tenant' => '1', '--apply' => true])->assertFailed();

        $this->assertSame(1, DB::table('freshdesk_config')->count());
    }

    private function createAdmin(string $email, string $userId, array $options = []): PendingCommand
    {
        $command = $this->artisan('cti:create-admin', ['email' => $email, 'fd_userId' => $userId] + $options);
        assert($command instanceof PendingCommand);

        return $command;
    }

    private function agent(string $userId): ?object
    {
        return DB::table('freshdesk_config')->where('fd_userId', $userId)->first();
    }

    private function role(int $tenantId, string $userId): ?string
    {
        return DB::table('cti_user_roles')->where('tenant_id', $tenantId)->where('fd_user_id', $userId)->value('role_code');
    }
}
