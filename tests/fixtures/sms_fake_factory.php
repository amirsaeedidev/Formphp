<?php
declare(strict_types=1);
namespace App\Sms;
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
/** Only required by the isolated CLI integration test BEFORE the real factory is autoloaded. */
final class QueueFakeHttp implements HttpTransport
{
    public array $calls=[];public mixed $next=null;public mixed $onCall=null;
    public function post(string $url,array $payload,array $headers=[],bool $json=true):array
    {
        $this->calls[]=compact('url','payload','headers','json');if($this->onCall!==null)($this->onCall)();$next=$this->next;$this->next=null;
        if($next instanceof \Throwable)throw $next;
        $value=$next??'1234567890123456789';
        return ['status'=>200,'json'=>['RetStatus'=>1,'Value'=>(string)$value],'raw'=>json_encode(['RetStatus'=>1,'Value'=>(string)$value])];
    }
    public function postXml(string $url,string $xml,array $headers=[]):array
    {
        $this->calls[]=compact('url','xml','headers');return ['status'=>200,'raw'=>'<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><SendByBaseNumber2Response xmlns="http://tempuri.org/"><SendByBaseNumber2Result>1234567890123456789</SendByBaseNumber2Result></SendByBaseNumber2Response></s:Body></s:Envelope>'];
    }
}
final class ProviderFactory
{
    public static ?QueueFakeHttp $http=null;
    public static function make(array $config):SmsProvider
    {self::$http??=new QueueFakeHttp();return new MelipayamakProvider($config,self::$http);}
}
