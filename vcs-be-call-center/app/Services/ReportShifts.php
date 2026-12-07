<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Ca trực của tenant (bảng cti_report_shifts), quản trị trên tab "Máy nhánh & Phân quyền" > "Ca trực".
 * Các ca phủ kín 24 giờ, không chồng nhau: mỗi thời điểm thuộc đúng một ca.
 * Ca qua đêm (giờ kết thúc <= giờ bắt đầu, vd. 23:00 -> 07:00) thuộc ngày bắt đầu ca.
 */
final class ReportShifts
{
    const TABLE = 'cti_report_shifts';

    const MAX_SHIFTS = 6;

    const MAX_NAME_LENGTH = 64;

    const DAY_SECONDS = 86400;

    /**
     * Ca trực của tenant theo thứ tự
     *
     * @param  int  $tenantId
     * @return array [['order', 'name', 'start', 'end', 'start_sec', 'end_sec'], ...]
     */
    public static function load($tenantId)
    {
        $rows = DB::table(self::TABLE)->where('tenant_id', $tenantId)->orderBy('shift_order')
            ->get(['shift_order', 'shift_name', 'start_time', 'end_time']);
        $shifts = [];
        foreach ($rows as $row) {
            $start = self::parseClock((string) $row->start_time);
            $end = self::parseClock((string) $row->end_time);
            if ($start === null || $end === null) {
                continue;
            }
            $shifts[] = self::make((int) $row->shift_order, (string) $row->shift_name, $start, $end);
        }

        return $shifts;
    }

    /**
     * Kiểm tra danh sách ca gửi lên từ màn hình quản trị
     *
     * @param  mixed  $input  [{shift_name, start_time, end_time}, ...]
     * @return array [shifts|null, thông báo lỗi|null]
     */
    public static function validate($input)
    {
        if (! is_array($input) || count($input) === 0 || count($input) > self::MAX_SHIFTS) {
            return [null, 'Cần từ 1 đến '.self::MAX_SHIFTS.' ca trực'];
        }
        $shifts = [];
        foreach (array_values($input) as $idx => $item) {
            $label = 'Ca thứ '.($idx + 1);
            if (! is_array($item)) {
                return [null, "{$label}: dữ liệu không hợp lệ"];
            }
            $name = trim(preg_replace('/\s+/u', ' ', (string) ($item['shift_name'] ?? '')));
            if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
                return [null, "{$label}: tên ca bắt buộc, tối đa ".self::MAX_NAME_LENGTH.' ký tự'];
            }
            $start = self::parseClock(trim((string) ($item['start_time'] ?? '')));
            $end = self::parseClock(trim((string) ($item['end_time'] ?? '')));
            if ($start === null || $end === null) {
                return [null, "{$name}: giờ phải có dạng HH:MM"];
            }
            if ($start === $end) {
                return [null, "{$name}: giờ bắt đầu trùng giờ kết thúc"];
            }
            $shifts[] = self::make($idx + 1, $name, $start, $end);
        }
        $coverageError = self::coverageError($shifts);

        return $coverageError === null ? [$shifts, null] : [null, $coverageError];
    }

    /**
     * Ca và ngày của ca chứa thời điểm $ts
     *
     * @return array|null ['order', 'date' (Y-m-d)]
     */
    public static function locate(array $shifts, $ts)
    {
        $dayTs = strtotime(date('Y-m-d', $ts).' 00:00:00');
        $sec = $ts - $dayTs;
        foreach ($shifts as $shift) {
            if ($shift['end_sec'] > $shift['start_sec']) {
                if ($sec >= $shift['start_sec'] && $sec < $shift['end_sec']) {
                    return ['order' => $shift['order'], 'date' => date('Y-m-d', $dayTs)];
                }

                continue;
            }
            if ($sec >= $shift['start_sec']) {
                return ['order' => $shift['order'], 'date' => date('Y-m-d', $dayTs)];
            }
            if ($sec < $shift['end_sec']) {
                return ['order' => $shift['order'], 'date' => date('Y-m-d', strtotime('-1 day', $dayTs))];
            }
        }

        return null;
    }

    /**
     * Số giây ca qua đêm kéo sang ngày hôm sau (để đọc thêm dữ liệu sau ngày cuối kỳ); 0 khi không có ca qua đêm
     */
    public static function overnightTailSeconds(array $shifts)
    {
        $tail = 0;
        foreach ($shifts as $shift) {
            if ($shift['end_sec'] <= $shift['start_sec']) {
                $tail = max($tail, $shift['end_sec']);
            }
        }

        return $tail;
    }

    /** Ca theo thứ tự, null khi không có */
    public static function find(array $shifts, $order)
    {
        foreach ($shifts as $shift) {
            if ($shift['order'] === (int) $order) {
                return $shift;
            }
        }

        return null;
    }

    /** Dữ liệu ca trả về giao diện */
    public static function present(array $shifts)
    {
        return array_map(function ($shift) {
            return ['order' => $shift['order'], 'name' => $shift['name'], 'start_time' => $shift['start'], 'end_time' => $shift['end']];
        }, $shifts);
    }

    /**
     * Ghi đè toàn bộ ca của tenant
     *
     * @param  int  $tenantId
     * @param  array  $shifts  kết quả validate()
     * @param  string  $updatedBy  fd_userId
     */
    public static function replace($tenantId, array $shifts, $updatedBy)
    {
        DB::transaction(function () use ($tenantId, $shifts, $updatedBy) {
            DB::table(self::TABLE)->where('tenant_id', $tenantId)->delete();
            $now = date('Y-m-d H:i:s');
            foreach ($shifts as $shift) {
                DB::table(self::TABLE)->insert([
                    'tenant_id' => $tenantId,
                    'shift_order' => $shift['order'],
                    'shift_name' => $shift['name'],
                    'start_time' => $shift['start'],
                    'end_time' => $shift['end'],
                    'updated_by' => $updatedBy,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    private static function make($order, $name, $startSec, $endSec)
    {
        return [
            'order' => $order,
            'name' => $name,
            'start' => self::clock($startSec),
            'end' => self::clock($endSec),
            'start_sec' => $startSec,
            'end_sec' => $endSec,
        ];
    }

    /**
     * Các ca phải phủ kín 24 giờ và không chồng nhau (tính theo phút trong ngày)
     */
    private static function coverageError(array $shifts)
    {
        $owner = array_fill(0, self::DAY_SECONDS / 60, null);
        foreach ($shifts as $shift) {
            $length = ($shift['end_sec'] - $shift['start_sec'] + self::DAY_SECONDS) % self::DAY_SECONDS;
            $first = intdiv($shift['start_sec'], 60);
            for ($i = 0; $i < intdiv($length, 60); $i++) {
                $minute = ($first + $i) % count($owner);
                if ($owner[$minute] !== null) {
                    return "{$shift['name']} chồng giờ với {$owner[$minute]} (từ ".self::clock($minute * 60).')';
                }
                $owner[$minute] = $shift['name'];
            }
        }
        $gap = array_search(null, $owner, true);

        return $gap === false ? null : 'Các ca chưa phủ kín 24 giờ: chưa có ca nào chứa '.self::clock($gap * 60);
    }

    private static function parseClock($value)
    {
        if (! preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:00)?$/', $value, $m)) {
            return null;
        }

        return (int) $m[1] * 3600 + (int) $m[2] * 60;
    }

    private static function clock($sec)
    {
        return sprintf('%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60));
    }
}
