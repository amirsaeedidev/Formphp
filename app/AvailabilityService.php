<?php
declare(strict_types=1);

namespace App;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class AvailabilityService
{
    public function __construct(private readonly PDO $pdo) {}

    public function getActiveServices(): array
    {
        $services = $this->pdo->query(
            'SELECT id,name,price_toman,pricing_mode,deposit_percent,duration_minutes,buffer_minutes,allowed_time_ranges,description
             FROM services WHERE active=1 AND deleted_at IS NULL ORDER BY name'
        )->fetchAll();
        foreach ($services as &$service) {
            $service['allowed_time_ranges'] = $this->allowedServiceWindows($service);
        }
        unset($service);
        return $services;
    }

    public function getSlots(string $date, int $serviceId, bool $includeUnavailable = false, bool $publicWindow = false, ?int $excludeBaleIntentId = null): array
    {
        $service = $this->assertBookable($serviceId);
        $this->validateDate($date, $publicWindow);
        $duration = (int)$service['duration_minutes'];
        $buffer = (int)$service['buffer_minutes'];
        $occupiedMinutes = $duration + $buffer;
        $allowedRanges = $this->allowedServiceWindows($service);
        $shifts = $this->workingShifts($date);
        if (!$shifts) return [];
        // A restricted service is only bookable where its own windows meet the working hours.
        $windows = ScheduleRules::intersectWindows($shifts, $allowedRanges);
        if (!$windows) return [];
        $rangeLabel = ScheduleRules::formatTimeRanges($allowedRanges);

        $timezone = new DateTimeZone('Asia/Tehran');
        $now = Helpers::now();
        $slots = [];
        $seen = [];
        foreach ($windows as $window) {
            $restricted = (bool)$window['restricted'];
            $interval = ScheduleRules::slotInterval(
                $window['slot_interval_minutes'] === null ? null : (int)$window['slot_interval_minutes'],
                $duration,
                $restricted
            );
            foreach (ScheduleRules::startTimes($date, $window['shift_start'], $window['shift_end'], $interval, $occupiedMinutes) as $time) {
                if (isset($seen[$time])) continue;
                $seen[$time] = true;
                $cursor = new DateTimeImmutable($date . ' ' . $time, $timezone);
                $serviceEnd = $cursor->add(new DateInterval('PT' . $duration . 'M'));
                $occupiedEnd = $cursor->add(new DateInterval('PT' . $occupiedMinutes . 'M'));
                $isPast = $cursor <= $now;
                $hasConflict = !$isPast && $this->hasConflict($date, $time, $occupiedEnd->format('H:i'), $excludeBaleIntentId);
                $available = !$isPast && !$hasConflict;
                if ($includeUnavailable || $available) {
                    $pricingMode = ($service['pricing_mode'] ?? 'fixed') === 'call' ? 'call' : 'fixed';
                    $depositPercent = $pricingMode === 'call' ? 0 : ($service['deposit_percent'] === null
                        ? (int)Settings::get('default_deposit_percent', 0)
                        : (int)$service['deposit_percent']);
                    $price = $pricingMode === 'call' ? 0 : (int)$service['price_toman'];
                    $slots[] = [
                        'time'=>$time,
                        'end_time'=>$serviceEnd->format('H:i'),
                        'available'=>$available,
                        'state'=>$available ? 'available' : ($isPast ? 'past' : 'unavailable'),
                        'is_past'=>$isPast,
                        'service_id'=>(int)$service['id'],
                        'service'=>$service['name'],
                        'pricing_mode'=>$pricingMode,
                        'price_label'=>$pricingMode === 'call' ? 'برای هماهنگی تماس بگیرید' : null,
                        'price_toman'=>$price,
                        'deposit_toman'=>(int)round($price * $depositPercent / 100),
                        'duration_minutes'=>$duration,
                        'buffer_minutes'=>$buffer,
                        'slot_interval_minutes'=>$interval,
                        'window_start'=>$window['shift_start'],
                        'window_end'=>$window['shift_end'],
                        'window_label'=>Helpers::faNumber($window['shift_start']) . ' تا ' . Helpers::faNumber($window['shift_end']),
                        'has_time_restriction'=>$restricted,
                        'allowed_time_ranges'=>$allowedRanges,
                        'allowed_time_ranges_label'=>$rangeLabel === '' ? null : $rangeLabel,
                    ];
                }
            }
        }
        usort($slots, static fn(array $a, array $b): int => strcmp($a['time'], $b['time']));
        return $slots;
    }

    public function assertSlotAvailable(string $date, string $time, int $serviceId, bool $publicWindow = false, ?int $excludeBaleIntentId = null): array
    {
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) throw new RuntimeException('ساعت انتخاب‌شده معتبر نیست.');
        $service = $this->assertBookable($serviceId);
        $slots = $this->getSlots($date, $serviceId, true, $publicWindow, $excludeBaleIntentId);
        foreach ($slots as $slot) {
            if ($slot['time'] === $time && $slot['available']) return $slot;
        }
        if ($slots === []) {
            throw new RuntimeException($this->allowedServiceWindows($service) === []
                ? 'در این روز ساعت کاری برای رزرو تعریف نشده است.'
                : 'در این روز، بازه ساعتی مجاز این خدمت با ساعات کاری هم‌پوشانی ندارد.');
        }
        if (!in_array($time, array_column($slots, 'time'), true)) {
            throw new RuntimeException($this->isInsideAllowedRanges($this->allowedServiceWindows($service), $time)
                ? 'این ساعت با الگوی نوبت‌دهی این خدمت نمی‌سازد؛ ساعت دیگری انتخاب کنید.'
                : 'این ساعت خارج از بازه مجاز این خدمت است؛ ساعت دیگری انتخاب کنید.');
        }
        throw new RuntimeException('این ساعت دیگر در دسترس نیست؛ ساعت دیگری انتخاب کنید.');
    }

    public function capacityStatus(string $date, int $serviceId): array
    {
        $slots = $this->getSlots($date, $serviceId, true);
        $total = count($slots);
        $available = count(array_filter($slots, static fn(array $slot): bool => $slot['available']));
        if ($total === 0) return ['status'=>'closed','total'=>0,'available'=>0];
        $ratio = $available / $total;
        return ['status'=>$available === 0 ? 'full' : ($ratio <= .35 ? 'limited' : 'open'),'total'=>$total,'available'=>$available];
    }

    /**
     * Normalized daily time restrictions of one service row; `[]` means the
     * service uses every published working hour (legacy behaviour).
     *
     * @return list<array{start:string,end:string}>
     */
    public function allowedServiceWindows(array $service): array
    {
        $raw = $service['allowed_time_ranges'] ?? null;
        if ($raw === null || $raw === '' || $raw === []) return [];
        try {
            return ScheduleRules::normalizeTimeRanges($raw);
        } catch (RuntimeException $e) {
            $name = trim((string)($service['name'] ?? ''));
            throw new RuntimeException($name === ''
                ? $e->getMessage()
                : 'محدودیت ساعتی خدمت «' . $name . '» نامعتبر است؛ ' . $e->getMessage());
        }
    }

    /** True when a start time falls inside one of the service's own windows. */
    private function isInsideAllowedRanges(array $ranges, string $time): bool
    {
        if ($ranges === []) return true;
        $minutes = ScheduleRules::minutes($time);
        foreach ($ranges as $range) {
            if ($minutes >= ScheduleRules::minutes($range['start']) && $minutes < ScheduleRules::minutes($range['end'])) return true;
        }
        return false;
    }

    private function assertBookable(int $serviceId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM services WHERE id=:id AND active=1 AND deleted_at IS NULL LIMIT 1');
        $stmt->execute(['id'=>$serviceId]);
        $service = $stmt->fetch();
        if (!$service) throw new RuntimeException('خدمت انتخاب‌شده فعال نیست.');
        return $service;
    }

    private function validateDate(string $date, bool $publicWindow = false): void
    {
        $timezone = new DateTimeZone('Asia/Tehran');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new RuntimeException('تاریخ انتخاب‌شده معتبر نیست.');
        $today = new DateTimeImmutable(Helpers::today(), $timezone);
        $publicBookingDays = max(3, min(10, (int)Settings::get('public_booking_days', 3)));
        $days = $publicWindow ? $publicBookingDays - 1 : max(1, min(365, (int)Settings::get('advance_booking_days', 60)));
        $max = $today->modify('+' . $days . ' days');
        if ($parsed < $today || $parsed > $max) {
            throw new RuntimeException($publicWindow
                ? 'رزرو عمومی فقط برای '.Helpers::faNumber($publicBookingDays).' روز نمایش‌داده‌شده در فرم مجاز است.'
                : 'این تاریخ در بازه مجاز مدیریت نوبت نیست.');
        }
    }

    public function workingShifts(string $date): array
    {
        $override = $this->pdo->prepare('SELECT is_closed,shift_start,shift_end,slot_interval_minutes FROM schedule_overrides WHERE override_date=:date LIMIT 1');
        $override->execute(['date'=>$date]);
        $specific = $override->fetch();
        if ($specific) {
            if ((int)$specific['is_closed'] === 1) return [];
            if ($specific['shift_start'] !== null && $specific['shift_end'] !== null) {
                return [[
                    'shift_start'=>(string)$specific['shift_start'],
                    'shift_end'=>(string)$specific['shift_end'],
                    'slot_interval_minutes'=>(int)$specific['slot_interval_minutes'],
                    'source'=>'override',
                ]];
            }
        }

        $day = ScheduleRules::weekday($date);
        $fallback = max(ScheduleRules::MIN_INTERVAL, min(ScheduleRules::MAX_INTERVAL, (int)Settings::get('slot_interval_minutes', 60)));
        $stmt = $this->pdo->prepare('SELECT shift_start,shift_end,COALESCE(slot_interval_minutes,:fallback) AS slot_interval_minutes FROM business_hours WHERE day_of_week=:day AND active=1 ORDER BY shift_start');
        $stmt->execute(['day'=>$day,'fallback'=>$fallback]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) $row['source'] = 'weekly';
        unset($row);
        return $rows;
    }

    private function hasConflict(string $date, string $start, string $end, ?int $excludeBaleIntentId = null): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM appointments WHERE appointment_date=:date
             AND status NOT IN ('rejected','cancelled','expired')
             AND start_time<:end AND end_time>:start LIMIT 1"
        );
        $stmt->execute(['date'=>$date,'start'=>$start,'end'=>$end]);
        if ($stmt->fetchColumn()) return true;
        $stmt = $this->pdo->prepare('SELECT 1 FROM blocked_times WHERE starts_at<:end AND ends_at>:start LIMIT 1');
        $stmt->execute(['start'=>$date.' '.$start,'end'=>$date.' '.$end]);
        if ($stmt->fetchColumn()) return true;
        $intentSql = "SELECT 1 FROM bale_payment_intents WHERE appointment_date=:date
            AND status IN ('created','sending','sent') AND expires_at>=:now
            AND start_time<:end AND end_time>:start";
        $intentParams = ['date'=>$date,'now'=>gmdate('Y-m-d H:i:s'),'start'=>$start,'end'=>$end];
        if ($excludeBaleIntentId !== null) {
            $intentSql .= ' AND id<>:exclude';
            $intentParams['exclude']=$excludeBaleIntentId;
        }
        $intentSql .= ' LIMIT 1';
        $stmt = $this->pdo->prepare($intentSql);
        $stmt->execute($intentParams);
        return (bool)$stmt->fetchColumn();
    }
}
