<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Http\Controllers\Managers\CallTicketController;
use Tests\Feature\CustomerTicketsTest;

/**
 * CallTicketController với lời gọi Freshdesk (curl) được thay bằng phản hồi giả, ghi lại mọi yêu cầu đã gửi.
 */
final class FakeFreshdeskCallTicketController extends CallTicketController
{
    /** @var array<int, array{url: string, method: string, data: mixed}> */
    public array $calls = [];

    /** Trạng thái Freshdesk trả về khi hỏi Ticket (2 = Open, 5 = Closed) */
    public int $ticketStatus = 2;

    /** true: Freshdesk từ chối tạo Ticket */
    public bool $failTicketCreate = false;

    /** Mô tả lỗi Freshdesk trả về khi từ chối tạo Ticket */
    public string $ticketErrorDescription = 'loi gia lap';

    /** @var array<int, array<string, mixed>> Ticket Freshdesk trả về khi liệt kê Ticket của người yêu cầu */
    public array $listedTickets = [];

    /** Hành động chạy ngay trước khi "tạo Ticket" (giả lập tiến trình khác chen vào) */
    public ?\Closure $beforeTicketCreate = null;

    /**
     * Phản hồi lần lượt khi tạo Private Note (POST /tickets/{id}/notes); hết mảng thì Freshdesk nhận Note (201).
     * null = giữ cách cũ: mọi yêu cầu không biết đều trả 404.
     *
     * @var array<int, array<string, mixed>>|null
     */
    public ?array $noteReplies = null;

    private int $nextTicketId = 9001;

    protected function executeCurl($url, $method, $data, $headers)
    {
        $this->calls[] = ['url' => (string) $url, 'method' => (string) $method, 'data' => $data];

        if ($this->noteReplies !== null && $method === 'POST' && preg_match('#/tickets/\d+/notes$#', (string) $url) === 1) {
            return array_shift($this->noteReplies) ?? ['code' => 201, 'data' => ['id' => 5001]];
        }

        if ($method === 'GET' && str_contains((string) $url, '/contacts?')) {
            return ['code' => 200, 'data' => []];
        }
        if ($method === 'POST' && str_ends_with((string) $url, '/contacts')) {
            return ['code' => 201, 'data' => ['id' => 4242, 'name' => 'Khach', 'phone' => '0901234567']];
        }
        if ($method === 'GET' && str_contains((string) $url, '/tickets?')) {
            return ['code' => 200, 'data' => $this->listedTickets];
        }
        if ($method === 'POST' && str_ends_with((string) $url, '/tickets')) {
            if ($this->beforeTicketCreate !== null) {
                ($this->beforeTicketCreate)();
            }
            if ($this->failTicketCreate) {
                return ['code' => 500, 'data' => ['description' => $this->ticketErrorDescription]];
            }

            return ['code' => 201, 'data' => CustomerTicketsTest::ticket($this->nextTicketId++, 4242, 2)];
        }
        if ($method === 'GET' && preg_match('#/tickets/(\d+)$#', (string) $url, $m) === 1) {
            return ['code' => 200, 'data' => CustomerTicketsTest::ticket((int) $m[1], 4242, $this->ticketStatus)];
        }
        if ($method === 'PUT' && preg_match('#/tickets/\d+$#', (string) $url) === 1) {
            return ['code' => 200];
        }

        return ['code' => 404, 'data' => []];
    }

    /**
     * @return array<int, array{url: string, method: string, data: mixed}>
     */
    public function requests(string $method, string $urlPattern): array
    {
        return array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['method'] === $method && preg_match($urlPattern, $call['url']) === 1
        ));
    }
}
