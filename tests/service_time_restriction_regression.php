<?php
declare(strict_types=1);

require __DIR__.'/mysql-test-bootstrap.php';

use App\AvailabilityService;
use App\BackupService;
use App\DataArchive;
use App\Database;
use App\Helpers;
use App\ScheduleRules;
use App\ScheduleService;
use App\SchemaUpgrades;
use App\Settings;

/**
 * Regression for per-service time restrictions and flexible durations
 * (30-minute / 120-minute services), plus the version 17 schema upgrade.
 */
function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FAIL: '.$message);
    echo "PASS: $message\n";
}
function times(array $slots): array { return array_column($slots, 'time'); }
function free(array $slots): array { return array_values(array_filter($slots, static fn(array $slot): bool => $slot['available'])); }
function throws(callable $call): string
{
    try { $call(); } catch (RuntimeException $e) { return $e->getMessage(); } catch (Throwable $e) { return $e::class; }
    return '';
}

$pdo = Database::connection();
$availability = new AvailabilityService($pdo);
$schedule = new ScheduleService($pdo);
$now = date('Y-m-d H:i:s');
$today = Helpers::today();
$date = Helpers::now()->modify('+1 day')->format('Y-m-d');

// The exact server-side validator used by admin/api/catalog.php (isolated so the
// endpoint's auth/CSRF guard is never executed from CLI).
$catalogSource = (string)file_get_contents(dirname(__DIR__).'/admin/api/catalog.php');
$start = strpos($catalogSource, 'function normalizeAllowedTimeRanges');
check($start !== false, 'catalog endpoint exposes the time-range validator');
// eval'd code lives in the global namespace, so the App aliases are expanded.
eval(str_replace(['Helpers::', 'ScheduleRules::'], ['\\App\\Helpers::', '\\App\\ScheduleRules::'], substr($catalogSource, $start)));

// ---------------------------------------------------------------- schema ---
check(SchemaUpgrades::VERSION === 17 && SchemaUpgrades::version($pdo) === 17, 'fresh install reports schema version 17');
check(in_array('allowed_time_ranges', array_column($pdo->query('SHOW COLUMNS FROM services')->fetchAll(), 'Field'), true), 'services.allowed_time_ranges column exists');
check((int)$pdo->query('SELECT COUNT(*) FROM services WHERE allowed_time_ranges IS NULL')->fetchColumn() >= 1, 'seeded service starts without a time restriction');

// Live upgrade path: an existing version 16 database gains the column on bootstrap.
$pdo->exec('ALTER TABLE `services` DROP COLUMN `allowed_time_ranges`');
$pdo->exec('DELETE FROM schema_migrations WHERE version>16');
check(SchemaUpgrades::version($pdo) === 16 && SchemaUpgrades::needsUpgrade($pdo), 'a version 16 database is detected as needing an upgrade');
SchemaUpgrades::ensure($pdo);
check(SchemaUpgrades::version($pdo) === 17 && !SchemaUpgrades::needsUpgrade($pdo), 'version 16 database is upgraded to 17 automatically');
check(in_array('allowed_time_ranges', array_column($pdo->query('SHOW COLUMNS FROM services')->fetchAll(), 'Field'), true), 'upgrade adds services.allowed_time_ranges without touching rows');
check((int)$pdo->query('SELECT COUNT(*) FROM services')->fetchColumn() >= 1, 'upgrade keeps existing services');
SchemaUpgrades::ensure($pdo);
check(SchemaUpgrades::version($pdo) === 17, 'upgrade is idempotent');
Database::assertReady();

// ------------------------------------------------------------ validation ---
check(normalizeAllowedTimeRanges(null, null) === null, 'no restriction stores NULL');
check(normalizeAllowedTimeRanges(0, []) === null, 'disabled checkbox stores NULL even with empty rows');
check(normalizeAllowedTimeRanges('1', [['start' => '10:00', 'end' => '14:00']]) === '[{"start":"10:00","end":"14:00"}]', 'one window is stored as JSON');
check(normalizeAllowedTimeRanges('1', [['start' => '۱۶:۰۰', 'end' => '۱۸:۰۰']]) === '[{"start":"16:00","end":"18:00"}]', 'Persian digits are normalized to HH:MM');
check(normalizeAllowedTimeRanges('1', [['start' => '9:00', 'end' => '14:00']]) === '[{"start":"09:00","end":"14:00"}]', 'a single-digit hour is padded');
check(normalizeAllowedTimeRanges('1', [['start' => '10:00', 'end' => '12:00'], ['start' => '11:00', 'end' => '14:00']]) === '[{"start":"10:00","end":"14:00"}]', 'overlapping windows are merged');
check(normalizeAllowedTimeRanges('1', [['start' => '', 'end' => ''], ['start' => '10:00', 'end' => '12:00']]) === '[{"start":"10:00","end":"12:00"}]', 'empty rows are ignored');
check(str_contains(throws(static fn() => normalizeAllowedTimeRanges('1', [['start' => '14:00', 'end' => '10:00']])), 'ساعت شروع باید قبل از ساعت پایان'), 'a backwards window is rejected');
check(str_contains(throws(static fn() => normalizeAllowedTimeRanges('1', [['start' => '10:00', 'end' => '10:00']])), 'ساعت شروع باید قبل از ساعت پایان'), 'a zero-length window is rejected');
check(throws(static fn() => normalizeAllowedTimeRanges('1', [['start' => '25:00', 'end' => '26:00']])) !== '', 'an impossible hour is rejected');
check(throws(static fn() => normalizeAllowedTimeRanges('1', [['start' => '10:00', 'end' => '']])) !== '', 'a half-filled window is rejected');
check(throws(static fn() => normalizeAllowedTimeRanges('1', [])) !== '', 'enabling the restriction without any window is rejected');
check(throws(static fn() => normalizeAllowedTimeRanges('0', [['start' => '10:00', 'end' => '12:00']])) !== '', 'windows without the checkbox enabled are rejected');
$tooMany = [];
for ($i = 0; $i < ScheduleRules::MAX_TIME_RANGES + 1; $i++) $tooMany[] = ['start' => sprintf('%02d:00', $i + 1), 'end' => sprintf('%02d:30', $i + 1)];
check(throws(static fn() => normalizeAllowedTimeRanges('1', $tooMany)) !== '', 'more than the maximum number of windows is rejected');
check(ScheduleRules::formatTimeRanges([['start' => '10:00', 'end' => '14:00'], ['start' => '16:00', 'end' => '18:00']]) === '۱۰:۰۰ تا ۱۴:۰۰ و ۱۶:۰۰ تا ۱۸:۰۰', 'the Persian label lists every window RTL-safe');

// ------------------------------------------------------------- schedule ---
$days = [];
for ($i = 0; $i < 7; $i++) $days[$i] = ['active' => true, 'start' => '09:00', 'end' => '18:00', 'interval' => 60];
$schedule->saveWeekly(['days' => $days, 'default_start' => '09:00', 'default_end' => '18:00', 'default_interval' => 60, 'advance_days' => 60, 'public_booking_days' => 5], true, null);

$createService = static function (string $name, int $duration, int $buffer, ?string $ranges) use ($pdo, $now): int {
    $stmt = $pdo->prepare('INSERT INTO services(name,price_toman,pricing_mode,duration_minutes,buffer_minutes,allowed_time_ranges,active,created_at,updated_at) VALUES(:name,250000,\'fixed\',:duration,:buffer,:ranges,1,:now,:now)');
    $stmt->execute(['name' => $name, 'duration' => $duration, 'buffer' => $buffer, 'ranges' => $ranges, 'now' => $now]);
    return (int)$pdo->lastInsertId();
};

$plain = $createService('آزمون بدون محدودیت', 60, 0, null);
check(times($availability->getSlots($date, $plain, true)) === ['09:00','10:00','11:00','12:00','13:00','14:00','15:00','16:00','17:00'], 'a service without restriction keeps using every working hour on the shift interval');
check((int)$availability->getSlots($date, $plain, true)[0]['slot_interval_minutes'] === 60, 'unrestricted service reports the shift interval');
check($availability->getSlots($date, $plain, true)[0]['has_time_restriction'] === false, 'unrestricted service is flagged as unrestricted');

$massage = $createService('ماساژ تخصصی', 60, 0, '[{"start":"10:00","end":"14:00"}]');
$massageSlots = $availability->getSlots($date, $massage, true);
check(times($massageSlots) === ['10:00','11:00','12:00','13:00'], 'a restricted service only offers starts inside its own window');
check(!in_array('09:00', times($massageSlots), true) && !in_array('14:00', times($massageSlots), true), 'the window end is exclusive and hours outside it never appear');
check(array_column($massageSlots, 'window_label')[0] === '۱۰:۰۰ تا ۱۴:۰۰', 'each slot reports its Persian window label');
check($massageSlots[0]['has_time_restriction'] === true, 'restricted slots are flagged for the public form');
check($massageSlots[0]['allowed_time_ranges_label'] === '۱۰:۰۰ تا ۱۴:۰۰', 'the restriction label is exposed to the public form');

$split = $createService('خدمات دو بازه', 30, 0, '[{"start":"10:00","end":"12:00"},{"start":"16:00","end":"18:00"}]');
$splitSlots = $availability->getSlots($date, $split, true);
check(times($splitSlots) === ['10:00','10:30','11:00','11:30','16:00','16:30','17:00','17:30'], 'a 30-minute service is offered in half-hour starts inside both windows');
check((int)$splitSlots[0]['slot_interval_minutes'] === 30, 'a 30-minute service narrows the slot interval to 30 minutes');
check(array_values(array_unique(array_map(static fn(array $s): string => $s['window_start'].'-'.$s['window_end'], $splitSlots))) === ['10:00-12:00','16:00-18:00'], 'slots keep their own window so the form can group them');
check(array_column($splitSlots, 'end_time')[1] === '11:00', 'each slot reports its real end time');

$half = $createService('نیم‌ساعته تمام‌روز', 30, 0, null);
$halfSlots = $availability->getSlots($date, $half, true);
check(count($halfSlots) === 9 && times($halfSlots) === ['09:00','10:00','11:00','12:00','13:00','14:00','15:00','16:00','17:00'], 'without a restriction the published shift interval still governs the rhythm');
check((int)$halfSlots[0]['slot_interval_minutes'] === 60, 'unrestricted half-hour service keeps the shift interval (admin schedule stays authoritative)');

$twoHours = $createService('خدمت دوساعته', 120, 15, '[{"start":"10:00","end":"16:00"}]');
$twoHourSlots = $availability->getSlots($date, $twoHours, true);
check(times($twoHourSlots) === ['10:00','12:00'], 'a 120-minute service with buffer only keeps starts whose service plus buffer ends inside the window');
check(array_column($twoHourSlots, 'end_time') === ['12:00','14:00'], 'two-hour slots report a two-hour end time');

$buffered = $createService('با بافر', 60, 30, '[{"start":"10:00","end":"13:00"}]');
check(times($availability->getSlots($date, $buffered, true)) === ['10:00','11:00'], 'buffer minutes still cut the last start of a restricted window');

$outside = $createService('خارج از ساعات کاری', 60, 0, '[{"start":"19:00","end":"21:00"}]');
check($availability->getSlots($date, $outside, true) === [], 'a window outside the working hours produces no slot');
check(str_contains(throws(static fn() => $availability->assertSlotAvailable($date, '19:00', $outside, true)), 'بازه ساعتی مجاز'), 'booking an out-of-window hour is rejected with a clear Persian reason');
check($availability->capacityStatus($date, $outside)['status'] === 'closed', 'capacity status reports closed when no window matches');

// ------------------------------------------------- booking-side behaviour ---
$restricted = $createService('محدود شده برای رزرو', 30, 0, '[{"start":"10:00","end":"12:00"}]');
$slot = $availability->assertSlotAvailable($date, '10:30', $restricted, true);
check($slot['time'] === '10:30' && $slot['end_time'] === '11:00', 'a half-hour start inside the window is bookable');
check(str_contains(throws(static fn() => $availability->assertSlotAvailable($date, '09:30', $restricted, true)), 'خارج از بازه مجاز'), 'a half-hour start outside the window is rejected');
check(str_contains(throws(static fn() => $availability->assertSlotAvailable($date, '11:00', $twoHours, true)), 'الگوی نوبت‌دهی'), 'an off-grid start inside the window is rejected (two-hour rhythm)');
check(str_contains(throws(static fn() => $availability->assertSlotAvailable($date, '16:00', $twoHours, true)), 'خارج از بازه مجاز'), 'the exclusive window end is rejected as out of range');
check(str_contains(throws(static fn() => $availability->assertSlotAvailable($date, '15:00', $twoHours, true)), 'الگوی نوبت‌دهی'), 'an in-window start that cannot finish in time is rejected');
check(times($availability->getSlots($date, $twoHours, true)) === ['10:00','12:00'], 'a two-hour service is offered on a two-hour rhythm');
check(str_contains(throws(static fn() => $availability->assertSlotAvailable($date, '24:00', $restricted, true)), 'معتبر نیست'), 'an impossible clock value is rejected before any query');

$pdo->prepare('INSERT INTO customers(name,phone,created_at,updated_at) VALUES(?,?,?,?)')->execute(['مشتری آزمون ساعت', '09121110000', $now, $now]);
$customer = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO appointments(tracking_code,customer_id,service_id,appointment_date,start_time,end_time,timezone,status,payment_method,service_name_snapshot,price_toman_snapshot,deposit_toman_snapshot,created_at,updated_at) VALUES(?,?,?,?,?,?,'Asia/Tehran','confirmed','none',?,250000,0,?,?)")
    ->execute(['TEST-TIME-1', $customer, $restricted, $date, '10:30', '11:00', 'محدود شده برای رزرو', $now, $now]);
$afterBooking = $availability->getSlots($date, $restricted, true);
$booked = array_values(array_filter($afterBooking, static fn(array $s): bool => $s['time'] === '10:30'))[0];
check($booked['available'] === false && $booked['state'] === 'unavailable', 'an existing appointment still blocks its restricted slot');
check(in_array('11:00', times(free($afterBooking)), true), 'the remaining window starts stay bookable');
check(str_contains(throws(static fn() => $availability->assertSlotAvailable($date, '10:30', $restricted, true)), 'دیگر در دسترس نیست'), 'booking a taken restricted slot is rejected');

// A past start inside the window keeps the familiar grey state.
$schedule->saveDateOverride($today, '08:00', '20:00', 60, true, null);
$pastSlots = $availability->getSlots($today, $restricted, true);
$past = array_values(array_filter($pastSlots, static fn(array $s): bool => $s['time'] === '08:00' || $s['time'] === '08:30'));
check($past === [] , 'a restricted service ignores hours before its own window even today');
$windowPast = array_values(array_filter($pastSlots, static fn(array $s): bool => $s['time'] === '10:00'));
check(count($windowPast) === 1, 'today still offers the restricted window');
if (Helpers::now()->format('H:i') > '10:00') {
    check($windowPast[0]['is_past'] === true && $windowPast[0]['state'] === 'past', 'a passed start inside the window is grey and not bookable');
} else {
    check($windowPast[0]['available'] === true, 'a future start inside the window is bookable today');
}
$schedule->resetDateOverride($today, true, null);

// Full-day closure and overrides keep winning over a service window.
$schedule->closeDay($date, true, null);
check($availability->getSlots($date, $massage, true) === [], 'closing the day removes every restricted slot');
$schedule->openDay($date, null);
check(times($availability->getSlots($date, $massage, true)) === ['10:00','11:00','12:00','13:00'], 'reopening the day restores the restricted window');
$schedule->saveDateOverride($date, '11:00', '13:00', 30, true, null);
check(times($availability->getSlots($date, $massage, true)) === ['11:00','12:00'], 'a temporary day schedule intersects the service window');
$schedule->saveDateOverride($date, '10:00', '12:00', 30, true, null);
check(times($availability->getSlots($date, $split, true)) === ['10:00','10:30','11:00','11:30'], 'a temporary day schedule keeps only the windows it still overlaps');
$schedule->resetDateOverride($date, true, null);

// A restricted window also narrows an interval-based override.
$schedule->saveDateOverride($date, '09:00', '18:00', 45, true, null);
$overrideSlots = $availability->getSlots($date, $split, true);
check(times($overrideSlots) === ['10:00','10:30','11:00','11:30','16:00','16:30','17:00','17:30'], 'a restricted service keeps its own duration step even when the day override is coarser');
$schedule->resetDateOverride($date, true, null);

// pricing_mode = call still works together with a restriction.
$pdo->prepare("UPDATE services SET pricing_mode='call',price_toman=0,deposit_percent=NULL,updated_at=:now WHERE id=:id")->execute(['now' => $now, 'id' => $massage]);
$callSlot = $availability->getSlots($date, $massage, true)[0];
check($callSlot['pricing_mode'] === 'call' && $callSlot['price_toman'] === 0 && $callSlot['deposit_toman'] === 0, 'a restricted call-for-coordination service never calculates a deposit');
check($callSlot['price_label'] === 'برای هماهنگی تماس بگیرید', 'a restricted call service keeps its Persian label');

// ------------------------------------------------------- public payloads ---
$active = (new AvailabilityService($pdo))->getActiveServices();
$massageRow = array_values(array_filter($active, static fn(array $s): bool => (int)$s['id'] === $massage))[0];
check($massageRow['allowed_time_ranges'] === [['start' => '10:00', 'end' => '14:00']], 'getActiveServices normalizes the stored JSON for the public API');
$plainRow = array_values(array_filter($active, static fn(array $s): bool => (int)$s['id'] === $plain))[0];
check($plainRow['allowed_time_ranges'] === [], 'getActiveServices reports an empty list for unrestricted services');

$pdo->prepare("UPDATE services SET allowed_time_ranges='not-json',updated_at=:now WHERE id=:id")->execute(['now' => $now, 'id' => $plain]);
check(str_contains(throws(static fn() => $availability->getSlots($date, $plain, true)), 'محدودیت ساعتی خدمت'), 'a corrupted restriction value fails loudly instead of silently opening all hours');
$pdo->prepare('UPDATE services SET allowed_time_ranges=NULL,updated_at=:now WHERE id=:id')->execute(['now' => $now, 'id' => $plain]);

// Admin catalog table + editor payload carry the restriction.
$adminSource = (string)file_get_contents(dirname(__DIR__).'/admin/catalog.php');
check(str_contains($adminSource, 'allowed_time_ranges') && str_contains($adminSource, 'ساعت‌های مجاز'), 'the admin catalog table shows the allowed hours column');
$catalogJs = (string)file_get_contents(dirname(__DIR__).'/admin/assets/catalog.js');
check(str_contains($catalogJs, 'time_restriction_enabled') && str_contains($catalogJs, 'allowed_time_ranges'), 'the catalog editor submits the restriction fields');
check(str_contains($catalogJs, 'DURATION_PRESETS') && str_contains($catalogJs, 'مدت دلخواه'), 'the catalog editor offers duration presets plus a manual value');
check(substr_count($catalogSource, "compact('name','price','pricingMode'") === 2, 'service create and update still bind every catalog value');
$publicJs = (string)file_get_contents(dirname(__DIR__).'/assets/app.js');
check(str_contains($publicJs, 'slot-window') && str_contains($publicJs, 'slot-until'), 'the public form renders window groups and slot end times');

// Backup archive must carry the new column (schema version 17).
$backupPath = BackupService::create($pdo, 'time-restriction-regression');
$info = DataArchive::inspect($backupPath);
check((int)$info['schema_version'] === 17, 'a new backup reports schema version 17');
check(in_array('allowed_time_ranges', $info['header']['tables']['services']['columns'], true), 'the backup format includes services.allowed_time_ranges');
@unlink($backupPath);

echo "All service time-restriction regression checks passed.\n";
