<?php
declare(strict_types=1);
namespace App\Sms;
use RuntimeException;
final class HttpClient implements HttpTransport
{
    public function __construct(private readonly int $timeout=12) {}
    public function post(string $url,array $payload,array $headers=[],bool $json=true): array
    {
        $body=$json?json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR):http_build_query($payload,'','&',PHP_QUERY_RFC3986);
        return $this->request($url,$body,array_merge([$json?'Content-Type: application/json; charset=UTF-8':'Content-Type: application/x-www-form-urlencoded; charset=UTF-8','Accept: application/json'],$headers));
    }
    public function postXml(string $url,string $xml,array $headers=[]): array
    { return $this->request($url,$xml,array_merge(['Content-Type: text/xml; charset=utf-8','Accept: text/xml'],$headers)); }
    private function request(string $url,string $body,array $headers): array
    {
        if(!filter_var($url,FILTER_VALIDATE_URL)||strtolower((string)parse_url($url,PHP_URL_SCHEME))!=='https'||parse_url($url,PHP_URL_USER)!==null||parse_url($url,PHP_URL_PASS)!==null||parse_url($url,PHP_URL_FRAGMENT)!==null)throw new RuntimeException('نشانی سرویس پیامک باید HTTPS بدون اطلاعات ورود در URL باشد.');
        foreach($headers as $h)if(!is_string($h)||strpbrk($h,"\r\n")!==false)throw new RuntimeException('سرآیند سرویس پیامک معتبر نیست.');
        $host=strtolower((string)parse_url($url,PHP_URL_HOST));$port=(int)(parse_url($url,PHP_URL_PORT)?:443);
        if($host===''||$host==='localhost'||$port<1||$port>65535||filter_var(trim($host,'[]'),FILTER_VALIDATE_IP,FILTER_FLAG_IPV6))throw new RuntimeException('مقصد سرویس‌دهنده مجاز نیست.');
        $ips=filter_var($host,FILTER_VALIDATE_IP)?[$host]:(gethostbynamel($host)?:[]);
        if(!$ips)throw new TransportException('transport');
        foreach($ips as $ip)if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE)||(int)explode('.',$ip)[0]>=224)throw new RuntimeException('مقصد داخلی یا رزروشده برای سرویس‌دهنده مجاز نیست.');
        if(!function_exists('curl_init'))throw new RuntimeException('افزونه cURL روی سرور فعال نیست.');
        $response='';$overflow=false;$ch=curl_init($url);
        if($ch===false)throw new TransportException('transport');
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_POSTFIELDS=>$body,
            CURLOPT_TIMEOUT=>max(3,min(30,$this->timeout)),CURLOPT_CONNECTTIMEOUT=>min(5,max(3,$this->timeout)),
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_PROXY=>'',CURLOPT_RESOLVE=>[$host.':'.$port.':'.$ips[0]],
            CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$response,&$overflow):int{if(strlen($response)+strlen($chunk)>65536){$overflow=true;return 0;}$response.=$chunk;return strlen($chunk);},
        ]);
        try{$ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$errno=curl_errno($ch);}
        finally{curl_close($ch);}
        if($overflow)throw new TransportException('response_too_large',true);
        // Portable libcurl errno values: DNS, connection, TLS handshake, certificate, CA file.
        if($ok===false)throw new TransportException($errno===CURLE_OPERATION_TIMEDOUT?'timeout':'transport',!in_array($errno,[6,7,35,60,77],true));
        $decoded=json_decode($response,true,32,JSON_BIGINT_AS_STRING);
        return ['status'=>$status,'json'=>$decoded,'raw'=>$response];
    }
}
