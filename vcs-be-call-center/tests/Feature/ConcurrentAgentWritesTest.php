<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallFlowSession;
use App\Services\CallFlowService;
use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\NamedLock;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\CreatesMitekTables;
use Tests\Support\FakesDatabaseLocks;
use Tests\TestCase;

/**
 * Nhiều Agent cùng đổ chuông hoặc cùng gác máy: mức khóa mặc định của MariaDB (REPEATABLE READ) khóa cả khoảng trống trong
 * chỉ mục nên các Agent chặn INSERT của nhau (lỗi 1213 Deadlock), mất trạng thái hoặc không hiện Popup Wrap-up.
 * SQLite không dựng lại được deadlock; test giữ hai điều kiện đã đo hết lỗi trên MariaDB 11.8: READ COMMITTED + khóa theo từng đối tượng.
 */
final class ConcurrentAgentWritesTest extends TestCase
{
    use CreatesMitekTables;
    use FakesDatabaseLocks;
    use RefreshDatabase;

    private const SESSION_KEY = '2000-khoa-aaaaaa';

    /** Tên khóa MariaDB dài tối đa 64 ký tự */
    private const MAX_LOCK_NAME = 64;

    /** @var list<string> tên khóa đã xin, theo thứ tự */
    private array $requestedLocks = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->registerDatabaseLocks();
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'GET_LOCK')) {
                $this->requestedLocks[] = (string) $query->bindings[0];
            }
        });
    }

    #[Test]
    #[DataProvider('ctiConnections')]
    public function cti_connections_do_not_lock_index_gaps(string $connection): void
    {
        $this->assertSame('READ COMMITTED', config("database.connections.{$connection}.isolation_level"));
    }

    /** @return array<string, array{string}> */
    public static function ctiConnections(): array
    {
        return ['MariaDB' => ['mariadb'], 'MySQL' => ['mysql']];
    }

    #[Test]
    public function named_lock_is_held_during_the_work_and_released_after(): void
    {
        $heldInside = NamedLock::run('thu_', '1:1001', fn (): int => count($this->heldDatabaseLocks));

        $this->assertSame(1, $heldInside);
        $this->assertSame([], $this->heldDatabaseLocks);
    }

    #[Test]
    public function named_lock_is_released_when_the_work_fails(): void
    {
        try {
            NamedLock::run('thu_', '1:1001', static fn () => throw new RuntimeException('loi ghi'));
            $this->fail('Lỗi của công việc phải được ném ra ngoài');
        } catch (RuntimeException $e) {
            $this->assertSame('loi ghi', $e->getMessage());
        }
        $this->assertSame([], $this->heldDatabaseLocks);
    }

    #[Test]
    public function work_still_runs_with_a_warning_when_the_lock_is_busy(): void
    {
        Log::spy();
        $this->databaseLocksBusy = true;

        $this->assertSame('xong', NamedLock::run('thu_', '1:1001', static fn (): string => 'xong'));
        Log::shouldHaveReceived('warning')->once();
    }

    #[Test]
    public function lock_name_fits_mariadb_limit_and_differs_per_key(): void
    {
        NamedLock::run('cti_agent_status_', str_repeat('9', 250), static fn (): bool => true);
        NamedLock::run('cti_agent_status_', '1:1002', static fn (): bool => true);

        $this->assertLessThanOrEqual(self::MAX_LOCK_NAME, strlen($this->requestedLocks[0]));
        $this->assertNotSame($this->requestedLocks[0], $this->requestedLocks[1]);
    }

    #[Test]
    public function agent_status_is_written_under_a_lock_of_that_agent(): void
    {
        $this->createAgentStatusTable();

        $this->logStatus('AVAILABLE')->assertOk()->assertJsonPath('data.changed', true);
        $this->logStatus('RINGING')->assertOk()->assertJsonPath('data.changed', true);
        $this->logStatus('RINGING')->assertOk()->assertJsonPath('data.changed', false);

        $this->assertCount(1, array_unique($this->requestedLocks), 'cùng một Agent dùng cùng một khóa');
        $this->assertSame([], $this->heldDatabaseLocks);
        $this->assertSame(2, DB::table('agent_status_logs')->count());
        $this->assertSame(1, DB::table('agent_status_logs')->whereNull('ended_at')->count());
    }

    #[Test]
    public function calls_that_end_together_use_separate_locks_and_each_gets_a_session(): void
    {
        $this->createCallFlowTables();

        foreach (['2000' => '1796000000.10', '2001' => '1796000000.20'] as $extension => $callId) {
            $decision = $this->decideWrapup((string) $extension, $callId);
            $this->assertTrue($decision['show_wrapup']);
        }

        $this->assertCount(2, array_unique($this->requestedLocks));
        $this->assertSame([], $this->heldDatabaseLocks);
        $this->assertSame(2, CallFlowSession::count());
    }

    #[Test]
    public function transfer_record_and_wrapup_of_one_call_share_the_same_lock(): void
    {
        $this->createCallFlowTables();

        CallFlowService::recordFlow(CallFlowSession::FLOW_CONSULTATION, '1796000000.10', '2000', '2001', '0900000001',
            CallFlowSession::STATUS_CONSULTING, ['tenant_id' => 1, 'root_call_id' => '1796000000.10']);
        $this->decideWrapup('2000', '1796000000.10');

        $this->assertCount(2, $this->requestedLocks);
        $this->assertCount(1, array_unique($this->requestedLocks));
        $this->assertSame(1, CallFlowSession::count(), 'cùng cuộc gọi không sinh phiên thứ hai');
    }

    /** @return array<string, mixed> */
    private function decideWrapup(string $extension, string $callId): array
    {
        return CallFlowService::decideWrapup([
            'tenant_id' => 1, 'root_call_id' => $callId, 'leg_id' => $callId, 'agent_extension' => $extension, 'answered' => true,
            'local_flow_type' => 'normal', 'customer_phone' => '0900000'.$extension, 'call_start_time' => time() - 30,
        ]);
    }

    private function logStatus(string $status): TestResponse
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_agent'])['access_token'];

        return $this->postJson('/api/v1/agent-status/log', [
            'fd_user_id' => '1001', 'extension' => '2000', 'hotdesk_session_key' => self::SESSION_KEY, 'status' => $status,
        ], ['Authorization' => 'Bearer '.$token]);
    }

    private function createAgentStatusTable(): void
    {
        $this->createMitekTables();
        $this->seedTenantAndAgent();
        Schema::create('agent_status_logs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            foreach (['fd_user_id', 'extension', 'hotdesk_session_key', 'status'] as $column) {
                $t->string($column);
            }
            foreach (['agent_name', 'reason_name', 'reason_note', 'call_id'] as $column) {
                $t->string($column)->nullable();
            }
            $t->dateTime('started_at');
            $t->dateTime('ended_at')->nullable();
            $t->unsignedInteger('duration_seconds')->nullable();
            $t->dateTime('last_seen_at')->nullable();
        });
    }

    private function createCallFlowTables(): void
    {
        Schema::create('call_flow_sessions', function (Blueprint $t): void {
            $t->id();
            $t->integer('tenant_id')->default(1);
            foreach (['root_call_id', 'canonical_call_uniqueid', 'customer_call_id', 'current_leg_id', 'customer_phone', 'flow_type',
                'flow_status', 'status', 'source_extension', 'from_extension', 'target_extension', 'to_extension',
                'current_owner_extension', 'ticket_id', 'room_id', 'ticket_granted_agent'] as $column) {
                $t->string($column)->nullable();
            }
            $t->boolean('answered')->default(false);
            $t->boolean('customer_connected')->default(true);
            $t->boolean('wrapup_processed')->default(false);
            $t->text('left_agents')->nullable();
            $t->dateTime('ended_at')->nullable();
            $t->timestamps();
        });
        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(1);
            foreach (['call_uniqueid', 'ticket_id', 'ticket_subject', 'status'] as $column) {
                $t->string($column)->nullable();
            }
        });
    }
}
