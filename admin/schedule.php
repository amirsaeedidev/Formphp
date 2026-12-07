<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\Auth;
use App\Helpers;
use App\Jalali;

Auth::requirePermission('settings.manage');
$activePage='schedule';$pageTitle='تقویم رزرو';$pageSubtitle='برنامه هفتگی و استثناهای هر تاریخ';
$today=Helpers::today();[$todayJy,$todayJm]=Jalali::isoToJalali($today);
$selectedDate=trim((string)($_GET['date']??''));$parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$selectedDate,new DateTimeZone('Asia/Tehran'));if(!$parsed||$parsed->format('Y-m-d')!==$selectedDate)$selectedDate=$today;[$initialJy,$initialJm]=Jalali::isoToJalali($selectedDate);
?>
<!doctype html><html lang="fa" dir="rtl" data-theme="light"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="app-base" content="<?=Helpers::e(app_base_path())?>"><meta name="theme-color" content="#f7f8fc"><meta name="csrf-token" content="<?=Helpers::e(Helpers::csrfToken())?>"><title>تقویم رزرو</title><link rel="icon" href="<?=Helpers::e(brand_favicon_url())?>"><link rel="stylesheet" href="<?=app_url('/admin/assets/admin.css?v=3.8.0')?>"><link rel="stylesheet" href="<?=app_url('/admin/assets/admin-enhancements.css?v=1.2.0')?>"><link rel="stylesheet" href="<?=app_url('/admin/assets/schedule.css?v=1.1.0')?>"><link rel="stylesheet" href="<?=app_url('/admin/assets/schedule-enhancements.css?v=1.1.0')?>"></head>
<body class="admin-body" data-page="schedule" data-jy="<?=(int)$initialJy?>" data-jm="<?=(int)$initialJm?>" data-today-jy="<?=(int)$todayJy?>" data-today-jm="<?=(int)$todayJm?>" data-today="<?=Helpers::e($today)?>" data-selected-date="<?=Helpers::e($selectedDate)?>">
<?php require __DIR__.'/partials/sidebar.php';?><div class="admin-main"><?php require __DIR__.'/partials/topbar.php';?>
<main class="dashboard-content schedule-content">
  <section class="schedule-intro">
    <div><span class="eyebrow">کنترل یکپارچه ظرفیت</span><h2>زمان‌بندی رزرو، بدون تداخل با نوبت‌ها</h2><p>ابتدا الگوی هفتگی را بسازید؛ سپس فقط برای تاریخ‌های خاص، ساعت یا روز را ببندید و باز کنید.</p></div>
    <nav class="schedule-jump" aria-label="بخش‌های صفحه"><a href="#weeklySchedule">برنامه هفتگی</a><a href="#bookingCalendar">استثناهای تاریخ</a></nav>
  </section>

  <section id="scheduleSummary" class="schedule-summary" aria-label="خلاصه امروز">
    <?php foreach([['رزروهای امروز','calendar'],['ساعت‌های آزاد','check'],['ساعت‌های بسته','lock'],['رزروهای انجام‌شده','done']] as[$label,$icon]):?>
    <article class="summary-card is-loading"><span class="summary-icon" data-icon="<?=$icon?>"></span><div><small><?=$label?></small><strong>—</strong><p>در حال محاسبه</p></div></article><?php endforeach;?>
  </section>

  <section id="weeklySchedule" class="panel schedule-panel">
    <header class="schedule-section-head"><div><span class="section-kicker">الگوی پایه</span><h2>ساعت کاری هفتگی</h2><p>برای هر روز حالت یکسره یا دو بازه با زمان استراحت انتخاب کنید؛ پایان هر بازه، ساعت شروع نوبت نیست.</p></div><span class="sync-note"><i></i>مبنای رزرو عمومی</span></header>
    <div class="schedule-defaults">
      <div class="schedule-field"><label for="defaultStart">شروع پیش‌فرض</label><input id="defaultStart" type="time" value="09:00" required></div>
      <div class="schedule-field"><label for="defaultEnd">پایان پیش‌فرض</label><input id="defaultEnd" type="time" value="22:00" required></div>
      <div class="schedule-field"><label for="defaultInterval">فاصله شروع نوبت</label><div class="input-suffix"><input id="defaultInterval" type="number" min="5" max="720" step="5" value="60" inputmode="numeric"><span>دقیقه</span></div></div>
      <div class="schedule-field"><label for="advanceDays">افق مدیریت</label><div class="input-suffix"><input id="advanceDays" type="number" min="2" max="365" value="60" inputmode="numeric"><span>روز</span></div></div>
      <div class="schedule-field"><label for="publicBookingDays">روزهای فرم عمومی</label><div class="input-suffix"><input id="publicBookingDays" type="number" min="3" max="10" value="3" inputmode="numeric"><span>روز</span></div></div>
      <button id="applyDefaults" class="soft-action" type="button">اعمال روی روزهای فعال</button>
    </div>
    <div id="weeklyDays" class="weekly-days" aria-live="polite"><div class="schedule-loading"><span></span><p>در حال دریافت برنامه هفتگی…</p></div></div>
    <div class="weekly-footer">
      <div class="boundary-tip"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg><span>نمونه: ۰۹:۰۰ تا ۲۲:۰۰ با فاصله ۶۰ دقیقه، دقیقاً ۱۳ شروع از ۰۹:۰۰ تا ۲۱:۰۰ می‌سازد.</span></div>
      <button id="saveWeekly" class="primary-action" type="button"><span>ذخیره برنامه هفتگی</span></button>
    </div>
    <div class="copy-weekly">
      <div><strong>کپی برنامه یک روز</strong><p>تنظیمات روز مبدأ را روی چند روز دیگر اعمال کنید.</p></div>
      <label><span>روز مبدأ</span><select id="copySource"><?php foreach(Jalali::WEEKDAYS as$i=>$day):?><option value="<?=$i?>"><?=$day?></option><?php endforeach;?></select></label>
      <div class="copy-target-wrap"><div class="copy-target-actions"><span id="copyTargetSummary">روز مقصد را انتخاب کنید</span><button id="selectAllCopyTargets" type="button">انتخاب همه</button><button id="clearCopyTargets" type="button">پاک‌کردن</button></div><div id="copyTargets" class="copy-targets"><?php foreach(Jalali::WEEKDAYS as$i=>$day):?><label><input type="checkbox" value="<?=$i?>"><span><?=$day?></span></label><?php endforeach;?></div></div>
      <button id="copyWeekly" class="outline-action" type="button">کپی و ذخیره روی مقصدها</button>
    </div>
  </section>

  <section id="bookingCalendar" class="schedule-calendar-section">
    <div class="panel schedule-calendar-card">
      <header class="schedule-section-head calendar-head"><div><span class="section-kicker">استثنای تاریخ مشخص</span><h2>تقویم رزرو</h2><p>تغییرات این بخش، برنامه عمومی هفتگی را دست‌کاری نمی‌کند.</p></div><div class="calendar-legend"><span><i class="open"></i>باز</span><span><i class="reserved"></i>رزرو</span><span><i class="blocked"></i>بسته</span><span><i class="closed"></i>تعطیل</span></div></header>
      <div class="schedule-calendar-toolbar">
        <div class="month-nav"><button id="scheduleNextMonth" type="button" aria-label="ماه بعد"><svg viewBox="0 0 24 24"><path d="m9 18 6-6-6-6"/></svg></button><strong id="scheduleMonthLabel">—</strong><button id="schedulePrevMonth" type="button" aria-label="ماه قبل"><svg viewBox="0 0 24 24"><path d="m15 18-6-6 6-6"/></svg></button></div>
        <button id="scheduleToday" class="today-action" type="button">برو به امروز</button>
      </div>
      <div class="schedule-weekdays"><?php foreach(Jalali::WEEKDAYS as$day):?><span><?=$day?></span><?php endforeach;?></div>
      <div id="scheduleCalendarGrid" class="schedule-calendar-grid"><div class="schedule-loading"><span></span><p>در حال دریافت تقویم…</p></div></div>
    </div>

    <aside class="panel date-editor" id="dateEditor">
      <header class="date-editor-head"><div><span id="selectedDateSource" class="date-source">یک تاریخ انتخاب کنید</span><h2 id="selectedDateLabel">برنامه روز</h2><p id="selectedDateMeta">وضعیت ساعت‌ها را اینجا می‌بینید.</p></div><button id="toggleDayClosed" class="danger-outline" type="button" disabled>بستن روز</button></header>
      <div id="dateEditorBody" class="date-editor-body">
        <div class="date-empty"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg><strong>یک تاریخ را انتخاب کنید</strong><p>برای مدیریت ساعت‌های همان روز، روی خانه تقویم بزنید.</p></div>
      </div>
    </aside>
  </section>
</main></div>

<dialog id="scheduleConfirm" class="schedule-dialog" aria-labelledby="confirmTitle"><form method="dialog"><span class="dialog-symbol"><svg viewBox="0 0 24 24"><path d="M12 3 2.8 20h18.4L12 3Z"/><path d="M12 9v5M12 17h.01"/></svg></span><h2 id="confirmTitle">تأیید تغییر برنامه</h2><p id="confirmMessage"></p><div id="confirmDetails" class="confirm-details" hidden></div><div class="dialog-actions"><button value="cancel" class="outline-action">انصراف</button><button value="confirm" class="danger-action">تأیید و ادامه</button></div></form></dialog>
<div id="toast" class="admin-toast" role="status" aria-live="polite" aria-atomic="true"></div>
<script src="<?=app_url('/admin/assets/admin.js?v=3.6.0')?>" defer></script><script src="<?=app_url('/admin/assets/schedule.js?v=1.4.0')?>" defer></script>
</body></html>
