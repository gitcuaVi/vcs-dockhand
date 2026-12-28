<?php

declare(strict_types=1);

namespace Tests\Feature\Mitek;

use App\Services\Mibe\MictiClient;
use App\Services\MitekNative\BlacklistService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * micti từ chối mọi request HTTP không có mã nội bộ: cti-backend phải gửi mã ở cả bốn lời gọi.
 */
final class MictiInternalKeyTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const KEY = 'ma-noi-bo-de-thu';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_supervisor');
        Schema::create('customer_blacklist', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('phone');
            $t->string('did')->nullable();
            $t->unsignedInteger('groupId');
            $t->string('calltype')->nullable();
            $t->string('reason')->nullable();
            $t->string('voice_server')->nullable();
            $t->integer('created_by')->nullable();
            $t->dateTime('created_at')->nullable();
        });
        config([
            'mibe.micti_host' => 'micti.test',
            'mibe.micti_port' => 3001,
            'mibe.micti_cti_port' => 3002,
            'mibe.micti_internal_key' => self::KEY,
        ]);
    }

    #[Test]
    public function every_request_to_micti_carries_the_internal_key(): void
    {
        // Giống micti: thiếu mã hoặc sai mã thì 401
        Http::fake(fn (ClientRequest $r) => $r->hasHeader(MictiClient::INTERNAL_KEY_HEADER, self::KEY)
            ? Http::response(['code' => 200]) : Http::response(['code' => 401], 401));
        $tenantId = (int) DB::table('groups')->value('id');

        MictiClient::fromConfig()->reloadConfig('Test');
        $this->assertTrue(MictiClient::fromConfig()->restartWebhook('tenant-secret', 'Test'));
        $this->assertSame(200, app(BlacklistService::class)->add($tenantId, '0912345678', 'Spam')['code']);
        $this->assertSame(200, app(BlacklistService::class)->remove($tenantId, '0912345678', 'gỡ')['code']);

        $sent = Http::recorded()->map(fn (array $pair): string => $pair[0]->method().' '.strtok($pair[0]->url(), '?'))->all();
        $this->assertSame([
            'GET http://micti.test:3001/reload-config',
            'GET http://micti.test:3002/restartWebhook',
            'POST http://micti.test:3002/addBlacklist',
            'POST http://micti.test:3002/removeBlacklist',
        ], $sent);
        Http::assertNotSent(fn (ClientRequest $r): bool => ! $r->hasHeader(MictiClient::INTERNAL_KEY_HEADER, self::KEY));
    }

    #[Test]
    public function a_refusal_is_logged_without_the_key_and_nothing_is_stored(): void
    {
        Http::fake(['http://micti.test:*' => Http::response(['code' => 401, 'message' => 'unauthorized'], 401)]);
        $warnings = [];
        Log::listen(function ($message) use (&$warnings): void {
            $warnings[] = $message->message;
        });
        $tenantId = (int) DB::table('groups')->value('id');

        $this->assertFalse(MictiClient::fromConfig()->restartWebhook('tenant-secret', 'Test'));
        $this->assertSame('add blacklist failed', app(BlacklistService::class)->add($tenantId, '0912345678', 'Spam')['message']);

        $this->assertDatabaseMissing('customer_blacklist', ['phone' => '0912345678']);
        $log = implode("\n", $warnings);
        $this->assertStringContainsString('restartWebhook trả HTTP 401', $log);
        $this->assertStringContainsString('addBlacklist trả HTTP 401', $log);
        $this->assertStringNotContainsString(self::KEY, $log);
    }
}
