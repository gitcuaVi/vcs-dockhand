<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\CtiAuth;
use App\Services\MitekNative\SharedTables;
use App\Services\MitekNative\TenantDirectory;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route as RouteFacade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\HistoryEndpointFixture;
use Tests\TestCase;

/**
 * Finding S1 (vòng 3): khoá của tenant (groups.secret) không còn là cách xác thực, client không nhận và không dùng được.
 * Kiểm ở trường hợp xấu nhất: tắt xác thực (CTI_AUTH_ENFORCE=false, chỉ có tác dụng ngoài production) nên request không token
 * vẫn tới được controller, và client gửi ĐÚNG khoá ở mọi vị trí từng được nhận (body, query, header X-Secret, đường dẫn).
 */
final class TenantSecretNotAcceptedTest extends TestCase
{
    use HistoryEndpointFixture;
    use RefreshDatabase;

    private const SECRET = 'tenant-secret-1';

    /** Hai route xác thực là nơi cấp token nên không thể đòi token CTI */
    private const ROUTES_WITHOUT_TOKEN = ['cti-auth.login', 'cti-auth.refresh'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHistoryFixture();
        Http::fake();
        config(['ami.host' => '', 'ami.username' => '', 'ami.secret' => '']);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: int, 3: int}> đường dẫn, dữ liệu gửi, mã HTTP, `code` trong JSON */
    public static function postRoutesThatUsedTheSecret(): array
    {
        $agent = ['fd_user_id' => '1001', 'extension' => '2000', 'hotdesk_session_key' => 'phien-1', 'status' => 'AVAILABLE'];
        $day = ['from' => '2026-12-04', 'to' => '2026-12-04'];
        $routes = [];
        foreach (['log', 'session-check', 'other-notes', 'queue-pause', 'reasons', 'reasons/labels', 'report-summary', 'report-days', 'report-sessions', 'report-intervals'] as $name) {
            $routes["agent-status/{$name}"] = [$agent + $day, 403, 403];
        }
        foreach (['overview', 'calls', 'call-detail', 'agents', 'agent-daily', 'queues', 'queue-slots', 'callbacks'] as $name) {
            $routes["call-report/{$name}"] = [$agent + $day + ['queue' => '5000', 'call_id' => '1796020001.101'], 403, 403];
        }
        $routes += [
            'calls/filter-options' => [[], 403, 403],
            'report-shifts/list' => [[], 403, 403],
            'report-shifts/save' => [$agent, 403, 403],
            'calls/flow-record' => [[], 401, 401],
            'calls/check-wrapup' => [[], 401, 401],
            'calls/resolve-context' => [[], 401, 401],
            'calls/handle-missed-call' => [['call_uniqueid' => '1796020001.101', 'customer_phone' => '0900000001'], 401, 401],
            'calls/workforce-timeline' => [['start_date' => '2026-12-04', 'end_date' => '2026-12-04'], 401, 401],
            'monitoring/live-wallboard' => [[], 400, 400],
            'monitoring/update-alert-ranges' => [['alert_ranges' => []], 400, 400],
            'history/call-logs-metadata' => [[], 400, 400],
            'call/runtimeQueues' => [['extension' => '2000'], 200, 400],
            'calls/transfer-agents' => [['extension' => '2000'], 200, 400],
            'call/getBlacklist' => [[], 200, 406],
            'call/addBlacklist' => [['phone' => '0900000009', 'reason' => 'Thu nghiem'], 200, 406],
            'call/removeBlacklist' => [['phone' => '0900000009', 'reason' => 'Thu nghiem'], 200, 406],
        ];

        return array_combine(array_keys($routes), array_map(static fn (string $path, array $case): array => [$path, ...$case], array_keys($routes), $routes));
    }

    /** @param  array<string, mixed>  $body */
    #[Test]
    #[DataProvider('postRoutesThatUsedTheSecret')]
    public function a_correct_tenant_secret_without_a_token_opens_no_post_route(string $path, array $body, int $status, int $code): void
    {
        config(['cti_auth.enforce' => false]);

        $this->postJson("/api/v1/{$path}?secret=".self::SECRET, $body + ['secret' => self::SECRET, 'groupId' => 1], ['X-Secret' => self::SECRET])
            ->assertStatus($status)
            ->assertJsonPath('code', $code);
    }

    /** Bản cũ còn nhận cả md5 của khoá: cũng không được nhận nữa */
    #[Test]
    public function a_correct_tenant_secret_in_the_url_opens_no_get_route(): void
    {
        config(['cti_auth.enforce' => false]);

        foreach ([self::SECRET, md5(self::SECRET), 'tenant-1'] as $value) {
            $this->getJson("/api/v1/call/getextensions?secret={$value}", ['X-Secret' => $value])->assertStatus(404);
            $this->getJson("/api/v1/getQueueBySecret/{$value}")->assertOk()->assertExactJson([]);
            $this->getJson("/api/v1/getExtensionNameBySecret/{$value}")->assertOk()->assertJsonPath('code', 500);
            $this->getJson("/api/v1/groupBySecret/{$value}")->assertStatus(406);
        }
    }

    #[Test]
    public function a_group_id_sent_without_a_token_lists_no_user(): void
    {
        config(['cti_auth.enforce' => false]);

        $this->postJson('/api/v1/integration/freshdesk/getListUsers', ['groupId' => 1, 'secret' => self::SECRET])
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    #[Test]
    public function with_a_token_the_same_routes_work_whatever_secret_the_app_sends(): void
    {
        // App đang chạy gửi lại giá trị nhận lúc đăng nhập (tenant-<id>); bản app cũ còn mở có thể gửi khoá thật của lần đăng nhập trước
        foreach (['tenant-1', self::SECRET, 'tenant-secret-2', ''] as $sent) {
            $this->getJson("/api/v1/getQueueBySecret/{$sent}", $this->historyHeaders())
                ->assertOk()->assertExactJson(['5000']);
            $this->postJson('/api/v1/history/call-logs-metadata', ['secret' => $sent], $this->historyHeaders())
                ->assertOk()->assertJsonPath('code', 200);
            $this->postJson('/api/v1/calls/filter-options', ['secret' => $sent], $this->historyHeaders())
                ->assertOk()->assertJsonPath('data.extensions', ['2000']);
        }
    }

    /** Trả lời câu hỏi của VCS "route nào còn nhận X-Secret": không route nào, vì mọi route API đều đi qua middleware token */
    #[Test]
    public function every_api_route_except_login_and_refresh_requires_a_cti_token(): void
    {
        $this->app->make(Kernel::class); // nạp nhóm middleware `cti` vào router
        $routes = collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(static fn (Route $route): bool => str_starts_with($route->uri(), 'api/'))
            ->reject(static fn (Route $route): bool => in_array($route->getName(), self::ROUTES_WITHOUT_TOKEN, true));
        $unprotected = $routes
            ->reject(static fn (Route $route): bool => in_array(CtiAuth::class, app('router')->gatherRouteMiddleware($route), true))
            ->map(static fn (Route $route): string => $route->uri())->values()->all();

        $this->assertGreaterThan(50, $routes->count());
        $this->assertSame([], $unprotected);
    }

    /** groupBySecret dùng GROUP_CONCAT ... SEPARATOR (SQLite không chạy được) nên kiểm câu SQL: không đọc cột khoá, chỉ tìm theo mã tenant */
    #[Test]
    public function group_info_does_not_read_the_secret_column(): void
    {
        $queries = DB::connection(SharedTables::connectionName())->pretend(static fn (): array => (new TenantDirectory)->groupInfo(1, 'token'));

        $this->assertCount(1, $queries);
        $this->assertStringNotContainsString('secret', $queries[0]['query']);
        $this->assertStringContainsString('groups', $queries[0]['query']);
    }
}
