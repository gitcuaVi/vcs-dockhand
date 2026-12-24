<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Lịch chạy nền (chạy bằng `php artisan schedule:run` mỗi phút từ crontab host)
|--------------------------------------------------------------------------
| Chuyển nguyên từ app/Console/Kernel.php của mibe (trừ lệnh ACBS của Mitek, vẫn chạy ở mibe).
*/

// Tự động quét và đồng bộ Ticket cuộc gọi nhỡ Inbound lên Freshdesk mỗi phút.
// Không chạy chồng (N5): lượt trước chậm (Freshdesk timeout) thì lượt sau bỏ qua, khóa tự hết hạn sau 10 phút nếu lượt trước chết.
Schedule::command('calls:sync-missed-tickets --minutes=10')->everyMinute()->withoutOverlapping(10);

// Báo cáo #6: cập nhật trường hợp cuộc gọi nhỡ và lịch sử liên hệ (bảng callback_cases)
// Không dùng withoutOverlapping; lệnh tự khóa theo tenant bằng GET_LOCK của MariaDB
Schedule::command('calls:sync-callback-cases')->everyMinute();

// Đóng trạng thái Đổ chuông / Đàm thoại / Giữ máy bị kẹt khi phiên Softphone đã ngừng hoạt động quá 5 phút
Schedule::command('agent-status:close-stale-calls --minutes=5')->everyMinute();

// Bản sao Ticket đang mở + số điện thoại Contact từ Freshdesk (ADR-0020); không chạy chồng nếu lượt trước chưa xong
Schedule::command('cti:fd-sync')->everyMinute()->withoutOverlapping(10);

// Thử lại Private Note ghi âm đã lỗi khi gán Ticket (T9): tối đa 6 lần mỗi Note, 5 Note mỗi lượt
Schedule::command('calls:retry-recording-notes')->everyMinute()->withoutOverlapping(10);

// Kho ghi âm S3: đẩy lại file lần trước đẩy lỗi, dọn bản còn sót trên máy chủ khi kho đã có (kho local thì không làm gì)
Schedule::command('cti:recordings-sync')->hourly()->withoutOverlapping(60);

// Kho ghi âm S3: đẩy mọi bản ghi âm đã xong của tổng đài, đánh dấu để tổng đài được xóa file WAV gốc (kho local thì không làm gì).
// Phải nằm cuối danh sách: lệnh này dùng hết phần còn lại của phút, các lệnh trên không phải chờ.
// Chạy ngay trong tiến trình: Schedule::command bỏ mọi thứ lệnh ghi ra, kể cả log khi LOG_CHANNEL=stderr, nên docker logs không thấy cảnh báo
Schedule::call(static fn (): int => Artisan::call('cti:recordings-archive'))->name('cti:recordings-archive')->everyMinute()->withoutOverlapping(10);
