<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class Jalali
{
    public const MONTHS = [
        1 => 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور',
        'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند',
    ];

    public const WEEKDAYS = [
        0 => 'شنبه', 1 => 'یکشنبه', 2 => 'دوشنبه', 3 => 'سه‌شنبه',
        4 => 'چهارشنبه', 5 => 'پنجشنبه', 6 => 'جمعه',
    ];

    public static function fromGregorian(int $gy, int $gm, int $gd): array
    {
        $gdm = [31, self::isGregorianLeap($gy) ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        $gy2 = $gy - 1600;
        $gm2 = $gm - 1;
        $gd2 = $gd - 1;

        $gDayNo = 365 * $gy2 + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100) + intdiv($gy2 + 399, 400);
        for ($i = 0; $i < $gm2; $i++) {
            $gDayNo += $gdm[$i];
        }
        $gDayNo += $gd2;

        $jDayNo = $gDayNo - 79;
        $jNp = intdiv($jDayNo, 12053);
        $jDayNo %= 12053;
        $jy = 979 + 33 * $jNp + 4 * intdiv($jDayNo, 1461);
        $jDayNo %= 1461;
        if ($jDayNo >= 366) {
            $jy += intdiv($jDayNo - 1, 365);
            $jDayNo = ($jDayNo - 1) % 365;
        }

        if ($jDayNo < 186) {
            $jm = 1 + intdiv($jDayNo, 31);
            $jd = 1 + ($jDayNo % 31);
        } else {
            $jm = 7 + intdiv($jDayNo - 186, 30);
            $jd = 1 + (($jDayNo - 186) % 30);
        }
        return [$jy, $jm, $jd];
    }

    public static function toGregorian(int $jy, int $jm, int $jd): array
    {
        if ($jm < 1 || $jm > 12 || $jd < 1 || $jd > self::daysInMonth($jy, $jm)) {
            throw new InvalidArgumentException('تاریخ شمسی معتبر نیست.');
        }

        $jy2 = $jy - 979;
        $jm2 = $jm - 1;
        $jd2 = $jd - 1;
        $jDayNo = 365 * $jy2 + intdiv($jy2, 33) * 8 + intdiv(($jy2 % 33) + 3, 4);
        for ($i = 0; $i < $jm2; $i++) {
            $jDayNo += $i < 6 ? 31 : 30;
        }
        $jDayNo += $jd2;

        $gDayNo = $jDayNo + 79;
        $gy = 1600 + 400 * intdiv($gDayNo, 146097);
        $gDayNo %= 146097;
        $leap = true;
        if ($gDayNo >= 36525) {
            $gDayNo--;
            $gy += 100 * intdiv($gDayNo, 36524);
            $gDayNo %= 36524;
            if ($gDayNo >= 365) {
                $gDayNo++;
            } else {
                $leap = false;
            }
        }
        $gy += 4 * intdiv($gDayNo, 1461);
        $gDayNo %= 1461;
        if ($gDayNo >= 366) {
            $leap = false;
            $gDayNo--;
            $gy += intdiv($gDayNo, 365);
            $gDayNo %= 365;
        }

        $gdm = [31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        $gm = 1;
        while ($gm <= 12 && $gDayNo >= $gdm[$gm - 1]) {
            $gDayNo -= $gdm[$gm - 1];
            $gm++;
        }
        $gd = $gDayNo + 1;
        return [$gy, $gm, $gd];
    }

    public static function daysInMonth(int $jy, int $jm): int
    {
        if ($jm < 1 || $jm > 12) {
            throw new InvalidArgumentException('ماه شمسی معتبر نیست.');
        }
        if ($jm <= 6) return 31;
        if ($jm <= 11) return 30;
        return self::isJalaliLeap($jy) ? 30 : 29;
    }

    public static function isJalaliLeap(int $jy): bool
    {
        [$gy1, $gm1, $gd1] = self::toGregorianUnchecked($jy, 1, 1);
        [$gy2, $gm2, $gd2] = self::toGregorianUnchecked($jy + 1, 1, 1);
        $tz = new DateTimeZone('UTC');
        $a = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $gy1, $gm1, $gd1), $tz);
        $b = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $gy2, $gm2, $gd2), $tz);
        return (int) $a->diff($b)->format('%a') === 366;
    }

    private static function toGregorianUnchecked(int $jy, int $jm, int $jd): array
    {
        $jy2 = $jy - 979;
        $jm2 = $jm - 1;
        $jd2 = $jd - 1;
        $jDayNo = 365 * $jy2 + intdiv($jy2, 33) * 8 + intdiv(($jy2 % 33) + 3, 4);
        for ($i = 0; $i < $jm2; $i++) $jDayNo += $i < 6 ? 31 : 30;
        $jDayNo += $jd2;
        $gDayNo = $jDayNo + 79;
        $gy = 1600 + 400 * intdiv($gDayNo, 146097);
        $gDayNo %= 146097;
        $leap = true;
        if ($gDayNo >= 36525) {
            $gDayNo--;
            $gy += 100 * intdiv($gDayNo, 36524);
            $gDayNo %= 36524;
            if ($gDayNo >= 365) $gDayNo++; else $leap = false;
        }
        $gy += 4 * intdiv($gDayNo, 1461);
        $gDayNo %= 1461;
        if ($gDayNo >= 366) {
            $leap = false;
            $gDayNo--;
            $gy += intdiv($gDayNo, 365);
            $gDayNo %= 365;
        }
        $gdm = [31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        $gm = 1;
        while ($gm <= 12 && $gDayNo >= $gdm[$gm - 1]) {
            $gDayNo -= $gdm[$gm - 1];
            $gm++;
        }
        return [$gy, $gm, $gDayNo + 1];
    }

    public static function isoToJalali(string $iso): array
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m)) {
            throw new InvalidArgumentException('تاریخ میلادی معتبر نیست.');
        }
        return self::fromGregorian((int) $m[1], (int) $m[2], (int) $m[3]);
    }

    public static function jalaliToIso(int $jy, int $jm, int $jd): string
    {
        [$gy, $gm, $gd] = self::toGregorian($jy, $jm, $jd);
        return sprintf('%04d-%02d-%02d', $gy, $gm, $gd);
    }

    public static function formatIso(string $iso, bool $withYear = true): string
    {
        [$jy, $jm, $jd] = self::isoToJalali($iso);
        $text = Helpers::faNumber($jd) . ' ' . self::MONTHS[$jm];
        return $withYear ? $text . ' ' . Helpers::faNumber($jy) : $text;
    }

    public static function weekdayFromIso(string $iso): string
    {
        $date = new DateTimeImmutable($iso, new DateTimeZone('Asia/Tehran'));
        $saturdayIndex = ((int) $date->format('w') + 1) % 7;
        return self::WEEKDAYS[$saturdayIndex];
    }

    public static function monthRange(int $jy, int $jm): array
    {
        $start = self::jalaliToIso($jy, $jm, 1);
        if ($jm === 12) {
            $endExclusive = self::jalaliToIso($jy + 1, 1, 1);
        } else {
            $endExclusive = self::jalaliToIso($jy, $jm + 1, 1);
        }
        return [$start, $endExclusive];
    }

    private static function isGregorianLeap(int $year): bool
    {
        return ($year % 4 === 0 && $year % 100 !== 0) || $year % 400 === 0;
    }
}
