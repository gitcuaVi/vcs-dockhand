<?php

namespace App\Services;

/**
 * Kỳ báo cáo theo ngày (from, to) kèm khung giờ tùy chọn (time_from, time_to dạng HH:MM) lặp lại mỗi ngày trong kỳ.
 * - Không có khung giờ: cả ngày, hành vi giữ nguyên như trước (from 00:00:00 -> to 23:59:59).
 * - Khung giờ [time_from, time_to): time_to <= time_from là khung qua đêm, thuộc ngày bắt đầu
 *   (vd. 23:00 -> 07:00 của ngày 18 là 18/11 23:00 -> 19/11 07:00; 15:00 -> 00:00 là đến hết ngày).
 */
final class ReportTimeWindow
{
    const DAY_SECONDS = 86400;

    private $dayStartTs;

    private $dayEndTs;

    private $startSec;

    private $endSec;

    private function __construct($dayStartTs, $dayEndTs, $startSec, $endSec)
    {
        $this->dayStartTs = $dayStartTs;
        $this->dayEndTs = $dayEndTs;
        $this->startSec = $startSec;
        $this->endSec = $endSec;
    }

    /**
     * @param  string  $from  Y-m-d
     * @param  string  $to  Y-m-d
     * @param  string  $timeFrom  HH:MM hoặc rỗng
     * @param  string  $timeTo  HH:MM hoặc rỗng
     * @return self
     *
     * @throws \InvalidArgumentException thông báo hiển thị được cho người dùng
     */
    public static function parse($from, $to, $timeFrom, $timeTo)
    {
        $from = trim((string) $from);
        $to = trim((string) $to);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            throw new \InvalidArgumentException('Kỳ báo cáo không hợp lệ: thiếu hoặc sai định dạng ngày');
        }
        $dayStartTs = strtotime($from.' 00:00:00');
        $dayEndTs = strtotime($to.' 23:59:59');
        if ($dayStartTs === false || $dayEndTs === false || $dayEndTs < $dayStartTs) {
            throw new \InvalidArgumentException('Kỳ báo cáo không hợp lệ: ngày bắt đầu lớn hơn ngày kết thúc');
        }

        $timeFrom = trim((string) $timeFrom);
        $timeTo = trim((string) $timeTo);
        if ($timeFrom === '' && $timeTo === '') {
            return new self($dayStartTs, $dayEndTs, null, null);
        }
        if ($timeFrom === '' || $timeTo === '') {
            throw new \InvalidArgumentException('Khung giờ không hợp lệ: cần nhập đủ giờ bắt đầu và giờ kết thúc');
        }
        $startSec = self::parseClock($timeFrom);
        $endSec = self::parseClock($timeTo);
        if ($startSec === null || $endSec === null) {
            throw new \InvalidArgumentException('Khung giờ không hợp lệ: giờ phải có dạng HH:MM');
        }
        if ($startSec === $endSec) {
            throw new \InvalidArgumentException('Khung giờ không hợp lệ: giờ bắt đầu trùng giờ kết thúc');
        }

        return new self($dayStartTs, $dayEndTs, $startSec, $endSec);
    }

    private static function parseClock($value)
    {
        if (! preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value, $m)) {
            return null;
        }

        return (int) $m[1] * 3600 + (int) $m[2] * 60;
    }

    public function hasWindow()
    {
        return $this->startSec !== null;
    }

    private function isOvernight()
    {
        return $this->hasWindow() && $this->endSec <= $this->startSec;
    }

    /** Mốc 00:00:00 của ngày bắt đầu kỳ */
    public function dayStartTs()
    {
        return $this->dayStartTs;
    }

    /** Mốc 23:59:59 của ngày kết thúc kỳ */
    public function dayEndTs()
    {
        return $this->dayEndTs;
    }

    /** Mốc đầu khoảng cần đọc dữ liệu (luôn từ 00:00 ngày đầu để dùng chung cache với kỳ cả ngày) */
    public function fetchStartTs()
    {
        return $this->dayStartTs;
    }

    /** Mốc bắt đầu khung giờ của ngày đầu kỳ (dùng cho truy vấn SQL kèm sqlClockCondition) */
    public function windowStartTs()
    {
        return $this->hasWindow() ? $this->dayStartTs + $this->startSec : $this->dayStartTs;
    }

    /** Mốc cuối khoảng cần đọc dữ liệu: khung qua đêm của ngày cuối kéo sang sáng hôm sau */
    public function fetchEndTs()
    {
        if (! $this->isOvernight()) {
            return $this->dayEndTs;
        }

        return $this->dayEndTs + 1 + $this->endSec - 1;
    }

    /** @return string HH:MM - HH:MM, rỗng khi không có khung giờ */
    public function label()
    {
        if (! $this->hasWindow()) {
            return '';
        }

        return sprintf('%s - %s', self::clock($this->startSec), self::clock($this->endSec));
    }

    private static function clock($sec)
    {
        return sprintf('%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60));
    }

    private static function secOfDay($ts)
    {
        return $ts - strtotime(date('Y-m-d', $ts).' 00:00:00');
    }

    /**
     * Ngày của ca chứa thời điểm $ts (phần sau nửa đêm của khung qua đêm thuộc ngày hôm trước)
     *
     * @return string Y-m-d
     */
    public function shiftDate($ts)
    {
        if ($this->isOvernight() && self::secOfDay($ts) < $this->endSec) {
            return date('Y-m-d', strtotime('-1 day', strtotime(date('Y-m-d', $ts))));
        }

        return date('Y-m-d', $ts);
    }

    /** Thời điểm $ts thuộc khung giờ của một ngày trong kỳ */
    public function contains($ts)
    {
        if (! $this->hasWindow()) {
            return true;
        }
        $sec = self::secOfDay($ts);
        $inClock = $this->isOvernight()
            ? ($sec >= $this->startSec || $sec < $this->endSec)
            : ($sec >= $this->startSec && $sec < $this->endSec);
        if (! $inClock) {
            return false;
        }
        $shiftTs = strtotime($this->shiftDate($ts));

        return $shiftTs >= $this->dayStartTs && $shiftTs <= $this->dayEndTs;
    }

    /**
     * Các khoảng [bắt đầu, kết thúc) tính giờ: mỗi ngày một khung; không có khung giờ thì là cả kỳ (đến 23:59:59 như trước)
     *
     * @param  string|null  $date  Y-m-d: chỉ lấy khoảng của ngày này
     * @return array [[startTs, endTs], ...]
     */
    public function segments($date = null)
    {
        if (! $this->hasWindow()) {
            if ($date === null) {
                return [[$this->dayStartTs, $this->dayEndTs]];
            }
            $dayTs = strtotime($date.' 00:00:00');

            return [[max($dayTs, $this->dayStartTs), min($dayTs + self::DAY_SECONDS - 1, $this->dayEndTs)]];
        }
        $segments = [];
        foreach ($this->dates() as $day) {
            if ($date !== null && $day !== $date) {
                continue;
            }
            $dayTs = strtotime($day.' 00:00:00');
            $endOffset = $this->isOvernight() ? self::DAY_SECONDS + $this->endSec : $this->endSec;
            $segments[] = [strtotime('+'.$this->startSec.' seconds', $dayTs), strtotime('+'.$endOffset.' seconds', $dayTs)];
        }

        return $segments;
    }

    /** @return string[] Các ngày Y-m-d trong kỳ */
    public function dates()
    {
        $dates = [];
        for ($day = date('Y-m-d', $this->dayStartTs); strtotime($day) <= $this->dayEndTs; $day = date('Y-m-d', strtotime('+1 day', strtotime($day)))) {
            $dates[] = $day;
        }

        return $dates;
    }

    /**
     * Số giây của khoảng [$startTs, $endTs] nằm trong các khung giờ
     *
     * @param  string|null  $date  Y-m-d: chỉ tính trong khung của ngày này
     */
    public function overlapSeconds($startTs, $endTs, $date = null)
    {
        $seconds = 0;
        foreach ($this->segments($date) as $segment) {
            $seconds += max(0, min($endTs, $segment[1]) - max($startTs, $segment[0]));
        }

        return $seconds;
    }

    /**
     * Phần đầu tiên và cuối cùng của khoảng [$startTs, $endTs] nằm trong các khung giờ
     *
     * @return array|null [startTs, endTs] hoặc null khi không giao khung nào
     */
    public function clipBounds($startTs, $endTs)
    {
        $first = null;
        $last = null;
        foreach ($this->segments() as $segment) {
            $s = max($startTs, $segment[0]);
            $e = min($endTs, $segment[1]);
            if ($e > $s) {
                $first = $first === null ? $s : min($first, $s);
                $last = $last === null ? $e : max($last, $e);
            }
        }

        return $first === null ? null : [$first, $last];
    }

    /**
     * Điều kiện SQL "giờ của cột thuộc khung giờ" (kết hợp với điều kiện khoảng ngày của truy vấn)
     *
     * @param  string  $column  tên cột datetime (chỉ truyền tên cột cố định trong code)
     * @return array|null [sql, bindings]; null khi không có khung giờ
     */
    public function sqlClockCondition($column)
    {
        if (! $this->hasWindow()) {
            return null;
        }
        $bindings = [self::clock($this->startSec).':00', self::clock($this->endSec).':00'];
        if ($this->isOvernight()) {
            return ["(TIME({$column}) >= ? OR TIME({$column}) < ?)", $bindings];
        }

        return ["(TIME({$column}) >= ? AND TIME({$column}) < ?)", $bindings];
    }
}
