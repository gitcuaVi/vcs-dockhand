<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

/**
 * Finding N14 (vòng 3): CORS_ALLOWED_ORIGINS.
 * App Freshdesk chạy trong iframe ở domain riêng nên để trống không thể là "chặn hết" (app sẽ ngừng hoạt động): vẫn mở,
 * nhưng production phải ghi cảnh báo để người vận hành khai origin.
 */
final class CorsExposureTest extends TestCase
{
    private const VARIABLE = 'CORS_ALLOWED_ORIGINS';

    private const APP_ORIGIN = 'https://app-iframe.example.test';

    protected function tearDown(): void
    {
        unset($_SERVER[self::VARIABLE], $_ENV[self::VARIABLE]);
        parent::tearDown();
    }

    /** @return array<string, array{0: string|null, 1: array<int, string>}> */
    public static function configuredOrigins(): array
    {
        return [
            'không khai báo' => [null, ['*']],
            'khai rỗng (compose truyền chuỗi rỗng)' => ['', ['*']],
            'chỉ có dấu phẩy và khoảng trắng' => [' , ', ['*']],
            'một origin' => [self::APP_ORIGIN, [self::APP_ORIGIN]],
            'thừa dấu / cuối (trình duyệt không gửi dấu này)' => [self::APP_ORIGIN.'/', [self::APP_ORIGIN]],
            'nhiều origin, thừa khoảng trắng' => [' https://a.test , https://b.test/ ,', ['https://a.test', 'https://b.test']],
        ];
    }

    /** @param  array<int, string>  $expected */
    #[Test]
    #[DataProvider('configuredOrigins')]
    public function origins_are_read_from_the_environment(?string $value, array $expected): void
    {
        if ($value !== null) {
            $_SERVER[self::VARIABLE] = $_ENV[self::VARIABLE] = $value;
        }

        $cors = require config_path('cors.php');

        $this->assertSame($expected, $cors['allowed_origins']);
    }

    #[Test]
    public function only_the_declared_origin_may_read_the_api_from_a_browser(): void
    {
        config(['cors.allowed_origins' => [self::APP_ORIGIN, 'https://second.example.test']]);

        $allowed = $this->preflight(self::APP_ORIGIN);
        $refused = $this->preflight('https://evil.example.test');

        $this->assertSame(self::APP_ORIGIN, $allowed->headers->get('Access-Control-Allow-Origin'));
        $this->assertNull($refused->headers->get('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function production_open_to_every_origin_warns_once_a_day(): void
    {
        $this->pretendWebRequestIn('production');
        config(['cors.allowed_origins' => ['*']]);

        $this->assertCount(1, $this->corsWarningsDuring(function (): void {
            $this->bootProvider();
            $this->bootProvider();
        }));
        $this->travel(25)->hours();
        $this->assertCount(1, $this->corsWarningsDuring(fn () => $this->bootProvider()), 'Chưa khai thì hôm sau nhắc lại');
    }

    #[Test]
    public function the_warning_says_which_variable_to_set(): void
    {
        $this->pretendWebRequestIn('production');
        config(['cors.allowed_origins' => ['*']]);

        $this->assertStringContainsString(self::VARIABLE, $this->corsWarningsDuring(fn () => $this->bootProvider())[0]);
    }

    #[Test]
    public function there_is_no_warning_when_origins_are_declared_or_outside_production(): void
    {
        config(['cors.allowed_origins' => [self::APP_ORIGIN]]);
        $this->pretendWebRequestIn('production');
        $this->assertSame([], $this->corsWarningsDuring(fn () => $this->bootProvider()));

        config(['cors.allowed_origins' => ['*']]);
        $this->pretendWebRequestIn('local');
        $this->assertSame([], $this->corsWarningsDuring(fn () => $this->bootProvider()));
    }

    /** cti-scheduler chạy artisan mỗi phút, không phục vụ trình duyệt */
    #[Test]
    public function background_commands_do_not_warn(): void
    {
        $this->app['env'] = 'production';
        config(['cors.allowed_origins' => ['*']]);

        $this->assertSame([], $this->corsWarningsDuring(fn () => $this->bootProvider()));
    }

    /** boot() chạy ở mọi request: bộ nhớ đệm hỏng thì bỏ qua lời nhắc, không được làm hỏng request */
    #[Test]
    public function a_broken_cache_never_breaks_the_request(): void
    {
        $this->pretendWebRequestIn('production');
        config(['cors.allowed_origins' => ['*']]);
        Cache::shouldReceive('add')->once()->andThrow(new RuntimeException('cache hỏng'));

        $this->assertSame([], $this->corsWarningsDuring(fn () => $this->bootProvider()));
    }

    private function preflight(string $origin): TestResponse
    {
        return $this->call('OPTIONS', '/api/v1/calls/assign-ticket', server: [
            'HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);
    }

    private function bootProvider(): void
    {
        (new AppServiceProvider($this->app))->boot();
    }

    /** Test chạy bằng dòng lệnh: đặt lại để provider thấy đây là request web của môi trường $environment */
    private function pretendWebRequestIn(string $environment): void
    {
        $this->app['env'] = $environment;
        (new ReflectionProperty(Application::class, 'isRunningInConsole'))->setValue($this->app, false);
    }

    /** @return array<int, string> */
    private function corsWarningsDuring(callable $action): array
    {
        $messages = [];
        Log::listen(static function (MessageLogged $event) use (&$messages): void {
            if ($event->level === 'warning' && str_contains($event->message, '[CORS]')) {
                $messages[] = $event->message;
            }
        });
        $action();

        return $messages;
    }
}
