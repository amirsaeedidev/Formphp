<?php
declare(strict_types=1);
namespace App\Sms {
    // Namespace function doubles exercise real HttpClient code without any network I/O.
    function gethostbynamel(string $h): array|false {return $GLOBALS['fake_ips']??['8.8.8.8'];}
    function curl_init(string $url): object {return (object)['url'=>$url];}
    function curl_setopt_array($ch,array $options): bool {$GLOBALS['curl_options']=$options;return true;}
    function curl_exec($ch): bool {
        if(!empty($GLOBALS['curl_errno']))return false;
        foreach($GLOBALS['curl_chunks']??['{"RetStatus":1,"Value":"1234567890123456789"}'] as $chunk)if(($GLOBALS['curl_options'][CURLOPT_WRITEFUNCTION])($ch,$chunk)===0)return false;
        return true;
    }
    function curl_getinfo($ch,int $info): int {return 200;}
    function curl_errno($ch): int {return $GLOBALS['curl_errno']??0;}
    function curl_close($ch): void {}
}
namespace {
    if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
    require dirname(__DIR__).'/scripts/mysql-bootstrap.php';
    $n=0;function transportCheck(bool $ok,string $label):void{global $n;if(!$ok)throw new RuntimeException('FAIL: '.$label);echo 'PASS: '.$label.PHP_EOL;$n++;}
    $h=new App\Sms\HttpClient(12);$r=$h->post('https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber',['text'=>'علی رضایی;۱۴:۳۰','password'=>'FAKE_KEY'],[],false);$o=$GLOBALS['curl_options'];
    transportCheck($o[CURLOPT_SSL_VERIFYHOST]===2&&$o[CURLOPT_SSL_VERIFYPEER]===true,'TLS peer/host verification never disabled');
    transportCheck($o[CURLOPT_FOLLOWLOCATION]===false&&$o[CURLOPT_PROTOCOLS]===CURLPROTO_HTTPS&&$o[CURLOPT_PROXY]==='','HTTPS only, redirects/proxies disabled');
    transportCheck($o[CURLOPT_RESOLVE]===['rest.payamak-panel.com:443:8.8.8.8'],'validated DNS IP pinned against rebinding');
    transportCheck($o[CURLOPT_TIMEOUT]===12&&$o[CURLOPT_CONNECTTIMEOUT]===5,'configured connect/read timeout');
    parse_str($o[CURLOPT_POSTFIELDS],$form);transportCheck($form['text']==='علی رضایی;۱۴:۳۰'&&$form['password']==='FAKE_KEY','actual http_build_query round-trip UTF-8 and delimiters');
    transportCheck(str_contains($o[CURLOPT_HTTPHEADER][0],'application/x-www-form-urlencoded'),'real form content type');
    transportCheck($r['status']===200&&$r['json']['Value']==='1234567890123456789','real bounded response parser');
    $h->post('https://example.com/',['message'=>'سلام']);$o=$GLOBALS['curl_options'];transportCheck(json_decode($o[CURLOPT_POSTFIELDS],true)['message']==='سلام','generic JSON sending contract unchanged');
    $h->postXml('https://api.payamak-panel.com/post/Send.asmx','<test/>',['SOAPAction: "test"']);transportCheck($GLOBALS['curl_options'][CURLOPT_POSTFIELDS]==='<test/>'&&str_contains($GLOBALS['curl_options'][CURLOPT_HTTPHEADER][0],'text/xml'),'SOAP XML content type and exact body');
    foreach(['http://example.com','https://user:password@example.com/','https://localhost/','https://127.0.0.1/','https://[::1]/'] as $url){$rejected=false;try{$h->post($url,[]);}catch(Throwable){$rejected=true;}transportCheck($rejected,'unsafe URL blocked: '.parse_url($url,PHP_URL_HOST));}
    $GLOBALS['fake_ips']=['8.8.8.8','10.0.0.1'];$rejected=false;try{$h->post('https://example.com',[]);}catch(Throwable){$rejected=true;}transportCheck($rejected,'mixed public/private DNS response rejected');$GLOBALS['fake_ips']=['8.8.8.8'];
    $rejected=false;try{$h->post('https://example.com',[],["X-Test: a\r\nInjected: yes"]);}catch(Throwable){$rejected=true;}transportCheck($rejected,'header injection blocked');
    foreach(['100.100.100.200','224.0.0.1','198.18.0.1','192.0.0.1','192.0.2.1','169.254.169.254'] as $ip){$GLOBALS['fake_ips']=[$ip];$rejected=false;try{$h->post('https://example.com',[]);}catch(Throwable){$rejected=true;}transportCheck($rejected,'non-global/reserved/multicast address blocked: '.$ip);}$GLOBALS['fake_ips']=['8.8.8.8'];
    $GLOBALS['curl_errno']=CURLE_OPERATION_TIMEDOUT;try{$h->post('https://example.com',[]);throw new RuntimeException('missing error');}catch(App\Sms\TransportException $e){transportCheck($e->kind==='timeout'&&$e->uncertain,'timeout classified conservatively');}
    $GLOBALS['curl_errno']=CURLE_COULDNT_CONNECT;try{$h->post('https://example.com',[]);throw new RuntimeException('missing error');}catch(App\Sms\TransportException $e){transportCheck($e->kind==='transport'&&!$e->uncertain,'connection refusal safely retryable');}
    $GLOBALS['curl_errno']=0;$GLOBALS['curl_chunks']=[str_repeat('X',65537)];try{$h->post('https://example.com',[]);throw new RuntimeException('missing error');}catch(App\Sms\TransportException $e){transportCheck($e->kind==='response_too_large'&&$e->uncertain,'oversized response bounded at 64KiB');}
    $GLOBALS['curl_chunks']=['{"id":"normal-1","return":{"status":200},"entries":[{"messageid":"normal-2"}],"data":{"message_outbox_ids":["normal-3"]}}'];
    $config=['api_key'=>'FAKE_OTHER_KEY','endpoint'=>'https://example.com/sms','sender'=>'50001','extra'=>[]];
    foreach([App\Sms\GenericJsonProvider::class,App\Sms\KavenegarProvider::class,App\Sms\IpPanelProvider::class] as $class){
        $provider=new $class($config,$h);$r=$provider->send('09123456789','متن عادی');transportCheck($r->success,'existing provider normal send: '.$class);
        $GLOBALS['curl_errno']=CURLE_OPERATION_TIMEDOUT;$r=$provider->send('09123456789','متن عادی');transportCheck(!$r->success&&$r->uncertain&&!$r->retryable,'existing provider timeout is not blindly retried: '.$class);$GLOBALS['curl_errno']=0;
    }
    echo "All $n HTTP transport checks passed. No network connections made.\n";
}
