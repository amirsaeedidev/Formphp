<?php
use App\Auth;use App\DatabaseSettings;use App\Helpers;
if(!defined('APP_ROOT')||Auth::role()!=='owner')return;
$dbState=DatabaseSettings::status();
?>
<section id="database-connection" class="panel">
<div class="panel-heading"><div><span class="heading-icon blue"><?=sideIcon('settings')?></span><span><h2>اتصال امن دیتابیس</h2><p>مخصوص مالک؛ تست و تغییر اتصال MySQL بدون ویرایش دستی فایل.</p></span></div></div>
<div class="settings-notice"><p>این بخش برای سایت از قبل نصب‌شده است، نه نصب اولیه. اطلاعات در فایل خصوصی خارج از ریشه سایت ذخیره می‌شوند. دیتابیس خالی یا دارای داده متفاوت جایگزین نمی‌شود؛ انتقال خودکار داده انجام نمی‌شود. نام کاربری و رمز ذخیره‌شده به مرورگر بازگردانده نمی‌شوند.</p></div>
<?php if(!$dbState['editable']):?><div class="settings-notice"><p><?=Helpers::e($dbState['reason'])?></p></div><?php endif;?>
<form id="databaseSettingsForm" class="admin-form" data-endpoint="<?=app_url('/admin/api/database-settings.php')?>">
<fieldset <?=$dbState['editable']?'':'disabled'?> style="border:0;padding:0;margin:0;min-width:0"><div class="form-grid">
<div class="form-field"><label for="dbHost">میزبان MySQL محلی</label><input id="dbHost" name="DB_HOST" dir="ltr" maxlength="253" value="<?=Helpers::e($dbState['host'])?>" required></div>
<div class="form-field"><label for="dbPort">پورت فعلی</label><input id="dbPort" name="DB_PORT" dir="ltr" value="<?=Helpers::e($dbState['port'])?>" readonly></div>
<div class="form-field wide"><label for="dbName">نام کامل دیتابیس با پیشوند cPanel</label><input id="dbName" name="DB_NAME" dir="ltr" maxlength="64" value="<?=Helpers::e($dbState['name'])?>" required></div>
<div class="form-field"><label for="dbUser">کاربر دیتابیس</label><input id="dbUser" name="DB_USER" type="password" dir="ltr" autocomplete="new-password" maxlength="128" placeholder="خالی = حفظ کاربر فعلی"></div>
<div class="form-field"><label for="dbPassword">رمز کاربر دیتابیس</label><input id="dbPassword" name="DB_PASS" type="password" dir="ltr" autocomplete="new-password" maxlength="1024" placeholder="خالی = حفظ رمز فعلی"></div>
<div class="form-field wide"><label for="dbOwnerPassword">رمز فعلی حساب مالک پنل (نه رمز دیتابیس)</label><input id="dbOwnerPassword" name="owner_password" type="password" autocomplete="current-password" maxlength="1024" required></div>
<div class="form-field wide"><label style="display:flex;align-items:flex-start;gap:8px;font-weight:500;line-height:1.9"><input name="confirm_change" type="checkbox" style="width:18px;height:18px;min-height:0;flex-shrink:0;margin-top:4px"> هنگام اعمال، Cron و هر نویسنده بیرونی/نصب دوم روی این دیتابیس را متوقف کرده‌ام و تغییر اتصال را تأیید می‌کنم.</label><small>درخواست‌های همین نصب هنگام اعمال موقتاً منتظر می‌مانند. پیش از تغییر، بکاپ داده و فایل اتصال ساخته می‌شود؛ سپس همه نشست‌ها نیازمند ورود مجدد خواهند بود.</small></div>
<div class="form-field wide"><div class="inline-actions"><button class="mini-button" type="submit" value="test">۱. تست اتصال</button><button id="applyDatabaseSettings" class="mini-button success" type="submit" value="apply" disabled>۲. بررسی داده و ذخیره امن</button></div></div>
</div></fieldset>
<p id="databaseSettingsResult" role="status" aria-live="polite" style="padding:0 18px 18px;overflow-wrap:anywhere"></p>
</form></section>
