<?php
use App\Auth;
use App\Helpers;
$admin = Auth::user();
$pageTitle = $pageTitle ?? 'داشبورد';
$pageSubtitle = $pageSubtitle ?? 'خلاصه وضعیت کسب‌وکار شما';
$roleLabels=['owner'=>'مالک سامانه','manager'=>'مدیر','operator'=>'اپراتور'];
$profileUrl=brand_profile_url();
?>
<header class="admin-topbar">
  <div class="topbar-title">
    <button id="openSidebar" class="icon-button mobile-menu" type="button" aria-label="باز کردن منو"><svg viewBox="0 0 24 24"><path d="M4 7h16M4 12h16M4 17h16"/></svg></button>
    <div><h1><?= Helpers::e($pageTitle) ?></h1><p><?= Helpers::e($pageSubtitle) ?></p></div>
  </div>
  <div class="topbar-actions">
    <button id="notificationButton" class="icon-button notification-button" type="button" aria-label="اعلان‌ها"><svg viewBox="0 0 24 24"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg><span id="notificationCount" hidden>۰</span></button>
    <button id="themeToggle" class="icon-button" type="button" aria-label="تغییر حالت روشن و تاریک"><svg class="sun-icon" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.42 1.42M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.42-1.42M17.66 6.34l1.41-1.41"/></svg><svg class="moon-icon" viewBox="0 0 24 24"><path d="M21 12.8A9 9 0 1 1 11.2 3 7 7 0 0 0 21 12.8Z"/></svg></button>
    <div class="profile-wrap">
      <button id="profileButton" class="profile-button" type="button" aria-expanded="false"><span class="profile-avatar"><?php if($profileUrl!==''):?><img src="<?=Helpers::e($profileUrl)?>" alt="" width="36" height="36"><?php else:?><?= Helpers::e(mb_substr((string)$admin['name'],0,1)) ?><?php endif;?></span><span class="profile-copy"><strong><?= Helpers::e($admin['name']) ?></strong><small><?=Helpers::e($roleLabels[$admin['role']]??'کاربر مدیریت')?></small></span><svg viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></svg></button>
      <div id="profileMenu" class="profile-menu" hidden><?php if(Auth::can('settings.manage')):?><a href="<?= app_url('/admin/settings.php') ?>">تنظیمات حساب</a><?php endif;?><a href="<?= app_url('/') ?>" target="_blank" rel="noopener noreferrer">مشاهده سایت رزرو</a><form action="<?= app_url('/admin/logout.php') ?>" method="post"><input type="hidden" name="csrf" value="<?= Helpers::e(Helpers::csrfToken()) ?>"><button type="submit">خروج از حساب</button></form></div>
    </div>
  </div>
</header>
