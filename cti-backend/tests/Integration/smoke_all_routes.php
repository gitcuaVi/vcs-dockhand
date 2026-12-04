<?php

/**
 * Kiểm thử khói toàn bộ route API với MariaDB thật (cấu trúc lấy từ production, dữ liệu giả).
 * Chạy trong mạng Docker không có internet: lời gọi Freshdesk, mibe, micti, AMI đều thất bại có kiểm soát.
 *
 * Gọi từng route qua HTTP kernel với token cti_admin; route lỗi 500 được in kèm nguyên nhân.
 * Cách chạy: php tests/Integration/smoke_all_routes.php
 * Thoát mã 1 nếu có route trả 500 do lỗi PHP (không tính lỗi kết nối dịch vụ ngoài đã được bắt).
 */

use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$token = CtiAuthConfig::tokenService()->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'admin@example.test', 'uid' => '1001', 'role' => 'cti_admin'])['access_token'];
$today = date('Y-m-d');

// Bộ tham số dùng chung cho mọi POST: đủ các tên trường controller đọc, giá trị hợp lệ với dữ liệu giả
$body = [
    'fd_user_id' => '1001', 'fd_userId' => '1001', 'fd_userid' => '1001', 'fd_email' => 'admin@example.test', 'email' => 'admin@example.test', 'userId' => '1001',
    'agent_name' => 'Admin A', 'extension' => '2000', 'device' => 'webrtc', 'status' => 'available',
    'hotdesk_session_key' => 'sess-1', 'occurred_at' => date('Y-m-d H:i:s'),
    'start_date' => $today, 'end_date' => $today, 'startDate' => $today, 'endDate' => $today, 'from' => $today, 'to' => $today, 'date' => $today,
    'page' => 1, 'per_page' => 20, 'limit' => 20,
    'call_uniqueid' => '1764200000.10', 'call_id' => '1764200000.10', 'root_call_id' => '1764200000.10', 'customer_phone' => '0901234567', 'phone' => '0907654321',
    'ticket_id' => '501', 'contact_id' => '77', 'contact_name' => 'Khách test', 'direction' => 'inbound', 'subject' => 'Test', 'ticket_subject' => 'Test',
    'queue' => '20000', 'paused' => false, 'reason' => 'LUNCH',
    'role_code' => 'cti_agent', 'permissions' => ['app.cti_softphone'],
    'labels' => [['reason_code' => 'LUNCH', 'display_name' => 'Ăn trưa']],
    'shifts' => [['shift_name' => 'Ca ngày', 'start_time' => '00:00', 'end_time' => '12:00'], ['shift_name' => 'Ca đêm', 'start_time' => '12:00', 'end_time' => '00:00']],
    'alert_ranges' => [],
    'supervisor_ext' => '2001', 'agent_ext' => '2000', 'action_type' => 'spy', 'client_request_id' => 'req-1',
    'flow_type' => 'normal', 'action' => 'answer', 'room_id' => 'conf_2000',
];

// Route có tác dụng phụ ra ngoài không chạy trong khói (gọi riêng ở test khác): không có
$params = ['ticketId' => '501', 'call_uniqueid' => '1764200000.10', 'secret' => 'x', 'groupId' => '1'];

$routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/'));
$failures = 0;
$summary = [];
foreach ($routes as $route) {
    $method = in_array('POST', $route->methods(), true) ? 'POST' : 'GET';
    $uri = '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => $params[$m[1]] ?? 'x', $route->uri());
    if (str_ends_with($route->uri(), 'cti-auth/login') || str_ends_with($route->uri(), 'cti-auth/refresh')) {
        continue; // đã có test riêng
    }
    $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
    $request = $method === 'GET'
        ? Request::create($uri.'?'.http_build_query(['start_date' => $today, 'end_date' => $today, 'url' => 'http://rec.invalid/a.wav']), 'GET', [], [], [], $server)
        : Request::create($uri, 'POST', [], [], [], $server, json_encode($body));

    $started = microtime(true);
    $response = $kernel->handle($request);
    $ms = (int) ((microtime(true) - $started) * 1000);
    $status = $response->getStatusCode();
    $content = (string) $response->getContent();
    $summary[$status] = ($summary[$status] ?? 0) + 1;

    $line = sprintf('%3d %5dms %-4s %s', $status, $ms, $method, $uri);
    if ($status >= 500) {
        $json = json_decode($content, true);
        $reason = is_array($json) ? (($json['exception'] ?? '').' '.($json['message'] ?? '').' @ '.basename((string) ($json['file'] ?? '')).':'.($json['line'] ?? '')) : substr($content, 0, 200);
        $isExternal = preg_match('/kết nối|Could not resolve|cURL error|Connection refused|AMI|tổng đài|Freshdesk|mibe|getaddrinfo|resolve host/iu', $reason) === 1;
        if (! $isExternal) {
            $failures++;
        }
        $line .= ($isExternal ? '  [dịch vụ ngoài] ' : '  [LỖI] ').trim($reason);
    }
    echo $line, PHP_EOL;
    $kernel->terminate($request, $response);
}

echo PHP_EOL, 'Tổng theo mã HTTP: ', json_encode($summary), PHP_EOL;
echo $failures === 0 ? 'KHÔNG có lỗi PHP' : "Có {$failures} route lỗi PHP", PHP_EOL;
exit($failures === 0 ? 0 : 1);
