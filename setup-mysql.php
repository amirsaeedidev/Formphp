<?php
declare(strict_types=1);
// One-time no-SSH installer. Access token lives only in external configuration.
ini_set('display_errors','0');
spl_autoload_register(static function(string $c):void{if(str_starts_with($c,'App\\')){$p=__DIR__.'/app/'.str_replace('\\','/',substr($c,4)).'.php';if(is_file($p))require_once $p;}});
App\ErrorHandler::register();
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'");
$token=App\Config::get('SETUP_TOKEN');
if(strlen($token)<32||is_file(__DIR__.'/storage/.mysql-setup-complete')){http_response_code(404);exit;}
if(empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off'){http_response_code(403);exit('نصب فقط با HTTPS مجاز است.');}
$message='';$done=false;
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    if(!hash_equals($token,(string)($_POST['token']??''))){http_response_code(403);$message='کلید راه‌اندازی صحیح نیست.';}
    else try{
        // Fixed private archive, no path from browser. Token is also a high-entropy CSRF capability.
        $report=App\Installer::migrate(App\Database::connection(),__DIR__.'/migration/source-v16.mbbackup');
        file_put_contents(__DIR__.'/storage/.mysql-setup-complete',gmdate(DATE_ATOM),LOCK_EX);@chmod(__DIR__.'/storage/.mysql-setup-complete',0600);
        $message='انتقال موفق بود. تعداد و SHA-256 همه جدول‌ها و پیوندهای داده تأیید شد. اکنون SETUP_TOKEN را خالی و setup-mysql.php را حذف کنید. مشخصات ورود پنل همان حساب قبلی است.';$done=true;
    }catch(Throwable $e){http_response_code(422);$message=$e instanceof PDOException?'MySQL ساختار یا داده را نپذیرفت. داده‌های تراکنش برگردانده شد؛ گزارش فنی را با ابزار خط فرمان روی محیط آزمایشی بررسی کنید.':$e->getMessage();}
}
?><!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>انتقال امن به MySQL</title><style>body{font:16px Tahoma;line-height:2;background:#f5f2fa;color:#30253d;max-width:640px;margin:60px auto;padding:24px}main{background:white;padding:30px;border-radius:16px}input,button{padding:12px;margin:12px 0;box-sizing:border-box;width:100%}button{background:#694787;color:white;border:0;border-radius:8px}</style><main><h1>انتقال دیتابیس به MySQL</h1><p>ابتدا دیتابیس خالی و کاربر مجاز را در cPanel بسازید و فایل تنظیمات را خارج از public_html قرار دهید. فایل داده موجود در پوشه محافظت‌شده migration منتقل می‌شود. هیچ دیتابیس دارای داده بازنویسی نخواهد شد.</p><p><?=htmlspecialchars($message,ENT_QUOTES,'UTF-8')?></p><?php if(!$done):?><form method="post"><label>کلید یک‌بار راه‌اندازی<input name="token" type="password" required minlength="32" autocomplete="off"></label><button>بررسی اتصال، ساخت جدول‌ها و انتقال با کنترل داده</button></form><?php endif;?></main></html>
