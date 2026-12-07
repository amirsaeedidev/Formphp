<?php
declare(strict_types=1);
namespace App\Sms;
// FOR A DISPOSABLE COPY ONLY: replace its app/Sms/ProviderFactory.php explicitly.
// Never replace the real project's factory. This fixture cannot send network requests.
if(getenv('APP_ENV')!=='sms-test'||!str_starts_with((string)getenv('DB_NAME'),'booking_test_')){http_response_code(404);exit;}
final class TestTransport implements HttpTransport
{
    public function post(string $url,array $payload,array $headers=[],bool $json=true):array
    {
        $value=($payload['bodyId']??0)===99999?'-4':'1234567890123456789';
        return ['status'=>200,'json'=>['RetStatus'=>1,'Value'=>$value],'raw'=>json_encode(['RetStatus'=>1,'Value'=>$value])];
    }
    public function postXml(string $url,string $xml,array $headers=[]):array
    {return ['status'=>200,'raw'=>'<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><SendByBaseNumber2Response xmlns="http://tempuri.org/"><SendByBaseNumber2Result>1234567890123456789</SendByBaseNumber2Result></SendByBaseNumber2Response></s:Body></s:Envelope>'];}
}
final class ProviderFactory
{
    public static function make(array $config):SmsProvider{return new MelipayamakProvider($config,new TestTransport());}
}
