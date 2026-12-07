<?php
declare(strict_types=1);

use App\Database;

const APP_ROOT = __DIR__ . '/..';

date_default_timezone_set('Asia/Tehran');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) return;
    $relative = substr($class, 4);
    $path = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) require_once $path;
});

if (!function_exists('app_url')) {
    function app_url(string $path = '/'): string { return \App\Url::to($path); }
}
if (!function_exists('app_base_path')) {
    function app_base_path(): string { return \App\Url::basePath(); }
}
if (!function_exists('brand_favicon_url')) {
    function brand_favicon_url(): string { return \App\Branding::faviconUrl(); }
}
if (!function_exists('brand_profile_url')) {
    function brand_profile_url(): string { return \App\Branding::profileUrl(); }
}

\App\ErrorHandler::register();

// Fresh packages can bootstrap from the browser before a database exists.
// Existing configured installs never enter this path, even if their database is temporarily down.
if(PHP_SAPI!=='cli'&&\App\FreshSetup::available()){
    header('Cache-Control: no-store');
    if(str_contains(\App\Url::requestPath(),'/api/')){
        http_response_code(503);header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['success'=>false,'message'=>'راه‌اندازی اولیه سایت هنوز تکمیل نشده است.'],JSON_UNESCAPED_UNICODE);exit;
    }
    header('Location: '.\App\Url::to('/setup.php'));exit;
}

if (PHP_SAPI !== 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
    $sessionPath=trim((string)(getenv('SESSION_PATH')?:APP_ROOT.'/storage/sessions'));
    if(!is_dir($sessionPath)&&!mkdir($sessionPath,0700,true)&&!is_dir($sessionPath))throw new RuntimeException('محل امن نشست‌ها قابل ایجاد نیست.');
    @chmod($sessionPath,0700);session_save_path($sessionPath);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    $secure = \App\Security::isHttps() || (string)getenv('SESSION_SECURE') === '1';
    $sameSite=ucfirst(strtolower(trim((string)(getenv('SESSION_SAMESITE')?:'Lax'))));
    if(!in_array($sameSite,['Lax','Strict','None'],true))$sameSite='Lax';
    if($sameSite==='None'&&!$secure)$sameSite='Lax';
    session_name('amir_booking_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => \App\Url::basePath() ?: '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => $sameSite,
    ]);
    session_start();
}

Database::connection();
// Additive structure upgrades run before the readiness guard, so an existing
// version 16 database gains `services.allowed_time_ranges` on the first request.
if ((string)getenv('DB_AUTO_UPGRADE') !== '0') {
    \App\SchemaUpgrades::ensure(Database::connection());
}
Database::assertReady();
\App\SecurityHeaders::send();
