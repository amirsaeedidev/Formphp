<?php
declare(strict_types=1);
namespace App\Sms;
use App\Helpers;use App\Jalali;use RuntimeException;
final class PatternConfig
{
    public const TYPES=[
        'customer_confirmation'=>['key'=>'body_id_customer','fields'=>['customer_name','date','time','admin_contact'],'label'=>'تأیید نوبت مشتری'],
        'admin_new_booking'=>['key'=>'body_id_admin','fields'=>['admin_name','customer_name','date','time'],'label'=>'نوبت جدید مدیر'],
        'customer_cancelled'=>['key'=>'body_id_cancel','fields'=>['customer_name','tracking_code'],'label'=>'لغو نوبت مشتری'],
        'customer_rescheduled'=>['key'=>'body_id_reschedule','fields'=>['customer_name','tracking_code','date','time'],'label'=>'تغییر زمان نوبت'],
        'admin_reminder'=>['key'=>'body_id_reminder','fields'=>['admin_name','customer_name','date','time','minutes','tracking_code'],'label'=>'یادآوری مدیر'],
    ];
    public static function options(array $settings): array
    {
        $extra=is_array($settings['sms_extra_params']??null)?$settings['sms_extra_params']:[];
        $mode=$extra['mode']??$settings['sms_mode']??'normal';
        if(!is_string($mode)||!in_array($mode,['normal','pattern'],true))throw new RuntimeException('sms_mode باید normal یا pattern باشد.');
        $transport=$extra['pattern_transport']??'rest';if(!is_string($transport)||!in_array($transport,['rest','soap2'],true))throw new RuntimeException('روش پترن باید rest یا soap2 باشد.');
        $ids=[];foreach(self::TYPES as $type=>$s)$ids[$type]=self::bodyId($extra[$s['key']]??$settings['sms_pattern_'.$type.'_body_id']??0,true);
        // A generic body_id never activates or overrides purpose-specific templates.
        return ['mode'=>$mode,'transport'=>$transport,'ids'=>$ids];
    }
    public static function recipient(string $input): ?string
    {
        $input=Helpers::enNumber(trim($input));
        if(!preg_match('/^[+0-9 ()-]+$/D',$input))return null;
        return Helpers::normalizePhone($input);
    }
    public static function bodyId(mixed $id,bool $allowEmpty=false): int
    {
        if($allowEmpty&&in_array($id,['',null,0,'0'],true))return 0;
        if(!is_int($id)&&!is_string($id))throw new RuntimeException('Body ID باید عدد صحیح مثبت باشد.');
        $s=(string)$id;if(!preg_match('/^[1-9][0-9]{0,9}$/D',$s)||(int)$s>2147483647)throw new RuntimeException('Body ID باید عدد صحیح مثبت در محدوده سرویس باشد.');return (int)$s;
    }
    public static function validateEnabled(array $settings): void
    {
        if(($settings['sms_provider']??'')!=='melipayamak')return;
        $o=self::options($settings);if($o['mode']!=='pattern'||empty($settings['sms_enabled']))return;
        $flags=['customer_confirmation'=>'sms_customer_confirmations_enabled','admin_new_booking'=>'sms_admin_notifications_enabled','customer_cancelled'=>'sms_customer_cancellations_enabled','customer_rescheduled'=>'sms_customer_reschedules_enabled','admin_reminder'=>'sms_admin_reminder_enabled'];
        if(!empty($settings['sms_customer_confirmations_enabled'])&&trim((string)($settings['admin_phone']??''))===''&&trim((string)($settings['sms_admin_recipient']??''))==='')throw new RuntimeException('برای پترن تأیید مشتری، شماره تماس مدیر را وارد کنید.');
        foreach($flags as $type=>$flag)if(!empty($settings[$flag])&&$o['ids'][$type]<1)throw new RuntimeException('Body ID پترن «'.self::TYPES[$type]['label'].'» را وارد کنید.');
    }
    public static function values(string $type,array $a,array $settings): array
    {
        if(!isset(self::TYPES[$type]))throw new RuntimeException('نوع پیامک پترنی شناخته‌شده نیست.');
        $now=Helpers::now();$start=\DateTimeImmutable::createFromFormat('!Y-m-d H:i',(string)($a['appointment_date']??'').' '.substr((string)($a['start_time']??''),0,5),$now->getTimezone());
        if($start===false)throw new RuntimeException('زمان نوبت برای پترن معتبر نیست.');
        $map=['customer_name'=>(string)($a['customer_name']??''),'date'=>Jalali::formatIso((string)($a['appointment_date']??'')),
            'time'=>substr((string)($a['start_time']??''),0,5),'tracking_code'=>(string)($a['tracking_code']??''),
            'admin_name'=>(string)($settings['admin_display_name']??'مدیر'),
            'admin_contact'=>trim((string)($settings['admin_phone']??''))?:trim((string)($settings['sms_admin_recipient']??'')),
            'minutes'=>Helpers::faNumber(max(1,min(1440,(int)ceil(($start->getTimestamp()-$now->getTimestamp())/60)))),
        ];
        return array_map(static fn($key)=>self::clean($map[$key]),self::TYPES[$type]['fields']);
    }
    public static function clean(string $value): string
    {
        if(!mb_check_encoding($value,'UTF-8')||str_contains($value,';'))throw new RuntimeException('متغیر پترن نباید شامل ; اضافی باشد و باید UTF-8 معتبر داشته باشد.');
        $value=trim(preg_replace('/[\p{Z}\r\n\t]+/u',' ',$value)??'');
        if($value===''||mb_strlen($value)>300||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$value))throw new RuntimeException('متغیر پترن خالی، طولانی یا دارای نویسه کنترلی است.');return $value;
    }
    public static function text(string $text,?int $expected=null): string
    {
        if(mb_strlen($text)>2000)throw new RuntimeException('مقادیر پترن بیش از حد طولانی‌اند.');$values=explode(';',$text);
        if(count($values)>20||($expected!==null&&count($values)!==$expected))throw new RuntimeException('تعداد متغیرهای پترن با ترتیب مورد انتظار سازگار نیست.');return implode(';',array_map([self::class,'clean'],$values));
    }
    public static function pack(int $bodyId,string $transport,string $text,int $count): string
    {return json_encode(['_booking_sms'=>1,'mode'=>'pattern','provider'=>'melipayamak','body_id'=>$bodyId,'transport'=>$transport,'count'=>$count,'text'=>self::text($text,$count)],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    public static function unpack(string $message): ?array
    {
        if(!str_starts_with($message,'{"_booking_sms":'))return null;
        $p=json_decode($message,true,16,JSON_THROW_ON_ERROR);
        if(($p['_booking_sms']??null)!==1||($p['mode']??'')!=='pattern'||($p['provider']??'')!=='melipayamak'||!in_array($p['transport']??'',['rest','soap2'],true)||!is_int($p['count']??null)||$p['count']<1||$p['count']>20||!is_string($p['text']??null))throw new RuntimeException('محتوای ذخیره‌شده صف پترن معتبر نیست.');
        // Retain an unconfigured ID as 0 so Provider reports invalid_body_id, never a fallback.
        $p['body_id']=self::bodyId($p['body_id']??0,true);self::text($p['text'],$p['count']);return $p;
    }
}
