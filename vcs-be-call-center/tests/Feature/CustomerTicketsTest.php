<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\Freshdesk\CustomerTicketLookup;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Tra Contact + Ticket theo số qua bản sao trong DB (ADR-0020).
 * Hạn mức Freshdesk của tài khoản chỉ 50 lệnh/phút nên số lệnh gọi ra ngoài là điều được kiểm tra chính.
 */
final class CustomerTicketsTest extends TestCase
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
        DB::table('groups')->where('id', 1)->update(['config' => json_encode(['domain' => 'https://'.self::DOMAIN.'/', 'api_key' => 'k'])]);
        Cache::flush();
        Cache::put('fd:ticket-status-names:'.self::DOMAIN, ['2' => 'Open', '3' => 'Pending'], 3600);
    }

    #[Test]
    public function known_customer_with_loaded_tickets_needs_no_freshdesk_call(): void
    {
        Http::fake();
        $this->seedContact(77, '0365186563', 'Nguyen Van A');
        $this->seedTicket(501, 77, 'Hỏi giá', 2, '2026-11-29 10:00:00');
        $this->seedTicket(502, 77, 'Đổi hàng', 3, '2026-11-30 09:00:00');
        DB::table('cti_fd_sync_state')->insert(['tenant_id' => 1, 'scope' => 'requester:77', 'status' => 'done']);

        $this->postJson('/api/v1/calls/customer-tickets', ['phone' => '+84365186563'], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.contact.id', '77')
            ->assertJsonPath('data.contact.name', 'Nguyen Van A')
            ->assertJsonPath('data.tickets.0.id', '502')
            ->assertJsonPath('data.tickets.0.status', 'Pending')
            ->assertJsonPath('data.tickets.1.id', '501')
            ->assertJsonPath('data.loading_more', false)
            ->assertJsonPath('data.cached', true);

        Http::assertNothingSent();
    }

    #[Test]
    public function new_customer_gets_newest_page_now_and_rest_loads_in_background(): void
    {
        $page = array_map(static fn (int $i): array => self::ticket(1000 + $i, 77, 2), range(1, 100));
        Http::fake([
            self::DOMAIN.'/api/v2/search/contacts*' => Http::response(['results' => [['id' => 77, 'name' => 'A', 'phone' => '0365186563', 'mobile' => '0911000111']], 'total' => 1]),
            self::DOMAIN.'/api/v2/tickets*' => Http::response($page),
        ]);

        $this->postJson('/api/v1/calls/customer-tickets', ['phone' => '0365186563'], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.contact.id', '77')
            ->assertJsonCount(100, 'data.tickets')
            ->assertJsonPath('data.loading_more', true);

        // search + 1 trang Ticket; Contact lưu cả phone lẫn mobile, khách chuyển sang nạp dần ở nền từ trang 2
        Http::assertSentCount(2);
        $this->assertDatabaseHas('cti_fd_contact_phones', ['tenant_id' => 1, 'contact_id' => 77, 'phone_key' => '0911000111', 'phone_source' => 'mobile']);
        $this->assertDatabaseHas('cti_fd_sync_state', ['tenant_id' => 1, 'scope' => 'requester:77', 'status' => 'running', 'next_page' => 2]);

        // Agent khác đổ chuông cùng số: đọc DB, không gọi Freshdesk, không đọc lại trang 1
        $this->postJson('/api/v1/calls/customer-tickets', ['phone' => '84911000111'], $this->headers())
            ->assertJsonPath('data.cached', true)
            ->assertJsonCount(100, 'data.tickets');
        Http::assertSentCount(2);
    }

    #[Test]
    public function customer_with_few_tickets_is_complete_after_first_page_and_closed_ones_are_dropped(): void
    {
        Http::fake([
            self::DOMAIN.'/api/v2/search/contacts*' => Http::response(['results' => [['id' => 77, 'name' => 'A', 'phone' => '0365186563']], 'total' => 1]),
            self::DOMAIN.'/api/v2/tickets*' => Http::response([self::ticket(501, 77, 2), self::ticket(502, 77, 4), self::ticket(503, 77, 5)]),
        ]);

        $this->postJson('/api/v1/calls/customer-tickets', ['phone' => '0365186563'], $this->headers())
            ->assertOk()
            ->assertJsonCount(1, 'data.tickets')
            ->assertJsonPath('data.tickets.0.id', '501')
            ->assertJsonPath('data.loading_more', false);
        $this->assertDatabaseHas('cti_fd_sync_state', ['scope' => 'requester:77', 'status' => 'done']);
    }

    #[Test]
    public function unknown_number_checks_exact_filter_and_returns_no_contact(): void
    {
        Http::fake([
            self::DOMAIN.'/api/v2/search/contacts*' => Http::response(['results' => [], 'total' => 0]),
            self::DOMAIN.'/api/v2/contacts*' => Http::response([]),
        ]);

        $this->postJson('/api/v1/calls/customer-tickets', ['phone' => '0911222333'], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.contact', null)
            ->assertJsonCount(0, 'data.tickets');

        Http::assertSentCount(2);
        Http::assertSent(fn (HttpRequest $r): bool => str_contains(urldecode($r->url()), "mobile:'+84911222333'"));
    }

    #[Test]
    public function reload_button_pulls_ticket_changes_before_reading(): void
    {
        $this->seedContact(77, '0365186563', 'A');
        $this->seedTicket(501, 77, 'Sắp đóng', 2, '2026-11-29 10:00:00');
        DB::table('cti_fd_sync_state')->insert([
            ['tenant_id' => 1, 'scope' => 'requester:77', 'status' => 'done', 'cursor_updated_at' => null],
            ['tenant_id' => 1, 'scope' => 'tickets', 'status' => 'idle', 'cursor_updated_at' => '2026-11-30 06:00:00'],
        ]);
        Http::fake([self::DOMAIN.'/api/v2/tickets*' => Http::response([self::ticket(501, 77, 5)])]);

        $this->postJson('/api/v1/calls/customer-tickets', ['phone' => '0365186563', 'force' => true], $this->headers())
            ->assertOk()
            ->assertJsonCount(0, 'data.tickets');
        $this->assertDatabaseMissing('cti_fd_open_tickets', ['ticket_id' => 501]);
    }

    #[Test]
    public function rate_limit_is_returned_and_blocks_further_calls_until_retry_after(): void
    {
        Http::fake(['*' => Http::response(['message' => 'too many'], 429, ['Retry-After' => '37'])]);

        $this->postJson('/api/v1/calls/customer-tickets', ['phone' => '0365186563'], $this->headers())
            ->assertStatus(429)
            ->assertHeader('Retry-After', '37')
            ->assertJsonPath('retry_after', 37);
        $this->postJson('/api/v1/calls/customer-tickets', ['phone' => '0988777666'], $this->headers())
            ->assertStatus(429);

        Http::assertSentCount(1);
    }

    #[Test]
    public function rejects_invalid_phone_and_missing_token(): void
    {
        Http::fake();
        // Ký tự lạ trong số bị middleware kiểm tra đầu vào chặn trước (400), không tới được câu truy vấn search
        $this->postJson('/api/v1/calls/customer-tickets', ['phone' => "0365'OR'1"], $this->headers())->assertStatus(400);
        $this->postJson('/api/v1/calls/customer-tickets', ['phone' => '12'], $this->headers())->assertStatus(422);
        $this->postJson('/api/v1/calls/customer-tickets', ['phone' => '0365186563'])->assertStatus(401);
        Http::assertNothingSent();
    }

    #[Test]
    public function phone_variants_cover_local_and_international_forms(): void
    {
        $this->assertSame(['0365186563', '84365186563', '+84365186563', '+840365186563'], CustomerTicketLookup::phoneVariants('0365186563'));
        $this->assertContains('0365186563', CustomerTicketLookup::phoneVariants('+84 365 186 563'));
        $this->assertSame([], CustomerTicketLookup::phoneVariants("0365'"));
    }

    /**
     * @return array<string, mixed>
     */
    public static function ticket(int $id, int $requester, int $status): array
    {
        return ['id' => $id, 'requester_id' => $requester, 'subject' => "T{$id}", 'status' => $status, 'priority' => 1,
            'created_at' => '2026-11-29T10:00:00Z', 'updated_at' => '2026-11-30T07:00:00Z'];
    }

    private function seedContact(int $contactId, string $phoneKey, string $name): void
    {
        DB::table('cti_fd_contact_phones')->insert(['tenant_id' => 1, 'contact_id' => $contactId, 'phone_key' => $phoneKey,
            'phone_source' => 'phone', 'contact_name' => $name, 'fd_updated_at' => '2026-11-30 00:00:00']);
    }

    private function seedTicket(int $ticketId, int $requester, string $subject, int $status, string $createdAt): void
    {
        DB::table('cti_fd_open_tickets')->insert(['tenant_id' => 1, 'ticket_id' => $ticketId, 'requester_id' => $requester,
            'subject' => $subject, 'status' => $status, 'fd_created_at' => $createdAt, 'fd_updated_at' => $createdAt]);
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
