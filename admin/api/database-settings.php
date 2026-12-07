<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/app/bootstrap.php';
use App\Auth;use App\Helpers;use App\DatabaseSettings;use App\RateLimitException;
header('Cache-Control: no-store');
Auth::requireAdmin(true);
if(Auth::role()!=='owner')Helpers::json(['success'=>false,'message'=>'این بخش فقط برای مالک سامانه مجاز است.'],403);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')Helpers::json(['success'=>false,'message'=>'فقط POST مجاز است.'],405);
if(!Helpers::verifyCsrf($_SERVER['HTTP_X_CSRF_TOKEN']??null))Helpers::json(['success'=>false,'message'=>'اعتبار امنیتی فرم صحیح نیست.'],419);
if(!App\Security::isHttps())Helpers::json(['success'=>false,'message'=>'برای واردکردن مشخصات دیتابیس از HTTPS معتبر استفاده کنید.'],403);
try{
    DatabaseSettings::limit((int)Auth::id());
    if((int)($_SERVER['CONTENT_LENGTH']??0)>8192)throw new RuntimeException('ورودی بیش از حد بزرگ است.');
    $v=Helpers::requestData();$password=$v['owner_password']??null;if(!is_string($password)||strlen($password)>1024)throw new RuntimeException('رمز حساب مالک را وارد کنید.');
    DatabaseSettings::verifyOwner((int)Auth::id(),$password);
    $action=$v['action']??'';if(!in_array($action,['test','apply'],true))throw new RuntimeException('عملیات معتبر نیست.');
    if($action==='test')Helpers::json(['success'=>true]+DatabaseSettings::test($v));
    if(($v['confirm_change']??false)!==true)throw new RuntimeException('توقف نویسنده‌های بیرونی و تغییر اتصال را صریحاً تأیید کنید.');
    $token=$v['test_token']??null;if(!is_string($token))throw new RuntimeException('تأیید تست معتبر نیست.');
    DatabaseSettings::apply($v,$token,(int)Auth::id());Auth::logout();
    Helpers::json(['success'=>true,'message'=>'اتصال پس از بررسی داده و تهیه پشتیبان ذخیره شد. دوباره وارد شوید.','login_url'=>app_url('/admin/login.php')]);
}catch(RateLimitException $e){header('Retry-After: '.$e->retryAfter);Helpers::json(['success'=>false,'message'=>$e->getMessage()],429);}
catch(RuntimeException $e){Helpers::json(['success'=>false,'message'=>$e instanceof PDOException?'بررسی دیتابیس انجام نشد؛ اطلاعات فعلی را حفظ و دسترسی‌ها را بررسی کنید.':$e->getMessage()],422);}
catch(Throwable){Helpers::json(['success'=>false,'message'=>'عملیات تنظیم اتصال کامل نشد؛ وضعیت فایل خصوصی و پشتیبان را بررسی کنید.'],422);}
