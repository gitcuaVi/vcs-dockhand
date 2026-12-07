<?php

namespace App\Services;

/**
 * Service chuyên trách tổng hợp các CDR leg raw thành các phiên cuộc gọi nghiệp vụ (Call Session).
 * Thuần túy xử lý dữ liệu trong bộ nhớ (In-memory data processing), không truy vấn CSDL hay API ngoài.
 */
class WorkforceCallSessionAggregator
{
    /** Ngữ cảnh FreePBX cúp máy ngay (số trong blacklist) */
    const BLOCKED_CALL_CONTEXT = 'app-blackhole';

    /**
     * Tổng hợp danh sách CDR raw legs thành các phiên cuộc gọi nghiệp vụ.
     *
     * @param  iterable  $cdrRows  Danh sách bản ghi CDR trong khoảng thời gian
     * @param  array  $validExtensions  Danh sách extension hợp lệ lấy động từ hệ thống
     * @return array Danh sách các phiên cuộc gọi đã tổng hợp
     */
    public function aggregate($cdrRows, array $validExtensions = []): array
    {
        $validExtMap = [];
        foreach ($validExtensions as $ext) {
            $e = trim((string) $ext);
            if ($e !== '') {
                $validExtMap[$e] = true;
            }
        }

        // 1. Phân loại và gom nhóm các leg theo Session Key (loại bỏ CDR spy)
        $groupedLegs = [];
        foreach ($cdrRows as $c) {
            if ($this->isSpyCdr($c)) {
                continue;
            }

            $src = trim((string) ($c->src ?? ''));
            $dst = trim((string) ($c->dst ?? ''));
            $cleanSrc = preg_replace('/\D/', '', $src);
            $uid = trim((string) ($c->uniqueid ?? ''));
            $lid = trim((string) (($c->linkedid ?? '') ?: $uid));

            // Xác định số khách hàng (clientPhone). Chặng Agent quay số ngoài có src là hotline (0287...) nên nhận theo kênh thiết bị:
            // nếu không, chặng gọi ra gom theo số hotline còn chặng chuyển tiếp cho Agent khác gom theo số khách -> tách thành 2 phiên
            $isExternalDst = $this->isExternalNumber($dst);
            $isOutboundLeg = ($this->isAgentDeviceChannel((string) ($c->channel ?? '')) || strlen($cleanSrc) <= 4) && $isExternalDst;
            $clientPhone = $isOutboundLeg ? $dst : $src;

            // Khóa phiên: ưu tiên linkedid + clientPhone tương tự History, fallback uniqueid
            $sessionKey = ($lid && $lid !== '0') ? "{$lid}_{$clientPhone}" : $uid;
            if (empty($sessionKey)) {
                $sessionKey = $uid ?: uniqid('session_', true);
            }

            $groupedLegs[$sessionKey][] = $c;
        }

        // 2. Tổng hợp trạng thái toàn diện cho từng phiên cuộc gọi
        $sessions = [];
        foreach ($groupedLegs as $sKey => $legs) {
            // Sắp xếp các leg theo thời gian tăng dần
            usort($legs, function ($a, $b) {
                return strcmp((string) ($a->calldate ?? ''), (string) ($b->calldate ?? ''));
            });

            // 2.1. Xác định chiều gọi chuẩn xác của toàn phiên (không bị leg phụ ghi đè)
            $direction = 'inbound';
            $hasInboundLeg = false;
            $hasOutboundLeg = false;
            $hasAgentDialOut = false;
            $isBlockedOnly = true;

            foreach ($legs as $leg) {
                $src = trim((string) ($leg->src ?? ''));
                $dst = trim((string) ($leg->dst ?? ''));
                $cleanSrc = preg_replace('/\D/', '', $src);
                $isExternalDst = $this->isExternalNumber($dst);

                if (strcasecmp(trim((string) ($leg->dcontext ?? '')), self::BLOCKED_CALL_CONTEXT) !== 0) {
                    $isBlockedOnly = false;
                }

                // Gọi ra: chặng bắt đầu từ thiết bị máy nhánh và quay số ngoài. Số hiện (src) có thể là hotline 0xxx
                // nên không dựa vào src, nếu không cuộc gọi ra bị hiểu nhầm là cuộc gọi vào (và thành cuộc nhỡ)
                if ($this->isAgentDeviceChannel((string) ($leg->channel ?? '')) && $isExternalDst) {
                    $hasAgentDialOut = true;

                    continue;
                }
                if (strlen($cleanSrc) >= 9 || str_starts_with($src, '0')) {
                    $hasInboundLeg = true;
                } elseif (strlen($cleanSrc) <= 4 && $isExternalDst) {
                    $hasOutboundLeg = true;
                }
            }

            // Phiên có chặng Agent quay số khách là cuộc gọi ra, kể cả khi sau đó chuyển cho Agent khác
            // (chặng chuyển tiếp mang số khách ở src, giống cuộc gọi vào)
            if ($hasAgentDialOut) {
                $direction = 'outbound';
            } elseif ($hasInboundLeg) {
                $direction = 'inbound';
            } elseif ($hasOutboundLeg) {
                $direction = 'outbound';
            } else {
                $direction = 'internal';
            }

            // 2.2. Phân tích trạng thái đàm thoại và agent tham gia phiên
            $earliestDate = (string) ($legs[0]->calldate ?? '');
            $hasAgentAnswered = false;
            $sessionAgents = [];

            foreach ($legs as $leg) {
                $calldate = (string) ($leg->calldate ?? '');
                if (empty($earliestDate) && ! empty($calldate)) {
                    $earliestDate = $calldate;
                }

                $disp = strtoupper(trim((string) ($leg->disposition ?? '')));
                $billsec = (int) ($leg->billsec ?? 0);

                // Thu thập các agent hợp lệ tham gia trong leg
                $legAgents = $this->extractAgentsFromLeg($leg, $validExtMap);
                foreach ($legAgents as $aExt) {
                    $sessionAgents[$aExt] = true;
                }

                if ($direction === 'inbound') {
                    // Với cuộc gọi vào: Chỉ coi là thành công khi có Agent thực sự trả lời đàm thoại (billsec > 0 và ANSWERED)
                    // Loại trừ leg Trunk/IVR tự answer để phát nhạc chờ
                    if (! empty($legAgents) && $disp === 'ANSWERED' && $billsec > 0) {
                        $hasAgentAnswered = true;
                    }
                } else {
                    // Với cuộc gọi ra hoặc nội bộ: Có leg ANSWERED với billsec > 0 là thành công
                    if ($disp === 'ANSWERED' && $billsec > 0) {
                        $hasAgentAnswered = true;
                    }
                }
            }

            // Trạng thái thành công / nhỡ của toàn phiên
            $isAnswered = $hasAgentAnswered;
            // Cuộc gọi nhỡ: Là cuộc gọi vào (inbound) mà toàn bộ phiên không có Agent nào nhấc máy trả lời
            // Cuộc gọi ra không trả lời không được tính thành cuộc gọi nhỡ
            // Số trong blacklist bị tổng đài cúp ngay (chưa đổ chuông Agent nào) cũng không phải cuộc nhỡ
            $isMissed = ($direction === 'inbound' && ! $hasAgentAnswered && ! $isBlockedOnly);

            $sessions[] = [
                'session_key' => $sKey,
                'start_time' => $earliestDate ?: date('Y-m-d H:i:s'),
                'direction' => $direction,
                'is_answered' => $isAnswered,
                'is_missed' => $isMissed,
                // Khóa mảng dạng số bị PHP đổi thành int: trả chuỗi để so khớp chặt với máy nhánh lọc (in_array strict)
                'agents' => array_map('strval', array_keys($sessionAgents)),
            ];
        }

        return $sessions;
    }

    /**
     * Nhận diện CDR giám sát Supervisor (ChanSpy, ExtenSpy, INVITE_SPY, INVITE_SWP)
     */
    private function isSpyCdr($c): bool
    {
        $lastApp = strtolower(trim((string) ($c->lastapp ?? '')));
        if ($lastApp === 'chanspy' || $lastApp === 'extenspy') {
            return true;
        }

        $dcontext = strtoupper(trim((string) ($c->dcontext ?? '')));
        if (str_contains($dcontext, 'INVITE_SPY') || str_contains($dcontext, 'INVITE_SWP')) {
            return true;
        }

        return false;
    }

    /**
     * Số ngoài (di động / cố định / hotline): từ 9 chữ số hoặc bắt đầu bằng 0
     */
    private function isExternalNumber(string $number): bool
    {
        $number = trim($number);

        return strlen((string) preg_replace('/\D/', '', $number)) >= 9 || str_starts_with($number, '0');
    }

    /**
     * Kênh thiết bị của máy nhánh (PJSIP/2001-0000a1), không phải trunk (PJSIP/FPT_Trunk-...) hay Local
     */
    private function isAgentDeviceChannel(string $channel): bool
    {
        return preg_match('/^(?:PJSIP|SIP)\/([1-9]\d{2,4})-/i', trim($channel)) === 1;
    }

    /**
     * Kiểm tra extension máy nhánh nội bộ hợp lệ
     */
    private function isValidLocalExt($ext): bool
    {
        if (empty($ext) || $ext === 's') {
            return false;
        }
        $clean = preg_replace('/\D/', '', (string) $ext);

        return strlen($clean) >= 3 && strlen($clean) <= 5 && ! str_starts_with($clean, '0');
    }

    /**
     * Trích xuất các extension hợp lệ của hệ thống tham gia từ 1 leg CDR
     */
    private function extractAgentsFromLeg($c, array $validExtMap): array
    {
        $found = [];
        $candidates = [];

        $dst = trim((string) ($c->dst ?? ''));
        $src = trim((string) ($c->src ?? ''));
        $ch = (string) ($c->channel ?? '');
        $dstCh = (string) ($c->dstchannel ?? '');

        if ($dst !== '' && $dst !== 's') {
            $candidates[] = $dst;
        }
        if ($src !== '' && $src !== 's') {
            $candidates[] = $src;
        }

        if (preg_match('/(?:PJSIP|SIP|Local)\/(\d{3,6})/i', $ch, $m)) {
            $candidates[] = $m[1];
        }
        if (preg_match('/(?:PJSIP|SIP|Local)\/(\d{3,6})/i', $dstCh, $m)) {
            $candidates[] = $m[1];
        }

        foreach ($candidates as $cand) {
            $candStr = (string) $cand;
            if (isset($validExtMap[$candStr])) {
                $found[$candStr] = true;
            }
        }

        return array_keys($found);
    }
}
