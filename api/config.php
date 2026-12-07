<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\AvailabilityService;
use App\Database;
use App\Helpers;
use App\Jalali;
use App\RateLimitException;
use App\RateLimiter;
use App\Security;
use App\ScheduleRules;
use App\Settings;

if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')Helpers::json(['success'=>false,'message'=>'روش درخواست معتبر نیست.'],405);
try{RateLimiter::enforce('booking_config','ip:'.Security::clientIp(),120,300,120);}catch(RateLimitException$e){header('Retry-After: '.$e->retryAfter);Helpers::json(['success'=>false,'message'=>$e->getMessage()],429);}
$availability=new AvailabilityService(Database::connection());$services=$availability->getActiveServices();
foreach($services as&$service){$ranges=$service['allowed_time_ranges']??[];$service['allowed_time_ranges']=$ranges;$service['allowed_time_ranges_label']=$ranges===[]?null:\App\ScheduleRules::formatTimeRanges($ranges);$service['duration_label']=serviceDurationLabel((int)$service['duration_minutes']);$service['time_note']=serviceTimeNote((int)$service['duration_minutes'],(int)$service['buffer_minutes'],$ranges);$service['pricing_mode']=($service['pricing_mode']??'fixed')==='call'?'call':'fixed';$percent=$service['pricing_mode']==='call'?0:($service['deposit_percent']===null?(int)Settings::get('default_deposit_percent',0):(int)$service['deposit_percent']);$service['id']=(int)$service['id'];$service['price_toman']=$service['pricing_mode']==='call'?0:(int)$service['price_toman'];$service['price_label']=$service['pricing_mode']==='call'?'برای هماهنگی تماس بگیرید':null;$service['duration_minutes']=(int)$service['duration_minutes'];$service['buffer_minutes']=(int)$service['buffer_minutes'];$service['deposit_percent']=$percent;$service['deposit_toman']=(int)round($service['price_toman']*$percent/100);}unset($service);
$dates=[];$today=Helpers::now()->setTime(0,0);$publicBookingDays=max(3,min(10,(int)Settings::get('public_booking_days',3)));
for($i=0;$i<$publicBookingDays;$i++){$date=$today->modify('+'.$i.' days')->format('Y-m-d');$weekday=Jalali::weekdayFromIso($date);$label=match($i){0=>'امروز',1=>'فردا',2=>'پس‌فردا',default=>$weekday};$dates[]=['iso'=>$date,'label'=>$label,'weekday'=>$weekday,'jalali'=>Jalali::formatIso($date)];}
$instagram=trim((string)Settings::get('instagram_url',''));if(!filter_var($instagram,FILTER_VALIDATE_URL)||strtolower((string)parse_url($instagram,PHP_URL_SCHEME))!=='https')$instagram='';
$card=preg_replace('/\D+/','',(string)Settings::get('card_number',''))??'';$baleEnabled=\App\BalePayService::isConfigured();
$cardLogoPath=trim(str_replace('\\','/',(string)Settings::get('card_logo_path','')));$cardLogoUrl='';if(preg_match('~\Aassets/uploads/card-logo-[a-f0-9]{32}\.(?:png|jpg|webp)\z~D',$cardLogoPath)&&is_file(dirname(__DIR__).'/'.$cardLogoPath))$cardLogoUrl=app_url('/'.$cardLogoPath);
$brandName=trim((string)Settings::get('brand_name','امیر'))?:'امیر';
Helpers::json(['success'=>true,'csrf_token'=>Helpers::csrfToken(),'brand'=>['name'=>$brandName,'subtitle'=>(string)Settings::get('brand_subtitle',''),'instagram_url'=>$instagram],'payment'=>['card_transfer'=>['enabled'=>strlen($card)===16&&trim((string)Settings::get('card_holder',''))!=='','card_number'=>$card,'card_holder'=>(string)Settings::get('card_holder',''),'card_label'=>(string)Settings::get('card_label','کارت‌بانکی'),'logo_url'=>$cardLogoUrl],'bale_pay'=>['enabled'=>$baleEnabled]],'dates'=>$dates,'services'=>$services]);

/** "۳۰ دقیقه" / "۲ ساعت و ۳۰ دقیقه" — short Persian duration label for the service card. */
function serviceDurationLabel(int $minutes): string
{
    $minutes=max(0,$minutes);$hours=intdiv($minutes,60);$rest=$minutes%60;
    if($hours===0)return Helpers::faNumber($minutes).' دقیقه';
    if($rest===0)return Helpers::faNumber($hours).' ساعت';
    return Helpers::faNumber($hours).' ساعت و '.Helpers::faNumber($rest).' دقیقه';
}

/** One-line Persian hint about slot rhythm and the service's own allowed hours. */
function serviceTimeNote(int $duration,int $buffer,array $ranges): string
{
    $parts=[];
    $parts[]=$duration>0?'هر نوبت '.serviceDurationLabel($duration).($buffer>0?' به‌علاوه '.Helpers::faNumber($buffer).' دقیقه فاصله تا نوبت بعدی':''):'';
    $parts[]=$ranges!==[]?'فقط بین '.ScheduleRules::formatTimeRanges($ranges).' قابل رزرو است':'در تمام ساعات کاری قابل رزرو است';
    return implode('؛ ',array_filter($parts)).'.';
}
