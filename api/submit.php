<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use App\AntiBot;
use App\Audit;
use App\AvailabilityService;
use App\BalePayService;
use App\Database;
use App\Helpers;
use App\Jalali;
use App\RateLimitException;
use App\RateLimiter;
use App\Security;
use App\Settings;
use App\SmsService;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    Helpers::json(['success'=>false,'message'=>'روش ارسال درخواست معتبر نیست.'],405);
}

$receiptMovedPath=null;
try {
    if (!Helpers::verifyCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf'] ?? null)) {
        Security::event('booking_csrf_failed','warning',Security::clientIp());
        Helpers::json(['success'=>false,'message'=>'نشست فرم رزرو معتبر نیست؛ صفحه را تازه‌سازی کنید.'],419);
    }
    if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') === 'cross-site') {
        Security::event('booking_cross_site_blocked','warning',Security::clientIp());
        Helpers::json(['success'=>false,'message'=>'منبع درخواست رزرو معتبر نیست.'],403);
    }
    RateLimiter::enforce('booking_submit_ip','ip:'.Security::clientIp(),10,600,600);
    RateLimiter::enforce('booking_submit_session','session:'.session_id(),6,600,600);
    AntiBot::assertHuman($_POST);

    $name=trim(preg_replace('/\s+/u',' ',(string)($_POST['name']??''))??'');
    $phone=Helpers::normalizePhone((string)($_POST['phone']??''));
    $date=(string)($_POST['date']??'');$time=(string)($_POST['time']??'');
    $serviceId=filter_var($_POST['service_id']??null,FILTER_VALIDATE_INT);
    $paymentMethod=(string)($_POST['payment_method']??'card_transfer');
    if(!preg_match('/^[\p{L}\x{200C}\s\'’\-]{3,60}$/u',$name))Helpers::json(['success'=>false,'field'=>'name','message'=>'نام و نام خانوادگی معتبر نیست.'],422);
    if(!$phone)Helpers::json(['success'=>false,'field'=>'phone','message'=>'شماره موبایل معتبر نیست.'],422);
    if(!$serviceId)Helpers::json(['success'=>false,'field'=>'service','message'=>'خدمت را انتخاب کنید.'],422);
    if(!in_array($paymentMethod,['card_transfer','bale_pay'],true))Helpers::json(['success'=>false,'field'=>'payment_method','message'=>'روش پرداخت معتبر نیست.'],422);
    RateLimiter::enforce('booking_submit_phone','phone:'.$phone,5,3600,1800);

    $receipt=null;
    $pdo=Database::connection();$availability=new AvailabilityService($pdo);
    if($paymentMethod==='bale_pay'){
        $intent=(new BalePayService($pdo))->initiate($name,$phone,$date,$time,(int)$serviceId);
        Helpers::json([
            'success'=>true,'message'=>'برای دریافت و پرداخت فاکتور وارد ربات بله شوید.','status'=>'awaiting_bale_payment',
            'payment_method'=>'bale_pay','redirect_url'=>$intent['redirect_url'],'public_id'=>$intent['public_id'],
            'status_token'=>$intent['status_token'],'expires_at'=>$intent['expires_at'],
        ],202);
    }
    $autoConfirm=(bool)Settings::get('auto_confirm_bookings',false);
    $result=Database::transaction(function(PDO $pdo)use($availability,$name,$phone,$date,$time,$serviceId,$paymentMethod,$autoConfirm,&$receipt,&$receiptMovedPath):array{
        $slot=$availability->assertSlotAvailable($date,$time,(int)$serviceId,true);
        $deposit=(int)$slot['deposit_toman'];$method=$deposit>0?$paymentMethod:'none';
        if($deposit>0&&$method==='card_transfer'){
            $card=preg_replace('/\D+/','',(string)Settings::get('card_number',''))??'';
            if(strlen($card)!==16||trim((string)Settings::get('card_holder',''))==='')throw new RuntimeException('تنظیمات کارت‌به‌کارت هنوز کامل نشده است.');
            $receipt=validateReceiptUpload($_FILES['receipt']??null);
        }
        $now=date('Y-m-d H:i:s');
        $customer=$pdo->prepare('INSERT INTO customers(name,phone,created_at,updated_at) VALUES(:name,:phone,:now,:now) ON DUPLICATE KEY UPDATE name=VALUES(name),updated_at=VALUES(updated_at)');
        $customer->execute(['name'=>$name,'phone'=>$phone,'now'=>$now]);
        $find=$pdo->prepare('SELECT id FROM customers WHERE phone=:phone');$find->execute(['phone'=>$phone]);$customerId=(int)$find->fetchColumn();

        $hourBucket=Helpers::now()->format('Y-m-d-H');
        try{$guard=$pdo->prepare('INSERT INTO booking_guards(phone_hash,hour_bucket,appointment_id,created_at) VALUES(:phone,:bucket,NULL,:now)');$guard->execute(['phone'=>Security::fingerprint($phone),'bucket'=>$hourBucket,'now'=>$now]);$guardId=(int)$pdo->lastInsertId();}
        catch(PDOException $exception){if(Database::isDuplicate($exception))throw new RuntimeException('برای این شماره موبایل در این ساعت یک درخواست ثبت شده است؛ لطفاً بعداً دوباره تلاش کنید.');throw $exception;}

        do{$tracking=Helpers::trackingCode();$check=$pdo->prepare('SELECT 1 FROM appointments WHERE tracking_code=:code');$check->execute(['code'=>$tracking]);}while($check->fetchColumn());
        $initialStatus=$autoConfirm?'confirmed':'pending_review';
        $appointment=$pdo->prepare("INSERT INTO appointments(tracking_code,customer_id,service_id,appointment_date,start_time,end_time,timezone,status,status_updated_at,auto_confirmed,payment_method,service_name_snapshot,price_toman_snapshot,deposit_toman_snapshot,created_at,updated_at) VALUES(:tracking,:customer,:service,:date,:start,:end,:timezone,:status,:now,:auto_confirmed,:method,:service_name,:price,:deposit,:now,:now)");
        $appointment->execute(['tracking'=>$tracking,'customer'=>$customerId,'service'=>$slot['service_id'],'date'=>$date,'start'=>$slot['time'],'end'=>$slot['end_time'],'timezone'=>'Asia/Tehran','status'=>$initialStatus,'auto_confirmed'=>$autoConfirm?1:0,'now'=>$now,'method'=>$method,'service_name'=>$slot['service'],'price'=>$slot['price_toman'],'deposit'=>$deposit]);
        $appointmentId=(int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE booking_guards SET appointment_id=:appointment WHERE id=:id')->execute(['appointment'=>$appointmentId,'id'=>$guardId]);

        if($deposit>0){
            $payment=$pdo->prepare("INSERT INTO payments(appointment_id,customer_id,amount_toman,type,method,status,created_at,updated_at) VALUES(:appointment,:customer,:amount,'deposit',:method,'pending',:now,:now)");
            $payment->execute(['appointment'=>$appointmentId,'customer'=>$customerId,'amount'=>$deposit,'method'=>$method,'now'=>$now]);$paymentId=(int)$pdo->lastInsertId();
            if($method==='card_transfer'&&$receipt){
                $dir=dirname(__DIR__).'/storage/receipts';if(!is_dir($dir)&&!mkdir($dir,0750,true)&&!is_dir($dir))throw new RuntimeException('ساخت پوشه رسیدها ممکن نشد.');@chmod($dir,0750);
                $fileName=strtolower($tracking).'-'.bin2hex(random_bytes(8)).'.'.$receipt['extension'];$receiptMovedPath=$dir.'/'.$fileName;
                if(!move_uploaded_file($receipt['tmp_path'],$receiptMovedPath))throw new RuntimeException('ذخیره تصویر رسید ممکن نشد.');@chmod($receiptMovedPath,0640);
                $save=$pdo->prepare("INSERT INTO payment_receipts(payment_id,appointment_id,customer_id,storage_path,original_name,mime_type,size_bytes,status,created_at,updated_at) VALUES(:payment,:appointment,:customer,:path,:name,:mime,:size,'pending',:now,:now)");
                $save->execute(['payment'=>$paymentId,'appointment'=>$appointmentId,'customer'=>$customerId,'path'=>'receipts/'.$fileName,'name'=>$receipt['original_name'],'mime'=>$receipt['mime'],'size'=>$receipt['size'],'now'=>$now]);
            }
        }
        $pdo->prepare("INSERT INTO notifications(admin_id,type,title,body,entity_type,entity_id,created_at) VALUES(NULL,'appointment_created',:title,:body,'appointment',:id,:now)")->execute(['title'=>$autoConfirm?'نوبت جدید خودکار تأیید شد':'درخواست نوبت جدید','body'=>$name.' برای '.Jalali::formatIso($date).' ساعت '.$time.($autoConfirm?' نوبت تأییدشده ثبت کرد.':' درخواست نوبت ثبت کرد.'),'id'=>$appointmentId,'now'=>$now]);
        Audit::log('create','appointment',$appointmentId,null,['tracking_code'=>$tracking,'customer_id'=>$customerId,'service_id'=>$slot['service_id'],'date'=>$date,'time'=>$time,'status'=>$initialStatus,'auto_confirmed'=>$autoConfirm,'payment_method'=>$method],'customer',null);
        return ['appointment_id'=>$appointmentId,'tracking_code'=>$tracking,'date'=>$date,'time'=>$time,'payment_method'=>$method,'deposit'=>$deposit,'status'=>$initialStatus,'auto_confirmed'=>$autoConfirm];
    },true);

    try{SmsService::notifyAdminNewAppointment($result['appointment_id']);}catch(Throwable $smsError){Security::event('sms_dispatch_exception','warning',(string)$result['appointment_id'],['purpose'=>'admin_new_booking','type'=>$smsError::class]);}
    if($result['status']==='confirmed')try{SmsService::notifyCustomerConfirmed($result['appointment_id']);}catch(Throwable $smsError){Security::event('sms_dispatch_exception','warning',(string)$result['appointment_id'],['purpose'=>'customer_confirmation','type'=>$smsError::class]);}
    Helpers::json([
        'success'=>true,
        'message'=>$result['status']==='confirmed'?'نوبت شما به‌صورت خودکار ثبت و تأیید شد.':'درخواست نوبت شما ثبت شد و در انتظار تأیید نهایی است.',
        'booking_id'=>$result['tracking_code'],'status'=>$result['status'],'auto_confirmed'=>$result['auto_confirmed'],
        'payment_method'=>$result['payment_method'],
    ],201);
} catch(RateLimitException $exception) {
    header('Retry-After: '.$exception->retryAfter);Helpers::json(['success'=>false,'message'=>$exception->getMessage(),'retry_after'=>$exception->retryAfter],429);
} catch(Throwable $exception) {
    if($receiptMovedPath&&is_file($receiptMovedPath))@unlink($receiptMovedPath);
    $known=($exception instanceof RuntimeException && !($exception instanceof \PDOException));
    $raw=$exception->getMessage();
    if(Database::isDuplicate($exception)&&str_contains(strtolower($raw),'appointments')){$message='این ساعت هم‌زمان توسط شخص دیگری رزرو شد؛ ساعت دیگری انتخاب کنید.';$http=409;}
    elseif($known){$message=$raw;$http=str_contains($raw,'در دسترس')||str_contains($raw,'این ساعت')||str_contains($raw,'این شماره')?409:422;}
    else{$message='ثبت نوبت با خطای داخلی روبه‌رو شد. لطفاً دوباره تلاش کنید.';$http=500;Security::event('booking_internal_error','critical',Security::clientIp(),['type'=>$exception::class]);}
    Helpers::json(['success'=>false,'message'=>$message],$http);
}

function validateReceiptUpload(mixed $file):array
{
    if(!is_array($file)||($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new RuntimeException('تصویر رسید پرداخت را انتخاب کنید.');
    $size=(int)($file['size']??0);if($size<=0||$size>5*1024*1024)throw new RuntimeException('حجم تصویر رسید باید کمتر از ۵ مگابایت باشد.');
    $tmp=(string)($file['tmp_name']??'');if($tmp===''||!is_uploaded_file($tmp))throw new RuntimeException('فایل آپلودشده معتبر نیست.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);$allowed=['image/jpeg'=>'jpg','image/png'=>'png'];
    $info=@getimagesize($tmp);if(!isset($allowed[$mime])||$info===false||($info[0]??0)>6000||($info[1]??0)>6000)throw new RuntimeException('فقط تصویر واقعی با قالب جی‌پی‌جی یا پی‌ان‌جی و ابعاد مجاز قابل قبول است.');
    return ['tmp_path'=>$tmp,'size'=>$size,'mime'=>$mime,'extension'=>$allowed[$mime],'original_name'=>mb_substr(basename((string)($file['name']??'receipt')),0,180)];
}
