<?php
declare(strict_types=1);

namespace App;

use App\Sms\ProviderFactory;
use App\Sms\PatternConfig;
use App\Sms\Credentials;
use App\Sms\ResponseLog;
use PDO;
use RuntimeException;

final class SmsService
{
    public const CUSTOMER_TEMPLATE = '[نام مشتری] عزیز، نوبت شما برای تاریخ [تاریخ] در ساعت [ساعت] ثبت و تأیید شد. جهت هماهنگی: [شماره تلفن ادمین]';
    public const ADMIN_TEMPLATE = '[نام ادمین] عزیز، نوبت مشتری شما در تاریخ [تاریخ] ثبت شد. لطفاً در پنل مدیریت تأیید نهایی کنید.';
    public const CANCELLED_TEMPLATE = '[نام مشتری] عزیز، نوبت شما با کد [کد پیگیری] لغو شد.';
    public const RESCHEDULED_TEMPLATE = '[نام مشتری] عزیز، زمان نوبت شما با کد [کد پیگیری] به تاریخ [تاریخ] ساعت [ساعت] تغییر کرد.';
    public const ADMIN_REMINDER_TEMPLATE = '[نام ادمین] عزیز، یادآوری نوبت [نام مشتری] در تاریخ [تاریخ] ساعت [ساعت]؛ حدود [دقایق یادآوری] دقیقه دیگر. کد: [کد پیگیری]';

    public static function notifyAdminNewAppointment(int $appointmentId): array
    {
        $appointment=self::appointment($appointmentId);
        $recipients=self::adminRecipients();
        $enabled=(bool)Settings::get('sms_enabled',false)&&(bool)Settings::get('sms_admin_notifications_enabled',true)&&!empty($recipients);
        $message=self::prepareMessage('admin_new_booking',$appointment,(string)Settings::get('sms_admin_template',self::ADMIN_TEMPLATE));
        $results=[];
        foreach($recipients as$i=>$phone){
            $results[]=self::queueAndSend(
                $appointmentId,(int)$appointment['customer_id'],'admin_new_booking',
                'appointment:'.$appointmentId.':admin_new_booking:'.($i+1),$phone,$message,$enabled
            );
        }
        return $results[0]??['status'=>'disabled','duplicate'=>false,'log_id'=>0];
    }

    public static function notifyCustomerConfirmed(int $appointmentId): array
    {
        $appointment=self::appointment($appointmentId);
        if($appointment['status']!=='confirmed')throw new RuntimeException('پیام تأیید فقط برای نوبت تأییدشده ارسال می‌شود.');
        $message=self::prepareMessage('customer_confirmation',$appointment,(string)Settings::get('sms_customer_template',self::CUSTOMER_TEMPLATE));
        return self::queueAndSend(
            $appointmentId,(int)$appointment['customer_id'],'customer_confirmation',
            'appointment:'.$appointmentId.':customer_confirmation',(string)$appointment['phone'],$message,(bool)Settings::get('sms_enabled',false)&&(bool)Settings::get('sms_customer_confirmations_enabled',true)
        );
    }

    public static function notifyCustomerCancelled(int $appointmentId,string$eventKey=''): array
    {
        $appointment=self::appointment($appointmentId);
        if($appointment['status']!=='cancelled')throw new RuntimeException('پیام لغو فقط برای نوبت لغوشده ارسال می‌شود.');
        $message=self::prepareMessage('customer_cancelled',$appointment,(string)Settings::get('sms_customer_cancelled_template',self::CANCELLED_TEMPLATE));
        $suffix=$eventKey!==''?substr(hash('sha256',$eventKey),0,16):substr(hash('sha256',(string)$appointment['status_updated_at']),0,16);
        return self::queueAndSend($appointmentId,(int)$appointment['customer_id'],'customer_cancelled','appointment:'.$appointmentId.':customer_cancelled:'.$suffix,(string)$appointment['phone'],$message,(bool)Settings::get('sms_enabled',false)&&(bool)Settings::get('sms_customer_cancellations_enabled',false));
    }

    public static function notifyCustomerRescheduled(int $appointmentId,string$eventKey): array
    {
        $appointment=self::appointment($appointmentId);
        if(in_array($appointment['status'],['rejected','cancelled','expired'],true))throw new RuntimeException('برای نوبت غیرفعال پیام تغییر زمان ارسال نمی‌شود.');
        $message=self::prepareMessage('customer_rescheduled',$appointment,(string)Settings::get('sms_customer_rescheduled_template',self::RESCHEDULED_TEMPLATE));
        $suffix=substr(hash('sha256',$eventKey),0,16);
        return self::queueAndSend($appointmentId,(int)$appointment['customer_id'],'customer_rescheduled','appointment:'.$appointmentId.':customer_rescheduled:'.$suffix,(string)$appointment['phone'],$message,(bool)Settings::get('sms_enabled',false)&&(bool)Settings::get('sms_customer_reschedules_enabled',false));
    }

    public static function queueDueAdminReminders(int$limit=100): int
    {
        if(!(bool)Settings::get('sms_enabled',false)||!(bool)Settings::get('sms_admin_reminder_enabled',false))return 0;
        $recipients=self::adminRecipients();
        if(empty($recipients))return 0;
        $limit=max(1,min(300,$limit));$minutes=max(1,min(1440,(int)Settings::get('sms_admin_reminder_minutes',30)));$now=Helpers::now();$until=$now->modify('+'.$minutes.' minutes');
        $stmt=Database::connection()->prepare("SELECT id FROM appointments WHERE status='confirmed' AND CONCAT(appointment_date,' ',start_time)>:now AND CONCAT(appointment_date,' ',start_time)<=:until ORDER BY appointment_date,start_time LIMIT $limit");
        $stmt->execute(['now'=>$now->format('Y-m-d H:i'),'until'=>$until->format('Y-m-d H:i')]);$queued=0;
        foreach($stmt->fetchAll()as$row){
            try{
                $appointment=self::appointment((int)$row['id']);$slot=$appointment['appointment_date'].' '.substr((string)$appointment['start_time'],0,5);
                $message=self::prepareMessage('admin_reminder',$appointment,(string)Settings::get('sms_admin_reminder_template',self::ADMIN_REMINDER_TEMPLATE));
                foreach($recipients as$i=>$phone){
                    $result=self::queueAndSend((int)$appointment['id'],(int)$appointment['customer_id'],'admin_reminder','appointment:'.$appointment['id'].':admin_reminder:'.$slot.':'.($i+1),$phone,$message,true);
                    if(empty($result['duplicate']))$queued++;
                }
            }catch(\Throwable$exception){Security::event('sms_reminder_queue_failed','warning',(string)$row['id'],['type'=>$exception::class]);}
        }
        return$queued;
    }

    public static function retry(int $logId,bool $confirmUncertain=false): array
    {
        $stmt=Database::connection()->prepare("SELECT l.status,l.error_code,l.purpose,l.idempotency_key,a.id appointment_id,a.status appointment_status,a.appointment_date,a.start_time FROM sms_logs l LEFT JOIN appointments a ON a.id=l.appointment_id WHERE l.id=:id");$stmt->execute(['id'=>$logId]);$log=$stmt->fetch();
        if(!$log)throw new RuntimeException('لاگ پیامک پیدا نشد.');
        if(self::isUncertain($log)&&!$confirmUncertain)throw new RuntimeException('نتیجه قبلی نامشخص است؛ ابتدا پنل ملی‌پیامک را بررسی و خطر ارسال تکراری را صریحاً تأیید کنید.');
        if(!in_array($log['status'],['failed','queued'],true))throw new RuntimeException('فقط پیامک ناموفق یا در صف قابل تلاش مجدد است.');
        if($log['purpose']==='customer_confirmation'&&$log['appointment_status']!=='confirmed')throw new RuntimeException('ارسال پیام تأیید برای نوبت تأییدنشده مجاز نیست.');
        if($log['purpose']==='customer_cancelled'&&$log['appointment_status']!=='cancelled')throw new RuntimeException('وضعیت نوبت دیگر لغوشده نیست.');
        if($log['purpose']==='admin_reminder'){
            $expected='appointment:'.$log['appointment_id'].':admin_reminder:'.$log['appointment_date'].' '.substr((string)$log['start_time'],0,5);
            if($log['appointment_status']!=='confirmed'||!str_starts_with((string)$log['idempotency_key'],$expected))throw new RuntimeException('زمان یا وضعیت نوبت تغییر کرده و این یادآوری منسوخ است.');
        }
        if($log['purpose']!=='manual'&&!(bool)Settings::get('sms_enabled',false))throw new RuntimeException('ابتدا ارسال پیامک را در تنظیمات فعال کنید.');
        return self::dispatch($logId,true);
    }

    public static function runDueRetries(int $limit=20): int
    {
        if(!(bool)Settings::get('sms_enabled',false))return 0;
        $limit=max(1,min(100,$limit));$now=date('Y-m-d H:i:s');
        $stale=Helpers::now()->modify('-5 minutes')->format('Y-m-d H:i:s');
        $query=Database::connection()->prepare("SELECT id FROM sms_logs WHERE purpose<>'manual' AND ((attempt_count<max_attempts AND (status='queued' OR (status='failed' AND next_retry_at IS NOT NULL AND next_retry_at<=:now))) OR (status='sending' AND last_attempt_at<=:stale)) ORDER BY created_at LIMIT $limit");
        $query->execute(['now'=>$now,'stale'=>$stale]);$rows=$query->fetchAll();
        $processed=0;foreach($rows as$row){try{self::dispatch((int)$row['id']);$processed++;}catch(\Throwable){}}
        return $processed;
    }

    private static function queueAndSend(?int $appointmentId,?int $customerId,string $purpose,string $key,string $recipient,string $message,bool $enabled,int $maxAttempts=0):array
    {
        $now=date('Y-m-d H:i:s');$max=max(1,min(10,(int)Settings::get('sms_max_attempts',3)));$provider=trim((string)Settings::get('sms_provider',''));
        $status=$enabled?'queued':'disabled';if($maxAttempts>0)$max=$maxAttempts;
        $stmt=Database::connection()->prepare('INSERT INTO sms_logs(appointment_id,customer_id,purpose,idempotency_key,provider,recipient,message,status,attempt_count,max_attempts,created_at,updated_at) VALUES(:appointment,:customer,:purpose,:key,:provider,:recipient,:message,:status,0, :max,:now,:now) ON DUPLICATE KEY UPDATE id=id');
        $stmt->execute(['appointment'=>$appointmentId,'customer'=>$customerId,'purpose'=>$purpose,'key'=>$key,'provider'=>$provider?:null,'recipient'=>$recipient,'message'=>$message,'status'=>$status,'max'=>$max,'now'=>$now]);
        $find=Database::connection()->prepare('SELECT id,status FROM sms_logs WHERE idempotency_key=:key');$find->execute(['key'=>$key]);$row=$find->fetch();
        if(!$row)throw new RuntimeException('ثبت لاگ پیامک ممکن نشد.');
        if($stmt->rowCount()===0)return ['status'=>$row['status'],'duplicate'=>true,'log_id'=>(int)$row['id']];
        if(!$enabled)return ['status'=>'disabled','duplicate'=>false,'log_id'=>(int)$row['id']];
        return self::dispatch((int)$row['id']);
    }

    private static function dispatch(int $logId,bool $force=false):array
    {
        $claimed=Database::transaction(function(PDO $pdo)use($logId,$force):?array{
            $stmt=$pdo->prepare('SELECT * FROM sms_logs WHERE id=:id');$stmt->execute(['id'=>$logId]);$row=$stmt->fetch();if(!$row)throw new RuntimeException('لاگ پیامک پیدا نشد.');
            if($row['status']==='sent')return ['_skip'=>'sent'];
            if($row['status']==='disabled')return ['_skip'=>'disabled'];
            if($row['purpose']!=='manual'&&!(bool)Settings::get('sms_enabled',false))return ['_skip'=>$row['status']];
            if($row['status']==='sending'){
                if(!empty($row['last_attempt_at'])&&$row['last_attempt_at']>Helpers::now()->modify('-5 minutes')->format('Y-m-d H:i:s'))return ['_skip'=>'sending'];
                $pdo->prepare("UPDATE sms_logs SET status='failed',error_code='delivery_uncertain',error_message='پردازش قبلی قطع شده؛ وضعیت ارسال را در پنل سرویس‌دهنده بررسی کنید.',next_retry_at=NULL,updated_at=:now WHERE id=:id")->execute(['now'=>date('Y-m-d H:i:s'),'id'=>$logId]);
                return ['_skip'=>'failed'];
            }
            if(!$force&&$row['status']==='failed'&&empty($row['next_retry_at']))return ['_skip'=>'failed'];

            if(in_array($row['purpose'],['customer_confirmation','customer_cancelled','admin_reminder'],true)){
                $appointment=$pdo->prepare('SELECT id,status,appointment_date,start_time FROM appointments WHERE id=:id');$appointment->execute(['id'=>$row['appointment_id']]);$current=$appointment->fetch();$relevant=(bool)$current;
                if($row['purpose']==='customer_confirmation')$relevant=$relevant&&$current['status']==='confirmed';
                elseif($row['purpose']==='customer_cancelled')$relevant=$relevant&&$current['status']==='cancelled';
                else{$expected=$current?'appointment:'.$current['id'].':admin_reminder:'.$current['appointment_date'].' '.substr((string)$current['start_time'],0,5):'';$relevant=$relevant&&$current['status']==='confirmed'&&str_starts_with((string)$row['idempotency_key'],$expected);}
                if(!$relevant){$pdo->prepare("UPDATE sms_logs SET status='disabled',error_code='obsolete',error_message='زمان یا وضعیت نوبت تغییر کرده است.',next_retry_at=NULL,updated_at=:now WHERE id=:id")->execute(['now'=>date('Y-m-d H:i:s'),'id'=>$logId]);return['_skip'=>'disabled'];}
            }
            if($row['status']==='sent')return ['_skip'=>'sent'];
            if((int)$row['attempt_count']>=(int)$row['max_attempts'])throw new RuntimeException('حداکثر تعداد تلاش ارسال انجام شده است.');
            if(!$force&&!empty($row['next_retry_at'])&&$row['next_retry_at']>date('Y-m-d H:i:s'))throw new RuntimeException('زمان تلاش مجدد این پیامک هنوز نرسیده است.');
            $pdo->prepare("UPDATE sms_logs SET status='sending',attempt_count=attempt_count+1,last_attempt_at=:now,updated_at=:now WHERE id=:id")->execute(['now'=>date('Y-m-d H:i:s'),'id'=>$logId]);
            $row['attempt_count']=(int)$row['attempt_count']+1;return $row;
        },true);
        if(isset($claimed['_skip']))return ['status'=>$claimed['_skip'],'duplicate'=>true,'log_id'=>$logId];

        $config=self::providerConfig();
        try{
            $storedProvider=trim((string)($claimed['provider']??''));
            if($storedProvider!==''&&$storedProvider!==$config['provider'])throw new RuntimeException('سرویس‌دهنده صف با تنظیمات فعلی متفاوت است؛ برای جلوگیری از ارسال اشتباه متوقف شد.');
            $config['mode']='normal';$config['body_id']=0;$message=(string)$claimed['message'];
            $snapshot=PatternConfig::unpack($message);
            if($snapshot!==null){
                if($config['provider']!=='melipayamak')throw new RuntimeException('پترن ذخیره‌شده فقط با ملی‌پیامک ارسال می‌شود.');
                $config['mode']='pattern';$config['body_id']=$snapshot['body_id'];$config['pattern_transport']=$snapshot['transport'];$config['pattern_count']=$snapshot['count'];$message=$snapshot['text'];
            }elseif($claimed['purpose']==='customer_cancelled'){
                // Old queued normal cancellation texts may include private reasons; never forward them.
                $a=self::appointment((int)$claimed['appointment_id']);
                $message=self::render(self::cancellationTemplate((string)Settings::get('sms_customer_cancelled_template',self::CANCELLED_TEMPLATE)),$a);
            }
            $result=ProviderFactory::make($config)->send((string)$claimed['recipient'],$message);
        }catch(\Throwable){$result=new \App\Sms\SmsResult(false,null,'configuration','تنظیمات یا محتوای ذخیره‌شده پیامک معتبر نیست؛ تنظیمات سرویس و پترن را بررسی کنید.',false);}
        ResponseLog::append($logId,$result,$config);
        $now=date('Y-m-d H:i:s');
        if($result->success){
            Database::connection()->prepare("UPDATE sms_logs SET status='sent',provider_message_id=:provider_id,error_code=NULL,error_message=NULL,next_retry_at=NULL,updated_at=:now WHERE id=:id")->execute(['provider_id'=>$result->messageId,'now'=>$now,'id'=>$logId]);
            return ['status'=>'sent','duplicate'=>false,'log_id'=>$logId];
        }
        $next=null;if($result->retryable&&!$result->uncertain&&$claimed['purpose']!=='manual'&&(int)$claimed['attempt_count']<(int)$claimed['max_attempts'])$next=Helpers::now()->modify('+'.min(60,2**(int)$claimed['attempt_count']).' minutes')->format('Y-m-d H:i:s');
        Database::connection()->prepare("UPDATE sms_logs SET status='failed',error_code=:code,error_message=:error,next_retry_at=:next,updated_at=:now WHERE id=:id")->execute(['code'=>mb_substr((string)($result->uncertain&&$result->errorCode!=='timeout'?'delivery_uncertain':($result->errorCode??'provider_error')),0,80),'error'=>self::safeError((string)($result->errorMessage??'ارسال پیامک ناموفق بود.')),'next'=>$next,'now'=>$now,'id'=>$logId]);
        return ['status'=>'failed','duplicate'=>false,'log_id'=>$logId,'error_code'=>$result->errorCode,'message'=>self::safeError((string)$result->errorMessage),'uncertain'=>$result->uncertain];
    }

    /**
     * Get all configured admin SMS recipients (up to 3 numbers).
     * @return string[] List of normalized phone numbers
     */
    private static function adminRecipients(): array
    {
        $recipients = [];
        $primary = Helpers::normalizePhone((string)Settings::get('sms_admin_recipient', ''))
            ?: Helpers::normalizePhone((string)Settings::get('admin_phone', ''));
        if ($primary !== null) $recipients[] = $primary;
        for ($i = 2; $i <= 3; $i++) {
            $phone = Helpers::normalizePhone((string)Settings::get('sms_admin_recipient_' . $i, ''));
            if ($phone !== null && !in_array($phone, $recipients, true)) $recipients[] = $phone;
        }
        return $recipients;
    }

    public static function deliveryLabel(string $message): string
    {
        try{$p=PatternConfig::unpack($message);return $p===null?'عادی':('پترن '.($p['transport']==='soap2'?'SOAP2':'REST').' · Body ID '.$p['body_id']);}
        catch(\Throwable){return 'محتوای صف نیازمند بررسی';}
    }
    public static function isUncertain(array $log): bool
    { return in_array($log['error_code']??'',['timeout','delivery_uncertain'],true); }

    public static function cancellationTemplate(string $template): string
    {
        // Existing customizable template is retained in settings; unsafe reason-bearing template is not sent.
        return str_contains($template,'[علت]') ? self::CANCELLED_TEMPLATE : $template;
    }

    private static function renderPatternValues(string $type,array $appointment): string
    { return implode(';',PatternConfig::values($type,$appointment,Settings::all())); }

    private static function prepareMessage(string $type,array $appointment,string $template): string
    {
        if($type==='customer_cancelled')$template=self::cancellationTemplate($template);
        if((string)Settings::get('sms_provider','')==='melipayamak'){
            $o=PatternConfig::options(Settings::all());
            if($o['mode']==='pattern')return PatternConfig::pack($o['ids'][$type],$o['transport'],self::renderPatternValues($type,$appointment),count(PatternConfig::TYPES[$type]['fields']));
        }
        return self::render($template,$appointment);
    }

    public static function sendTest(string $recipient,string $mode,mixed $bodyId,string $text,string $nonce,string $transport='rest',?int $expected=null): array
    {
        $recipient=PatternConfig::recipient($recipient)??'';
        if($recipient==='')throw new RuntimeException('شماره گیرنده معتبر نیست.');
        if(!in_array($mode,['normal','pattern'],true)||!in_array($transport,['rest','soap2'],true))throw new RuntimeException('روش تست معتبر نیست.');
        if(!preg_match('/^[a-f0-9]{32}$/D',$nonce))throw new RuntimeException('شناسه یکتای تست معتبر نیست؛ صفحه را تازه کنید.');
        if($mode==='pattern'){
            if(Settings::get('sms_provider','')!=='melipayamak')throw new RuntimeException('برای تست پترن، سرویس‌دهنده ملی‌پیامک را انتخاب کنید.');
            $id=PatternConfig::bodyId($bodyId);$text=PatternConfig::text($text,$expected);
            $text=PatternConfig::pack($id,$transport,$text,count(explode(';',$text)));
        }else{
            $text=trim($text);if($text===''||mb_strlen($text)>1000)throw new RuntimeException('متن تست باید بین ۱ تا ۱۰۰۰ نویسه باشد.');
            if(str_starts_with($text,'{"_booking_sms":'))throw new RuntimeException('متن تست عادی نباید قالب داخلی صف باشد.');
        }
        // Explicit owner/manager test works with global SMS off, but never auto-retries (max_attempts=1).
        return self::queueAndSend(null,null,'manual','sms-test:'.(string)Auth::id().':'.$nonce,$recipient,$text,true,1);
    }

    private static function providerConfig():array
    {
        $extra=Settings::get('sms_extra_params',[]);if(!is_array($extra))$extra=[];
        return [
            'provider'=>(string)Settings::get('sms_provider',''),'endpoint'=>(string)Settings::get('sms_endpoint',''),
            'api_key'=>(string)Settings::get('sms_api_key',''),'username'=>(string)Settings::get('sms_username',''),
            'password'=>(string)Settings::get('sms_password',''),'sender'=>(string)Settings::get('sms_sender',''),
            'timeout'=>(int)Settings::get('sms_timeout_seconds',12),'extra'=>$extra,
        ];
    }

    private static function appointment(int $id):array
    {
        $stmt=Database::connection()->prepare('SELECT a.id,a.customer_id,a.tracking_code,a.appointment_date,a.start_time,a.status,a.status_reason,a.status_updated_at,c.name customer_name,c.phone FROM appointments a JOIN customers c ON c.id=a.customer_id WHERE a.id=:id');$stmt->execute(['id'=>$id]);$row=$stmt->fetch();if(!$row)throw new RuntimeException('نوبت برای ارسال پیامک پیدا نشد.');return $row;
    }

    private static function render(string $template,array $appointment):string
    {
        $adminContact=trim((string)Settings::get('admin_phone','')) ?: trim((string)Settings::get('sms_admin_recipient',''));
        $values=[
            '[نام مشتری]'=>$appointment['customer_name'],'[تاریخ]'=>Jalali::formatIso($appointment['appointment_date']),
            '[ساعت]'=>substr((string)$appointment['start_time'],0,5),'[شماره تلفن ادمین]'=>$adminContact,
            '[نام ادمین]'=>(string)Settings::get('admin_display_name','مدیر'),'[کد پیگیری]'=>$appointment['tracking_code'],'[دقایق یادآوری]'=>Helpers::faNumber(max(1,min(1440,(int)Settings::get('sms_admin_reminder_minutes',30)))),'[علت]'=>'',
        ];
        return mb_substr(strtr(trim($template),$values),0,1000);
    }

    private static function safeError(string $message):string
    {
        $message=Credentials::redact($message,self::providerConfig());
        return mb_substr(preg_replace('/https?:\/\/\S+/u','[endpoint]',$message)??'خطای داخلی سرویس‌دهنده',0,500);
    }
}
