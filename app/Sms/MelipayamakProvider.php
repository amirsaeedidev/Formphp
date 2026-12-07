<?php
declare(strict_types=1);
namespace App\Sms;
/** No SDK, no HTTP fallback, no network retry. SOAP2 is an explicit alternative, never an automatic fallback. */
final class MelipayamakProvider implements SmsProvider
{
    public const NORMAL_ENDPOINT='https://rest.payamak-panel.com/api/SendSMS/SendSMS';
    public const PATTERN_ENDPOINT='https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber';
    public const SOAP_ENDPOINT='https://api.payamak-panel.com/post/Send.asmx';
    private const ERRORS=[
        '-111'=>'IP درخواست‌کننده مجاز نیست.','-110'=>'استفاده از APIKey حساب به جای رمز پنل الزامی است.',
        '-109'=>'IP مجاز API را در پنل ملی‌پیامک تنظیم کنید.','-108'=>'IP به دلیل تلاش ناموفق مسدود شده است.',
        '-10'=>'وجود لینک در متغیرهای پترن مجاز نیست.','-7'=>'خطای خط فرستنده؛ با پشتیبانی تماس بگیرید.',
        '-6'=>'خطای داخلی ملی‌پیامک.','-5'=>'تعداد یا محتوای متغیرها با الگوی تأییدشده یکسان نیست.',
        '-4'=>'Body ID نامعتبر است یا پترن هنوز تأیید نشده است.','-3'=>'خط خدماتی تعریف نشده است.',
        '-2'=>'هر درخواست پترن فقط یک گیرنده می‌پذیرد.','-1'=>'دسترسی وب‌سرویس خدماتی فعال نیست.',
        '0'=>'نام کاربری یا APIKey معتبر نیست.','2'=>'اعتبار پنل پیامک کافی نیست.',
        '3'=>'محدودیت روزانه ارسال.','4'=>'محدودیت حجم ارسال.','5'=>'سرشماره فرستنده معتبر نیست.',
        '6'=>'ملی‌پیامک در حال به‌روزرسانی است.','7'=>'متن دارای کلمه فیلترشده است.',
        '9'=>'ارسال از خط عمومی مجاز نیست.','10'=>'حساب ملی‌پیامک فعال نیست.','11'=>'پیامک ارسال نشده است.',
        '12'=>'مدارک حساب کامل نیست.','14'=>'متن دارای لینک غیرمجاز است.','15'=>'عبارت لغو لازم در متن وجود ندارد.',
        '16'=>'شماره گیرنده یافت نشد.','17'=>'متن پیامک خالی است.','18'=>'شماره گیرنده معتبر نیست.',
        '19'=>'محدودیت ساعتی ارسال.','35'=>'گیرنده در فهرست مسدود مخابرات است.',
    ];
    public function __construct(private readonly array $config,private readonly HttpTransport $http) {}
    public function send(string $recipient,string $message): SmsResult
    {
        $recipient=PatternConfig::recipient($recipient)??'';
        if($recipient==='')return $this->fail('invalid_recipient','شماره موبایل گیرنده معتبر نیست.');
        // The API parameter is named password, but its value is the ACCOUNT APIKey.
        $username=trim((string)($this->config['username']??''));$key=trim((string)($this->config['api_key']??''));
        // Legacy field may contain an APIKey entered under the old label. Never fall back to a login password by default.
        if($key===''&&($this->config['extra']['legacy_password_is_api_key']??false)===true)$key=trim((string)($this->config['password']??''));
        if($username===''||$key==='')return $this->fail('configuration','نام کاربری و APIKey ملی‌پیامک را در تنظیمات امن وارد کنید.');
        $mode=$this->config['mode']??'normal';
        if(!in_array($mode,['normal','pattern'],true))return $this->fail('configuration','نوع ارسال پیامک معتبر نیست.');
        if($mode==='pattern'){
            try{$id=PatternConfig::bodyId($this->config['body_id']??0);}catch(\Throwable){return $this->fail('invalid_body_id','Body ID این پترن باید عدد صحیح مثبت باشد.');}
            try{$message=PatternConfig::text($message,isset($this->config['pattern_count'])?(int)$this->config['pattern_count']:null);}catch(\Throwable $e){return $this->fail('invalid_pattern_values',$e->getMessage());}
            $transport=$this->config['pattern_transport']??'rest';
            if(!in_array($transport,['rest','soap2'],true))return $this->fail('configuration','روش پترن پشتیبانی نمی‌شود.');
            if($transport==='soap2'&&!class_exists(\DOMDocument::class))return $this->fail('configuration','برای SOAP2 افزونه DOM/XML را فعال کنید یا REST را انتخاب کنید.');
            $payload=['username'=>$username,'password'=>$key,'text'=>$message,'to'=>$recipient,'bodyId'=>$id];
            return $this->sendByPattern($payload,$transport);
        }
        return $this->sendNormal($recipient,$message,$username,$key);
    }
    private function sendNormal(string $recipient,string $message,string $username,string $key): SmsResult
    {
        if(trim($message)===''||!mb_check_encoding($message,'UTF-8')||mb_strlen($message)>2000||str_contains($message,"\0"))return $this->fail('invalid_message','متن پیامک عادی خالی یا نامعتبر است.');
        $sender=trim((string)($this->config['sender']??''));if($sender==='')return $this->fail('configuration','سرشماره ارسال عادی ملی‌پیامک تنظیم نشده است.');
        $endpoint=trim((string)($this->config['endpoint']??''))?:self::NORMAL_ENDPOINT;
        // Do not forward account API keys to an arbitrary configurable URL.
        if($endpoint!==self::NORMAL_ENDPOINT)return $this->fail('configuration','نشانی ملی‌پیامک را خالی بگذارید یا نشانی رسمی SendSMS را وارد کنید.');
        $payload=['username'=>$username,'password'=>$key,'to'=>$recipient,'from'=>$sender,'text'=>$message,'isFlash'=>'false'];
        return $this->request(fn()=> $this->http->post($endpoint,$payload,[],false),'normal','rest');
    }
    private function sendByPattern(array $payload,string $transport): SmsResult
    {
        if($transport==='rest')return $this->request(fn()=> $this->http->post(self::PATTERN_ENDPOINT,$payload,[],false),'pattern','rest');
        $parts='';foreach($payload as $k=>$v)$parts.='<'.$k.'>'.htmlspecialchars((string)$v,ENT_XML1|ENT_QUOTES,'UTF-8').'</'.$k.'>';
        $xml='<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><SendByBaseNumber2 xmlns="http://tempuri.org/">'.$parts.'</SendByBaseNumber2></soap:Body></soap:Envelope>';
        return $this->request(fn()=> $this->http->postXml(self::SOAP_ENDPOINT,$xml,['SOAPAction: "http://tempuri.org/SendByBaseNumber2"']),'pattern','soap2');
    }
    private function request(callable $send,string $mode,string $transport): SmsResult
    {
        try{$r=$send();}
        catch(TransportException $e){return new SmsResult(false,null,$e->kind==='timeout'?'timeout':($e->uncertain?'delivery_uncertain':'transport'),$e->uncertain?'نتیجه ارسال مشخص نیست؛ پیش از هر ارسال مجدد پنل ملی‌پیامک را بررسی کنید.':$e->getMessage(),!$e->uncertain,$e->uncertain);}
        catch(\Throwable){return $this->fail('configuration','پیکربندی ارتباط امن با ملی‌پیامک کامل نیست.');}
        $raw=(string)($r['raw']??'');
        $meta=['http_status'=>(int)($r['status']??0),'transport'=>$transport,'raw'=>mb_substr(Credentials::redact($raw,$this->config),0,8192)];
        if($meta['http_status']<200||$meta['http_status']>=300)return new SmsResult(false,null,'delivery_uncertain','پاسخ HTTP موفق دریافت نشد؛ وضعیت پیام را پیش از تکرار در پنل بررسی کنید.',false,true,$meta);
        $status=null;
        if($transport==='soap2')$value=$this->soapValue($raw);
        else{
            $json=$r['json']??json_decode($raw,true,32,JSON_BIGINT_AS_STRING);
            if(is_array($json)){$value=$json['Value']??$json['value']??$json['RecId']??$json['recId']??$json['messageId']??$json['SendByBaseNumber2Result']??null;$status=$json['RetStatus']??$json['retStatus']??null;}
            else $value=is_scalar($json)?$json:trim($raw);
        }
        // Values such as 2, 6, 10 and 35 are ERRORS, not positive receipt IDs.
        $v=is_int($value)||is_string($value)?trim((string)$value):'';
        if($status!==null&&(string)$status!=='1'){
            $code=is_scalar($status)?(string)$status:'unknown';
            return new SmsResult(false,null,'provider_'.$mode, self::ERRORS[$code]??'ملی‌پیامک درخواست را نپذیرفت.', $code==='6',false,$meta);
        }
        if(array_key_exists($v,self::ERRORS))return new SmsResult(false,null,'provider_'.$mode,self::ERRORS[$v],$v==='6',false,$meta);
        // Official method-2 docs: recId has more than 15 digits. Keep it as string (no int/float loss).
        if(preg_match('/^[1-9][0-9]{15,24}$/D',$v))return new SmsResult(true,$v,null,null,false,false,$meta);
        return new SmsResult(false,null,'delivery_uncertain','شناسه معتبر ارسال در پاسخ وجود ندارد؛ وضعیت پیامک نیازمند بررسی است.',false,true,$meta);
    }
    private function soapValue(string $raw): ?string
    {
        if(preg_match('/<!DOCTYPE|<!ENTITY/i',$raw))return null;
        $previous=libxml_use_internal_errors(true);
        try{
            $doc=new \DOMDocument();$doc->resolveExternals=false;$doc->substituteEntities=false;
            if(!$doc->loadXML($raw,LIBXML_NONET))return null;
            $xp=new \DOMXPath($doc);$xp->registerNamespace('s','http://schemas.xmlsoap.org/soap/envelope/');$xp->registerNamespace('m','http://tempuri.org/');
            $nodes=$xp->query('/s:Envelope/s:Body/m:SendByBaseNumber2Response/m:SendByBaseNumber2Result');
            return $nodes!==false&&$nodes->length===1?trim($nodes->item(0)->textContent):null;
        }finally{libxml_clear_errors();libxml_use_internal_errors($previous);}
    }
    private function fail(string $code,string $message): SmsResult {return new SmsResult(false,null,$code,$message,false);}
}
