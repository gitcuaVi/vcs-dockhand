<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Freshdesk\FreshdeskApi;
use App\Services\Freshdesk\FreshdeskSync;
use Illuminate\Console\Command;

/**
 * Nạp sẵn mọi Ticket đang mở của tài khoản vào bản sao (ADR-0020), chạy tay một lần khi lên môi trường mới.
 * Tìm kiếm theo trạng thái mở, chia khoảng ngày tạo (mỗi khoảng tối đa 300 kết quả); dùng ngân sách tác vụ nền,
 * hết ngân sách thì chờ sang phút sau. Xong (status = done) thì mọi khách được coi là đã đủ Ticket, không cần nạp dần.
 * Chạy lại được: ghi đè (upsert) theo mã Ticket.
 *
 * Ví dụ: docker exec -u www-data cti-backend php artisan cti:fd-preload --tenant=1 --since=2020-01-01
 */
final class PreloadFreshdeskTickets extends Command
{
    private const WAIT_SECONDS = 20;

    protected $signature = 'cti:fd-preload {--tenant=1 : groups.id} {--since=2015-01-01 : Ngày tạo Ticket cũ nhất cần nạp (YYYY-MM-DD)}';

    protected $description = 'Nạp sẵn toàn bộ Ticket đang mở của Freshdesk vào bản sao trong DB';

    public function handle(): int
    {
        $tenantId = (int) $this->option('tenant');
        $since = (string) $this->option('since');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) !== 1) {
            $this->error('--since phải có dạng YYYY-MM-DD');

            return self::FAILURE;
        }
        $api = FreshdeskApi::forTenant($tenantId);
        if ($api === null) {
            $this->error("Tenant {$tenantId} chưa cấu hình domain / API key Freshdesk");

            return self::FAILURE;
        }

        $started = time();
        $result = (new FreshdeskSync($tenantId, $api))->preloadOpenTickets(
            $since,
            fn (string $line) => $this->line(date('H:i:s').' '.$line),
            function (): void {
                $this->line(date('H:i:s').' Chờ ngân sách API Freshdesk của phút sau...');
                sleep(self::WAIT_SECONDS);
            }
        );

        $this->info(sprintf('Xong: %d Ticket đang mở, %d khoảng ngày, %d giây.', $result['tickets'], $result['ranges'], time() - $started));
        if ($result['overflow_days'] !== []) {
            $this->warn('Ngày có hơn 300 Ticket mở (chưa nạp đủ, khách của ngày đó sẽ nạp dần khi gọi vào): '.implode(', ', $result['overflow_days']));
        }

        return self::SUCCESS;
    }
}
