<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dựng môi trường tối thiểu để gọi POST /api/v1/history/call-logs-metadata trong SQLite :memory:
 * (tenant 1 có hotline máy 2000, 2001 hàng đợi đã publish; bảng cdr / queue_log / agent_status_logs rỗng).
 * Test dùng trait này phải `use RefreshDatabase` và gọi setUpHistoryFixture() trong setUp().
 */
trait HistoryEndpointFixture
{
    use CreatesMitekTables;

    protected function setUpHistoryFixture(): void
    {
        $this->registerSqliteMd5();
        $this->createMitekTables();
        $this->createLoginTables();
        $this->seedTenantAndAgent('cti_admin');
        Schema::table('group_hotline', function (Blueprint $t): void {
            $t->string('status')->nullable();
        });
        DB::table('group_hotline')->where('groupId', 1)->update(['status' => 'publish']);

        Schema::create('agent_status_logs', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('tenant_id');
            $t->string('fd_user_id')->nullable();
            $t->string('agent_name')->nullable();
            $t->string('extension')->nullable();
            $t->string('hotdesk_session_key')->nullable();
            $t->string('status')->nullable();
            $t->string('reason_name')->nullable();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('ended_at')->nullable();
        });

        config(['database.connections.voice_server_1' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        Schema::connection('voice_server_1')->create('queue_log', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('time')->nullable();
            foreach (['callid', 'queuename', 'agent', 'event', 'data1', 'data2', 'data3'] as $c) {
                $t->string($c)->nullable();
            }
        });

        config(['database.connections.asteriskcdrdb' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        Schema::connection('asteriskcdrdb')->create('cdr', function (Blueprint $t): void {
            foreach (['uniqueid', 'linkedid', 'src', 'dst', 'cnum', 'channel', 'dstchannel', 'recordingfile', 'disposition', 'lastapp', 'dcontext'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('calldate')->nullable();
            $t->integer('billsec')->default(0);
            $t->integer('duration')->default(0);
        });
    }

    private function registerSqliteMd5(): void
    {
        $pdo = DB::connection()->getPdo();
        if ($pdo instanceof \Pdo\Sqlite) {
            $pdo->createFunction('md5', 'md5', 1);
        } elseif (method_exists($pdo, 'sqliteCreateFunction')) {
            $pdo->sqliteCreateFunction('md5', 'md5', 1);
        }
    }

    /**
     * @return array<string, string>
     */
    private function historyHeaders(): array
    {
        $identity = ['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_admin'];

        return ['Authorization' => 'Bearer '.CtiAuthConfig::tokenService()->issueAccess($identity)['access_token']];
    }

    /**
     * Gọi API Lịch sử như tab Lịch sử (gửi kèm danh sách máy nhánh), trả phần data.
     *
     * @param  array<int, string>  $extensions
     * @param  array<string, mixed>  $extra  tham số thêm (vd. time_from, time_to)
     * @return array<string, mixed>
     */
    private function history(array $extensions, array $extra = [], string $from = '2026-12-04', string $to = '2026-12-04'): array
    {
        return (array) $this->callHistory($extensions, $extra, $from, $to)->assertOk()->json('data');
    }

    /**
     * @param  array<int, string>  $extensions
     * @param  array<string, mixed>  $extra
     */
    private function callHistory(array $extensions, array $extra = [], string $from = '2026-12-04', string $to = '2026-12-04'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/history/call-logs-metadata', array_merge([
            'startDate' => "{$from} 00:00:00",
            'endDate' => "{$to} 23:59:59",
            'extensions' => $extensions,
        ], $extra), $this->historyHeaders());
    }

    private function cdr(string $linkedId, string $uniqueId, string $src, string $dst, string $lastApp, string $disposition, string $at, int $billsec, string $channel, string $dstChannel): void
    {
        DB::connection('asteriskcdrdb')->table('cdr')->insert([
            'uniqueid' => $uniqueId, 'linkedid' => $linkedId, 'src' => $src, 'dst' => $dst, 'lastapp' => $lastApp,
            'disposition' => $disposition, 'calldate' => $at, 'billsec' => $billsec, 'duration' => max($billsec, 15),
            'channel' => $channel, 'dstchannel' => $dstChannel,
        ]);
    }
}
