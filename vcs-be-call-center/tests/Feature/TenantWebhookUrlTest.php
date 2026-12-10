<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\PbxAdmin\TenantInputRules;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Finding N2 (review DH01 vòng 2): URL webhook micti do Admin tenant nhập phải là https và không trỏ vào địa chỉ nội bộ
 * (micti gọi URL này từ trong mạng nội bộ). Host người vận hành tin cậy (CTI_WEBHOOK_HOSTS) được miễn;
 * CTI_WEBHOOK_STRICT=false quay về chỉ kiểm http / https.
 */
final class TenantWebhookUrlTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const UAT_WEBHOOK = 'https://minhan-callcenter-cti.t-plus.vn/call';

    /**
     * @return array<string, array{0: string}>
     */
    public static function acceptedUrls(): array
    {
        return [
            'URL webhook của UAT' => [self::UAT_WEBHOOK],
            'tên miền công cộng có cổng' => ['https://hook.example.com:8443/events'],
            'tên miền con' => ['https://a.b.example.org/x?y=1'],
            'IP công cộng' => ['https://8.8.8.8/call'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedUrls(): array
    {
        return [
            'http thường' => ['http://hook.example.com/call'],
            'localhost' => ['https://localhost/call'],
            'loopback' => ['https://127.0.0.1/call'],
            'mạng riêng 10.x' => ['https://10.10.210.61/call'],
            'mạng riêng 192.168.x' => ['https://192.168.1.5/call'],
            'mạng riêng 172.16.x' => ['https://172.16.0.9/call'],
            'metadata cloud' => ['https://169.254.169.254/latest/meta-data'],
            'IPv6 loopback' => ['https://[::1]/call'],
            'tên máy nội bộ không có dấu chấm' => ['https://vcs-cti-backend/call'],
            'đuôi .internal' => ['https://billing.internal/call'],
            'đuôi .local' => ['https://printer.local/call'],
            'IP viết dạng số thập phân' => ['https://2130706433/call'],
            'IP viết dạng hệ 16' => ['https://0x7f.0.0.1/call'],
            'có tài khoản trong URL' => ['https://user:pass@hook.example.com/call'],
        ];
    }

    #[Test]
    #[DataProvider('acceptedUrls')]
    public function public_https_urls_are_accepted(string $url): void
    {
        $this->assertNull(TenantInputRules::webhookUrlError($url));
    }

    #[Test]
    #[DataProvider('refusedUrls')]
    public function internal_or_plain_http_urls_are_refused(string $url): void
    {
        $this->assertNotNull(TenantInputRules::webhookUrlError($url));
    }

    #[Test]
    public function trusted_host_is_exempt_from_the_checks(): void
    {
        $this->assertNull(TenantInputRules::webhookUrlError('http://vcs-cti-backend:8080/call', ['vcs-cti-backend']));
        $this->assertNotNull(TenantInputRules::webhookUrlError('http://other-internal/call', ['vcs-cti-backend']));
    }

    // ---------- Qua API ----------

    private function setUpTenantScreen(): void
    {
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_admin');
        TenantAdminTest::createTenantTables();
        config([
            'mibe.micti_host' => 'micti.test',
            'mibe.micti_cti_port' => 3002,
            'database.connections.pbx_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'mibe.pbx_connection' => 'pbx_test',
        ]);
        $pbx = Schema::connection('pbx_test');
        $pbx->create('incoming', function (Blueprint $t): void {
            $t->string('extension');
            $t->string('description')->nullable();
        });
        $pbx->create('outbound_routes', function (Blueprint $t): void {
            $t->string('outcid')->nullable();
        });
        Http::fake(['http://micti.test:*' => Http::response('ok', 200)]);
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_admin'])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }

    private function saveWebhook(string $url): \Illuminate\Testing\TestResponse
    {
        return $this->putJson('/api/v1/cti-admin/tenant/webhook', ['url' => $url, 'events' => ['ringing_in']], $this->headers());
    }

    private function storedWebhook(): string
    {
        return (string) json_decode((string) DB::table('groups')->where('id', 1)->value('webhook_url'), true)['callcenter'];
    }

    #[Test]
    public function api_saves_the_uat_webhook_url(): void
    {
        $this->setUpTenantScreen();

        $this->saveWebhook(self::UAT_WEBHOOK)->assertOk();

        $this->assertSame(self::UAT_WEBHOOK, $this->storedWebhook());
    }

    #[Test]
    public function api_refuses_an_internal_url_and_keeps_the_stored_one(): void
    {
        $this->setUpTenantScreen();
        $this->saveWebhook(self::UAT_WEBHOOK)->assertOk();

        $this->saveWebhook('https://10.10.210.61/call')->assertStatus(422);

        $this->assertSame(self::UAT_WEBHOOK, $this->storedWebhook());
    }

    #[Test]
    public function api_allows_an_internal_url_for_a_host_listed_by_the_operator(): void
    {
        $this->setUpTenantScreen();
        config(['cti_auth.webhook_hosts' => ['vcs-cti-backend']]);

        $this->saveWebhook('http://vcs-cti-backend/call')->assertOk();
    }

    #[Test]
    public function api_kill_switch_goes_back_to_http_or_https_only(): void
    {
        $this->setUpTenantScreen();
        config(['cti_auth.webhook_strict' => false]);

        $this->saveWebhook('http://10.10.210.61/call')->assertOk();
    }

    #[Test]
    public function api_still_refuses_a_url_that_is_not_http_or_https_even_with_the_kill_switch(): void
    {
        $this->setUpTenantScreen();
        config(['cti_auth.webhook_strict' => false]);

        $this->saveWebhook('ftp://hook.example.com/call')->assertStatus(422);
    }

    #[Test]
    public function api_allows_clearing_the_webhook_url(): void
    {
        $this->setUpTenantScreen();

        $this->putJson('/api/v1/cti-admin/tenant/webhook', ['url' => '', 'events' => []], $this->headers())->assertOk();
    }
}
