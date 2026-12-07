<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\CtiAuth;
use App\Models\CallTicketAssociation;
use App\Models\CtiRole;
use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\RecordingConverter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Finding review DH01 vòng 1: A3 (ghi âm theo tenant), A4 (liên kết Call–Ticket theo tenant), A5 (ma trận quyền theo tenant).
 * Tenant 1: Admin 1001 máy 2000, hàng đợi 5000. Tenant 2: Admin 2001 máy 3000, hàng đợi 6000.
 */
final class ReviewDh01RoundTwoTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $createdFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->createLoginTables();
        $this->seedTenantAndAgent('cti_admin');
        DB::table('group_hotline')->insert(['groupId' => 2, 'extensions' => '3000', 'queues' => '6000', 'queue_config' => '{}']);
        DB::table('freshdesk_config')->insert([
            'fd_userId' => '2001', 'fd_email' => 'admin2@example.test', 'fd_name' => 'Admin T2', 'extension' => '3000',
            'groupId' => 2, 'status' => 'active', 'type' => 'hotdesk', 'device' => 'webrtc',
        ]);
        DB::table('cti_user_roles')->insert(['tenant_id' => 2, 'fd_user_id' => '2001', 'role_code' => 'cti_admin']);
        // cti_roles dạng cũ trên production: role_code duy nhất toàn hệ thống, chưa có tenant_id
        Schema::drop('cti_roles');
        Schema::create('cti_roles', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('role_code', 50)->unique();
            $table->string('role_name')->nullable();
            $table->text('description')->nullable();
            $table->text('permissions')->nullable();
            $table->timestamps();
        });
        foreach (['cti_admin' => ['admin.manage_users', 'tab.history', 'tab.settings_view'], 'cti_supervisor' => ['tab.history'], 'cti_agent' => ['app.cti_softphone']] as $code => $perms) {
            DB::table('cti_roles')->insert(['role_code' => $code, 'role_name' => $code, 'permissions' => json_encode($perms)]);
        }

        // Bảng liên kết dạng cũ (chưa có tenant_id) + 1 dòng có sẵn, rồi chạy migration như trên production
        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->id();
            $t->string('call_uniqueid', 64)->unique();
            foreach (['ticket_id', 'previous_ticket_id', 'ticket_subject', 'contact_id', 'contact_name', 'customer_phone', 'direction',
                'agent_extension', 'agent_name', 'recording_url', 'missed_reason', 'status', 'reassign_reason', 'reassigned_by', 'freshdesk_note_id'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('duration_seconds')->default(0);
            $t->boolean('is_missed_call')->default(false);
            $t->timestamps();
        });
        DB::table('call_ticket_associations')->insert(['call_uniqueid' => 'old.1', 'ticket_id' => '50', 'customer_phone' => '0901', 'status' => 'assigned']);
        $this->runMigration('2026_12_02_000001_add_tenant_id_to_call_ticket_associations.php');
        $this->runMigration('2026_12_02_000002_add_tenant_id_to_cti_roles.php');

        config(['database.connections.asteriskcdrdb' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        Schema::connection('asteriskcdrdb')->create('cdr', function (Blueprint $t): void {
            foreach (['uniqueid', 'linkedid', 'src', 'dst', 'cnum', 'channel', 'dstchannel', 'recordingfile', 'disposition', 'lastapp', 'dcontext'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('calldate')->nullable();
            $t->integer('billsec')->default(0);
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->createdFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function runMigration(string $file): void
    {
        (require base_path('database/migrations/'.$file))->up();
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

    private function link(int $tenant, string $callId, string $ticketId): void
    {
        DB::table('call_ticket_associations')->insert([
            'tenant_id' => $tenant, 'call_uniqueid' => $callId, 'ticket_id' => $ticketId, 'customer_phone' => '0909', 'status' => 'assigned',
        ]);
    }

    // ---------- A4 ----------

    #[Test]
    public function a4_migration_adds_tenant_id_and_assigns_existing_rows_to_first_tenant(): void
    {
        $this->assertTrue(Schema::hasColumn('call_ticket_associations', 'tenant_id'));
        $this->assertSame(1, (int) DB::table('call_ticket_associations')->where('call_uniqueid', 'old.1')->value('tenant_id'));
    }

    #[Test]
    public function a4_calls_by_ticket_only_returns_own_tenant(): void
    {
        $this->link(1, '1795000001.1', '123');
        $this->link(2, '1795000002.1', '123');

        $body = (string) $this->getJson('/api/v1/calls/by-ticket/123', $this->headers(1))->assertOk()->getContent();

        $this->assertStringContainsString('1795000001.1', $body);
        $this->assertStringNotContainsString('1795000002.1', $body);
    }

    #[Test]
    public function a4_cannot_unlink_another_tenants_call(): void
    {
        $this->link(2, '1795000002.1', '123');

        $this->postJson('/api/v1/calls/unlink-ticket', ['call_uniqueid' => '1795000002.1'], $this->headers(1))->assertStatus(406);

        $this->assertSame('123', DB::table('call_ticket_associations')->where('call_uniqueid', '1795000002.1')->value('ticket_id'));
    }

    #[Test]
    public function a4_new_link_takes_tenant_from_token_or_first_tenant(): void
    {
        $this->app['request']->attributes->set(CtiAuth::CLAIMS_ATTRIBUTE, ['gid' => 2]);
        $fromToken = CallTicketAssociation::create(['call_uniqueid' => 'n.2', 'customer_phone' => '0909']);
        $this->app['request']->attributes->remove(CtiAuth::CLAIMS_ATTRIBUTE);
        $background = CallTicketAssociation::create(['call_uniqueid' => 'n.1', 'customer_phone' => '0909']);

        $this->assertSame(2, (int) DB::table('call_ticket_associations')->where('id', $fromToken->id)->value('tenant_id'));
        $this->assertSame(1, (int) DB::table('call_ticket_associations')->where('id', $background->id)->value('tenant_id'));
    }

    // ---------- A3 ----------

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

    #[Test]
    public function a3_cannot_play_or_download_another_tenants_recording(): void
    {
        DB::connection('asteriskcdrdb')->table('cdr')->insert(['uniqueid' => '9999000001.1', 'linkedid' => '9999000001.1', 'src' => '0901234567', 'dst' => '3000', 'dstchannel' => 'PJSIP/3000-0001']);
        $this->makeRecording('9999000001.1');

        $this->getJson('/api/v1/calls/9999000001.1/recording', $this->headers(1))->assertStatus(404);
        $this->get('/api/v1/calls/9999000001.1/recording/download', $this->headers(1))->assertStatus(404);
    }

    #[Test]
    public function a3_own_tenant_recording_still_available(): void
    {
        DB::connection('asteriskcdrdb')->table('cdr')->insert(['uniqueid' => '9999000002.1', 'linkedid' => '9999000002.1', 'src' => '0901234567', 'dst' => '5000', 'dstchannel' => 'PJSIP/2000-0002']);
        $this->makeRecording('9999000002.1');

        $this->getJson('/api/v1/calls/9999000002.1/recording', $this->headers(1))->assertOk();
        $this->get('/api/v1/calls/9999000002.1/recording/download', $this->headers(1))->assertOk();
    }

    // ---------- A5 ----------

    #[Test]
    public function a5_migration_keeps_existing_roles_as_system_defaults(): void
    {
        $this->assertSame(3, DB::table('cti_roles')->where('tenant_id', CtiRole::DEFAULT_TENANT)->count());
    }

    #[Test]
    public function a5_permission_matrix_change_only_affects_own_tenant(): void
    {
        $this->postJson('/api/v1/cti/roles/update-permissions', ['role_code' => 'cti_agent', 'permissions' => ['app.cti_softphone', 'tab.history']], $this->headers(1))
            ->assertOk();

        $this->assertSame(['app.cti_softphone', 'tab.history'], CtiRole::findForTenant(1, 'cti_agent')->permissions);
        $this->assertSame(['app.cti_softphone'], CtiRole::findForTenant(2, 'cti_agent')->permissions);

        $tenant2Roles = collect($this->getJson('/api/v1/cti/roles', $this->headers(2))->assertOk()->json('data'))->keyBy('role_code');
        $this->assertSame(['app.cti_softphone'], $tenant2Roles['cti_agent']['permissions']);
    }

    #[Test]
    public function a5_unknown_role_code_is_rejected(): void
    {
        DB::table('freshdesk_config')->insert([
            'fd_userId' => '1005', 'fd_email' => 'a5@example.test', 'fd_name' => 'A5', 'extension' => '2005',
            'groupId' => 1, 'status' => 'active', 'type' => 'hotdesk', 'device' => 'webrtc',
        ]);

        $this->postJson('/api/v1/cti/users/update-role', ['fd_userId' => '1005', 'role_code' => 'super_admin'], $this->headers(1))
            ->assertStatus(400);
        $this->postJson('/api/v1/cti/roles/update-permissions', ['role_code' => 'super_admin', 'permissions' => ['admin.manage_users']], $this->headers(1))
            ->assertStatus(400);
    }
}
