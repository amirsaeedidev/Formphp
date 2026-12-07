<?php
declare(strict_types=1);

namespace App\Sms;

final class IpPanelProvider implements SmsProvider
{
    public function __construct(private readonly array $config,private readonly HttpClient $http){}
    public function send(string $recipient,string $message):SmsResult
    {
        $key=(string)($this->config['api_key']??'');$endpoint=(string)($this->config['endpoint']??'');
        if($key===''||$endpoint==='')return new SmsResult(false,null,'configuration','توکن و نشانی سرویس آی‌پی‌پنل کامل نیست.');
        $payload=['sending_number'=>$this->config['sender']??'','recipients'=>[$recipient],'message'=>$message];
        try{$r=$this->http->post($endpoint,$payload,['Authorization: AccessKey '.$key],true);}catch(TransportException $e){return SmsResult::transportFailure($e);}catch(\Throwable){return new SmsResult(false,null,'transport','ارتباط با آی‌پی‌پنل برقرار نشد.');}
        if($r['status']>=200&&$r['status']<300){$json=$r['json']??[];$id=$json['data']['message_outbox_ids'][0]??$json['message_id']??null;return new SmsResult(true,$id!==null?(string)$id:null);}
        return new SmsResult(false,null,'http_'.$r['status'],'پاسخ ناموفق آی‌پی‌پنل دریافت شد.');
    }
}
