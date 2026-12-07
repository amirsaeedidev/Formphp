<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use App\BalePayService;
use App\Database;
use App\Helpers;
use App\RateLimitException;
use App\RateLimiter;
use App\Security;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    Helpers::json(['success'=>false,'message'=>'روش درخواست معتبر نیست.'],405);
}
if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') === 'cross-site') {
    Helpers::json(['success'=>false,'message'=>'منبع درخواست معتبر نیست.'],403);
}
try {
    RateLimiter::enforce('bale_payment_status','ip:'.Security::clientIp(),90,300,120);
    $data=Helpers::requestData();
    $publicId=trim((string)($data['public_id']??''));
    $token=trim((string)($data['status_token']??''));
    $status=(new BalePayService(Database::connection()))->status($publicId,$token);
    Helpers::json(['success'=>true]+$status);
} catch (RateLimitException $exception) {
    header('Retry-After: '.$exception->retryAfter);
    Helpers::json(['success'=>false,'message'=>$exception->getMessage()],429);
} catch (Throwable $exception) {
    $known=($exception instanceof RuntimeException && !($exception instanceof \PDOException));
    if(!$known)Security::event('bale_status_error','warning',Security::clientIp(),['type'=>$exception::class]);
    Helpers::json(['success'=>false,'message'=>$known?$exception->getMessage():'دریافت وضعیت پرداخت ممکن نشد.'],$known?403:500);
}
