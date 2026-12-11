<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Tra Agent đang dùng một máy nhánh tại một thời điểm, theo phiên Hotdesk trong agent_status_logs
 * (một máy nhánh có thể do nhiều Agent dùng ở các thời điểm khác nhau).
 * Tên ưu tiên lấy theo freshdesk_config.fd_name của Agent, giống báo cáo hiệu suất.
 */
final class HotdeskAgentResolver
{
    /** @var array [ext => [['start' => ts, 'end' => ts, 'fd_user_id' => string, 'agent_name' => string], ...]] */
    private $sessionsByExt = [];

    /** @var array [fd_user_id => fd_name] */
    private $namesById;

    /**
     * @param  int  $tenantId
     * @param  string  $start  Y-m-d H:i:s
     * @param  string  $end  Y-m-d H:i:s
     * @param  array  $namesById  [fd_user_id => tên Freshdesk]
     */
    public function __construct($tenantId, $start, $end, array $namesById)
    {
        $this->namesById = $namesById;
        $nowTs = time();
        $rows = DB::table('agent_status_logs')
            ->where('tenant_id', $tenantId)
            // OFFLINE chỉ là mốc kết thúc phiên (giống CallReportService), không tính là đang dùng máy nhánh
            ->where('status', '<>', 'OFFLINE')
            ->where('started_at', '<=', $end)
            ->where(function ($q) use ($start) {
                $q->whereNull('ended_at')->orWhere('ended_at', '>=', $start);
            })
            ->get(['extension', 'hotdesk_session_key', 'fd_user_id', 'agent_name', 'started_at', 'ended_at']);

        $sessions = [];
        foreach ($rows as $row) {
            $ext = trim((string) $row->extension);
            if ($ext === '') {
                continue;
            }
            $startTs = strtotime($row->started_at);
            $endTs = $row->ended_at === null ? $nowTs : strtotime($row->ended_at);
            $key = $ext.'|'.$row->hotdesk_session_key;
            if (! isset($sessions[$key])) {
                $sessions[$key] = ['ext' => $ext, 'start' => $startTs, 'end' => $endTs, 'fd_user_id' => (string) $row->fd_user_id, 'agent_name' => (string) $row->agent_name];
            }
            $sessions[$key]['start'] = min($sessions[$key]['start'], $startTs);
            $sessions[$key]['end'] = max($sessions[$key]['end'], $endTs);
        }
        foreach ($sessions as $session) {
            $this->sessionsByExt[$session['ext']][] = $session;
        }
    }

    /**
     * Tên Agent dùng máy nhánh $ext tại thời điểm $ts; không có phiên Hotdesk nào khớp trả null
     *
     * @param  string  $ext
     * @param  int  $ts
     * @return string|null
     */
    public function nameAt($ext, $ts)
    {
        $session = $this->sessionAt($ext, $ts);
        if ($session === null) {
            return null;
        }
        $fdName = isset($this->namesById[$session['fd_user_id']]) ? trim((string) $this->namesById[$session['fd_user_id']]) : '';

        return $fdName !== '' ? $fdName : ($session['agent_name'] !== '' ? $session['agent_name'] : null);
    }

    /**
     * fd_user_id của Agent dùng máy nhánh $ext tại thời điểm $ts; không có phiên Hotdesk nào khớp trả null
     *
     * @param  string  $ext
     * @param  int  $ts
     * @return string|null
     */
    public function idAt($ext, $ts)
    {
        $session = $this->sessionAt($ext, $ts);

        return ($session !== null && (string) $session['fd_user_id'] !== '') ? (string) $session['fd_user_id'] : null;
    }

    /**
     * Các máy nhánh mà Agent $fdUserId đã dùng (có phiên Hotdesk) trong khoảng nạp của resolver
     *
     * @return array<int, string>
     */
    public function extensionsOf($fdUserId)
    {
        $extensions = [];
        foreach ($this->sessionsByExt as $ext => $sessions) {
            foreach ($sessions as $session) {
                if ((string) $session['fd_user_id'] === (string) $fdUserId) {
                    $extensions[] = (string) $ext;
                    break;
                }
            }
        }

        return $extensions;
    }

    /**
     * Phiên Hotdesk đang dùng máy nhánh $ext tại thời điểm $ts
     *
     * @return array|null
     */
    private function sessionAt($ext, $ts)
    {
        $ext = trim((string) $ext);
        if ($ext === '' || ! isset($this->sessionsByExt[$ext])) {
            return null;
        }
        foreach ($this->sessionsByExt[$ext] as $session) {
            if ($ts >= $session['start'] && $ts <= $session['end']) {
                return $session;
            }
        }

        return null;
    }
}
