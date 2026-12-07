<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/app/bootstrap.php';
use App\Auth;use App\Helpers;use App\RateLimiter;use App\RateLimitException;use App\SmsService;use App\Audit;
Auth::requirePermission('settings.manage',true);Auth::requirePermission('sms.manage',true);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')Helpers::json(['success'=>false,'message'=>'فقط POST مجاز است.'],405);
if(!Helpers::verifyCsrf($_SERVER['HTTP_X_CSRF_TOKEN']??null))Helpers::json(['success'=>false,'message'=>'اعتبار امنیتی فرم صحیح نیست.'],419);
try{
    $v=Helpers::requestData();if(($v['confirm_send']??false)!==true)throw new RuntimeException('ارسال واقعی و مصرف اعتبار را تأیید کنید.');
    RateLimiter::enforce('sms_test','admin:'.Auth::id(),5,300,300,true);
    RateLimiter::enforce('sms_test_hour','admin:'.Auth::id(),10,3600,3600,true);
    $count=$v['expected_count']??null;
    if($count!==null&&$count!==''){if(filter_var($count,FILTER_VALIDATE_INT)===false||(int)$count<1||(int)$count>20)throw new RuntimeException('تعداد متغیر باید بین ۱ تا ۲۰ باشد.');$count=(int)$count;}else $count=null;
    $result=SmsService::sendTest((string)($v['recipient']??''),(string)($v['mode']??'normal'),$v['body_id']??0,(string)($v['text']??''),(string)($v['nonce']??''),(string)($v['transport']??'rest'),$count);
    Audit::log('test_send','sms_log',(int)$result['log_id'],null,['status'=>$result['status'],'mode'=>(string)($v['mode']??'normal')]);
    $ok=$result['status']==='sent';
    Helpers::json(['success'=>$ok,'message'=>$ok?'درخواست تست توسط سرویس‌دهنده پذیرفته شد؛ تحویل نهایی را در پنل پیامک بررسی کنید.':($result['message']??'تست ارسال موفق نبود؛ لاگ پیامک را بررسی کنید.'),'status'=>$result['status'],'error_code'=>$result['error_code']??null,'uncertain'=>$result['uncertain']??false,'log_id'=>$result['log_id'],'duplicate'=>$result['duplicate']??false],$ok?200:422);
}catch(RateLimitException $e){header('Retry-After: '.$e->retryAfter);Helpers::json(['success'=>false,'message'=>$e->getMessage()],429);}
catch(Throwable $e){Helpers::json(['success'=>false,'message'=>App\ErrorHandler::publicMessage($e)],422);}
