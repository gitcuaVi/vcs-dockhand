<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Managers\CallTicketController;
use App\Services\Freshdesk\FreshdeskApi;
use App\Services\Freshdesk\FreshdeskKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Support\BuildsMissedCallFixture;
use Tests\TestCase;

/**
 * Finding N12: lệnh cti:freshdesk-keys mã hóa / giải mã key của mọi tenant, và mọi nơi đọc key vẫn chạy với dữ liệu đã mã hóa.
 * Fixture có 2 tenant: key 'khoa-1' và 'khoa-2' dạng rõ.
 */
final class EncryptFreshdeskKeysCommandTest extends TestCase
{
    use BuildsMissedCallFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMissedCallFixture();
        Cache::flush();
    }

    private function rawConfig(int $tenantId): string
    {
        return (string) DB::table('groups')->where('id', $tenantId)->value('config');
    }

    /** @return array<string, mixed> */
    private function config(int $tenantId): array
    {
        $decoded = json_decode($this->rawConfig($tenantId), true);
        $this->assertIsArray($decoded, 'Cột config phải còn là JSON hợp lệ (micti chạy JSON.parse)');

        return $decoded;
    }

    #[Test]
    public function dry_run_changes_nothing(): void
    {
        $before = [$this->rawConfig(1), $this->rawConfig(2)];

        $this->artisan('cti:freshdesk-keys', ['action' => 'encrypt'])->assertSuccessful();

        $this->assertSame($before, [$this->rawConfig(1), $this->rawConfig(2)]);
    }

    #[Test]
    public function apply_encrypts_the_key_of_every_tenant_and_keeps_the_config_valid_json(): void
    {
        $this->artisan('cti:freshdesk-keys', ['action' => 'encrypt', '--apply' => true])->assertSuccessful();

        foreach ([1 => ['one.freshdesk.com', 'khoa-1'], 2 => ['two.freshdesk.com', 'khoa-2']] as $tenantId => [$domain, $key]) {
            $this->assertStringNotContainsString($key, $this->rawConfig($tenantId));
            $config = $this->config($tenantId);
            $this->assertSame($domain, $config['domain']);
            $this->assertStringStartsWith(FreshdeskKey::PREFIX, $config['api_key']);
            $this->assertSame($key, FreshdeskKey::decrypt($config['api_key']));
        }
    }

    #[Test]
    public function a_second_run_has_nothing_to_do_and_does_not_rewrite_the_data(): void
    {
        $this->artisan('cti:freshdesk-keys', ['action' => 'encrypt', '--apply' => true])->assertSuccessful();
        $after = [$this->rawConfig(1), $this->rawConfig(2)];

        $this->artisan('cti:freshdesk-keys', ['action' => 'encrypt', '--apply' => true])->assertSuccessful();

        $this->assertSame($after, [$this->rawConfig(1), $this->rawConfig(2)]);
    }

    #[Test]
    public function decrypt_restores_the_plain_keys_for_rolling_back_to_the_old_code(): void
    {
        $original = [$this->config(1), $this->config(2)];
        $this->artisan('cti:freshdesk-keys', ['action' => 'encrypt', '--apply' => true])->assertSuccessful();

        $this->artisan('cti:freshdesk-keys', ['action' => 'decrypt', '--apply' => true])->assertSuccessful();

        $this->assertSame($original, [$this->config(1), $this->config(2)]);
    }

    #[Test]
    public function decrypt_dry_run_changes_nothing(): void
    {
        $this->artisan('cti:freshdesk-keys', ['action' => 'encrypt', '--apply' => true])->assertSuccessful();
        $encrypted = [$this->rawConfig(1), $this->rawConfig(2)];

        $this->artisan('cti:freshdesk-keys', ['action' => 'decrypt'])->assertSuccessful();

        $this->assertSame($encrypted, [$this->rawConfig(1), $this->rawConfig(2)]);
    }

    #[Test]
    public function keys_in_the_nested_mitek_positions_are_encrypted_too_and_other_fields_survive(): void
    {
        DB::table('groups')->where('id', 1)->update(['config' => json_encode([
            'type' => 'freshdesk', 'domain' => 'one.freshdesk.com', 'freshdesk' => ['domain' => 'one.freshdesk.com', 'api_key' => 'khoa-long', 'apiKey' => 'khoa-camel'],
            'ghi_chu' => 'Giữ nguyên tiếng Việt',
        ])]);

        $this->artisan('cti:freshdesk-keys', ['action' => 'encrypt', '--apply' => true])->assertSuccessful();

        $raw = $this->rawConfig(1);
        $this->assertStringNotContainsString('khoa-long', $raw);
        $this->assertStringNotContainsString('khoa-camel', $raw);
        $config = $this->config(1);
        $this->assertSame('Giữ nguyên tiếng Việt', $config['ghi_chu']);
        $this->assertSame('khoa-long', FreshdeskKey::decrypt($config['freshdesk']['api_key']));
        $this->assertSame('khoa-camel', FreshdeskKey::decrypt($config['freshdesk']['apiKey']));
    }

    #[Test]
    public function a_config_that_is_not_json_is_reported_and_the_other_tenants_are_still_processed(): void
    {
        DB::table('groups')->where('id', 1)->update(['config' => 'khong-phai-json']);

        $this->artisan('cti:freshdesk-keys', ['action' => 'encrypt', '--apply' => true])->assertFailed();

        $this->assertSame('khong-phai-json', $this->rawConfig(1));
        $this->assertStringStartsWith(FreshdeskKey::PREFIX, $this->config(2)['api_key']);
    }

    #[Test]
    public function tenants_without_a_config_are_ignored(): void
    {
        DB::table('groups')->where('id', 2)->update(['config' => null]);

        $this->artisan('cti:freshdesk-keys', ['action' => 'encrypt', '--apply' => true])->assertSuccessful();

        $this->assertNull(DB::table('groups')->where('id', 2)->value('config'));
    }

    #[Test]
    public function decrypt_refuses_to_touch_a_key_it_cannot_decrypt(): void
    {
        DB::table('groups')->where('id', 1)->update(['config' => json_encode(['domain' => 'one.freshdesk.com', 'api_key' => FreshdeskKey::PREFIX.'hong'])]);
        $before = $this->rawConfig(1);

        $this->artisan('cti:freshdesk-keys', ['action' => 'decrypt', '--apply' => true])->assertFailed();

        $this->assertSame($before, $this->rawConfig(1));
    }

    #[Test]
    public function an_unknown_action_is_refused(): void
    {
        $this->artisan('cti:freshdesk-keys', ['action' => 'xoa'])->assertFailed();
    }

    #[Test]
    public function without_an_app_key_the_command_refuses_to_run(): void
    {
        config(['app.key' => '']);

        $this->artisan('cti:freshdesk-keys', ['action' => 'encrypt', '--apply' => true])->assertFailed();
    }

    // ---------- Mọi nơi đọc key vẫn chạy khi key đã mã hóa ----------

    #[Test]
    public function the_freshdesk_api_client_uses_the_decrypted_key(): void
    {
        $this->artisan('cti:freshdesk-keys', ['action' => 'encrypt', '--apply' => true])->assertSuccessful();
        Http::swap(new HttpFactory);
        Http::fake(['https://one.freshdesk.com/*' => Http::response([], 200)]);

        $api = FreshdeskApi::forTenant(1);
        $this->assertNotNull($api);
        $api->get('/api/v2/tickets');

        Http::assertSent(fn (HttpRequest $r): bool => $r->header('Authorization')[0] === 'Basic '.base64_encode('khoa-1:X'));
    }

    #[Test]
    public function the_ticket_controller_uses_the_decrypted_key_per_tenant(): void
    {
        $this->artisan('cti:freshdesk-keys', ['action' => 'encrypt', '--apply' => true])->assertSuccessful();
        $controller = new CallTicketController;
        $method = new ReflectionMethod($controller, 'getFreshdeskCredentials');

        $one = $method->invoke($controller, Request::create('/x', 'POST', []), 1);
        $two = $method->invoke($controller, Request::create('/x', 'POST', []), 2);

        $this->assertSame(['one.freshdesk.com', 'khoa-1'], [$one['domain'], $one['api_key']]);
        $this->assertSame(['two.freshdesk.com', 'khoa-2'], [$two['domain'], $two['api_key']]);
    }

    #[Test]
    public function the_missed_call_ticket_flow_still_creates_tickets_with_encrypted_keys(): void
    {
        $this->artisan('cti:freshdesk-keys', ['action' => 'encrypt', '--apply' => true])->assertSuccessful();

        $result = $this->missed('9999000050.1');

        $this->assertNotEmpty($result['ticket_id']);
    }

    #[Test]
    public function with_a_wrong_app_key_the_reader_gets_no_key_instead_of_the_cipher_text(): void
    {
        $this->artisan('cti:freshdesk-keys', ['action' => 'encrypt', '--apply' => true])->assertSuccessful();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('z', 32))]);
        app()->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Crypt::clearResolvedInstance('encrypter');

        $this->assertNull(FreshdeskApi::forTenant(1), 'Không dùng chuỗi mã hóa làm API key');
    }
}
