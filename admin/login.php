<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Auth;
use App\Database;
use App\Helpers;
use App\RateLimitException;
use App\RateLimiter;
use App\Security;
use App\Settings;
use App\Url;

if (Auth::check()) {
    header('Location: ' . Url::to('/admin/index.php'));
    exit;
}
$error = '';
$adminExists = (int) Database::connection()->query('SELECT COUNT(*) FROM admins')->fetchColumn() > 0;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $username = mb_substr(trim((string)($_POST['username'] ?? '')), 0, 100);
    try {
        RateLimiter::enforce('admin_login_ip', 'ip:' . Security::clientIp(), 10, 900, 900);
        if (!Helpers::verifyCsrf($_POST['csrf'] ?? null)) {
            Security::event('admin_login_csrf_failed', 'warning', Security::clientIp());
            $error = 'نشست ورود معتبر نیست؛ صفحه را تازه‌سازی کنید.';
        } else {
            RateLimiter::enforce('admin_login_account', 'username:' . mb_strtolower($username), 6, 900, 900);
            if (Auth::attempt($username, (string)($_POST['password'] ?? ''))) {
            $return = Url::safeAdminReturn((string)($_POST['return'] ?? ''));
            header('Location: ' . $return); exit;
        } else {
            Security::event('admin_login_failed', 'warning', $username);
            $error = 'نام کاربری یا رمز عبور درست نیست.';
            }
        }
    } catch (RateLimitException $exception) {
        http_response_code(429);header('Retry-After: '.$exception->retryAfter);$error = $exception->getMessage();
    }
}
$brand = trim((string) Settings::get('brand_name', 'امیر')) ?: 'امیر';
?>
<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="app-base" content="<?=Helpers::e(app_base_path())?>"><meta name="theme-color" content="#cdb4db"><title>ورود به پنل مدیریت | <?= Helpers::e($brand) ?></title><link rel="icon" href="<?=Helpers::e(brand_favicon_url())?>"><link rel="stylesheet" href="<?= app_url('/admin/assets/admin.css?v=3.5.0') ?>"><link rel="stylesheet" href="<?=app_url('/admin/assets/admin-enhancements.css?v=1.2.0')?>"></head>
<body class="login-page">
<main class="login-shell">
  <section class="login-visual" aria-hidden="true"><div class="visual-orb orb-one"></div><div class="visual-orb orb-two"></div><div class="login-visual-copy"><span class="visual-mark"><?= Helpers::e(mb_substr($brand,0,1)) ?></span><h1>مدیریت هوشمند،<br>تجربه‌ای آرام‌تر</h1><p>نوبت‌ها، پرداخت‌ها و مشتریان را در یک فضای امن و یکپارچه مدیریت کنید.</p></div></section>
  <section class="login-card">
    <div class="login-mobile-brand"><span><?= Helpers::e(mb_substr($brand,0,1)) ?></span><strong><?= Helpers::e($brand) ?></strong></div>
    <div class="login-heading"><span>پنل مدیریت</span><h2>خوش آمدید</h2><p>برای ورود، اطلاعات حساب مدیریت را وارد کنید.</p></div>
    <?php if (!$adminExists): ?><div class="login-alert">مدیر اولیه ساخته نشده است. ابتدا اسکریپت نصب را اجرا کنید.</div><?php endif; ?>
    <?php if ($error): ?><div class="login-alert is-error" role="alert"><?= Helpers::e($error) ?></div><?php endif; ?>
    <form method="post" class="login-form">
      <input type="hidden" name="csrf" value="<?= Helpers::e(Helpers::csrfToken()) ?>">
      <input type="hidden" name="return" value="<?= Helpers::e(Url::safeAdminReturn((string)($_GET['return'] ?? ''))) ?>">
      <label for="username">نام کاربری</label><div class="login-input"><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg><input id="username" name="username" autocomplete="username" required placeholder="نام کاربری"></div>
      <label for="password">رمز عبور</label><div class="login-input"><svg viewBox="0 0 24 24"><rect x="4" y="10" width="16" height="11" rx="3"/><path d="M8 10V7a4 4 0 0 1 8 0v3M12 15v2"/></svg><input id="password" name="password" type="password" autocomplete="current-password" required placeholder="رمز عبور"><button id="showPassword" type="button" aria-label="نمایش رمز"><svg viewBox="0 0 24 24"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/><circle cx="12" cy="12" r="2.5"/></svg></button></div>
      <button class="login-submit" type="submit" <?= !$adminExists ? 'disabled' : '' ?>>ورود به داشبورد<svg viewBox="0 0 24 24"><path d="m9 18 6-6-6-6"/></svg></button>
    </form>
    <p class="login-security"><svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/><path d="m9 12 2 2 4-4"/></svg>ارتباط امن و اطلاعات پایدار در پایگاه‌داده</p>
  </section>
</main>
<script src="<?= app_url('/admin/assets/login.js?v=3.5.0') ?>" defer></script>
</body></html>
