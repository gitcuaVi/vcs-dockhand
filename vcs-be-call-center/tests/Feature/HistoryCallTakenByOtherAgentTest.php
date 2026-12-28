<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\HistoryEndpointFixture;
use Tests\TestCase;

/**
 * Agent chỉ có history.view_own (A = máy 2000, B = máy 2001) khi một cuộc gọi đổ chuông cho nhiều Agent:
 * lượt đổ chuông mà Agent khác đã nghe thay không phải cuộc nhỡ của mình và không mở quyền nghe ghi âm.
 */
final class HistoryCallTakenByOtherAgentTest extends TestCase
{
    use HistoryEndpointFixture;
    use RefreshDatabase;

    private const AGENT_A = 1;

    private const AGENT_B = 2;

    private const CALL = '1796030001.201';

    private const CUSTOMER = '0900000001';

    private const TRUNK = 'PJSIP/FPT_Trunk-0000a0';

    private const DAY = '2026-12-05';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHistoryFixture();
        Schema::create('call_ticket_associations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(0);
            $table->string('call_uniqueid', 64)->unique();
        });
        Schema::create('call_flow_sessions', function (Blueprint $table): void {
            $table->id();
            foreach (['flow_type', 'from_extension', 'to_extension'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });
        DB::table('freshdesk_config')->insert([
            'fd_userId' => '1002', 'fd_email' => 'b@example.test', 'fd_name' => 'Agent B', 'extension' => '2001',
            'groupId' => 1, 'status' => 'active', 'type' => 'hotdesk', 'device' => 'webrtc',
        ]);
        DB::table('cti_roles')->insert(['tenant_id' => 0, 'role_code' => 'cti_agent', 'permissions' => json_encode(['history.view_own'])]);
    }

    /**
     * Lượt đổ chuông của hàng đợi tới một máy; $talk = null: không nghe
     *
     * @return array<string, mixed>
     */
    private static function ring(string $extension, int $second, ?int $talk = null): array
    {
        return self::leg(self::CUSTOMER, $extension, $second, $talk, "Local/{$extension}@from-queue-0000000{$extension};2") + ['is_own_channel' => true];
    }

    /**
     * Chuyển trực tiếp: kênh của khách gọi sang máy khác
     *
     * @return array<string, mixed>
     */
    private static function transfer(string $extension, int $second, ?int $talk = null): array
    {
        return self::leg(self::CUSTOMER, $extension, $second, $talk, self::TRUNK);
    }

    /**
     * @return array<string, mixed>
     */
    private static function leg(string $src, string $dst, int $second, ?int $talk, string $channel): array
    {
        return ['src' => $src, 'dst' => $dst, 'second' => $second, 'talk' => $talk, 'channel' => $channel, 'dstchannel' => "PJSIP/{$dst}-0000b1"];
    }

    /**
     * agent_a / agent_b: từng dòng Lịch sử người đó thấy ("nghe", "nhỡ", "không nghe"); connects: giây Agent nghe theo queue_log.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function calls(): array
    {
        return [
            'đổ chuông cả hai, B nghe' => [[
                'legs' => [self::ring('2000', 0), self::ring('2001', 0, 11)], 'connects' => [4],
                'agent_a' => [], 'agent_b' => ['nghe'], 'a_may_listen' => false,
            ]],
            'A lỡ, xoay vòng sang B và B nghe' => [[
                'legs' => [self::ring('2000', 0), self::ring('2001', 20, 11)], 'connects' => [24],
                'agent_a' => [], 'agent_b' => ['nghe'], 'a_may_listen' => false,
            ]],
            'máy A đổ chuông sau máy B, B nghe' => [[
                'legs' => [self::ring('2000', 5), self::ring('2001', 0, 5)], 'connects' => [10],
                'agent_a' => [], 'agent_b' => ['nghe'], 'a_may_listen' => false,
            ]],
            'B đang nói chuyện nên CDR chưa có chặng của B' => [[
                'legs' => [self::ring('2000', 0)], 'connects' => [8], 'without_queue_leg' => true,
                'agent_a' => [], 'agent_b' => [], 'a_may_listen' => false,
            ]],
            'không ai nghe' => [[
                'legs' => [self::ring('2000', 0), self::ring('2001', 0)], 'connects' => [],
                'agent_a' => ['nhỡ'], 'agent_b' => ['nhỡ'], 'a_may_listen' => true,
            ]],
            'A lỡ lượt đầu, lượt sau A nghe' => [[
                'legs' => [self::ring('2000', 0), self::ring('2000', 20, 11)], 'connects' => [24],
                'agent_a' => ['nghe'], 'agent_b' => [], 'a_may_listen' => true,
            ]],
            'A bấm nghe đúng lúc khách cúp máy' => [[
                'legs' => [self::ring('2000', 0, 0)], 'connects' => [5],
                'agent_a' => ['nghe'], 'agent_b' => [], 'a_may_listen' => true,
            ]],
            'A nghe rồi chuyển trực tiếp, B nghe' => [[
                'legs' => [self::ring('2000', 0, 15), self::transfer('2001', 20, 30)], 'connects' => [0],
                'agent_a' => ['nghe'], 'agent_b' => ['nghe'], 'a_may_listen' => true,
            ]],
            'A nghe rồi chuyển trực tiếp, B không nghe' => [[
                'legs' => [self::ring('2000', 0, 15), self::transfer('2001', 20)], 'connects' => [0],
                'agent_a' => ['nghe'], 'agent_b' => ['nhỡ'], 'a_may_listen' => true,
            ]],
            'A lỡ, B nghe rồi chuyển lại cho A, A không nghe' => [[
                'legs' => [self::ring('2000', 0), self::ring('2001', 0, 11), self::transfer('2000', 20)], 'connects' => [4],
                'agent_a' => ['nhỡ'], 'agent_b' => ['nghe'], 'a_may_listen' => true,
            ]],
            'A gọi ra, khách không nghe' => [[
                'legs' => [['dstchannel' => self::TRUNK] + self::leg('2000', self::CUSTOMER, 0, null, 'PJSIP/2000-0000b1')],
                'connects' => [], 'without_queue_leg' => true,
                'agent_a' => ['không nghe'], 'agent_b' => [], 'a_may_listen' => true,
            ]],
            'A gọi nội bộ, B không nghe' => [[
                'legs' => [self::leg('2000', '2001', 0, null, 'PJSIP/2000-0000b1')], 'connects' => [], 'without_queue_leg' => true,
                'agent_a' => ['không nghe'], 'agent_b' => ['không nghe'], 'a_may_listen' => true,
            ]],
        ];
    }

    /** @param  array<string, mixed>  $call */
    #[Test]
    #[DataProvider('calls')]
    public function agent_history_leaves_out_only_the_rings_another_agent_answered(array $call): void
    {
        $this->seedCall($call);

        $this->assertSame($call['agent_a'], $this->outcomesSeenBy(self::AGENT_A), 'Agent A');
        $this->assertSame($call['agent_b'], $this->outcomesSeenBy(self::AGENT_B), 'Agent B');
    }

    /** @param  array<string, mixed>  $call */
    #[Test]
    #[DataProvider('calls')]
    public function agent_whose_phone_only_rang_cannot_listen_to_the_recording(array $call): void
    {
        $this->seedCall($call);

        $this->assertSame(! $call['a_may_listen'], $this->isRefusedAsNotOwn(self::AGENT_A));
    }

    #[Test]
    public function hotdesk_extension_that_only_rang_is_left_out_too(): void
    {
        DB::table('agent_status_logs')->insert([
            'tenant_id' => 1, 'fd_user_id' => '1001', 'agent_name' => 'Agent A', 'extension' => '2002', 'hotdesk_session_key' => 'a-2002',
            'status' => 'AVAILABLE', 'started_at' => self::DAY.' 10:00:00', 'ended_at' => self::DAY.' 13:00:00',
        ]);
        $this->seedCall(['legs' => [self::ring('2002', 0), self::ring('2001', 0, 11)], 'connects' => [4]]);

        $this->assertSame([], $this->outcomesSeenBy(self::AGENT_A));
    }

    #[Test]
    public function other_calls_of_the_agent_are_kept_next_to_a_call_taken_by_another_agent(): void
    {
        $this->seedCall(['legs' => [self::ring('2000', 0), self::ring('2001', 0, 11)], 'connects' => [4]]);
        $this->cdr('1796030002.301', '1796030002.301', '0900000002', '2000', 'Dial', 'NO ANSWER', self::DAY.' 11:30:00', 0, self::TRUNK, 'PJSIP/2000-0000c1');

        $phones = array_column($this->callsSeenBy(self::AGENT_A), 'customer_phone');

        $this->assertSame(['0900000002'], $phones);
    }

    #[Test]
    public function admin_still_sees_the_call_as_answered_by_the_other_agent(): void
    {
        $this->seedCall(['legs' => [self::ring('2000', 0), self::ring('2001', 0, 11)], 'connects' => [4]]);

        $calls = (array) $this->historyOf('cti_admin', self::AGENT_A)->json('data.calls');

        $this->assertCount(1, $calls);
        $this->assertSame('2001', (string) $calls[0]['agent_extension']);
        $this->assertFalse($calls[0]['is_missed']);
    }

    #[Test]
    public function unreadable_queue_log_falls_back_to_the_cdr(): void
    {
        $this->seedCall(['legs' => [self::ring('2000', 0), self::ring('2001', 0, 11)], 'connects' => []]);
        Schema::connection('voice_server_1')->drop('queue_log');

        $this->assertSame([], $this->outcomesSeenBy(self::AGENT_A));
    }

    /** A lỡ lượt đầu, B nghe rồi chuyển lại cho A: khi A đang nói chuyện, CDR chưa có chặng A nghe nên không được từ chối */
    #[Test]
    public function agent_talking_after_a_transfer_back_can_still_assign_the_ticket(): void
    {
        $this->seedCall(['legs' => [self::ring('2000', 0), self::ring('2001', 0, 11)], 'connects' => [4]]);

        $this->assertSame('ticket_missing', $this->assignTicketStatus(), 'qua được kiểm quyền, tới bước hỏi Ticket trên Freshdesk');
    }

    #[Test]
    public function agent_cannot_assign_a_ticket_to_a_call_that_never_reached_their_phone(): void
    {
        $this->seedCall(['legs' => [self::ring('2001', 0, 11)], 'connects' => [4], 'without_queue_leg' => true]);

        $this->assertSame('call_not_found', $this->assignTicketStatus());
    }

    /** Agent A gán Ticket cho cuộc gọi; Freshdesk giả trả 404 nên qua được kiểm quyền thì nhận "ticket_missing" */
    private function assignTicketStatus(): ?string
    {
        Schema::table('groups', function (Blueprint $table): void {
            $table->text('config')->nullable();
        });
        DB::table('groups')->where('id', 1)->update(['config' => json_encode(['domain' => 'example.freshdesk.com', 'api_key' => 'khoa-thu-nghiem'])]);
        Http::fake(['*' => Http::response(['description' => 'not found'], 404)]);

        return $this->postJson('/api/v1/calls/assign-ticket', [
            'call_uniqueid' => self::CALL, 'ticket_id' => '777', 'customer_phone' => self::CUSTOMER, 'agent_extension' => '2000',
        ], $this->headersFor('cti_agent', self::AGENT_A))->json('status');
    }

    /** @param  array<string, mixed>  $call */
    private function seedCall(array $call): void
    {
        foreach ($call['legs'] as $index => $leg) {
            $uniqueId = isset($leg['is_own_channel']) ? self::CALL.$index : self::CALL;
            $this->cdr(self::CALL, $uniqueId, $leg['src'], $leg['dst'], 'Dial', $leg['talk'] === null ? 'NO ANSWER' : 'ANSWERED', self::at($leg['second']), (int) $leg['talk'], $leg['channel'], $leg['dstchannel']);
        }
        if (! isset($call['without_queue_leg'])) {
            $this->cdr(self::CALL, self::CALL, self::CUSTOMER, '5000', 'Queue', $call['connects'] ? 'ANSWERED' : 'NO ANSWER', self::at(0), 20, self::TRUNK, 'Local/2000@from-queue-1;1');
        }
        foreach ($call['connects'] as $second) {
            DB::connection('voice_server_1')->table('queue_log')->insert([
                'time' => self::at($second).'.250000', 'callid' => self::CALL, 'queuename' => '5000', 'agent' => 'Agent', 'event' => 'CONNECT',
            ]);
        }
    }

    private static function at(int $second): string
    {
        return sprintf('%s 11:00:%02d', self::DAY, $second);
    }

    /**
     * @return array<string, string>
     */
    private function headersFor(string $role, int $sub): array
    {
        $identity = ['sub' => $sub, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => (string) (1000 + $sub), 'role' => $role];

        return ['Authorization' => 'Bearer '.CtiAuthConfig::tokenService()->issueAccess($identity)['access_token'], 'X-Secret' => 'tenant-secret-1'];
    }

    private function historyOf(string $role, int $sub): TestResponse
    {
        return $this->postJson('/api/v1/history/call-logs-metadata', [
            'startDate' => self::DAY.' 00:00:00', 'endDate' => self::DAY.' 23:59:59', 'extensions' => [],
        ], $this->headersFor($role, $sub))->assertOk();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function callsSeenBy(int $agent): array
    {
        return (array) $this->historyOf('cti_agent', $agent)->json('data.calls');
    }

    /**
     * @return array<int, string>
     */
    private function outcomesSeenBy(int $agent): array
    {
        return array_map(static fn (array $call): string => match (true) {
            (bool) $call['is_missed'] => 'nhỡ',
            (bool) $call['is_answered'] => 'nghe',
            default => 'không nghe',
        }, $this->callsSeenBy($agent));
    }

    /** Cuộc gọi không có file ghi âm nên luôn trả 404: phân biệt bằng cảnh báo "không phải cuộc gọi của máy nhánh tài khoản" */
    private function isRefusedAsNotOwn(int $agent): bool
    {
        $isRefused = false;
        Log::listen(static function ($event) use (&$isRefused): void {
            $isRefused = $isRefused || str_contains((string) $event->message, 'history.view_own');
        });
        $this->getJson('/api/v1/calls/'.self::CALL.'/recording', $this->headersFor('cti_agent', $agent));

        return $isRefused;
    }
}
