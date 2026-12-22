<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Managers\CallTicketController;
use App\Http\Middleware\CtiAuth;
use App\Models\Group;
use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\MissedCallTenantResolver;
use App\Services\MissedTicketRetryTracker;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Support\BuildsMissedCallFixture;
use Tests\TestCase;

/**
 * Review DH01 vòng 3 (commit 84c4d0e):
 * - N4: không xác định được tenant thì từ chối, không lấy tenant đầu tiên.
 * - N5: cron và API dùng chung một khóa cho cùng một cuộc nhỡ.
 * - N11: cron không in số khách đầy đủ ở mọi nhánh.
 * - T10: tenant chưa cấu hình Freshdesk không mượn cấu hình của tenant khác.
 */
final class ReviewDh01RoundThreeTest extends TestCase
{
    use BuildsMissedCallFixture;
    use RefreshDatabase;

    private const CALL = '9999000070.1';

    private const SESSION_INVALID = 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang.';

    private string $alertLog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMissedCallFixture();
        Http::fake();
        $this->app->instance(CallTicketController::class, $this->controller);
        $this->alertLog = sys_get_temp_dir().'/review_r3_'.uniqid().'.log';
        config(['logging.channels.'.MissedTicketRetryTracker::LOG_CHANNEL => ['driver' => 'single', 'path' => $this->alertLog, 'level' => 'info']]);
        DB::table('cti_roles')->insert([
            'tenant_id' => 0, 'role_code' => 'cti_admin', 'role_name' => 'Admin', 'permissions' => json_encode(['tab.history', 'reports.view', 'tab.settings']),
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->alertLog);
        parent::tearDown();
    }

    private function publishQueues(int $tenantId, string $queues, string $extensions = ''): void
    {
        DB::table('group_hotline')->insert(['groupId' => $tenantId, 'status' => 'publish', 'queues' => $queues, 'extensions' => $extensions]);
    }

    private function missedCdr(string $callId = self::CALL, string $queue = '20000'): void
    {
        DB::connection('asteriskcdrdb')->table('cdr')->insert([
            'uniqueid' => $callId, 'linkedid' => $callId, 'src' => self::PHONE, 'dst' => $queue, 'dcontext' => 'ext-queues',
            'lastapp' => 'Queue', 'disposition' => 'NO ANSWER', 'billsec' => 0, 'calldate' => date('Y-m-d H:i:s'),
        ]);
    }

    /** Chạy cron cuộc nhỡ, trả nội dung cron in ra */
    private function runCron(): string
    {
        $this->assertSame(0, Artisan::call('calls:sync-missed-tickets', ['--minutes' => 30]));

        return Artisan::output();
    }

    /** @return array<string, string> */
    private function headers(int $tenantId): array
    {
        $token = CtiAuthConfig::tokenService()->issueAccess([
            'sub' => 1, 'gid' => $tenantId, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_admin',
        ])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }

    private function actAsTokenOf(int $tenantId): void
    {
        $this->app['request']->attributes->set(CtiAuth::CLAIMS_ATTRIBUTE, ['gid' => $tenantId]);
    }

    /** @param array<string, mixed> $input */
    private function authenticatedTenant(array $input = [], array $server = []): ?Group
    {
        return (new ReflectionMethod(CallTicketController::class, 'authenticateTenant'))
            ->invoke($this->controller, Request::create('/api/v1/x', 'POST', $input, [], [], $server));
    }

    private function tenantOf(string $callId): ?int
    {
        $value = DB::table('call_ticket_associations')->where('call_uniqueid', $callId)->value('tenant_id');

        return $value === null ? null : (int) $value;
    }

    private function alerts(): string
    {
        return is_file($this->alertLog) ? (string) file_get_contents($this->alertLog) : '';
    }

    // ---------- N4: tenant chỉ lấy từ token ----------

    #[Test]
    public function n4_tenant_comes_from_the_token(): void
    {
        $this->actAsTokenOf(2);

        $this->assertSame(2, (int) $this->authenticatedTenant()?->id);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, string>}> */
    public static function requestsWithoutTenant(): array
    {
        return [
            'không gửi gì' => [[], []],
            'chỉ có Bearer chưa xác thực' => [[], ['HTTP_AUTHORIZATION' => 'Bearer token-bat-ky']],
            'groupId do client khai' => [['groupId' => 2], []],
            'secret sai' => [['secret' => 'khong-dung'], []],
            'secret đúng nhưng không có token' => [[], ['HTTP_X_SECRET' => 'tenant-secret-2']],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $server
     */
    #[Test]
    #[DataProvider('requestsWithoutTenant')]
    public function n4_a_request_without_a_verified_token_has_no_tenant(array $input, array $server): void
    {
        $this->assertNull($this->authenticatedTenant($input, $server));
    }

    #[Test]
    public function n4_a_token_of_a_deleted_tenant_has_no_tenant(): void
    {
        $this->actAsTokenOf(99);

        $this->assertNull($this->authenticatedTenant());
    }

    #[Test]
    public function n4_emergency_rollback_outside_production_accepts_only_an_exact_secret(): void
    {
        config(['cti_auth.enforce' => false]);

        $this->assertSame(2, (int) $this->authenticatedTenant([], ['HTTP_X_SECRET' => 'tenant-secret-2'])?->id);
        $this->assertNull($this->authenticatedTenant(['secret' => 'khong-dung']));
        $this->assertNull($this->authenticatedTenant(['groupId' => 2]));
    }

    #[Test]
    public function n4_endpoints_answer_401_when_the_tenant_is_unknown(): void
    {
        config(['cti_auth.enforce' => false]);

        $this->postJson('/api/v1/calls/handle-missed-call', ['call_uniqueid' => self::CALL, 'customer_phone' => self::PHONE])
            ->assertStatus(401)->assertJsonPath('message', self::SESSION_INVALID);
        $this->postJson('/api/v1/calls/workforce-timeline', ['start_date' => date('Y-m-d'), 'end_date' => date('Y-m-d')])
            ->assertStatus(401)->assertJsonPath('message', self::SESSION_INVALID);

        $this->assertSame(0, DB::table('call_ticket_associations')->count());
        $this->assertSame([], $this->controller->calls, 'Không gọi Freshdesk của tenant nào');
    }

    #[Test]
    public function n4_ticket_map_of_an_unknown_tenant_creates_no_missed_ticket(): void
    {
        config(['cti_auth.enforce' => false]);

        $this->postJson('/api/v1/calls/get-ticket-map', [
            'call_uniqueids' => [self::CALL], 'missed_calls' => [['call_uniqueid' => self::CALL, 'customer_phone' => self::PHONE]],
        ])->assertOk();

        $this->assertSame([], $this->controller->calls);
        $this->assertNull($this->tenantOf(self::CALL));
    }

    #[Test]
    public function n4_api_creates_the_ticket_for_the_tenant_of_the_token(): void
    {
        $this->postJson('/api/v1/calls/handle-missed-call', ['call_uniqueid' => self::CALL, 'customer_phone' => self::PHONE, 'groupId' => 1], $this->headers(2))
            ->assertOk();

        $this->assertNotEmpty($this->lastTicketPayload('two.freshdesk.com'));
        $this->assertSame([], $this->lastTicketPayload('one.freshdesk.com'));
        $this->assertSame(2, $this->tenantOf(self::CALL));
    }

    // ---------- N4: cron ----------

    #[Test]
    public function n4_cron_uses_the_only_tenant_with_queues_even_when_it_is_not_the_first_tenant(): void
    {
        $this->publishQueues(2, '20000');
        $this->missedCdr();

        $this->runCron();

        $this->assertSame(2, $this->tenantOf(self::CALL));
        $this->assertNotEmpty($this->lastTicketPayload('two.freshdesk.com'));
        $this->assertSame([], $this->lastTicketPayload('one.freshdesk.com'), 'Không được tạo Ticket trên Freshdesk của tenant đầu tiên');
    }

    #[Test]
    public function n4_cron_does_not_guess_when_no_tenant_published_queues_and_there_are_several_tenants(): void
    {
        $this->missedCdr();

        $output = $this->runCron();

        $this->assertNull($this->tenantOf(self::CALL));
        $this->assertSame([], $this->controller->calls);
        $this->assertStringContainsString('không xác định được tenant', $output);
        $this->assertStringContainsString('KHÔNG XÁC ĐỊNH ĐƯỢC TENANT', $this->alerts());
    }

    #[Test]
    public function n4_a_system_with_a_single_tenant_works_without_published_queues(): void
    {
        DB::table('groups')->where('id', 2)->delete();
        $this->missedCdr();

        $this->runCron();

        $this->assertSame(1, MissedCallTenantResolver::resolve('20000'));
        $this->assertSame(1, $this->tenantOf(self::CALL));
    }

    #[Test]
    public function n4_in_a_single_tenant_system_any_answered_call_still_counts_as_contacted(): void
    {
        DB::table('groups')->where('id', 2)->delete();
        $this->publishQueues(1, '20000');
        $this->previousMissedTicket(1, 'prev.1', '555', date('Y-m-d H:i:s', time() - 60));
        // Máy 2999 chưa khai trong danh sách máy nhánh của tenant: tổng đài chỉ có một tenant nên vẫn là cuộc của tenant đó
        $this->answeredCdr('9999000071.1', date('Y-m-d H:i:s', time() - 30), 'PJSIP/2999-0001');
        $this->missedCdr();

        $this->runCron();

        $this->assertSame([], $this->controller->requests('PUT', '#/tickets/555$#'), 'Đã liên hệ được khách thì tạo Ticket mới, không gộp');
        $this->assertCount(1, $this->controller->requests('POST', '#/api/v2/tickets$#'));
    }

    // ---------- T10: không mượn Freshdesk của tenant khác ----------

    #[Test]
    public function t10_a_tenant_without_freshdesk_config_does_not_borrow_another_tenants(): void
    {
        DB::table('groups')->where('id', 2)->update(['config' => null]);

        $this->postJson('/api/v1/freshdesk/sync-groups', [], $this->headers(2))
            ->assertStatus(406)
            ->assertJsonPath('message', 'Chưa cấu hình kết nối Freshdesk. Vui lòng báo Admin kiểm tra Cài đặt > Tenant & Kết nối.');

        $this->assertSame([], $this->controller->calls, 'Không được gọi Freshdesk của tenant 1');
    }

    #[Test]
    public function t10_without_a_tenant_there_are_no_credentials(): void
    {
        $credentials = (new ReflectionMethod(CallTicketController::class, 'getFreshdeskCredentials'))->invoke($this->controller);

        $this->assertSame(['domain' => null, 'api_key' => null], $credentials);
    }

    // ---------- N5: cron và API chung một khóa ----------

    #[Test]
    public function n5_an_api_call_during_the_cron_run_does_not_create_a_second_ticket(): void
    {
        $this->publishQueues(1, '20000');
        $this->missedCdr();
        $api = null;
        $this->controller->beforeTicketCreate = function () use (&$api): void {
            $this->controller->beforeTicketCreate = null;
            $api = $this->postJson('/api/v1/calls/handle-missed-call', ['call_uniqueid' => self::CALL, 'customer_phone' => self::PHONE], $this->headers(1));
        };

        $this->runCron();

        $this->assertNotNull($api, 'API phải chen vào đúng lúc cron đang tạo Ticket');
        $api->assertOk()->assertJsonPath('is_locked', true);
        $this->assertCount(1, $this->controller->requests('POST', '#/api/v2/tickets$#'), 'Một cuộc nhỡ chỉ được một Ticket');
        $this->assertSame([], $this->heldDatabaseLocks, 'Xử lý xong phải nhả khóa');
    }

    #[Test]
    public function n5_a_call_held_by_another_process_is_left_untouched_for_the_next_run(): void
    {
        $this->publishQueues(1, '20000');
        $this->addRetryColumns();
        $retry = '9999000072.1';
        DB::table('call_ticket_associations')->insert([
            'tenant_id' => 1, 'call_uniqueid' => $retry, 'customer_phone' => self::PHONE, 'is_missed_call' => 1, 'status' => 'unassigned',
            'missed_reason' => 'NO ANSWER', 'missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 2,
            'missed_ticket_next_at' => date('Y-m-d H:i:s', time() - 60), 'created_at' => date('Y-m-d H:i:s', time() - 600),
        ]);
        $this->databaseLocksBusy = true;

        $output = $this->runCron();

        $this->assertSame([], $this->controller->calls);
        $row = DB::table('call_ticket_associations')->where('call_uniqueid', $retry)->first();
        $this->assertSame(['pending', 2, null], [$row->missed_ticket_status, (int) $row->missed_ticket_attempts, $row->ticket_id], 'Chưa có Ticket thì không được ghi là đã tạo');
        $this->assertStringContainsString('0/1', $output, 'Không tính là xử lý thành công');
        $this->assertStringNotContainsString('Đã tạo/gộp', $output);
        $this->assertSame('', $this->alerts());
    }

    private function addRetryColumns(): void
    {
        Schema::table('call_ticket_associations', function (Blueprint $t): void {
            $t->string('missed_ticket_status', 16)->nullable();
            $t->unsignedSmallInteger('missed_ticket_attempts')->default(0);
            $t->dateTime('missed_ticket_next_at')->nullable();
            $t->string('missed_ticket_error', 255)->nullable();
        });
    }

    // ---------- N11: cron không in số khách ----------

    /** Mọi nội dung cron in ra và ghi log trong lúc chạy */
    private function everythingWrittenByCron(int $expectedExit = 0): string
    {
        $logged = [];
        Log::listen(static function ($event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context, JSON_UNESCAPED_UNICODE);
        });
        $this->assertSame($expectedExit, Artisan::call('calls:sync-missed-tickets', ['--minutes' => 30]));

        return Artisan::output()."\n".implode("\n", $logged)."\n".$this->alerts();
    }

    #[Test]
    public function n11_blacklisted_and_merged_calls_are_reported_without_the_full_phone(): void
    {
        $this->publishQueues(1, '20000');
        DB::table('customer_blacklist')->insert(['groupId' => 1, 'phone' => self::PHONE, 'is_blacklist' => 1]);
        $this->missedCdr();
        $blacklisted = $this->everythingWrittenByCron();

        DB::table('customer_blacklist')->delete();
        $this->previousMissedTicket(1, 'prev.1', '555', date('Y-m-d H:i:s', time() - 5));
        $this->missedCdr('9999000073.1');
        $merged = $this->everythingWrittenByCron();

        $this->assertStringNotContainsString(self::PHONE, $blacklisted);
        $this->assertStringNotContainsString(self::PHONE, $merged);
        $this->assertStringContainsString(self::CALL, $blacklisted, 'Vẫn còn mã cuộc gọi để tra cứu');
    }

    #[Test]
    public function n11_a_freshdesk_error_that_echoes_the_phone_is_masked(): void
    {
        $this->publishQueues(1, '20000');
        $this->controller->failTicketCreate = true;
        $this->controller->ticketErrorDescription = 'So '.self::PHONE.' khong hop le';
        $this->missedCdr();

        $written = $this->everythingWrittenByCron();

        $this->assertStringNotContainsString(self::PHONE, $written);
        $this->assertStringContainsString('*******567 khong hop le', $written, 'Vẫn giữ lý do lỗi để chẩn đoán');
    }

    #[Test]
    public function n11_a_database_error_that_carries_the_phone_is_masked(): void
    {
        $this->publishQueues(1, '20000');
        Schema::drop('customer_blacklist'); // câu SQL lỗi có kèm số khách
        Schema::table('call_ticket_associations', fn (Blueprint $t) => $t->dropColumn('missed_reason'));
        $this->missedCdr();

        $written = $this->everythingWrittenByCron(expectedExit: 1);

        $this->assertStringContainsString('customer_blacklist', $written);
        $this->assertStringContainsString('missed_reason', $written);
        $this->assertStringNotContainsString(self::PHONE, $written);
    }
}
