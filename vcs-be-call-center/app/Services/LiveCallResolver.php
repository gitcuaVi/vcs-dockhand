<?php

namespace App\Services;

use App\Services\Ami\AmiAction;
use Illuminate\Support\Facades\Log;

/**
 * Tra mã cuộc gọi thật (Linkedid) của cuộc gọi đang diễn ra trên tổng đài qua AMI CoreShowChannels.
 *
 * Dùng cho cuộc gọi ra từ Softphone WebRTC: CTI Gateway không gửi sự kiện cho cuộc gọi ra
 * và bản tin SIP không mang mã Asterisk, nên trình duyệt chỉ có mã tạm "out-...".
 * Chỉ đọc kênh, không ghi dữ liệu.
 */
class LiveCallResolver
{
    const PHONE_MATCH_DIGITS = 9;

    const AMI_TIMEOUT_SECONDS = 4;

    const STATUS_RESOLVED = 'resolved';

    const STATUS_NOT_FOUND = 'not_found';

    const STATUS_AMBIGUOUS = 'ambiguous';

    const STATUS_AMI_ERROR = 'ami_error';

    /**
     * @param  string  $extension  máy nhánh của Agent
     * @param  string  $customerPhone  số khách hàng
     * @param  string|null  $connectorServer
     * @return array{status: string, message: string, linkedid?: string, uniqueid?: string, channel?: string}
     */
    public static function resolve($extension, $customerPhone, $connectorServer = null)
    {
        $payload = AmiAction::make('CoreShowChannels', ['ActionID' => 'live_call_'.$extension]);
        $res = AsteriskAmiService::executeAmiSocketRaw($payload, $connectorServer, 'CoreShowChannelsComplete', self::AMI_TIMEOUT_SECONDS);

        if (empty($res['success'])) {
            Log::warning('[LiveCallResolver] Không đọc được danh sách kênh: '.($res['error'] ?? 'không rõ nguyên nhân'));

            return [
                'status' => self::STATUS_AMI_ERROR,
                'message' => 'Không đọc được danh sách kênh từ tổng đài. Vui lòng thử lại.',
            ];
        }

        return self::pickChannel($res['blocks'] ?? [], $extension, $customerPhone);
    }

    /**
     * Chọn đúng kênh của Agent đang nói chuyện với khách: kênh PJSIP/{máy nhánh}- đang Up,
     * đã nối Bridge và có số quay (Exten) hoặc số đầu bên kia (ConnectedLineNum) khớp số khách.
     *
     * @param  array  $blocks  các khối sự kiện CoreShowChannel
     * @param  string  $extension
     * @param  string  $customerPhone
     * @return array
     */
    public static function pickChannel(array $blocks, $extension, $customerPhone)
    {
        $channelPrefix = 'PJSIP/'.$extension.'-';
        $phoneTail = self::phoneTail($customerPhone);
        if ($phoneTail === '') {
            return [
                'status' => self::STATUS_NOT_FOUND,
                'message' => "Số khách hàng {$customerPhone} không đủ ".self::PHONE_MATCH_DIGITS.' chữ số để đối chiếu',
            ];
        }

        $matches = array_values(array_filter($blocks, function ($blk) use ($channelPrefix, $phoneTail) {
            if (strcasecmp($blk['Event'] ?? '', 'CoreShowChannel') !== 0) {
                return false;
            }
            if (strpos($blk['Channel'] ?? '', $channelPrefix) !== 0) {
                return false;
            }
            if (strcasecmp($blk['ChannelStateDesc'] ?? '', 'Up') !== 0 || empty($blk['BridgeId'])) {
                return false;
            }

            return self::phoneTail($blk['Exten'] ?? '') === $phoneTail
                || self::phoneTail($blk['ConnectedLineNum'] ?? '') === $phoneTail;
        }));

        if (count($matches) === 0) {
            return [
                'status' => self::STATUS_NOT_FOUND,
                'message' => "Tổng đài chưa có cuộc gọi đang nói chuyện giữa máy nhánh {$extension} và số {$customerPhone}",
            ];
        }
        if (count($matches) > 1) {
            return [
                'status' => self::STATUS_AMBIGUOUS,
                'message' => "Máy nhánh {$extension} có ".count($matches)." cuộc gọi đang nói chuyện với số {$customerPhone}, không xác định được cuộc gọi",
            ];
        }

        $channel = $matches[0];
        $linkedId = trim((string) ($channel['Linkedid'] ?? ''));
        if (! preg_match('/^[0-9]{1,20}\.[0-9]{1,10}$/', $linkedId)) {
            return [
                'status' => self::STATUS_NOT_FOUND,
                'message' => "Kênh {$channel['Channel']} không có Linkedid hợp lệ",
            ];
        }

        return [
            'status' => self::STATUS_RESOLVED,
            'message' => 'Đã xác định mã cuộc gọi trên tổng đài',
            'linkedid' => $linkedId,
            'uniqueid' => trim((string) ($channel['Uniqueid'] ?? '')),
            'channel' => (string) $channel['Channel'],
        ];
    }

    /**
     * Mã cuộc gọi thật (Linkedid) của cuộc gọi đang nói chuyện của một máy nhánh, không cần số khách.
     * Dùng khi mời hội nghị: Softphone chỉ có mã chặng, có thể là chặng đổ chuông của máy khác trong hàng đợi.
     *
     * @param  string  $extension  máy nhánh của Agent
     * @param  string|null  $connectorServer
     * @return array{status: string, message: string, linkedid?: string, uniqueid?: string, channel?: string}
     */
    public static function resolveByExtension($extension, $connectorServer = null)
    {
        $payload = AmiAction::make('CoreShowChannels', ['ActionID' => 'live_ext_'.$extension]);
        $res = AsteriskAmiService::executeAmiSocketRaw($payload, $connectorServer, 'CoreShowChannelsComplete', self::AMI_TIMEOUT_SECONDS);

        if (empty($res['success'])) {
            Log::warning('[LiveCallResolver] Không đọc được danh sách kênh: '.($res['error'] ?? 'không rõ nguyên nhân'));

            return [
                'status' => self::STATUS_AMI_ERROR,
                'message' => 'Không đọc được danh sách kênh từ tổng đài. Vui lòng thử lại.',
            ];
        }

        return self::pickChannelByExtension($res['blocks'] ?? [], $extension);
    }

    /**
     * Các kênh PJSIP/{máy nhánh}- đang Up cùng một Linkedid -> mã cuộc gọi; nhiều Linkedid khác nhau -> không xác định
     *
     * @param  array  $blocks  các khối sự kiện CoreShowChannel
     * @param  string  $extension
     * @return array
     */
    public static function pickChannelByExtension(array $blocks, $extension)
    {
        $channelPrefix = 'PJSIP/'.$extension.'-';
        $matches = array_values(array_filter($blocks, function ($blk) use ($channelPrefix) {
            return strcasecmp($blk['Event'] ?? '', 'CoreShowChannel') === 0
                && strpos($blk['Channel'] ?? '', $channelPrefix) === 0
                && strcasecmp($blk['ChannelStateDesc'] ?? '', 'Up') === 0;
        }));

        $linkedIds = [];
        foreach ($matches as $blk) {
            $linkedId = trim((string) ($blk['Linkedid'] ?? ''));
            if (preg_match('/^[0-9]{1,20}\.[0-9]{1,10}$/', $linkedId)) {
                $linkedIds[$linkedId] = $blk;
            }
        }

        if (count($linkedIds) === 0) {
            return [
                'status' => self::STATUS_NOT_FOUND,
                'message' => "Máy nhánh {$extension} chưa có cuộc gọi đang nói chuyện trên tổng đài",
            ];
        }
        if (count($linkedIds) > 1) {
            return [
                'status' => self::STATUS_AMBIGUOUS,
                'message' => "Máy nhánh {$extension} có ".count($linkedIds).' cuộc gọi đang nói chuyện, không xác định được cuộc gọi',
            ];
        }

        $linkedId = (string) array_key_first($linkedIds);
        $channel = $linkedIds[$linkedId];

        return [
            'status' => self::STATUS_RESOLVED,
            'message' => 'Đã xác định mã cuộc gọi trên tổng đài',
            'linkedid' => $linkedId,
            'uniqueid' => trim((string) ($channel['Uniqueid'] ?? '')),
            'channel' => (string) $channel['Channel'],
        ];
    }

    /**
     * 9 số cuối của số điện thoại (bỏ ký tự không phải số) để so khớp các định dạng 0xxx / 84xxx / +84xxx
     *
     * @param  string  $phone
     * @return string chuỗi rỗng khi không đủ số
     */
    private static function phoneTail($phone)
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if (strlen($digits) < self::PHONE_MATCH_DIGITS) {
            return '';
        }

        return substr($digits, -self::PHONE_MATCH_DIGITS);
    }
}
