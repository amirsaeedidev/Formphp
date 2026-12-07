<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\Auth;
use App\Helpers;
use App\Jalali;

Auth::requirePermission('appointments.manage');
$activePage='calendar';$pageTitle='تقویم نوبت‌ها';$pageSubtitle='مدیریت کامل برنامه و ظرفیت نوبت‌ها';
$today=Helpers::today();[$todayJy,$todayJm]=Jalali::isoToJalali($today);$selectedDate=(string)($_GET['date']??'');$parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$selectedDate);if(!$parsed||$parsed->format('Y-m-d')!==$selectedDate)$selectedDate='';[$currentJy,$currentJm]=Jalali::isoToJalali($selectedDate?:$today);
?>
<!doctype html><html lang="fa" dir="rtl" data-theme="light"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="app-base" content="<?=Helpers::e(app_base_path())?>"><meta name="theme-color" content="#f7f8fc"><meta name="csrf-token" content="<?= Helpers::e(Helpers::csrfToken()) ?>"><title>تقویم نوبت‌ها</title><link rel="icon" href="<?=Helpers::e(brand_favicon_url())?>"><link rel="stylesheet" href="<?= app_url('/admin/assets/admin.css?v=3.5.0') ?>"><link rel="stylesheet" href="<?=app_url('/admin/assets/admin-enhancements.css?v=1.2.0')?>"><link rel="stylesheet" href="<?= app_url('/admin/assets/calendar.css?v=3.5.0') ?>"></head>
<body class="admin-body" data-page="calendar" data-jy="<?= (int)$currentJy ?>" data-jm="<?= (int)$currentJm ?>" data-today-jy="<?= (int)$todayJy ?>" data-today-jm="<?= (int)$todayJm ?>" data-selected-date="<?= Helpers::e($selectedDate) ?>">
<?php require __DIR__.'/partials/sidebar.php'; ?><div class="admin-main"><?php require __DIR__.'/partials/topbar.php'; ?>
<main class="dashboard-content calendar-content">
  <section class="panel calendar-toolbar">
    <div class="calendar-nav"><button id="nextMonth" class="calendar-arrow" type="button" aria-label="ماه بعد"><svg viewBox="0 0 24 24"><path d="m9 18 6-6-6-6"/></svg></button><div class="month-selectors"><label><span class="visually-hidden">ماه شمسی</span><select id="jalaliMonth" class="filter-control"><?php foreach(Jalali::MONTHS as $num=>$name):?><option value="<?=$num?>" <?=$num===$currentJm?'selected':''?>><?=Helpers::e($name)?></option><?php endforeach;?></select></label><label><span class="visually-hidden">سال شمسی</span><select id="jalaliYear" class="filter-control"><?php for($year=$currentJy-3;$year<=$currentJy+4;$year++):?><option value="<?=$year?>" <?=$year===$currentJy?'selected':''?>><?=Helpers::faNumber($year)?></option><?php endfor;?></select></label></div><button id="prevMonth" class="calendar-arrow" type="button" aria-label="ماه قبل"><svg viewBox="0 0 24 24"><path d="m15 18-6-6 6-6"/></svg></button><button id="todayButton" class="today-button" type="button">امروز</button></div>
    <div class="view-switch" role="group" aria-label="نوع نمایش"><button type="button" data-view="month" class="is-active">ماه</button><button type="button" data-view="week">هفته</button><button type="button" data-view="day">روز</button></div>
  </section>

  <section class="panel calendar-filters">
    <div class="search-field"><svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg><input id="calendarSearch" type="search" placeholder="جستجوی نام، موبایل یا کد پیگیری"></div>
    <select id="serviceFilter" class="filter-control"><option value="">همه خدمات</option></select>
    <select id="statusFilter" class="filter-control"><option value="">همه وضعیت‌ها</option><option value="confirmed">تأیید شده</option><option value="pending_review">در انتظار تأیید</option><option value="rejected">رد شده</option><option value="cancelled">لغو شده</option><option value="completed">انجام شده</option><option value="no_show">عدم مراجعه</option><option value="expired">منقضی شده</option></select>
    <button id="clearFilters" class="clear-filters" type="button">پاک‌کردن فیلترها</button>
  </section>

  <div class="calendar-layout">
    <section class="panel calendar-card">
      <div class="calendar-card-head"><div><h2 id="calendarTitle">—</h2><p id="calendarSubtitle">در حال دریافت تقویم جلالی…</p></div><div class="capacity-legend"><span><i class="open"></i>آزاد</span><span><i class="limited"></i>محدود</span><span><i class="full"></i>تکمیل</span><span><i class="closed"></i>تعطیل</span></div></div>
      <div id="monthView" class="month-view">
        <div class="weekday-row"><?php foreach(Jalali::WEEKDAYS as $day):?><span><?=$day?></span><?php endforeach;?></div>
        <div id="calendarGrid" class="calendar-grid"><div class="calendar-loading"><span></span><p>در حال دریافت اطلاعات ماه…</p></div></div>
      </div>
      <div id="weekView" class="week-view" hidden></div>
      <div id="singleDayView" class="single-day-view" hidden></div>
    </section>

    <aside class="panel day-detail">
      <div class="day-detail-head"><div><span id="selectedWeekday">روز انتخاب‌شده</span><h2 id="selectedJalaliDate">یک روز را انتخاب کنید</h2></div><span id="selectedDayBadge" class="day-total-badge">۰ نوبت</span></div>
      <div id="dayStats" class="day-stats"><div><span>کل نوبت‌ها</span><strong>۰</strong></div><div><span>تأیید شده</span><strong>۰</strong></div><div><span>در انتظار</span><strong>۰</strong></div><div><span>درآمد روز</span><strong>۰ تومان</strong></div></div>
      <div class="day-appointment-head"><strong>برنامه روز</strong><span>به ترتیب ساعت</span></div>
      <div id="calendarAppointments" class="calendar-appointments"><div class="calendar-empty"><svg viewBox="0 0 24 24"><path d="M8 2v4M16 2v4M3 9h18M5 4h14a2 2 0 0 1 2 2v15H3V6a2 2 0 0 1 2-2Z"/></svg><strong>هنوز روزی انتخاب نشده است</strong><p>برای مشاهده نوبت‌ها، یک روز را لمس کنید.</p></div></div>
    </aside>
  </div>
</main></div>
<div id="toast" class="admin-toast" role="status" aria-live="polite" aria-atomic="true"></div><div id="actionModal" class="modal-shell" hidden><div class="modal-backdrop" data-close-modal></div><section class="admin-modal" role="dialog" aria-modal="true" aria-labelledby="modalTitle"><button class="modal-close" type="button" data-close-modal aria-label="بستن"><svg viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></svg></button><div id="modalContent"></div></section></div>
<script src="<?= app_url('/admin/assets/admin.js?v=3.5.0') ?>" defer></script><script src="<?= app_url('/admin/assets/calendar.js?v=3.5.0') ?>" defer></script>
</body></html>
