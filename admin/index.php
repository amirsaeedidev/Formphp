<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Auth;
use App\Helpers;

Auth::requirePermission('dashboard.view');
$activePage = 'dashboard';
$pageTitle = 'داشبورد';
$pageSubtitle = 'خلاصه وضعیت کسب‌وکار شما';
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="light">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="app-base" content="<?=Helpers::e(app_base_path())?>">
  <meta name="theme-color" content="#f7f8fc"><meta name="csrf-token" content="<?= Helpers::e(Helpers::csrfToken()) ?>">
  <title>داشبورد مدیریت</title><link rel="icon" href="<?=Helpers::e(brand_favicon_url())?>"><link rel="stylesheet" href="<?= app_url('/admin/assets/admin.css?v=3.5.0') ?>"><link rel="stylesheet" href="<?=app_url('/admin/assets/admin-enhancements.css?v=1.2.0')?>">
</head>
<body class="admin-body" data-page="dashboard">
<?php require __DIR__ . '/partials/sidebar.php'; ?>
<div class="admin-main">
  <?php require __DIR__ . '/partials/topbar.php'; ?>
  <main class="dashboard-content">
    <?php if ((int)(Auth::user()['must_change_password'] ?? 0) === 1): ?>
      <div class="security-banner"><span><svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/><path d="M12 8v5M12 17h.01"/></svg></span><div><strong>امنیت حساب مدیریت</strong><p>رمز اولیه را از بخش تنظیمات حساب تغییر دهید.</p></div><a href="<?= app_url('/admin/settings.php#account') ?>">تغییر رمز</a></div>
    <?php endif; ?>

    <section class="attention-bar finalization-center" aria-label="مرکز نهایی‌سازی نوبت">
      <div class="attention-copy"><span class="waiting-list-icon"><img src="<?=app_url('/assets/icons/waiting-list-icon.svg')?>" width="42" height="42" alt=""></span><div><strong>مرکز نهایی‌سازی نوبت</strong><p>درخواست‌های تازه را از یک مسیر بررسی، تأیید و در صورت نیاز جابه‌جا کنید.</p></div></div>
      <div class="attention-actions single-action">
        <a class="attention-action primary finalization-link" href="<?= app_url('/admin/payments.php?queue=1') ?>"><b id="pendingFinalizationCount">—</b><span>لیست انتظار</span><em>بررسی پرداخت، ثبت نهایی و تغییر زمان</em><svg viewBox="0 0 24 24"><path d="m15 18-6-6 6-6"/></svg></a>
      </div>
    </section>

    <section class="stats-grid" aria-label="آمار امروز">
      <article class="stat-card stat-lilac" data-stat="appointments"><div class="stat-top"><span class="stat-icon"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M8 3v4M16 3v4M3 10h18M8 14h2M14 14h2M8 18h2"/></svg></span><span class="stat-change skeleton-line"></span></div><p>نوبت‌های امروز</p><strong class="stat-value skeleton-text">—</strong><small>بر پایه نوبت‌های ثبت‌شده</small></article>
      <article class="stat-card stat-pink" data-stat="customers"><div class="stat-top"><span class="stat-icon"><svg viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6M22 11h-6"/></svg></span><span class="stat-change skeleton-line"></span></div><p>مشتریان امروز</p><strong class="stat-value skeleton-text">—</strong><small>مشتریان جدید ثبت‌شده</small></article>
      <article class="stat-card stat-blue" data-stat="revenue"><div class="stat-top"><span class="stat-icon"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="15" rx="3"/><path d="M3 10h18M8 15h3"/></svg></span><span class="stat-change skeleton-line"></span></div><p>درآمد امروز</p><strong class="stat-value stat-money skeleton-text">—</strong><small>پرداخت‌های تأییدشده</small></article>
      <article class="stat-card stat-sky" data-stat="receipts"><div class="stat-top"><span class="stat-icon"><svg viewBox="0 0 24 24"><path d="M6 2h9l4 4v16H6z"/><path d="M14 2v5h5M9 13h6M9 17h4"/></svg></span><span class="stat-change skeleton-line"></span></div><p>رسیدهای در انتظار بررسی</p><strong class="stat-value skeleton-text">—</strong><small>نیازمند اقدام مدیر</small></article>
    </section>

    <section id="upcoming" class="panel upcoming-panel">
      <div class="panel-heading"><div><span class="heading-icon"><svg viewBox="0 0 24 24"><path d="M8 2v4M16 2v4M3 9h18M5 4h14a2 2 0 0 1 2 2v15H3V6a2 2 0 0 1 2-2Z"/></svg></span><span><h2>نوبت‌های پیش‌رو</h2><p>بررسی و مدیریت سریع سه روز آینده</p></span></div><a class="text-link" href="<?= app_url('/admin/calendar.php') ?>">تقویم کامل<svg viewBox="0 0 24 24"><path d="m15 18-6-6 6-6"/></svg></a></div>
      <div id="dayTabs" class="day-tabs" role="tablist"><div class="day-tab-skeleton"></div><div class="day-tab-skeleton"></div><div class="day-tab-skeleton"></div></div>
      <div class="appointment-list-head"><strong id="selectedDayTitle">نوبت‌های روز</strong><span id="selectedDayCount"></span></div>
      <div id="appointmentList" class="appointment-list"><div class="list-skeleton"></div><div class="list-skeleton"></div></div>
      <div class="panel-footer"><a href="<?= app_url('/admin/calendar.php') ?>">مشاهده همه نوبت‌ها<svg viewBox="0 0 24 24"><path d="m15 18-6-6 6-6"/></svg></a></div>
    </section>

    <section class="charts-grid">
      <article class="panel chart-panel">
        <div class="panel-heading chart-heading"><div><span class="heading-icon lilac"><svg viewBox="0 0 24 24"><path d="M3 3v18h18M7 16l4-5 4 3 5-7"/></svg></span><span><h2>روند تعداد مشتریان</h2><p>تغییرات ثبت مشتری در بازه انتخابی</p></span></div><label class="select-wrap"><span class="visually-hidden">بازه نمودار مشتریان</span><select id="customerRange"><option value="1">امروز</option><option value="7" selected>۷ روز</option><option value="30">۳۰ روز</option><option value="90">۳ ماه</option><option value="180">۶ ماه</option><option value="366">امسال</option></select><svg viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></svg></label></div>
        <div id="customerChart" class="modern-chart" data-unit="مشتری"><div class="chart-skeleton"></div></div>
      </article>
      <article class="panel chart-panel">
        <div class="panel-heading chart-heading"><div><span class="heading-icon blue"><svg viewBox="0 0 24 24"><path d="M3 3v18h18M7 15l4-4 3 2 6-7"/><path d="M7 20h13v-4l-6-1-3-2-4 3z"/></svg></span><span><h2>روند درآمد</h2><p>جمع پرداخت‌های تأییدشده</p></span></div><div id="revenueGroup" class="segmented"><button data-group="daily" class="is-active" type="button">روزانه</button><button data-group="weekly" type="button">هفتگی</button><button data-group="monthly" type="button">ماهانه</button></div></div>
        <div id="revenueChart" class="modern-chart" data-unit="تومان"><div class="chart-skeleton"></div></div>
      </article>
    </section>

    <section class="overview-grid">
      <article class="panel status-panel">
        <div class="panel-heading"><div><span class="heading-icon pink"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 3v9l7 4"/></svg></span><span><h2>وضعیت نوبت‌ها</h2><p>توزیع وضعیت‌های ماه جاری</p></span></div></div>
        <div class="donut-wrap"><div id="statusDonut" class="donut-chart"><svg viewBox="0 0 120 120"><circle class="donut-track" cx="60" cy="60" r="45"/><g id="donutSegments"></g></svg><div class="donut-center"><strong id="donutTotal">—</strong><span>کل نوبت</span></div></div><div id="statusLegend" class="status-legend"></div></div>
      </article>
      <article class="panel performance-panel">
        <div class="panel-heading"><div><span class="heading-icon sky"><svg viewBox="0 0 24 24"><path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/></svg></span><span><h2>عملکرد این ماه</h2><p>شاخص‌های واقعی ماه جاری</p></span></div></div>
        <div id="performanceGrid" class="performance-grid"><div><span>تعداد کل نوبت‌ها</span><strong data-performance="appointments">—</strong></div><div><span>تعداد مشتریان</span><strong data-performance="customers">—</strong></div><div class="wide"><span>درآمد</span><strong data-performance="revenue">—</strong></div><div><span>نرخ لغو</span><strong data-performance="cancel_rate">—</strong></div><div><span>عدم مراجعه</span><strong data-performance="no_show_rate">—</strong></div></div>
      </article>
    </section>

    <section class="lists-grid">
      <article id="receipts" class="panel data-panel">
        <div class="panel-heading"><div><span class="heading-icon pink"><svg viewBox="0 0 24 24"><path d="M6 2h9l4 4v16H6z"/><path d="M14 2v5h5M9 13h6M9 17h4"/></svg></span><span><h2>رسیدهای در انتظار بررسی</h2><p>اولویت‌بندی‌شده بر اساس وضعیت</p></span></div><a class="text-link" href="<?= app_url('/admin/payments.php') ?>">همه رسیدها</a></div>
        <div id="receiptList" class="data-list"><div class="list-skeleton"></div></div>
      </article>
      <article class="panel data-panel">
        <div class="panel-heading"><div><span class="heading-icon lilac"><svg viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M18 8h4M20 6v4"/></svg></span><span><h2>مشتریان اخیر</h2><p>آخرین مشتریان ثبت‌شده</p></span></div><a class="text-link" href="<?= app_url('/admin/customers.php') ?>">همه مشتریان</a></div>
        <div id="customerList" class="data-list"><div class="list-skeleton"></div></div>
      </article>
    </section>

    <section class="panel quick-panel">
      <div class="panel-heading"><div><span class="heading-icon blue"><svg viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg></span><span><h2>دسترسی سریع</h2><p>عملیات پرکاربرد مدیریت</p></span></div></div>
      <div class="quick-grid">
        <a href="<?= app_url('/') ?>" target="_blank"><span><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M8 3v4M16 3v4M12 13v5M9.5 15.5h5"/></svg></span><strong>رزرو نوبت جدید</strong><small>بازکردن فرم رزرو</small></a>
        <a href="<?= app_url('/admin/customers.php?action=new') ?>"><span><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0M19 8v6M22 11h-6"/></svg></span><strong>افزودن مشتری</strong><small>ثبت پرونده جدید</small></a>
        <?php if(Auth::can('services.manage')):?><a href="<?= app_url('/admin/catalog.php?action=service#services') ?>"><span><svg viewBox="0 0 24 24"><circle cx="6" cy="7" r="3"/><circle cx="6" cy="17" r="3"/><path d="m8.6 8.5 11.4 6.5M8.6 15.5 20 9"/></svg></span><strong>افزودن خدمت</strong><small>قیمت و مدت خدمت</small></a><?php endif;?>
        <?php if(Auth::can('settings.manage')):?><a href="<?= app_url('/admin/settings.php#sms') ?>"><span><svg viewBox="0 0 24 24"><path d="M21 15a4 4 0 0 1-4 4H8l-5 3V7a4 4 0 0 1 4-4h10a4 4 0 0 1 4 4z"/></svg></span><strong>تنظیمات پیامک</strong><small>سرویس‌دهنده و متن‌ها</small></a><?php endif;?>
        <a href="#receipts"><span><svg viewBox="0 0 24 24"><path d="M6 2h9l4 4v16H6z"/><path d="M14 2v5h5M9 13h6"/></svg></span><strong>بررسی رسیدها</strong><small>پرداخت‌های منتظر</small></a>
      </div>
    </section>
  </main>
</div>
<div id="toast" class="admin-toast" role="status" aria-live="polite" aria-atomic="true"></div>
<div id="actionModal" class="modal-shell" hidden><div class="modal-backdrop" data-close-modal></div><section class="admin-modal" role="dialog" aria-modal="true" aria-labelledby="modalTitle"><button class="modal-close" type="button" data-close-modal aria-label="بستن"><svg viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></svg></button><div id="modalContent"></div></section></div>
<script src="<?= app_url('/admin/assets/admin.js?v=3.5.0') ?>" defer></script><script src="<?= app_url('/admin/assets/dashboard.js?v=3.5.0') ?>" defer></script>
</body></html>
