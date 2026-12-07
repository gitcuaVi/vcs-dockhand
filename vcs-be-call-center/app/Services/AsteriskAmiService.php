<?php

namespace App\Services;

use App\Models\ServerConfig;
use App\Services\Ami\AmiAction;
use App\Services\Ami\AmiClient;

class AsteriskAmiService
{
    // User profile ConfBridge của Supervisor (Nghe ngầm / Tham gia) khi không đọc được cấu hình
    public const DEFAULT_SUPERVISOR_CONF_PROFILES = ['conf_supervisor_listen', 'conf_silent_user'];

    /**
     * Tự tạo cấu hình kết nối AMI độc lập, không đụng vào Helper của Mitek
     *
     * @param  string|null  $connectorServer
     * @return array|null
     */
    public static function getAmiOptions($connectorServer = null)
    {
        $host = null;
        $port = null;
        $user = null;
        $secret = null;

        if (! empty($connectorServer)) {
            try {
                if (class_exists('\App\Models\ServerConfig')) {
                    $srv = ServerConfig::where('connector_server', $connectorServer)->first();
                    if ($srv) {
                        $host = ! empty($srv->ami_host) ? $srv->ami_host : (! empty($srv->ip) ? $srv->ip : (! empty($srv->host) ? $srv->host : null));
                        $port = ! empty($srv->ami_port) ? $srv->ami_port : (! empty($srv->port) ? $srv->port : null);
                        $user = ! empty($srv->ami_user) ? $srv->ami_user : (! empty($srv->username) ? $srv->username : null);
                        $secret = ! empty($srv->ami_pass) ? $srv->ami_pass : (! empty($srv->password) ? $srv->password : (! empty($srv->secret) ? $srv->secret : null));
                    }
                }
            } catch (\Exception $e) {
                \Log::warning('[AsteriskAmiService::getAmiOptions] Lỗi tra cứu ServerConfig: '.$e->getMessage());
            }
        }

        if (empty($host)) {
            $host = config('ami.host');
        }
        if (empty($port)) {
            $port = config('ami.port', 5038);
        }
        if (empty($user)) {
            $user = config('ami.username');
        }
        if (empty($secret)) {
            $secret = config('ami.secret');
        }

        if (empty($host) || empty($user) || empty($secret)) {
            return null;
        }

        return [
            'host' => $host,
            'scheme' => 'tcp://',
            'port' => (int) $port,
            'username' => $user,
            'secret' => $secret,
            'connect_timeout' => 3,
            'read_timeout' => 4000,
        ];
    }

    /**
     * Tạo AMI Client từ cấu hình kết nối độc lập
     *
     * @param  string|null  $connectorServer
     * @return AmiClient
     *
     * @throws \Exception
     */
    public static function createClient($connectorServer = null)
    {
        $options = self::getAmiOptions($connectorServer);
        if (empty($options) || empty($options['host']) || empty($options['username']) || empty($options['secret'])) {
            throw new \Exception('Cấu hình kết nối tổng đài Asterisk AMI không khả dụng');
        }

        return app()->makeWith(AmiClient::class, ['options' => $options]);
    }

    /**
     * Trích xuất số máy nhánh từ chuỗi Location hoặc MemberName
     * (Ví dụ: PJSIP/2000, Local/2000@from-queue/n, SIP/2000 => 2000)
     *
     * @param  string  $location
     * @param  string  $name
     * @return string
     */
    /**
     * Kênh là thiết bị của máy nhánh Agent (PJSIP/2001-xxxx, SIP/2001-xxxx), không phải kênh Local / trunk.
     */
    public static function isAgentDeviceChannel(string $channel, ?string $extension = null): bool
    {
        if (preg_match('#^(?:PJSIP|SIP)/([0-9]{3,5})-#i', trim($channel), $m) !== 1 || str_starts_with($m[1], '0')) {
            return false;
        }

        return $extension === null || $extension === '' || $extension === $m[1];
    }

    public static function extractExtension($location, $name = '')
    {
        if (preg_match('/(?:PJSIP|SIP|Local)\/([0-9]+)/i', $location, $m)) {
            return $m[1];
        }
        if (preg_match('/^([0-9]{3,6})$/', trim($location), $m)) {
            return $m[1];
        }
        if (! empty($name) && preg_match('/^([0-9]{3,6})$/', trim($name), $m)) {
            return $m[1];
        }
        if (! empty($name) && preg_match('/\b([0-9]{3,6})\b/', $name, $m)) {
            return $m[1];
        }

        return trim($location);
    }

    /**
     * Chuyển đổi mã trạng thái Asterisk Device Status sang chuỗi chuẩn hóa
     *
     * @param  int|string  $status
     * @param  bool|int  $isPaused
     * @return string available|in_call|ringing|paused|unavailable
     */
    public static function normalizeStatus($status, $isPaused = false)
    {
        if ($isPaused) {
            return 'paused';
        }
        $st = (int) $status;
        switch ($st) {
            case 1: // AST_DEVICE_NOT_INUSE
                return 'available';
            case 2: // AST_DEVICE_INUSE
            case 3: // AST_DEVICE_BUSY
            case 8: // AST_DEVICE_ONHOLD
            case 16:
                return 'in_call';
            case 6: // AST_DEVICE_RINGING
            case 7: // AST_DEVICE_RINGINUSE
                return 'ringing';
            case 0: // AST_DEVICE_UNKNOWN
            case 4: // AST_DEVICE_INVALID
            case 5: // AST_DEVICE_UNAVAILABLE
            default:
                return 'unavailable';
        }
    }

    /**
     * Tạm nghỉ / Sẵn sàng một thành viên hàng đợi qua AMI QueuePause (gửi đúng mã lý do)
     *
     * @param  string  $interface  Interface thành viên hàng đợi (ví dụ: Local/2000@from-queue/n)
     * @param  string  $queue  Mã hàng đợi
     * @param  bool  $paused  true = Tạm nghỉ, false = Sẵn sàng
     * @param  string  $reason  Mã lý do tạm nghỉ
     * @param  string|null  $connectorServer
     * @return array ['success' => bool, 'message' => string]
     *
     * @throws \Exception
     */
    public static function queuePause($interface, $queue, $paused, $reason = '', $connectorServer = null)
    {
        $client = self::createClient($connectorServer);
        $response = null;

        try {
            $client->open();
            $reasonValue = $reason !== '' ? $reason : null;
            $action = AmiAction::make('QueuePause', [
                'Interface' => $interface,
                'Paused' => $paused ? 'true' : 'false',
                'Queue' => $queue,
                'Reason' => $reasonValue,
            ]);
            $response = $client->send($action);
        } finally {
            try {
                $client->close();
            } catch (\Exception $closeErr) {
            }
        }

        return [
            'success' => $response ? (bool) $response->isSuccess() : false,
            'message' => $response ? (string) $response->getMessage() : 'Không nhận được phản hồi từ Asterisk AMI',
        ];
    }

    /**
     * Rút một máy nhánh khỏi mọi hàng đợi đang là thành viên (Agent đổi / bị gỡ máy nhánh).
     * Dùng đúng Location đang có trên tổng đài làm Interface; thành viên cố định (static) không rút được sẽ báo vào failed.
     *
     * @param  string  $extension
     * @param  string|null  $connectorServer
     * @return array ['removed' => string[], 'failed' => array<string, string>]
     *
     * @throws \Exception
     */
    public static function removeExtensionFromAllQueues($extension, $connectorServer = null)
    {
        $extension = trim((string) $extension);
        $result = ['removed' => [], 'failed' => []];
        if (! preg_match('/^[0-9]{2,10}$/', $extension)) {
            return $result;
        }

        $targets = [];
        foreach (self::getQueueStatus($connectorServer)['members'] as $member) {
            if ((string) $member['extension'] === $extension && $member['queue'] !== '' && $member['location'] !== '') {
                $targets[$member['queue']] = $member['location'];
            }
        }
        if (empty($targets)) {
            return $result;
        }

        $client = self::createClient($connectorServer);
        try {
            $client->open();
            foreach ($targets as $queue => $location) {
                $response = $client->send(AmiAction::make('QueueRemove', ['Queue' => $queue, 'Interface' => $location]));
                if ($response && $response->isSuccess()) {
                    $result['removed'][] = (string) $queue;
                } else {
                    $result['failed'][(string) $queue] = $response ? (string) $response->getMessage() : 'Không nhận được phản hồi từ Asterisk AMI';
                }
            }
        } finally {
            try {
                $client->close();
            } catch (\Exception $closeErr) {
            }
        }

        return $result;
    }

    /**
     * Máy nhánh của Agent vừa đổi / bị gỡ: rút máy cũ khỏi hàng đợi để không còn đổ chuông và không truyền sang người nhận máy sau.
     * Không ném lỗi (máy nhánh mới đã lưu); lỗi tổng đài chỉ ghi log để xử lý tay.
     *
     * @param  string|null  $oldExtension
     * @param  string|null  $newExtension
     * @param  string|null  $connectorServer
     * @param  string  $context  Nơi gọi (ghi log)
     * @return void
     */
    public static function releaseOldExtensionQueues($oldExtension, $newExtension, $connectorServer, $context)
    {
        $oldExtension = trim((string) $oldExtension);
        if ($oldExtension === '' || $oldExtension === 'null' || $oldExtension === trim((string) $newExtension)) {
            return;
        }

        try {
            $result = self::removeExtensionFromAllQueues($oldExtension, $connectorServer);
        } catch (\Exception $e) {
            \Log::error("[{$context}] Không rút được máy nhánh cũ {$oldExtension} khỏi hàng đợi: ".$e->getMessage());

            return;
        }

        if (! empty($result['removed'])) {
            \Log::info("[{$context}] Đã rút máy nhánh cũ {$oldExtension} khỏi hàng đợi: ".implode(',', $result['removed']));
        }
        if (! empty($result['failed'])) {
            \Log::error("[{$context}] Tổng đài không rút được máy nhánh cũ {$oldExtension} khỏi hàng đợi", $result['failed']);
        }
    }

    /**
     * Lấy toàn bộ trạng thái Hàng đợi và Thành viên đang trực bằng 1 lượt gọi AMI QueueStatus
     *
     * @param  string|null  $connectorServer
     * @param  string|null  $queue  Tên hoặc số queue cần lọc cụ thể (nếu bỏ trống thì lấy tất cả)
     * @return array
     *
     * @throws \Exception
     */
    public static function getQueueStatus($connectorServer = null, $queue = null)
    {
        $client = self::createClient($connectorServer);

        $queuesData = [];
        $membersData = [];
        $entriesData = [];

        try {
            $client->open();
            $action = AmiAction::make('QueueStatus', ['Queue' => $queue ?: null]);
            $response = $client->send($action);
            $events = $response ? $response->getEvents() : [];
        } finally {
            try {
                $client->close();
            } catch (\Exception $closeErr) {
            }
        }

        foreach ($events as $event) {
            $eventName = $event->getName();

            if (strcasecmp($eventName, 'QueueParams') === 0) {
                $qId = trim((string) $event->getKey('Queue'));
                if ($qId !== '') {
                    $queuesData[$qId] = [
                        'queue_id' => $qId,
                        'calls' => (int) $event->getKey('Calls'),
                        'holdtime' => (int) $event->getKey('HoldTime'),
                        'talktime' => (int) $event->getKey('TalkTime'),
                        'completed' => (int) $event->getKey('Completed'),
                        'abandoned' => (int) $event->getKey('Abandoned'),
                        'service_level' => (int) $event->getKey('ServiceLevel'),
                        'service_level_perf' => (float) $event->getKey('ServiceLevelPerf'),
                        'strategy' => (string) $event->getKey('Strategy'),
                        'max' => (int) $event->getKey('Max'),
                        'members' => [],
                    ];
                }
            } elseif (strcasecmp($eventName, 'QueueMember') === 0) {
                $qId = trim((string) $event->getKey('Queue'));
                $location = (string) $event->getKey('Location');
                $name = (string) ($event->getKey('Name') ?: $event->getKey('MemberName'));
                $extension = self::extractExtension($location, $name);
                $statusCode = (int) $event->getKey('Status');
                $paused = (int) $event->getKey('Paused') > 0;
                $pausedReason = trim((string) ($event->getKey('PausedReason') ?: $event->getKey('Reason')));
                $callsTaken = (int) $event->getKey('CallsTaken');
                $penalty = (int) $event->getKey('Penalty');

                $normalizedStatus = self::normalizeStatus($statusCode, $paused);

                $memberItem = [
                    'queue' => $qId,
                    'extension' => $extension,
                    'name' => $name,
                    'location' => $location,
                    'raw_status' => $statusCode,
                    'status' => $normalizedStatus,
                    'paused' => $paused,
                    'pause_reason' => $pausedReason,
                    'calls_taken' => $callsTaken,
                    'penalty' => $penalty,
                    'membership' => (string) $event->getKey('Membership'),
                ];

                $membersData[] = $memberItem;
                if (isset($queuesData[$qId])) {
                    $queuesData[$qId]['members'][] = $memberItem;
                }
            } elseif (strcasecmp($eventName, 'QueueEntry') === 0) {
                $qId = trim((string) $event->getKey('Queue'));
                $entriesData[] = [
                    'queue' => $qId,
                    'position' => (int) $event->getKey('Position'),
                    'channel' => (string) $event->getKey('Channel'),
                    'uniqueid' => (string) $event->getKey('Uniqueid'),
                    'callerid_num' => (string) $event->getKey('CallerIDNum'),
                    'callerid_name' => (string) $event->getKey('CallerIDName'),
                    'wait' => (int) $event->getKey('Wait'),
                ];
            }
        }

        return [
            'success' => true,
            'queues' => $queuesData,
            'members' => $membersData,
            'entries' => $entriesData,
        ];
    }

    /**
     * Tra cứu danh sách PJSIP Endpoints trên PBX
     *
     * @param  string|null  $connectorServer
     * @return array
     */
    public static function getPjsipEndpoints($connectorServer = null)
    {
        try {
            $client = self::createClient($connectorServer);
            $client->open();

            // PJSIPShowEndpoints action
            $action = AmiAction::make('PJSIPShowEndpoints');

            $response = $client->send($action);
            $events = $response->getEvents();
            $client->close();

            $endpoints = [];
            foreach ($events as $event) {
                if (strcasecmp($event->getName(), 'EndpointList') === 0) {
                    $objName = (string) $event->getKey('ObjectName');
                    $endpoints[$objName] = [
                        'endpoint' => $objName,
                        'devicestate' => (string) $event->getKey('DeviceState'),
                        'active_channels' => (string) $event->getKey('ActiveChannels'),
                    ];
                }
            }

            return $endpoints;
        } catch (\Exception $e) {
            \Log::warning('[AsteriskAmiService::getPjsipEndpoints] Lỗi: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Tra cứu trạng thái máy nhánh cụ thể qua ExtensionState
     *
     * @param  string  $extension
     * @param  string  $context
     * @param  string|null  $connectorServer
     * @return array
     */
    public static function getExtensionState($extension, $context = 'ext-local', $connectorServer = null)
    {
        try {
            $client = self::createClient($connectorServer);
            $client->open();
            $action = AmiAction::make('ExtensionState', ['Exten' => $extension, 'Context' => $context]);
            $response = $client->send($action);
            $client->close();

            $statusCode = (int) $response->getKey('Status');
            $statusText = self::normalizeStatus($statusCode, false);

            return [
                'success' => true,
                'extension' => $extension,
                'status_code' => $statusCode,
                'status' => $statusText,
                'message' => (string) $response->getKey('Message'),
            ];
        } catch (\Exception $e) {
            \Log::warning('[AsteriskAmiService::getExtensionState] Lỗi: '.$e->getMessage());

            return [
                'success' => false,
                'extension' => $extension,
                'status' => 'unavailable',
                'error' => 'Không đọc được trạng thái máy nhánh từ tổng đài',
            ];
        }
    }

    /**
     * Đổi mã Status của AMI ExtensionState (mã bit của hint, khác mã Device State ở normalizeStatus)
     * sang trạng thái gọn: ringing | in_use | idle | unavailable | unknown.
     * Mã: -1 không có hint, 0 rảnh, 1 đang dùng, 2 bận, 4 không đăng ký, 8 đổ chuông, 16 giữ máy (có thể cộng dồn).
     */
    public static function extensionHintState(int $statusCode): string
    {
        if ($statusCode < 0) {
            return 'unknown';
        }
        if (($statusCode & 8) !== 0) {
            return 'ringing';
        }
        if (($statusCode & (1 | 2 | 16)) !== 0) {
            return 'in_use';
        }
        if (($statusCode & 4) !== 0) {
            return 'unavailable';
        }

        return 'idle';
    }

    /**
     * Mở socket TCP trực tiếp gửi Action thô tới AMI và đọc khối phản hồi (siêu tốc, chống nghẽn PAMI)
     *
     * Chỉ nhận AmiAction (lọc CR/LF trong từng trường) để không chèn được dòng lệnh AMI qua tham số.
     * Lỗi kết nối / đăng nhập: chi tiết (địa chỉ, phản hồi tổng đài) chỉ ghi log, 'error' trả câu chung.
     *
     * @param  string|null  $connectorServer
     * @param  string|null  $completeMarker  Từ khóa kết thúc khối sự kiện (ví dụ: ConfbridgeListComplete)
     * @param  int  $timeout  Giây chờ socket
     * @return array
     */
    public static function executeAmiSocketRaw(AmiAction $action, $connectorServer = null, $completeMarker = null, $timeout = 4)
    {
        $options = self::getAmiOptions($connectorServer);
        if (empty($options) || empty($options['host']) || empty($options['username']) || empty($options['secret'])) {
            return ['success' => false, 'error' => 'Cấu hình AMI không hợp lệ'];
        }

        $host = $options['host'];
        $port = (int) $options['port'];

        $fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
        if (! $fp) {
            \Log::warning("[AsteriskAmiService] Không thể kết nối AMI {$host}:{$port} - {$errstr} ({$errno})");

            return ['success' => false, 'error' => 'Không kết nối được tổng đài'];
        }
        stream_set_timeout($fp, $timeout);

        // Đăng nhập với Events: off
        fwrite($fp, AmiAction::make('Login', ['Username' => $options['username'], 'Secret' => $options['secret'], 'Events' => 'off'])->serialize());
        $loginRes = '';
        while (! feof($fp)) {
            $line = fgets($fp, 512);
            if ($line === false) {
                break;
            }
            $loginRes .= $line;
            if (trim($line) === '') {
                break;
            }
        }

        if (strpos($loginRes, 'Success') === false) {
            fclose($fp);
            \Log::warning('[AsteriskAmiService] Xác thực AMI thất bại: '.trim($loginRes));

            return ['success' => false, 'error' => 'Không đăng nhập được tổng đài'];
        }

        // Gửi lệnh chính
        fwrite($fp, $action->serialize());
        $rawOutput = '';
        $blocks = [];
        $currentBlock = [];

        while (! feof($fp)) {
            $line = fgets($fp, 512);
            if ($line === false) {
                break;
            }
            $rawOutput .= $line;
            $trimmed = trim($line);

            if ($trimmed === '') {
                if (! empty($currentBlock)) {
                    $blocks[] = $currentBlock;
                    $currentBlock = [];
                }
            } else {
                $parts = explode(':', $trimmed, 2);
                if (count($parts) === 2) {
                    $currentBlock[trim($parts[0])] = trim($parts[1]);
                }
            }

            if (! empty($completeMarker) && strpos($trimmed, $completeMarker) !== false) {
                if (! empty($currentBlock)) {
                    $blocks[] = $currentBlock;
                    $currentBlock = [];
                }
                break;
            }

            // Asterisk trả Response: Error (VD: phòng ConfBridge đã đóng) thì không gửi tiếp completeMarker -> dừng ngay, tránh chờ hết timeout
            if ($trimmed === '' && ! empty($blocks) && strcasecmp((string) (end($blocks)['Response'] ?? ''), 'Error') === 0) {
                break;
            }

            // Nếu gặp Response: Error ngay từ đầu thì không cần chờ completeMarker
            if (empty($completeMarker) && isset($currentBlock['Response'])) {
                $blocks[] = $currentBlock;
                $currentBlock = [];
                break;
            }
        }

        // Đăng xuất và đóng socket
        fwrite($fp, AmiAction::make('Logoff')->serialize());
        fclose($fp);

        return [
            'success' => true,
            'raw' => $rawOutput,
            'blocks' => $blocks,
        ];
    }

    /**
     * Máy nhánh nào đang tham vấn / hội nghị, đọc từ các kênh đang mở trên tổng đài (Action CoreShowChannels).
     * Không hỏi được tổng đài thì trả mảng rỗng (màn Giám sát hiện "Đang gọi" như trước).
     *
     * @return array<string, array{mode: string, peer: string}>
     */
    public static function getAgentCallModes($connectorServer = null): array
    {
        $res = self::executeAmiSocketRaw(AmiAction::make('CoreShowChannels', ['ActionID' => 'agent_call_modes']), $connectorServer, 'CoreShowChannelsComplete', 4);
        if (! $res['success']) {
            return [];
        }

        return self::resolveAgentCallModes($res['blocks'], [
            (string) config('call_center.supervisor_listen_profile', 'conf_supervisor_listen'),
            (string) config('call_center.supervisor_barge_profile', 'conf_silent_user'),
        ]);
    }

    /**
     * Suy ra chế độ cuộc gọi của từng máy nhánh từ sự kiện CoreShowChannel:
     * - conference: kênh thiết bị của máy đang ở phòng ConfBridge có từ 2 máy nhánh trở lên
     *   (máy được mời đã rời thì Agent và khách vẫn ở phòng, không tính là hội nghị nữa)
     * - consult: máy mở 2 kênh cùng lúc (giữ khách + gọi máy nhánh khác); máy được tham vấn cũng đánh dấu theo
     * - monitoring: Supervisor đang giám sát (kênh ChanSpy, hoặc vào phòng hội nghị bằng profile Supervisor);
     *   kênh giám sát không tính vào tham vấn / hội nghị (Supervisor bấm 2 lần -> 2 kênh ChanSpy, không phải tham vấn)
     *
     * @param  array<int, array<string, string>>  $blocks
     * @param  array<int, string>  $supervisorProfiles  user profile ConfBridge của Supervisor
     * @return array<string, array{mode: string, peer: string}>
     */
    public static function resolveAgentCallModes(array $blocks, array $supervisorProfiles = self::DEFAULT_SUPERVISOR_CONF_PROFILES): array
    {
        $channelsByExt = [];
        $agentsByRoom = [];
        $monitoring = [];
        foreach ($blocks as $blk) {
            if (($blk['Event'] ?? '') !== 'CoreShowChannel') {
                continue;
            }
            $channel = (string) ($blk['Channel'] ?? '');
            if (! self::isAgentDeviceChannel($channel)) {
                continue;
            }
            $ext = self::extractExtension($channel);
            $app = strtolower((string) ($blk['Application'] ?? ''));
            $appData = explode(',', (string) ($blk['ApplicationData'] ?? ''));
            if ($app === 'chanspy' || $app === 'extenspy') {
                $monitoring[$ext] = preg_match('#(?:PJSIP|SIP)/(\d{3,5})#i', $appData[0], $mm) === 1 ? $mm[1] : '';

                continue;
            }
            if ($app === 'confbridge') {
                $room = trim($appData[0]);
                if (in_array(trim($appData[2] ?? ''), $supervisorProfiles, true)) {
                    $monitoring[$ext] = preg_match('/^conf_(\d{3,5})$/', $room, $mm) === 1 ? $mm[1] : '';

                    continue;
                }
                if ($room !== '') {
                    $agentsByRoom[$room][$ext] = true;
                }
            }
            $channelsByExt[$ext][] = $blk;
        }

        $modes = [];
        foreach ($agentsByRoom as $exts) {
            if (count($exts) < 2) {
                continue;
            }
            foreach (array_keys($exts) as $ext) {
                $modes[(string) $ext] = ['mode' => 'conference', 'peer' => ''];
            }
        }

        foreach ($channelsByExt as $ext => $channels) {
            $ext = (string) $ext;
            if (isset($modes[$ext]) || count($channels) < 2) {
                continue;
            }
            $peer = '';
            foreach ($channels as $blk) {
                $connected = trim((string) ($blk['ConnectedLineNum'] ?? ''));
                if ($connected !== $ext && isset($channelsByExt[$connected])) {
                    $peer = $connected;
                }
            }
            $modes[$ext] = ['mode' => 'consult', 'peer' => $peer];
            if ($peer !== '' && ! isset($modes[$peer])) {
                $modes[$peer] = ['mode' => 'consult', 'peer' => $ext];
            }
        }

        foreach ($monitoring as $ext => $peer) {
            if (! isset($modes[(string) $ext])) {
                $modes[(string) $ext] = ['mode' => 'monitoring', 'peer' => (string) $peer];
            }
        }

        return $modes;
    }

    /**
     * Lấy danh sách thành viên thực tế hiện diện trong phòng ConfBridge bằng Action ConfbridgeList
     *
     * @param  string  $roomId  Mã phòng ConfBridge (VD: conf_2000)
     * @param  string|null  $connectorServer
     * @return array
     */
    public static function getConfbridgeMembers($roomId, $connectorServer = null)
    {
        $roomId = trim((string) $roomId);
        if (empty($roomId)) {
            return ['success' => false, 'error' => 'Thiếu roomId', 'members' => [], 'agents' => [], 'customers' => []];
        }

        $cmd = AmiAction::make('ConfbridgeList', ['Conference' => $roomId, 'ActionID' => "cflist_{$roomId}"]);
        $res = self::executeAmiSocketRaw($cmd, $connectorServer, 'ConfbridgeListComplete', 4);

        if (! $res['success']) {
            return [
                'success' => false,
                'error' => $res['error'],
                'members' => [],
                'agents' => [],
                'customers' => [],
            ];
        }

        $allMembers = [];
        $agents = [];
        $customers = [];
        $supervisors = [];

        foreach ($res['blocks'] as $blk) {
            $event = $blk['Event'] ?? ($blk['Response'] ?? '');
            if (strcasecmp($event, 'ConfbridgeList') === 0) {
                $channel = $blk['Channel'] ?? '';
                $callerNum = $blk['CallerIDNum'] ?? '';
                $callerName = $blk['CallerIDName'] ?? '';
                $admin = ($blk['Admin'] ?? 'No') === 'Yes';
                $uniqueid = $blk['Uniqueid'] ?? '';

                $ext = self::extractExtension($channel, $callerNum);

                // Nhận diện Agent: chỉ kênh thiết bị PJSIP/SIP của máy nhánh 3-5 số.
                // Kênh Local/{máy}@from-queue-...;2 là kênh KHÁCH (hàng đợi giao cuộc gọi qua Local mang số máy nhận),
                // không được tính là Agent: trước đây chủ phòng rời trước thì kênh khách bị đá nhầm, cuộc gọi tắt cho cả khách mời.
                $isDevice = self::isAgentDeviceChannel($channel, $ext);
                // Agent vào phòng với profile end_marked (rời theo khách); Supervisor (Nghe ngầm / Tham gia) vào với profile
                // không end_marked -> không tính là Agent khi xét người rời cuối và không nhận Wrap-up.
                // Tổng đài không trả trường EndMarked thì giữ cách cũ (mọi máy nhánh là Agent).
                $isSupervisor = $isDevice && isset($blk['EndMarked']) && strcasecmp((string) $blk['EndMarked'], 'Yes') !== 0;
                $isAgent = $isDevice && ! $isSupervisor;

                $memberData = [
                    'channel' => $channel,
                    'callerid_num' => $callerNum,
                    'callerid_name' => $callerName,
                    'extension' => $isDevice ? $ext : null,
                    'is_agent' => $isAgent,
                    'is_supervisor' => $isSupervisor,
                    'admin' => $admin,
                    'uniqueid' => $uniqueid,
                ];

                $allMembers[] = $memberData;
                if ($isAgent) {
                    $agents[] = $memberData;
                } elseif ($isSupervisor) {
                    $supervisors[] = $memberData;
                } else {
                    $customers[] = $memberData;
                }
            }
        }

        return [
            'success' => true,
            'room_id' => $roomId,
            'total_members' => count($allMembers),
            'members' => $allMembers,
            'agents' => $agents,
            'customers' => $customers,
            'supervisors' => $supervisors,
        ];
    }

    /**
     * Ngắt duy nhất một kênh cụ thể khỏi phòng ConfBridge bằng Action ConfbridgeKick
     *
     * @param  string  $roomId
     * @param  string  $channel
     * @param  string|null  $connectorServer
     * @return array
     */
    public static function kickConfbridgeChannel($roomId, $channel, $connectorServer = null)
    {
        $roomId = trim((string) $roomId);
        $channel = trim((string) $channel);

        if (empty($roomId) || empty($channel)) {
            return ['success' => false, 'error' => 'Thiếu roomId hoặc channel'];
        }

        $cmd = AmiAction::make('ConfbridgeKick', ['Conference' => $roomId, 'Channel' => $channel, 'ActionID' => "cfkick_{$roomId}"]);
        $res = self::executeAmiSocketRaw($cmd, $connectorServer, null, 3);

        $isOk = false;
        foreach ($res['blocks'] ?? [] as $b) {
            if (isset($b['Response']) && strcasecmp($b['Response'], 'Success') === 0) {
                $isOk = true;
                break;
            }
        }

        \Log::info("[kickConfbridgeChannel] Kick {$channel} khỏi phòng {$roomId}: ".($isOk ? 'Thành công' : 'Thất bại'));

        return ['success' => $isOk, 'raw' => $res['raw'] ?? ''];
    }

    /**
     * Các kênh đang mở trên tổng đài (CoreShowChannels): tên kênh, bridge đang ở, ứng dụng đang chạy.
     *
     * @return array<int, array{channel: string, bridge_id: string, application: string}>|null null khi không hỏi được tổng đài
     */
    public static function listActiveChannels($connectorServer = null): ?array
    {
        $res = self::executeAmiSocketRaw(AmiAction::make('CoreShowChannels', ['ActionID' => 'list_channels']), $connectorServer, 'CoreShowChannelsComplete', 4);
        if (empty($res['success'])) {
            return null;
        }
        $channels = [];
        foreach ($res['blocks'] ?? [] as $b) {
            if (isset($b['Channel']) && strcasecmp((string) ($b['Event'] ?? ''), 'CoreShowChannel') === 0) {
                $channels[] = [
                    'channel' => (string) $b['Channel'],
                    'bridge_id' => (string) ($b['BridgeId'] ?? ''),
                    'application' => (string) ($b['Application'] ?? ''),
                ];
            }
        }

        return $channels;
    }

    /**
     * Đặt biến kênh (vd. profile ConfBridge của khách trước khi vào phòng)
     *
     * @return array{success: bool, message: string}
     */
    public static function setChannelVariable(string $channel, string $variable, string $value, $connectorServer = null): array
    {
        return self::sendAmiCommand(AmiAction::make('Setvar', ['Channel' => $channel, 'Variable' => $variable, 'Value' => $value]), $connectorServer);
    }

    /**
     * Đưa 1 kênh (kèm 1 kênh phụ nếu có, đi cùng lúc) vào phòng ConfBridge bằng Redirect
     *
     * @return array{success: bool, message: string}
     */
    public static function redirectToConference(string $channel, ?string $extraChannel, string $roomId, $connectorServer = null): array
    {
        $hasExtra = $extraChannel !== null && $extraChannel !== '';
        $res = self::sendAmiCommand(AmiAction::make('Redirect', [
            'Channel' => $channel, 'Context' => 'custom-confbridge', 'Exten' => $roomId, 'Priority' => 1,
            'ExtraChannel' => $hasExtra ? $extraChannel : null,
            'ExtraContext' => $hasExtra ? 'custom-confbridge' : null,
            'ExtraExten' => $hasExtra ? $roomId : null,
            'ExtraPriority' => $hasExtra ? 1 : null,
        ]), $connectorServer);
        \Log::info("[redirectToConference] {$channel}".($hasExtra ? " + {$extraChannel}" : '')." -> {$roomId}: ".($res['success'] ? 'Thành công' : 'Thất bại - '.$res['message']));

        return $res;
    }

    /**
     * Gửi 1 lệnh AMI trả về 1 khối Response, đọc đủ dòng Message (lý do lỗi của tổng đài)
     *
     * @return array{success: bool, message: string}
     */
    private static function sendAmiCommand(AmiAction $action, $connectorServer = null): array
    {
        $res = self::executeAmiSocketRaw($action, $connectorServer, 'Message:', 4);
        if (empty($res['success'])) {
            return ['success' => false, 'message' => (string) ($res['error'] ?? 'Không kết nối được tổng đài')];
        }
        foreach ($res['blocks'] ?? [] as $b) {
            if (isset($b['Response'])) {
                return [
                    'success' => strcasecmp((string) $b['Response'], 'Success') === 0,
                    'message' => (string) ($b['Message'] ?? ''),
                ];
            }
        }

        return ['success' => false, 'message' => 'Tổng đài không trả kết quả'];
    }

    /**
     * Đóng phòng ConfBridge: ngắt mọi thành viên còn lại (khách, Supervisor) khi Agent cuối đã rời
     */
    public static function kickAllFromConfbridge($roomId, $connectorServer = null): void
    {
        $roomId = trim((string) $roomId);
        if ($roomId === '') {
            return;
        }
        self::executeAmiSocketRaw(AmiAction::make('ConfbridgeKick', ['Conference' => $roomId, 'Channel' => 'all']), $connectorServer, null, 3);
        \Log::info("[kickAllFromConfbridge] Đóng phòng {$roomId}: Agent cuối đã rời");
    }

    /**
     * Kiểm tra và giải phóng khách hàng nếu trong phòng ConfBridge không còn bất kỳ Agent nào
     * (Chống để khách hàng bị mắc kẹt lại một mình trong phòng hội nghị)
     *
     * @param  string  $roomId
     * @param  string|null  $connectorServer
     * @return array
     */
    public static function clearConfbridgeIfNoAgentsLeft($roomId, $connectorServer = null)
    {
        $status = self::getConfbridgeMembers($roomId, $connectorServer);
        if (! $status['success']) {
            return ['cleared' => false, 'error' => $status['error']];
        }

        // Nếu số agent bằng 0 mà vẫn còn thành viên (khách hàng hoặc trunk)
        if (count($status['agents']) === 0 && count($status['members']) > 0) {
            \Log::warning("[clearConfbridgeIfNoAgentsLeft] Phòng {$roomId} không còn agent nào nhưng còn ".count($status['members']).' thành viên. Tiến hành giải phóng để khách không bị kẹt!');

            // Kick từng thành viên còn sót lại hoặc dùng Channel: all
            self::executeAmiSocketRaw(AmiAction::make('ConfbridgeKick', ['Conference' => $roomId, 'Channel' => 'all']), $connectorServer, null, 3);

            return ['cleared' => true, 'kicked_count' => count($status['members'])];
        }

        return ['cleared' => false, 'remaining_agents' => count($status['agents'])];
    }
}
