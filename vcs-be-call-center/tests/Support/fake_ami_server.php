<?php

/**
 * Tổng đài AMI giả cho test: trả lời theo kịch bản cố định,
 * ghi các Action nhận được (mỗi dòng 1 JSON) vào file log.
 *
 * Cách chạy: php fake_ami_server.php <port> <log_file> <login_ok:1|0> [loop]
 *   loop: phục vụ liên tiếp nhiều kết nối (kiểm thử tích hợp); mặc định chỉ 1 kết nối rồi thoát.
 */
[$script, $port, $logFile, $loginOk] = $argv + [null, null, null, '1'];
$loop = ($argv[4] ?? '') === 'loop';

$server = stream_socket_server("tcp://0.0.0.0:{$port}", $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$errstr}\n");
    exit(1);
}
fwrite(STDOUT, "ready\n");

do {
    $conn = @stream_socket_accept($server, $loop ? 3600 : 10);
    if ($conn === false) {
        exit($loop ? 0 : 1);
    }
    serveConnection($conn, $logFile, $loginOk);
} while ($loop);

/**
 * @param  resource  $conn
 */
function serveConnection($conn, string $logFile, string $loginOk): void
{
    fwrite($conn, "Asterisk Call Manager/9.0.0\r\n");
    $current = [];
    while (($line = fgets($conn)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($line !== '') {
            [$key, $value] = array_map('trim', explode(':', $line, 2) + [1 => '']);
            $current[$key] = $value;

            continue;
        }
        if ($current === []) {
            continue;
        }
        $action = $current;
        $current = [];
        file_put_contents($logFile, json_encode($action)."\n", FILE_APPEND);
        if (! replyTo($conn, $action, $loginOk)) {
            fclose($conn);

            return;
        }
    }
    fclose($conn);
}

/**
 * @param  resource  $conn
 * @param  array<string, string>  $action
 * @return bool false khi phiên kết thúc (Logoff)
 */
function replyTo($conn, array $action, string $loginOk): bool
{
    $id = $action['ActionID'] ?? '';
    switch (strtolower($action['Action'] ?? '')) {
        case 'login':
            send($conn, [$loginOk === '1'
                ? ['Response' => 'Success', 'ActionID' => $id, 'Message' => 'Authentication accepted']
                : ['Response' => 'Error', 'ActionID' => $id, 'Message' => 'Authentication failed']]);

            return true;
        case 'queuestatus':
            send($conn, [
                // Một sự kiện không thuộc Action này (ActionID khác) phải bị bỏ qua
                ['Event' => 'QueueMember', 'ActionID' => 'other', 'Queue' => '99999', 'Location' => 'PJSIP/9999'],
                ['Response' => 'Success', 'ActionID' => $id, 'EventList' => 'start', 'Message' => 'Queue status will follow'],
                ['Event' => 'QueueParams', 'ActionID' => $id, 'Queue' => '20000', 'Calls' => '2', 'Strategy' => 'ringall'],
                ['Event' => 'QueueMember', 'ActionID' => $id, 'Queue' => '20000', 'Name' => 'Agent 2000', 'Location' => 'Local/2000@from-queue/n', 'Status' => '1', 'Paused' => '1', 'PausedReason' => 'LUNCH', 'Membership' => 'dynamic'],
                ['Event' => 'QueueEntry', 'ActionID' => $id, 'Queue' => '20000', 'Position' => '1', 'CallerIDNum' => '0901234567', 'Wait' => '15'],
                ['Event' => 'QueueStatusComplete', 'ActionID' => $id, 'EventList' => 'Complete', 'ListItems' => '3'],
            ]);

            return true;
        case 'logoff':
            send($conn, [['Response' => 'Goodbye', 'ActionID' => $id, 'Message' => 'Thanks for all the fish.']]);

            return false;
        default:
            send($conn, [['Response' => 'Success', 'ActionID' => $id, 'Message' => 'OK '.($action['Action'] ?? '')]]);

            return true;
    }
}

/**
 * @param  resource  $conn
 * @param  array<int, array<string, string>>  $blocks
 */
function send($conn, array $blocks): void
{
    foreach ($blocks as $block) {
        $text = '';
        foreach ($block as $key => $value) {
            $text .= "{$key}: {$value}\r\n";
        }
        fwrite($conn, $text."\r\n");
    }
}
