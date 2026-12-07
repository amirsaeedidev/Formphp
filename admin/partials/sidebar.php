<?php
use App\Auth;
use App\Helpers;
$activePage = $activePage ?? 'dashboard';
$brand = trim((string) \App\Settings::get('brand_name', 'امیر')) ?: 'امیر';
$sidebarProfileUrl=brand_profile_url();
function sideIcon(string $name): string {
    $paths = [
        'grid'=>'<rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="7" rx="2"/><rect x="3" y="14" width="7" height="7" rx="2"/><rect x="14" y="14" width="7" height="7" rx="2"/>',
        'calendar'=>'<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/>',
        'users'=>'<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
        'user'=>'<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'scissors'=>'<circle cx="6" cy="7" r="3"/><circle cx="6" cy="17" r="3"/><path d="m8.6 8.5 11.4 6.5M8.6 15.5 20 9M14.5 12 20 5"/>',
        'wallet'=>'<path d="M20 7V5a2 2 0 0 0-2-2H5a3 3 0 0 0 0 6h16v10a2 2 0 0 1-2 2H5a3 3 0 0 1-3-3V6"/><path d="M16 13h2"/>',
        'message'=>'<path d="M21 15a4 4 0 0 1-4 4H8l-5 3V7a4 4 0 0 1 4-4h10a4 4 0 0 1 4 4z"/>',
        'chart'=>'<path d="M3 3v18h18"/><path d="m7 16 4-5 4 3 5-7"/>',
        'clock'=>'<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'location'=>'<path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/>',
        'settings'=>'<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-2.8 2.8-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.6v.2h-4V21a1.7 1.7 0 0 0-1-1.6 1.7 1.7 0 0 0-1.9.3l-.1.1L4.2 17l.1-.1a1.7 1.7 0 0 0 .3-1.9A1.7 1.7 0 0 0 3 14H2.8v-4H3a1.7 1.7 0 0 0 1.6-1 1.7 1.7 0 0 0-.3-1.9L4.2 7 7 4.2l.1.1a1.7 1.7 0 0 0 1.9.3A1.7 1.7 0 0 0 10 3V2.8h4V3a1.7 1.7 0 0 0 1 1.6 1.7 1.7 0 0 0 1.9-.3l.1-.1L19.8 7l-.1.1a1.7 1.7 0 0 0-.3 1.9 1.7 1.7 0 0 0 1.6 1h.2v4H21a1.7 1.7 0 0 0-1.6 1Z"/>',
        'activity'=>'<path d="M3 12h4l2-7 4 14 2-7h6"/>',
    ];
    return '<svg viewBox="0 0 24 24" aria-hidden="true">'.($paths[$name] ?? $paths['grid']).'</svg>';
}
?>
<div id="sidebarOverlay" class="sidebar-overlay"></div>
<aside id="adminSidebar" class="admin-sidebar" aria-label="منوی مدیریت">
  <div class="sidebar-brand">
    <span class="sidebar-logo"><?php if($sidebarProfileUrl!==''):?><img src="<?=Helpers::e($sidebarProfileUrl)?>" alt="" width="38" height="38"><?php else:?><?= Helpers::e(mb_substr($brand,0,1)) ?><?php endif;?></span>
    <span><strong><?= Helpers::e($brand) ?></strong><small>پنل مدیریت</small></span>
    <button id="closeSidebar" class="sidebar-close" type="button" aria-label="بستن منو"><svg viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
  </div>
  <nav class="sidebar-nav">
    <span class="nav-label">مدیریت</span>
    <a class="nav-item <?= $activePage === 'dashboard' ? 'is-active' : '' ?>" href="<?= app_url('/admin/index.php') ?>"><?= sideIcon('grid') ?><span>داشبورد</span></a>
    <button class="nav-item nav-parent is-open" type="button" aria-expanded="true"><?= sideIcon('calendar') ?><span>نوبت‌ها</span><svg class="nav-chevron" viewBox="0 0 24 24"><path d="m9 18 6-6-6-6"/></svg></button>
    <div class="nav-submenu">
      <?php if(Auth::can('settings.manage')):?><a class="<?= $activePage === 'schedule' ? 'is-active' : '' ?>" href="<?= app_url('/admin/schedule.php') ?>">تقویم رزرو</a><?php endif;?>
      <a class="<?= $activePage === 'calendar' ? 'is-active' : '' ?>" href="<?= app_url('/admin/calendar.php') ?>">تقویم نوبت‌ها</a>
      <a class="<?= $activePage === 'appointments' ? 'is-active' : '' ?>" href="<?= app_url('/admin/appointments.php?status=pending_review') ?>">در انتظار تأیید</a>
      <a href="<?= app_url('/admin/appointments.php?status=confirmed') ?>">تأیید شده</a>
      <a href="<?= app_url('/admin/appointments.php?status=rejected') ?>">رد شده</a>
      <a href="<?= app_url('/admin/appointments.php?status=cancelled') ?>">لغو شده</a>
    </div>
    <a class="nav-item <?= $activePage === 'customers' ? 'is-active' : '' ?>" href="<?= app_url('/admin/customers.php') ?>"><?= sideIcon('users') ?><span>مشتریان</span></a>
    <?php if(Auth::can('services.manage')):?><a class="nav-item <?= $activePage === 'catalog' ? 'is-active' : '' ?>" href="<?= app_url('/admin/catalog.php#services') ?>"><?= sideIcon('scissors') ?><span>خدمات</span></a><?php endif;?>
    <button class="nav-item nav-parent <?= $activePage === 'payments' ? 'is-active' : '' ?>" type="button" aria-expanded="false"><?= sideIcon('wallet') ?><span>پرداخت‌ها</span><svg class="nav-chevron" viewBox="0 0 24 24"><path d="m9 18 6-6-6-6"/></svg></button>
    <div class="nav-submenu" hidden><a href="<?= app_url('/admin/payments.php?method=card_transfer') ?>">رسیدهای کارت‌به‌کارت</a><a href="<?= app_url('/admin/payments.php') ?>">همه پرداخت‌ها</a></div>
    <?php if(Auth::can('sms.view')):?><button class="nav-item nav-parent <?= $activePage === 'sms' ? 'is-active' : '' ?>" type="button" aria-expanded="false"><?= sideIcon('message') ?><span>پیامک</span><svg class="nav-chevron" viewBox="0 0 24 24"><path d="m9 18 6-6-6-6"/></svg></button>
    <div class="nav-submenu" hidden><a href="<?= app_url('/admin/sms.php') ?>">لاگ پیامک‌ها</a><?php if(Auth::can('settings.manage')):?><a href="<?= app_url('/admin/settings.php#sms') ?>">تنظیمات پیامک</a><?php endif;?></div><?php endif;?>
    <?php if(Auth::can('reports.view')):?><a class="nav-item <?= $activePage === 'reports' ? 'is-active' : '' ?>" href="<?= app_url('/admin/reports.php') ?>"><?= sideIcon('chart') ?><span>گزارشات</span></a><?php endif;?>
    <a class="nav-item <?= $activePage === 'waiting' ? 'is-active' : '' ?>" href="<?= app_url('/admin/waiting-list.php') ?>"><?= sideIcon('clock') ?><span>درخواست‌های انتظار</span></a>
    <span class="nav-label nav-label-bottom">سیستم</span>
    <?php if(Auth::can('settings.manage')):?><a class="nav-item <?= $activePage === 'settings' ? 'is-active' : '' ?>" href="<?= app_url('/admin/settings.php') ?>"><?= sideIcon('settings') ?><span>تنظیمات</span></a><?php endif;?>
    <?php if(Auth::can('activity.view')):?><a class="nav-item <?= $activePage === 'activity' ? 'is-active' : '' ?>" href="<?= app_url('/admin/activity.php') ?>"><?= sideIcon('activity') ?><span>لاگ فعالیت‌ها</span></a><?php endif;?>
  </nav>
  <div class="sidebar-foot"><span class="system-dot"></span><span><strong>سامانه فعال است</strong><small>داده‌ها مستقیم از پایگاه‌داده</small></span></div>
</aside>
