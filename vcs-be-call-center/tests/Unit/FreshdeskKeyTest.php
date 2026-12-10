<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Freshdesk\FreshdeskKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Finding N12 (review DH01 vòng 2): API key Freshdesk lưu mã hóa trong groups.config.
 */
final class FreshdeskKeyTest extends TestCase
{
    private const KEY = 'AbCdEf1234567890xyz';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    #[Test]
    public function encrypt_then_decrypt_returns_the_original_key(): void
    {
        $stored = FreshdeskKey::encrypt(self::KEY);

        $this->assertStringStartsWith(FreshdeskKey::PREFIX, $stored);
        $this->assertStringNotContainsString(self::KEY, $stored);
        $this->assertSame(self::KEY, FreshdeskKey::decrypt($stored));
    }

    #[Test]
    public function encrypting_twice_does_not_double_encrypt(): void
    {
        $once = FreshdeskKey::encrypt(self::KEY);

        $this->assertSame($once, FreshdeskKey::encrypt($once));
    }

    #[Test]
    public function empty_key_stays_empty(): void
    {
        $this->assertSame('', FreshdeskKey::encrypt(''));
        $this->assertSame('', FreshdeskKey::decrypt(''));
    }

    #[Test]
    public function the_same_key_encrypts_to_different_strings_each_time(): void
    {
        $this->assertNotSame(FreshdeskKey::encrypt(self::KEY), FreshdeskKey::encrypt(self::KEY));
    }

    #[Test]
    public function plain_text_is_read_as_is_for_data_not_yet_encrypted(): void
    {
        $this->assertSame(self::KEY, FreshdeskKey::decrypt(self::KEY));
        $this->assertSame(self::KEY, FreshdeskKey::tryDecrypt(self::KEY));
    }

    #[Test]
    public function garbage_after_the_prefix_cannot_be_decrypted(): void
    {
        $this->assertNull(FreshdeskKey::tryDecrypt(FreshdeskKey::PREFIX.'khong-phai-chuoi-ma-hoa'));
    }

    #[Test]
    public function a_changed_app_key_gives_an_empty_key_and_one_error_log_per_five_minutes(): void
    {
        $stored = FreshdeskKey::encrypt(self::KEY);
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        Log::spy();

        $first = FreshdeskKey::decrypt($stored);
        $second = FreshdeskKey::decrypt($stored);

        $this->assertSame(['', ''], [$first, $second]);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'APP_KEY'))->once();
    }

    #[Test]
    public function from_config_reads_every_known_position_in_priority_order(): void
    {
        $this->assertSame('top', FreshdeskKey::fromConfig(['api_key' => 'top', 'freshdesk' => ['api_key' => 'nested']]));
        $this->assertSame('nested', FreshdeskKey::fromConfig(['freshdesk' => ['api_key' => 'nested', 'apiKey' => 'camel']]));
        $this->assertSame('camel', FreshdeskKey::fromConfig(['freshdesk' => ['apiKey' => 'camel']]));
        $this->assertSame('nested', FreshdeskKey::fromConfig(['api_key' => '', 'freshdesk' => ['api_key' => 'nested']]));
    }

    #[Test]
    public function from_config_returns_empty_when_there_is_no_key(): void
    {
        $this->assertSame('', FreshdeskKey::fromConfig([]));
        $this->assertSame('', FreshdeskKey::fromConfig(['domain' => 'a.freshdesk.com']));
        $this->assertSame('', FreshdeskKey::fromConfig(['freshdesk' => 'khong-phai-mang']));
        $this->assertSame('', FreshdeskKey::fromConfig(['api_key' => null]));
    }

    #[Test]
    public function from_config_decrypts_an_encrypted_key(): void
    {
        $this->assertSame(self::KEY, FreshdeskKey::fromConfig(['api_key' => FreshdeskKey::encrypt(self::KEY)]));
        $this->assertSame(self::KEY, FreshdeskKey::fromConfig(['freshdesk' => ['api_key' => FreshdeskKey::encrypt(self::KEY)]]));
    }

    #[Test]
    public function convert_encrypts_every_position_and_keeps_the_other_fields(): void
    {
        $config = ['type' => 'freshdesk', 'domain' => 'a.freshdesk.com', 'api_key' => 'k1', 'freshdesk' => ['domain' => 'x', 'api_key' => 'k2', 'apiKey' => 'k3'], 'extra' => ['a' => 1]];

        $result = FreshdeskKey::convert($config, true);

        $this->assertSame(3, $result['changed']);
        $this->assertSame(0, $result['failed']);
        foreach ([$result['config']['api_key'], $result['config']['freshdesk']['api_key'], $result['config']['freshdesk']['apiKey']] as $value) {
            $this->assertStringStartsWith(FreshdeskKey::PREFIX, $value);
        }
        $this->assertSame(['type' => 'freshdesk', 'domain' => 'a.freshdesk.com', 'extra' => ['a' => 1]], array_diff_key($result['config'], ['api_key' => 1, 'freshdesk' => 1]));
        $this->assertSame('x', $result['config']['freshdesk']['domain']);
    }

    #[Test]
    public function convert_is_idempotent_and_reversible(): void
    {
        $config = ['domain' => 'a.freshdesk.com', 'api_key' => self::KEY];

        $encrypted = FreshdeskKey::convert($config, true);
        $again = FreshdeskKey::convert($encrypted['config'], true);
        $decrypted = FreshdeskKey::convert($encrypted['config'], false);

        $this->assertSame(0, $again['changed']);
        $this->assertSame(1, $decrypted['changed']);
        $this->assertSame($config, $decrypted['config']);
    }

    #[Test]
    public function convert_reports_a_key_that_cannot_be_decrypted_and_leaves_it_alone(): void
    {
        $config = ['api_key' => FreshdeskKey::PREFIX.'hong'];

        $result = FreshdeskKey::convert($config, false);

        $this->assertSame([0, 1], [$result['changed'], $result['failed']]);
        $this->assertSame($config, $result['config']);
    }

    #[Test]
    public function convert_skips_empty_and_non_string_values(): void
    {
        $config = ['api_key' => '', 'freshdesk' => ['api_key' => 123, 'apiKey' => null]];

        $result = FreshdeskKey::convert($config, true);

        $this->assertSame([0, 0], [$result['changed'], $result['failed']]);
        $this->assertSame($config, $result['config']);
    }

    #[Test]
    public function mask_hides_the_key_in_every_position(): void
    {
        $masked = FreshdeskKey::mask(['domain' => 'a', 'api_key' => 'k1', 'freshdesk' => ['api_key' => 'k2', 'apiKey' => 'k3', 'domain' => 'b']], '***');

        $this->assertSame(['domain' => 'a', 'api_key' => '***', 'freshdesk' => ['api_key' => '***', 'apiKey' => '***', 'domain' => 'b']], $masked);
    }

    #[Test]
    public function mask_does_not_invent_a_key_that_is_not_there(): void
    {
        $this->assertSame(['domain' => 'a'], FreshdeskKey::mask(['domain' => 'a'], '***'));
    }

    #[Test]
    public function the_encryption_switch_defaults_to_on_and_can_be_turned_off(): void
    {
        $this->assertTrue(FreshdeskKey::encryptionEnabled());

        config(['app.encrypt_freshdesk_key' => false]);

        $this->assertFalse(FreshdeskKey::encryptionEnabled());
    }
}
