<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\Freshdesk\FreshdeskMirror;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Bấm Gán: hỏi lại Ticket trên Freshdesk (ADR-0020). Ticket đã xóa / spam / không tồn tại thì báo Agent, bỏ khỏi bản sao.
 */
final class AssignTicketCheckTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const DOMAIN = 'acme.freshdesk.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        Schema::table('groups', function (Blueprint $table): void {
            $table->text('config')->nullable();
        });
        $this->seedTenantAndAgent();
        DB::table('groups')->where('id', 1)->update(['config' => json_encode(['domain' => self::DOMAIN, 'api_key' => 'k'])]);
        // Kiểm tra cuộc gọi thuộc tenant (finding P1) đọc bảng liên kết trước khi hỏi lại Ticket
        Schema::create('call_ticket_associations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(0);
            $table->string('call_uniqueid', 64)->unique();
        });
        Cache::flush();
    }

    #[Test]
    public function missing_ticket_is_rejected_and_removed_from_mirror(): void
    {
        FreshdeskMirror::applyTicket(1, CustomerTicketsTest::ticket(999, 77, 2));
        Http::fake([self::DOMAIN.'/api/v2/tickets/999' => Http::response(['code' => 'access_denied'], 404)]);

        $this->postJson('/api/v1/calls/assign-ticket', ['call_uniqueid' => '1796019768.4429', 'ticket_id' => '999'], $this->headers())
            ->assertStatus(404)
            ->assertJsonPath('status', 'ticket_missing');

        $this->assertDatabaseMissing('cti_fd_open_tickets', ['ticket_id' => 999]);
    }

    #[Test]
    public function deleted_ticket_is_rejected(): void
    {
        FreshdeskMirror::applyTicket(1, CustomerTicketsTest::ticket(998, 77, 2));
        Http::fake([self::DOMAIN.'/api/v2/tickets/998' => Http::response(array_merge(CustomerTicketsTest::ticket(998, 77, 2), ['deleted' => true]))]);

        $this->postJson('/api/v1/calls/assign-ticket', ['call_uniqueid' => '1796019768.4429', 'ticket_id' => '998'], $this->headers())
            ->assertStatus(404)
            ->assertJsonPath('status', 'ticket_missing');

        $this->assertDatabaseMissing('cti_fd_open_tickets', ['ticket_id' => 998]);
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_agent'])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }
}
