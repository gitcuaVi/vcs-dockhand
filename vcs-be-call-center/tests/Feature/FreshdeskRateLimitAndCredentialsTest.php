<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Managers\CallTicketController;
use App\Services\Freshdesk\FreshdeskApi;
use App\Services\Freshdesk\FreshdeskRateLimited;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Support\BuildsMissedCallFixture;
use Tests\TestCase;

/**
 * Findings T9 và T10 (review DH01 vòng 2):
 * - T9: lệnh cURL gọi Freshdesk trong CallTicketController tôn trọng 429 / Retry-After và dùng chung cờ giới hạn với FreshdeskApi.
 * - T10: domain / key Freshdesk của tenant trong CSDL được ưu tiên hơn giá trị client gửi lên.
 */
final class FreshdeskRateLimitAndCredentialsTest extends TestCase
{
    use BuildsMissedCallFixture;
    use RefreshDatabase;

    /** @var array<int, resource|false> */
    private array $processes = [];

    private string $hitsFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMissedCallFixture();
        Cache::flush();
        $this->hitsFile = (string) tempnam(sys_get_temp_dir(), 'fdhits');
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        @unlink($this->hitsFile);
        parent::tearDown();
    }

    // ---------- T9: 429 / Retry-After ----------

    private function startFreshdeskLikeServer(): int
    {
        $router = sprintf(<<<'PHP'
            <?php
            file_put_contents('%s', 'x', FILE_APPEND);
            $path = $_SERVER['REQUEST_URI'];
            if ($path === '/limited') { http_response_code(429); header('Retry-After: 7'); echo '{"description":"Too many requests"}'; return; }
            if ($path === '/no-header') { http_response_code(429); echo '{}'; return; }
            header('Content-Type: application/json');
            echo '{"ok":true}';
            PHP, $this->hitsFile);
        $script = tempnam(sys_get_temp_dir(), 'fdr').'.php';
        file_put_contents($script, $router);
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($sock, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($sock);
        $this->processes[] = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        for ($i = 0; $i < 50; $i++) {
            if ($conn = @fsockopen('127.0.0.1', $port)) {
                fclose($conn);

                return $port;
            }
            usleep(50_000);
        }
        $this->fail('Máy chủ HTTP giả không khởi động được');
    }

    private function hits(): int
    {
        return strlen((string) file_get_contents($this->hitsFile));
    }

    private function controller(): CallTicketController
    {
        return new class extends CallTicketController
        {
            /** @return array<string, mixed> */
            public function curl(string $url): array
            {
                return $this->executeCurl($url, 'GET', null, ['Accept: application/json']);
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function multipart(CallTicketController $controller, string $url): array
    {
        $method = new ReflectionMethod($controller, 'executeMultipartCurl');

        return $method->invoke($controller, $url, ['body' => 'x'], []);
    }

    #[Test]
    public function http_429_is_returned_with_the_retry_after_and_remembered(): void
    {
        $port = $this->startFreshdeskLikeServer();

        $result = $this->controller()->curl("http://127.0.0.1:{$port}/limited");

        $this->assertSame(429, $result['code']);
        $this->assertSame(7, $result['retry_after']);
        $this->assertGreaterThan(0, FreshdeskApi::rateLimitedFor('127.0.0.1'));
        $this->assertLessThanOrEqual(7, FreshdeskApi::rateLimitedFor('127.0.0.1'));
    }

    #[Test]
    public function while_rate_limited_freshdesk_is_not_called_again(): void
    {
        $port = $this->startFreshdeskLikeServer();
        $controller = $this->controller();
        $controller->curl("http://127.0.0.1:{$port}/limited");
        $this->assertSame(1, $this->hits());

        $second = $controller->curl("http://127.0.0.1:{$port}/ok");

        $this->assertSame(429, $second['code']);
        $this->assertArrayHasKey('retry_after', $second);
        $this->assertSame(1, $this->hits(), 'Đang trong thời gian chờ: không gửi thêm yêu cầu nào');
    }

    #[Test]
    public function missing_retry_after_header_uses_the_default_wait(): void
    {
        $port = $this->startFreshdeskLikeServer();

        $result = $this->controller()->curl("http://127.0.0.1:{$port}/no-header");

        $this->assertSame(FreshdeskApi::DEFAULT_RETRY_AFTER_SECONDS, $result['retry_after']);
    }

    #[Test]
    public function normal_response_is_untouched_and_sets_no_limit(): void
    {
        $port = $this->startFreshdeskLikeServer();

        $result = $this->controller()->curl("http://127.0.0.1:{$port}/ok");

        $this->assertSame(200, $result['code']);
        $this->assertTrue($result['data']['ok']);
        $this->assertSame(0, FreshdeskApi::rateLimitedFor('127.0.0.1'));
    }

    #[Test]
    public function multipart_uploads_respect_429_the_same_way(): void
    {
        $port = $this->startFreshdeskLikeServer();
        $controller = $this->controller();

        $first = $this->multipart($controller, "http://127.0.0.1:{$port}/limited");
        $second = $this->multipart($controller, "http://127.0.0.1:{$port}/ok");

        $this->assertSame([429, 7], [$first['code'], $first['retry_after']]);
        $this->assertSame(429, $second['code']);
        $this->assertSame(1, $this->hits());
    }

    #[Test]
    public function a_429_seen_by_the_curl_path_stops_freshdesk_api_too(): void
    {
        $port = $this->startFreshdeskLikeServer();
        $this->controller()->curl("http://127.0.0.1:{$port}/limited");

        $this->expectException(FreshdeskRateLimited::class);
        (new FreshdeskApi('127.0.0.1', 'khoa'))->get('/anything');
    }

    #[Test]
    public function a_429_seen_by_freshdesk_api_stops_the_curl_path_too(): void
    {
        Http::fake(['https://acme.freshdesk.com/*' => Http::response([], 429, ['Retry-After' => '30'])]);
        try {
            (new FreshdeskApi('acme.freshdesk.com', 'khoa'))->get('/api/v2/tickets');
            $this->fail('Phải ném FreshdeskRateLimited');
        } catch (FreshdeskRateLimited) {
            // đúng: ghi nhận giới hạn dùng chung
        }

        $result = $this->controller()->curl('https://acme.freshdesk.com/api/v2/tickets/1');

        $this->assertSame(429, $result['code'], 'Không gọi ra mạng khi domain đang bị giới hạn');
        $this->assertLessThanOrEqual(30, $result['retry_after']);
    }

    #[Test]
    public function absurd_retry_after_is_capped(): void
    {
        FreshdeskApi::markRateLimited('acme.freshdesk.com', 999999);

        $this->assertLessThanOrEqual(600, FreshdeskApi::rateLimitedFor('acme.freshdesk.com'));
        $this->assertGreaterThan(0, FreshdeskApi::rateLimitedFor('acme.freshdesk.com'));
    }

    // ---------- T10: domain / key ----------

    /**
     * @param  array<string, string>  $input
     * @return array{domain: ?string, api_key: ?string}
     */
    private function credentials(array $input, int $tenantId = 1): array
    {
        $controller = new CallTicketController;
        $method = new ReflectionMethod($controller, 'getFreshdeskCredentials');

        return $method->invoke($controller, Request::create('/x', 'POST', $input), $tenantId);
    }

    #[Test]
    public function tenant_database_config_wins_over_the_domain_sent_by_the_client(): void
    {
        $creds = $this->credentials(['domain' => 'other.freshdesk.com']);

        $this->assertSame(['one.freshdesk.com', 'khoa-1'], [$creds['domain'], $creds['api_key']]);
    }

    #[Test]
    public function tenant_database_key_wins_over_a_key_sent_by_the_client(): void
    {
        $creds = $this->credentials(['domain' => 'other.freshdesk.com', 'api_key' => 'khoa-cua-nguoi-gui']);

        $this->assertSame('khoa-1', $creds['api_key']);
        $this->assertSame('one.freshdesk.com', $creds['domain']);
    }

    #[Test]
    public function each_tenant_gets_its_own_freshdesk(): void
    {
        $this->assertSame(['two.freshdesk.com', 'khoa-2'], array_values($this->credentials([], 2)));
    }

    #[Test]
    public function client_values_are_never_used_even_when_the_tenant_has_no_freshdesk_config(): void
    {
        // Finding T10: không còn nhánh dùng domain / key client gửi khi tenant chưa cấu hình (nơi gọi báo "Chưa cấu hình kết nối Freshdesk")
        DB::table('groups')->where('id', 1)->update(['config' => null]);

        $withKey = $this->credentials(['domain' => 'legacy.freshdesk.com', 'api_key' => 'khoa-cu']);
        $domainOnly = $this->credentials(['domain' => 'legacy.freshdesk.com']);

        $this->assertSame([null, null], [$withKey['domain'], $withKey['api_key']]);
        $this->assertSame([null, null], [$domainOnly['domain'], $domainOnly['api_key']]);
    }

    #[Test]
    public function url_style_domain_in_the_database_is_normalised(): void
    {
        DB::table('groups')->where('id', 1)->update(['config' => json_encode(['domain' => 'https://one.freshdesk.com/', 'api_key' => 'khoa-1'])]);

        $this->assertSame('one.freshdesk.com', $this->credentials(['domain' => 'x.freshdesk.com'])['domain']);
    }
}
