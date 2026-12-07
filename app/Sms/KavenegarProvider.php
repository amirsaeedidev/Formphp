<?php
declare(strict_types=1);

namespace App\Sms;

final class KavenegarProvider implements SmsProvider
{
    public function __construct(private readonly array $config, private readonly HttpClient $http) {}

    public function send(string $recipient,string $message):SmsResult
    {
        $key=(string)($this->config['api_key']??'');
        if($key==='')return new SmsResult(false,null,'configuration','کلید دسترسی کاوه‌نگار تنظیم نشده است.');
        $endpoint=trim((string)($this->config['endpoint']??''))?:'https://api.kavenegar.com/v1/'.rawurlencode($key).'/sms/send.json';
        $payload=['receptor'=>$recipient,'message'=>$message];if(($this->config['sender']??'')!=='')$payload['sender']=$this->config['sender'];
        try{$r=$this->http->post($endpoint,$payload,[],false);}catch(TransportException $e){return SmsResult::transportFailure($e);}catch(\Throwable$e){return new SmsResult(false,null,'transport','ارتباط با کاوه‌نگار برقرار نشد.');}
        $entry=$r['json']['return']??[];$success=$r['status']>=200&&$r['status']<300&&((int)($entry['status']??200)===200);
        if($success){$id=$r['json']['entries'][0]['messageid']??null;return new SmsResult(true,$id!==null?(string)$id:null);}
        return new SmsResult(false,null,'provider_'.($entry['status']??$r['status']),mb_substr((string)($entry['message']??'پاسخ ناموفق کاوه‌نگار'),0,400));
    }
}
