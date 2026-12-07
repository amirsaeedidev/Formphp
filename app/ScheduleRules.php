<?php
declare(strict_types=1);

namespace App;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Shared, Tehran-safe rules for public availability and admin scheduling. */
final class ScheduleRules
{
    public const MIN_INTERVAL = 5;
    public const MAX_INTERVAL = 720;
    /** A service may declare at most this many daily time restrictions. */
    public const MAX_TIME_RANGES = 6;

    public static function isTime(string $time): bool
    {
        return (bool)preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time);
    }

    public static function validateShift(string $start, string $end, int $interval): void
    {
        if (!self::isTime($start) || !self::isTime($end)) {
            throw new RuntimeException('ساعت شروع و پایان باید کامل و معتبر باشند.');
        }
        if ($start >= $end) throw new RuntimeException('ساعت شروع باید قبل از ساعت پایان باشد.');
        if ($interval < self::MIN_INTERVAL || $interval > self::MAX_INTERVAL) {
            throw new RuntimeException('فاصله شروع نوبت‌ها باید عددی بین ۵ تا ۷۲۰ دقیقه باشد.');
        }
    }

    /**
     * Returns start times only. End time is an exclusive start boundary:
     * 09:00–22:00 / 60 => 09:00 ... 21:00 (13 starts), never 22:00.
     */
    public static function startTimes(string $date, string $start, string $end, int $interval, int $occupiedMinutes = 0): array
    {
        self::validateShift($start, $end, $interval);
        if ($occupiedMinutes < 0) throw new RuntimeException('مدت نوبت معتبر نیست.');
        $timezone = new DateTimeZone('Asia/Tehran');
        $cursor = new DateTimeImmutable($date . ' ' . $start, $timezone);
        $boundary = new DateTimeImmutable($date . ' ' . $end, $timezone);
        $step = new DateInterval('PT' . $interval . 'M');
        $occupied = new DateInterval('PT' . $occupiedMinutes . 'M');
        $times = [];
        while ($cursor < $boundary && ($occupiedMinutes === 0 || $cursor->add($occupied) <= $boundary)) {
            $times[] = $cursor->format('H:i');
            $cursor = $cursor->add($step);
        }
        return $times;
    }

    /** Saturday=0 ... Friday=6, matching business_hours.day_of_week. */
    public static function weekday(string $isoDate): int
    {
        $timezone = new DateTimeZone('Asia/Tehran');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $isoDate, $timezone);
        if (!$date || $date->format('Y-m-d') !== $isoDate) throw new RuntimeException('تاریخ انتخاب‌شده معتبر نیست.');
        return (((int)$date->format('w')) + 1) % 7;
    }

    public static function addMinutes(string $date, string $time, int $minutes): string
    {
        $timezone = new DateTimeZone('Asia/Tehran');
        return (new DateTimeImmutable($date . ' ' . $time, $timezone))
            ->add(new DateInterval('PT' . max(0, $minutes) . 'M'))
            ->format('H:i');
    }

    public static function minutes(string $time): int
    {
        if (!self::isTime($time)) throw new RuntimeException('ساعت باید با فرمت HH:MM و معتبر باشد.');
        return ((int)substr($time, 0, 2)) * 60 + (int)substr($time, 3, 2);
    }

    /**
     * Validates and normalizes a service's daily time restrictions.
     *
     * Accepted input: `null`/`''`/`[]` (no restriction) or a list of
     * `{"start":"10:00","end":"14:00"}` items. Ranges must live inside one
     * calendar day (`start < end`), are sorted and merged when they touch or
     * overlap, so a service never yields duplicated slots.
     *
     * @return list<array{start:string,end:string}>
     */
    public static function normalizeTimeRanges(mixed $ranges): array
    {
        if ($ranges === null || $ranges === '' || $ranges === []) return [];
        if (is_string($ranges)) {
            $trimmed = trim($ranges);
            if ($trimmed === '') return [];
            $decoded = json_decode($trimmed, true);
            if (!is_array($decoded)) throw new RuntimeException('محدودیت ساعتی خدمت قالب JSON معتبر ندارد.');
            $ranges = $decoded;
        }
        if (!is_array($ranges)) throw new RuntimeException('محدودیت ساعتی خدمت باید فهرستی از بازه‌ها باشد.');
        if ($ranges === []) return [];
        if (count($ranges) > self::MAX_TIME_RANGES) {
            throw new RuntimeException('حداکثر ' . Helpers::faNumber(self::MAX_TIME_RANGES) . ' بازه ساعتی برای هر خدمت مجاز است.');
        }

        $windows = [];
        foreach ($ranges as $index => $range) {
            $position = Helpers::faNumber($index + 1);
            if (!is_array($range)) throw new RuntimeException('بازه ساعتی ' . $position . ' معتبر نیست.');
            $start = self::normalizeClock($range['start'] ?? null, 'شروع بازه ساعتی ' . $position);
            $end = self::normalizeClock($range['end'] ?? null, 'پایان بازه ساعتی ' . $position);
            if (self::minutes($start) >= self::minutes($end)) {
                throw new RuntimeException('در بازه ساعتی ' . $position . '، ساعت شروع باید قبل از ساعت پایان باشد.');
            }
            $windows[] = ['start' => $start, 'end' => $end];
        }

        usort($windows, static fn(array $a, array $b): int => strcmp($a['start'], $b['start']) ?: strcmp($a['end'], $b['end']));
        $merged = [];
        foreach ($windows as $window) {
            $last = $merged === [] ? null : $merged[count($merged) - 1];
            if ($last !== null && self::minutes($window['start']) <= self::minutes($last['end'])) {
                if (self::minutes($window['end']) > self::minutes($last['end'])) $merged[count($merged) - 1]['end'] = $window['end'];
                continue;
            }
            $merged[] = $window;
        }
        return $merged;
    }

    /**
     * Intersection of the day's working windows with a service's own allowed
     * windows. An empty `$allowed` means "no service restriction", so the
     * working windows are returned untouched (existing behaviour).
     *
     * @param list<array{shift_start?:string,shift_end?:string,start?:string,end?:string,slot_interval_minutes?:int|null,source?:string}> $shifts
     * @param list<array{start:string,end:string}> $allowed
     * @return list<array{shift_start:string,shift_end:string,slot_interval_minutes:int|null,source:string,restricted:bool}>
     */
    public static function intersectWindows(array $shifts, array $allowed): array
    {
        if ($allowed === []) {
            $plain = [];
            foreach ($shifts as $shift) {
                $start = (string)($shift['shift_start'] ?? $shift['start'] ?? '');
                $end = (string)($shift['shift_end'] ?? $shift['end'] ?? '');
                if (!self::isTime($start) || !self::isTime($end) || $start >= $end) continue;
                $plain[] = [
                    'shift_start' => $start,
                    'shift_end' => $end,
                    'slot_interval_minutes' => isset($shift['slot_interval_minutes']) ? (int)$shift['slot_interval_minutes'] : null,
                    'source' => (string)($shift['source'] ?? 'weekly'),
                    'restricted' => false,
                ];
            }
            return $plain;
        }

        $windows = [];
        foreach ($shifts as $shift) {
            $shiftStart = self::minutes((string)($shift['shift_start'] ?? $shift['start'] ?? ''));
            $shiftEnd = self::minutes((string)($shift['shift_end'] ?? $shift['end'] ?? ''));
            if ($shiftStart >= $shiftEnd) continue;
            foreach ($allowed as $range) {
                $start = max($shiftStart, self::minutes($range['start']));
                $end = min($shiftEnd, self::minutes($range['end']));
                if ($start >= $end) continue;
                $windows[] = [
                    'shift_start' => self::fromMinutes($start),
                    'shift_end' => self::fromMinutes($end),
                    'slot_interval_minutes' => isset($shift['slot_interval_minutes']) ? (int)$shift['slot_interval_minutes'] : null,
                    'source' => (string)($shift['source'] ?? 'weekly'),
                    'restricted' => true,
                ];
            }
        }

        // Two shifts may share the same allowed range; keep the calendar clean.
        usort($windows, static fn(array $a, array $b): int => strcmp($a['shift_start'], $b['shift_start']) ?: strcmp($a['shift_end'], $b['shift_end']));
        $merged = [];
        foreach ($windows as $window) {
            $last = $merged === [] ? null : $merged[count($merged) - 1];
            if ($last !== null && self::minutes($window['shift_start']) <= self::minutes($last['shift_end'])) {
                if (self::minutes($window['shift_end']) > self::minutes($last['shift_end'])) $merged[count($merged) - 1]['shift_end'] = $window['shift_end'];
                continue;
            }
            $merged[] = $window;
        }
        return $merged;
    }

    /**
     * Slot start interval for a service inside one working window.
     *
     * Without a service time restriction the shift's own interval wins, so the
     * published admin schedule and the public form keep matching exactly
     * (legacy behaviour, untouched).
     *
     * A restricted service is offered on its own rhythm, because the window it
     * books into belongs to the service itself: the step is exactly the service
     * duration. A 30-minute service therefore shows half-hour starts
     * (09:00, 09:30, 10:00, …) and a 120-minute service two-hour starts,
     * instead of flooding the form with overlapping offers.
     */
    public static function slotInterval(?int $shiftInterval, int $durationMinutes, bool $restricted): int
    {
        $clamp = static fn(int $minutes): int => max(self::MIN_INTERVAL, min(self::MAX_INTERVAL, $minutes));
        $duration = $clamp(max(1, $durationMinutes));
        if ($restricted || $shiftInterval === null) return $duration;
        return $clamp($shiftInterval);
    }

    public static function fromMinutes(int $minutes): string
    {
        $minutes = max(0, min(24 * 60, $minutes));
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** "10:00 تا 14:00 و 16:00 تا 18:00" — Persian, RTL-safe label for UI. */
    public static function formatTimeRanges(array $ranges): string
    {
        $parts = [];
        foreach (self::normalizeTimeRanges($ranges) as $range) {
            $parts[] = Helpers::faNumber($range['start']) . ' تا ' . Helpers::faNumber($range['end']);
        }
        return implode(' و ', $parts);
    }

    private static function normalizeClock(mixed $value, string $label): string
    {
        if (!is_string($value) && !is_int($value)) throw new RuntimeException($label . ' وارد نشده است.');
        $time = Helpers::enNumber(trim((string)$value));
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $time, $matches) === 1) {
            $time = sprintf('%02d:%02d', (int)$matches[1], (int)$matches[2]);
        }
        if (!self::isTime($time)) throw new RuntimeException($label . ' باید با فرمت HH:MM و معتبر باشد.');
        return $time;
    }
}
