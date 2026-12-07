<?php
declare(strict_types=1);

namespace App\Sms;

final class GenericJsonProvider implements SmsProvider
{
    public function __construct(private readonly array $config, private readonly HttpClient $http) {}

    public function send(string $recipient, string $message): SmsResult
    {
        $headers=[];
        if(($this->config['api_key']??'')!=='')$headers[]='Authorization: Bearer '.$this->config['api_key'];
        $payload=['to'=>$recipient,'message'=>$message];
        if(($this->config['sender']??'')!=='')$payload['sender']=$this->config['sender'];
        if(($this->config['username']??'')!=='')$payload['username']=$this->config['username'];
        if(($this->config['password']??'')!=='')$payload['password']=$this->config['password'];
        foreach(($this->config['extra']??[])as$key=>$value)if(is_string($key)&&is_scalar($value))$payload[$key]=$value;
        try{$response=$this->http->post((string)$this->config['endpoint'],$payload,$headers,true);}catch(TransportException $e){return SmsResult::transportFailure($e);}catch(\Throwable$e){return new SmsResult(false,null,'transport',self::safe($e->getMessage()));}
        if($response['status']>=200&&$response['status']<300){$json=$response['json']??[];$id=$json['id']??$json['message_id']??$json['messageId']??null;return new SmsResult(true,$id!==null?(string)$id:null);}
        return new SmsResult(false,null,'http_'.$response['status'],'پاسخ ناموفق سرویس‌دهنده با کد '.$response['status']);
    }

    private static function safe(string $message):string{return mb_substr(preg_replace('/https?:\/\/\S+/u','[endpoint]',$message)??'خطای ارتباط با سرویس‌دهنده',0,400);}
}
