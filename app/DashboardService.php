<?php
declare(strict_types=1);

namespace App;

use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use PDO;

final class DashboardService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function payload(int $rangeDays = 7, string $revenueGroup = 'daily', ?string $appointmentDate = null): array
    {
        $today = Helpers::today();
        $appointmentDate = $this->validIsoDate($appointmentDate) ? $appointmentDate : $today;
        [$jy, $jm] = Jalali::isoToJalali($today);
        [$monthStart, $monthEnd] = Jalali::monthRange($jy, $jm);

        return [
            'generated_at' => Helpers::now()->format(DATE_ATOM),
            'stats' => $this->stats($today),
            'attention' => $this->attentionCounts(),
            'three_days' => $this->threeDays($today),
            'selected_date' => $appointmentDate,
            'appointments' => $this->appointmentsForDate($appointmentDate),
            'customers_chart' => $this->trend('customers', max(1, min(366, $rangeDays)), $today),
            'revenue_chart' => $this->revenueTrend($revenueGroup, $today),
            'appointment_status' => $this->statusDistribution($monthStart, $monthEnd),
            'performance' => $this->performance($monthStart, $monthEnd),
            'pending_receipts' => $this->pendingReceipts(),
            'recent_customers' => $this->recentCustomers(),
            'unread_notifications' => $this->unreadNotifications(),
        ];
    }

    private function stats(string $today): array
    {
        $yesterday = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
        $todayAppointments = $this->scalar("SELECT COUNT(*) FROM appointments WHERE appointment_date = :date AND status NOT IN ('rejected','cancelled','expired')", ['date' => $today]);
        $yesterdayAppointments = $this->scalar("SELECT COUNT(*) FROM appointments WHERE appointment_date = :date AND status NOT IN ('rejected','cancelled','expired')", ['date' => $yesterday]);
        $todayCustomers = $this->scalar('SELECT COUNT(*) FROM customers WHERE date(created_at) = :date', ['date' => $today]);
        $yesterdayCustomers = $this->scalar('SELECT COUNT(*) FROM customers WHERE date(created_at) = :date', ['date' => $yesterday]);
        $todayRevenue = $this->scalar("SELECT COALESCE(SUM(amount_toman),0) FROM payments WHERE status = 'approved' AND date(COALESCE(approved_at, created_at)) = :date", ['date' => $today]);
        $yesterdayRevenue = $this->scalar("SELECT COALESCE(SUM(amount_toman),0) FROM payments WHERE status = 'approved' AND date(COALESCE(approved_at, created_at)) = :date", ['date' => $yesterday]);
        $pending = $this->scalar("SELECT COUNT(*) FROM payment_receipts WHERE status = 'pending'");
        $pendingPrevious = $this->scalar("SELECT COUNT(*) FROM payment_receipts WHERE status = 'pending' AND date(created_at) < :date", ['date' => $today]);

        return [
            ['key' => 'appointments', 'value' => $todayAppointments, 'change' => $this->change($todayAppointments, $yesterdayAppointments)],
            ['key' => 'customers', 'value' => $todayCustomers, 'change' => $this->change($todayCustomers, $yesterdayCustomers)],
            ['key' => 'revenue', 'value' => $todayRevenue, 'change' => $this->change($todayRevenue, $yesterdayRevenue)],
            ['key' => 'receipts', 'value' => $pending, 'change' => $this->change($pending, $pendingPrevious)],
        ];
    }

    private function attentionCounts(): array
    {
        return [
            'pending_finalizations' => $this->scalar("SELECT COUNT(*) FROM appointments WHERE status = 'pending_review'"),
            'pending_appointments' => $this->scalar("SELECT COUNT(*) FROM appointments WHERE status = 'pending_review'"),
            'pending_receipts' => $this->scalar("SELECT COUNT(*) FROM payment_receipts WHERE status = 'pending'"),
        ];
    }

    private function threeDays(string $today): array
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM appointments WHERE appointment_date = :date AND status NOT IN ('rejected','cancelled','expired')");
        $items = [];
        foreach ([0 => 'امروز', 1 => 'فردا', 2 => 'پس‌فردا'] as $offset => $label) {
            $date = (new DateTimeImmutable($today))->modify('+' . $offset . ' day')->format('Y-m-d');
            $stmt->execute(['date' => $date]);
            $items[] = [
                'date' => $date,
                'label' => $label,
                'jalali' => Jalali::formatIso($date),
                'count' => (int) $stmt->fetchColumn(),
                'is_today' => $offset === 0,
            ];
        }
        return $items;
    }

    public function appointmentsForDate(string $date): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.id,a.tracking_code,a.appointment_date,a.service_id,a.start_time,a.end_time,a.status,a.status_reason,a.notes,
                    c.name customer_name,c.phone,a.service_name_snapshot service_name,a.price_toman_snapshot,a.deposit_toman_snapshot,a.payment_method,
                    p.status payment_status,(SELECT status FROM sms_logs l WHERE l.appointment_id=a.id AND l.purpose=\'customer_confirmation\' ORDER BY l.id DESC LIMIT 1) sms_status
             FROM appointments a
             INNER JOIN customers c ON c.id=a.customer_id
             LEFT JOIN payments p ON p.appointment_id=a.id AND p.type=\'deposit\'
             WHERE a.appointment_date=:date
             ORDER BY a.start_time ASC'
        );
        $stmt->execute(['date' => $date]);
        return $stmt->fetchAll();
    }

    private function trend(string $type, int $days, string $today): array
    {
        $start = (new DateTimeImmutable($today))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        if ($type === 'customers') {
            $stmt = $this->pdo->prepare('SELECT date(created_at) AS d, COUNT(*) AS value FROM customers WHERE date(created_at) BETWEEN :start AND :end GROUP BY d');
        } else {
            $stmt = $this->pdo->prepare("SELECT appointment_date AS d, COUNT(*) AS value FROM appointments WHERE appointment_date BETWEEN :start AND :end AND status NOT IN ('rejected','cancelled','expired') GROUP BY d");
        }
        $stmt->execute(['start' => $start, 'end' => $today]);
        $values = [];
        foreach ($stmt->fetchAll() as $row) $values[$row['d']] = (int) $row['value'];
        return $this->bucketize($values, $start, $today, $days > 100 ? 30 : ($days > 30 ? 7 : 1), 'count');
    }

    private function revenueTrend(string $group, string $today): array
    {
        $days = match ($group) { 'monthly' => 365, 'weekly' => 84, default => 14 };
        $bucket = match ($group) { 'monthly' => 30, 'weekly' => 7, default => 1 };
        $start = (new DateTimeImmutable($today))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $stmt = $this->pdo->prepare(
            "SELECT date(COALESCE(approved_at, created_at)) AS d, COALESCE(SUM(amount_toman),0) AS value
             FROM payments WHERE status = 'approved' AND date(COALESCE(approved_at, created_at)) BETWEEN :start AND :end GROUP BY d"
        );
        $stmt->execute(['start' => $start, 'end' => $today]);
        $values = [];
        foreach ($stmt->fetchAll() as $row) $values[$row['d']] = (int) $row['value'];
        return $this->bucketize($values, $start, $today, $bucket, 'money');
    }

    private function bucketize(array $values, string $start, string $end, int $bucketDays, string $unit): array
    {
        $startDate = new DateTimeImmutable($start);
        $endDate = (new DateTimeImmutable($end))->modify('+1 day');
        $points = [];
        $cursor = $startDate;
        while ($cursor < $endDate) {
            $bucketStart = $cursor;
            $bucketEnd = min($cursor->modify('+' . $bucketDays . ' days'), $endDate);
            $sum = 0;
            for ($d = $bucketStart; $d < $bucketEnd; $d = $d->modify('+1 day')) {
                $sum += $values[$d->format('Y-m-d')] ?? 0;
            }
            $points[] = [
                'date' => $bucketStart->format('Y-m-d'),
                'label' => Jalali::formatIso($bucketStart->format('Y-m-d'), false),
                'value' => $sum,
            ];
            $cursor = $bucketEnd;
        }
        return ['unit' => $unit, 'points' => $points];
    }

    private function statusDistribution(string $start, string $end): array
    {
        $stmt = $this->pdo->prepare('SELECT status, COUNT(*) AS count FROM appointments WHERE appointment_date >= :start AND appointment_date < :end GROUP BY status');
        $stmt->execute(['start' => $start, 'end' => $end]);
        $result = ['confirmed'=>0,'pending_review'=>0,'rejected'=>0,'cancelled'=>0,'completed'=>0,'no_show'=>0,'expired'=>0];
        foreach ($stmt->fetchAll() as $row) $result[$row['status']] = (int) $row['count'];
        return $result;
    }

    private function performance(string $start, string $end): array
    {
        $appointments = $this->scalar('SELECT COUNT(*) FROM appointments WHERE appointment_date >= :start AND appointment_date < :end', ['start' => $start, 'end' => $end]);
        $customers = $this->scalar('SELECT COUNT(DISTINCT customer_id) FROM appointments WHERE appointment_date >= :start AND appointment_date < :end', ['start' => $start, 'end' => $end]);
        $revenue = $this->scalar("SELECT COALESCE(SUM(p.amount_toman),0) FROM payments p INNER JOIN appointments a ON a.id = p.appointment_id WHERE p.status = 'approved' AND a.appointment_date >= :start AND a.appointment_date < :end", ['start' => $start, 'end' => $end]);
        $cancelled = $this->scalar("SELECT COUNT(*) FROM appointments WHERE appointment_date >= :start AND appointment_date < :end AND status IN ('rejected','cancelled')", ['start' => $start, 'end' => $end]);
        $noShow = $this->scalar("SELECT COUNT(*) FROM appointments WHERE appointment_date >= :start AND appointment_date < :end AND status = 'no_show'", ['start' => $start, 'end' => $end]);
        return [
            'appointments' => $appointments,
            'customers' => $customers,
            'revenue' => $revenue,
            'cancel_rate' => $appointments ? round($cancelled * 100 / $appointments, 1) : 0,
            'no_show_rate' => $appointments ? round($noShow * 100 / $appointments, 1) : 0,
        ];
    }

    private function pendingReceipts(): array
    {
        $stmt = $this->pdo->query(
            "SELECT r.id, r.status, r.is_suspicious, r.created_at, p.amount_toman,
                    c.name AS customer_name, a.tracking_code, a.appointment_date
             FROM payment_receipts r
             INNER JOIN payments p ON p.id = r.payment_id
             INNER JOIN customers c ON c.id = r.customer_id
             INNER JOIN appointments a ON a.id = r.appointment_id
             WHERE r.status = 'pending' ORDER BY r.is_suspicious DESC, r.created_at ASC LIMIT 5"
        );
        return $stmt->fetchAll();
    }

    private function recentCustomers(): array
    {
        $stmt = $this->pdo->query(
            "SELECT c.id, c.name, c.phone, c.is_vip, c.created_at,
                    COUNT(a.id) AS total_appointments,
                    MAX(CASE WHEN a.status = 'completed' THEN a.appointment_date END) AS last_visit
             FROM customers c
             LEFT JOIN appointments a ON a.customer_id = c.id
             GROUP BY c.id,c.name,c.phone,c.is_vip,c.created_at ORDER BY c.created_at DESC,c.id DESC LIMIT 5"
        );
        return $stmt->fetchAll();
    }

    private function unreadNotifications(): int
    {
        $adminId = Auth::id();
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM notifications WHERE (admin_id IS NULL OR admin_id = :admin) AND read_at IS NULL');
        $stmt->execute(['admin' => $adminId]);
        return (int) $stmt->fetchColumn();
    }

    private function scalar(string $sql, array $params = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    private function change(int $current, int $previous): ?float
    {
        if ($previous === 0) return $current === 0 ? 0.0 : null;
        return round(($current - $previous) * 100 / $previous, 1);
    }

    private function validIsoDate(?string $date): bool
    {
        if (!$date || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return false;
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed && $parsed->format('Y-m-d') === $date;
    }
}
