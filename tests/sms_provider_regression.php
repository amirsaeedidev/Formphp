<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/scripts/mysql-bootstrap.php';
use App\Sms\HttpTransport;use App\Sms\MelipayamakProvider;use App\Sms\PatternConfig;use App\Sms\TransportException;use App\Sms\Credentials;
final class FakeSmsHttp implements HttpTransport
{
    public array $calls=[];public array $reply=['status'=>200,'json'=>['RetStatus'=>1,'Value'=>'1234567890123456789'],'raw'=>'{"RetStatus":1,"Value":"1234567890123456789"}'];public ?Throwable $exception=null;
    public function post(string $url,array $payload,array $headers=[],bool $json=true): array{$this->calls[]=compact('url','payload','headers','json');if($this->exception)throw $this->exception;return $this->reply;}
    public function postXml(string $url,string $xml,array $headers=[]):array{$this->calls[]=compact('url','xml','headers');if($this->exception)throw $this->exception;return $this->reply;}
}
$n=0;function checkSms(bool $yes,string $label):void{global $n;if(!$yes)throw new RuntimeException('FAIL: '.$label);$n++;echo "PASS: $label\n";}
$config=['provider'=>'melipayamak','username'=>'FAKE_PRIVATE_USER','api_key'=>'FAKE_API_KEY','password'=>'FAKE_LOGIN_PASSWORD','sender'=>'50001234','mode'=>'normal'];$http=new FakeSmsHttp();
$r=(new MelipayamakProvider($config,$http))->send('09123456789','سلام کاربر فارسی');
checkSms($r->success&&$r->messageId==='1234567890123456789','TEST1 normal success retains exact string receipt ID');
$c=$http->calls[0];checkSms($c['url']===MelipayamakProvider::NORMAL_ENDPOINT&&$c['payload']['text']==='سلام کاربر فارسی'&&$c['json']===false,'normal uses complete text and FORM encoding');
checkSms($c['payload']['password']==='FAKE_API_KEY'&&!in_array('FAKE_LOGIN_PASSWORD',$c['payload'],true),'APIKey sent under password, never panel password');
$pattern=array_replace($config,['mode'=>'pattern','body_id'=>15234,'pattern_count'=>3]);
$r=(new MelipayamakProvider($pattern,$http))->send('۰۹۱۲۳۴۵۶۷۸۹','علی رضایی;۱۴۰۵/۰۶/۱۸;۱۴:۳۰');$c=end($http->calls);
checkSms($r->success,'TEST2 pattern success');checkSms($c['url']===MelipayamakProvider::PATTERN_ENDPOINT&&array_keys($c['payload'])===['username','password','text','to','bodyId']&&!isset($c['payload']['from']),'pattern endpoint and exact parameter set');
checkSms($c['payload']['text']==='علی رضایی;۱۴۰۵/۰۶/۱۸;۱۴:۳۰'&&$c['json']===false,'TEST6/7 exact semicolon ordering, Persian whitespace and encoding');
foreach([0,-1,'1x','1.5',true,2147483648] as $id){$before=count($http->calls);$r=(new MelipayamakProvider(array_replace($pattern,['body_id'=>$id]),$http))->send('09123456789','a;b;c');checkSms(!$r->success&&$r->errorCode==='invalid_body_id'&&count($http->calls)===$before,'TEST3 invalid bodyId rejected: '.json_encode($id));}
foreach([['username'=>''],['api_key'=>'']] as $override){$before=count($http->calls);$r=(new MelipayamakProvider(array_replace($pattern,$override),$http))->send('09123456789','a;b;c');checkSms($r->errorCode==='configuration'&&count($http->calls)===$before,'TEST4 missing credential never calls transport');}
foreach(['bad','abc09123456789','09123456789;09129999999','0912',''] as $phone){$before=count($http->calls);$r=(new MelipayamakProvider($pattern,$http))->send($phone,'a;b;c');checkSms($r->errorCode==='invalid_recipient'&&count($http->calls)===$before,'TEST5 invalid recipient blocked');}
$r=(new MelipayamakProvider($pattern,$http))->send('09123456789','a;b;c;d');checkSms($r->errorCode==='invalid_pattern_values','incorrect parameter count blocked');
$r=(new MelipayamakProvider($pattern,$http))->send('09123456789','a;;c');checkSms($r->errorCode==='invalid_pattern_values','empty variable blocked');
$r=(new MelipayamakProvider($pattern,$http))->send('09123456789',"علی\nرضایی;date;time");$c=end($http->calls);checkSms($c['payload']['text']==='علی رضایی;date;time','newlines normalized without changing Persian characters');
foreach([-111,-110,-109,-108,-10,-7,-6,-5,-4,-3,-2,-1,0,2,6,7,10,11,12,16,17,18,19,35] as $code){
 $http->reply=['status'=>200,'json'=>['RetStatus'=>1,'Value'=>(string)$code],'raw'=>json_encode(['RetStatus'=>1,'Value'=>(string)$code])];$r=(new MelipayamakProvider($pattern,$http))->send('09123456789','a;b;c');checkSms(!$r->success&&$r->errorCode==='provider_pattern'&&$r->retryable===($code===6),'HTTP200 business error is not a receipt: '.$code);
}
$http->reply=['status'=>200,'json'=>['RetStatus'=>2,'Value'=>'1234567890123456789'],'raw'=>''];$r=(new MelipayamakProvider($pattern,$http))->send('09123456789','a;b;c');checkSms(!$r->success,'failure status overrides a positive Value');
foreach(['', '<html>proxy</html>','1','123','{"RetStatus":1}','{"Value":"accepted"}','null'] as $raw){$http->reply=['status'=>200,'raw'=>$raw];$r=(new MelipayamakProvider($pattern,$http))->send('09123456789','a;b;c');checkSms(!$r->success&&$r->uncertain&&!$r->retryable,'malformed or unverified success is uncertain');}
$http->reply=['status'=>200,'raw'=>'{"Value":123456789012345678901,"RetStatus":1}'];$r=(new MelipayamakProvider($pattern,$http))->send('09123456789','a;b;c');checkSms($r->success&&$r->messageId==='123456789012345678901','large JSON numeric recId decoded without float loss');
$http->reply=['status'=>503,'json'=>null,'raw'=>'Unavailable FAKE_API_KEY FAKE_PRIVATE_USER FAKE_LOGIN_PASSWORD'];$r=(new MelipayamakProvider($pattern,$http))->send('09123456789','a;b;c');checkSms(!$r->success&&!$r->retryable&&$r->uncertain,'TEST8 HTTP error is safe and not blindly retried');
checkSms(!str_contains(json_encode($r->response),'FAKE_API_KEY')&&!str_contains(json_encode($r->response),'FAKE_PRIVATE_USER')&&!str_contains(json_encode($r->response),'FAKE_LOGIN_PASSWORD'),'provider raw diagnostics redact ALL credentials');
$http->exception=new TransportException('timeout',true);$r=(new MelipayamakProvider($pattern,$http))->send('09123456789','a;b;c');checkSms($r->errorCode==='timeout'&&$r->uncertain&&!$r->retryable,'timeout is ambiguous and has no automatic resend');
$http->exception=new TransportException('transport',false);$r=(new MelipayamakProvider($pattern,$http))->send('09123456789','a;b;c');checkSms($r->errorCode==='transport'&&$r->retryable&&!$r->uncertain,'safe pre-send transport failure may retry');$http->exception=null;
$soap=array_replace($pattern,['pattern_transport'=>'soap2']);$xml='<?xml version="1.0"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><SendByBaseNumber2Response xmlns="http://tempuri.org/"><SendByBaseNumber2Result>1234567890123456789</SendByBaseNumber2Result></SendByBaseNumber2Response></soap:Body></soap:Envelope>';
$http->reply=['status'=>200,'raw'=>$xml];$r=(new MelipayamakProvider($soap,$http))->send('09123456789','علی & رضا;<date>;14:30');$c=end($http->calls);checkSms($r->success&&$c['url']===MelipayamakProvider::SOAP_ENDPOINT,'SOAP2 parsing and fixed HTTPS endpoint');
checkSms(str_contains($c['xml'],'<SendByBaseNumber2 xmlns="http://tempuri.org/">')&&str_contains($c['xml'],'علی &amp; رضا;&lt;date&gt;;14:30')&&in_array('SOAPAction: "http://tempuri.org/SendByBaseNumber2"',$c['headers'],true),'SOAP2 exact method/action and XML escaping');
$http->reply=['status'=>200,'raw'=>str_replace('1234567890123456789','-4',$xml)];$r=(new MelipayamakProvider($soap,$http))->send('09123456789','a;b;c');checkSms(!$r->success&&$r->errorCode==='provider_pattern','SOAP2 business error parsed');
$http->reply=['status'=>200,'raw'=>'<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]>'.$xml];$r=(new MelipayamakProvider($soap,$http))->send('09123456789','a;b;c');checkSms(!$r->success&&$r->uncertain,'SOAP DOCTYPE/XXE rejected');
$http->reply=['status'=>200,'raw'=>'<SendByBaseNumber2Result>1234567890123456789</SendByBaseNumber2Result>'];$r=(new MelipayamakProvider($soap,$http))->send('09123456789','a;b;c');checkSms(!$r->success,'SOAP accepts only the expected namespace/envelope');
$settings=['sms_provider'=>'melipayamak','sms_extra_params'=>['mode'=>'pattern','body_id_customer'=>1,'body_id_admin'=>2,'body_id_cancel'=>3,'body_id_reschedule'=>4,'body_id_reminder'=>5],'admin_phone'=>'09120000000','admin_display_name'=>'مدیر','sms_admin_reminder_minutes'=>90];
$a=['customer_name'=>'علی رضایی','appointment_date'=>'2026-09-09','start_time'=>'14:30','tracking_code'=>'ABC123','status_reason'=>'PRIVATE_REASON'];$o=PatternConfig::options($settings);$expected=['customer_confirmation'=>4,'admin_new_booking'=>4,'customer_cancelled'=>2,'customer_rescheduled'=>4,'admin_reminder'=>6];
foreach($expected as $type=>$count){$v=PatternConfig::values($type,$a,$settings);checkSms(count($v)===$count&&!in_array('PRIVATE_REASON',$v,true),'variables/order count for '.$type);}
checkSms(PatternConfig::values('customer_cancelled',$a,$settings)===['علی رضایی','ABC123'],'cancellation never contains reason');
checkSms(PatternConfig::options(['sms_extra_params'=>['body_id'=>111]])['mode']==='normal','body_id alone never implicitly enables pattern');
checkSms(PatternConfig::options(['sms_mode'=>'pattern'])['mode']==='pattern','central sms_mode supported');
checkSms(PatternConfig::options(['sms_mode'=>'pattern','sms_extra_params'=>['mode'=>'normal']])['mode']==='normal','explicit JSON mode has deterministic precedence');
$e=['mode'=>'pattern','api_key'=>'FAKE_API_KEY','nested'=>['password'=>'FAKE_LOGIN_PASSWORD']];$safe=Credentials::publicExtra($e,$config);checkSms(!str_contains(json_encode($safe),'FAKE_')&&Credentials::restoreRedactions($safe,$e)===$e,'JSON extra redaction is reversible ONLY on server');
$e=['callback'=>'https://example.com/?api_key=FAKE_API_KEY','nested'=>['token'=>'NESTED_SECRET']];$cfg=$config+['extra'=>$e];$safe=Credentials::publicExtra($e,$cfg);checkSms(Credentials::restoreRedactions($safe,$e)===$e,'secret embedded inside a JSON URL survives redacted form round trip');
checkSms(!str_contains(Credentials::redact('Echo NESTED_SECRET and FAKE_API_KEY',$cfg),'SECRET'),'nested extra secrets redacted in response echoes');
$date=App\Jalali::formatIso($a['appointment_date']);$now=App\Helpers::now();$remaining=max(1,min(1440,(int)ceil(((new DateTimeImmutable($a['appointment_date'].' '.$a['start_time'],$now->getTimezone()))->getTimestamp()-$now->getTimestamp())/60)));$orders=['customer_confirmation'=>['علی رضایی',$date,'14:30','09120000000'],'admin_new_booking'=>['مدیر','علی رضایی',$date,'14:30'],'customer_cancelled'=>['علی رضایی','ABC123'],'customer_rescheduled'=>['علی رضایی','ABC123',$date,'14:30'],'admin_reminder'=>['مدیر','علی رضایی',$date,'14:30',App\Helpers::faNumber($remaining),'ABC123']];
foreach($orders as $type=>$ordered)checkSms(PatternConfig::values($type,$a,$settings)===$ordered,'exact approved variable ordering: '.$type);
checkSms(PatternConfig::options(['sms_pattern_enabled'=>true])['mode']==='normal','mode omission never implicitly enables pattern');
echo "All $n SMS provider checks passed. No live SMS requests were made.\n";
