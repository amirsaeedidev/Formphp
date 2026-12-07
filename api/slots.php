<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\Auth;use App\AvailabilityService;use App\Database;use App\Helpers;use App\RateLimitException;use App\RateLimiter;use App\Security;
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')Helpers::json(['success'=>false,'message'=>'روش درخواست معتبر نیست.'],405);
try{
 RateLimiter::enforce('booking_slots','ip:'.Security::clientIp(),90,300,120);
 $date=(string)($_GET['date']??'');$serviceId=filter_var($_GET['service_id']??null,FILTER_VALIDATE_INT);if(!$serviceId)Helpers::json(['success'=>false,'message'=>'خدمت را انتخاب کنید.'],422);
 $isAdmin=Auth::check()&&Auth::user()!==null;
 $availability=new AvailabilityService(Database::connection());
 $slots=$availability->getSlots($date,(int)$serviceId,true,!$isAdmin);
 // Every slot carries its window and rhythm, so a 30-minute service renders
 // half-hour starts and a time-restricted service renders only its own hours.
 $first=$slots[0]??null;
 $windows=[];
 foreach($slots as $slot){$windows[$slot['window_start'].'-'.$slot['window_end']]=['start'=>$slot['window_start'],'end'=>$slot['window_end'],'label'=>$slot['window_label']];}
 Helpers::json([
  'success'=>true,
  'date'=>$date,
  'slots'=>$slots,
  'service'=>[
   'id'=>(int)$serviceId,
   'name'=>(string)($first['service']??''),
   'duration_minutes'=>(int)($first['duration_minutes']??0),
   'buffer_minutes'=>(int)($first['buffer_minutes']??0),
   'slot_interval_minutes'=>(int)($first['slot_interval_minutes']??0),
   'has_time_restriction'=>(bool)($first['has_time_restriction']??false),
   'allowed_time_ranges'=>$first['allowed_time_ranges']??[],
   'allowed_time_ranges_label'=>$first['allowed_time_ranges_label']??null,
  ],
  'windows'=>array_values($windows),
  'slot_interval_minutes'=>(int)($first['slot_interval_minutes']??0),
  'has_time_restriction'=>(bool)($first['has_time_restriction']??false),
  'allowed_time_ranges_label'=>$first['allowed_time_ranges_label']??null,
 ]);}
catch(RateLimitException$e){header('Retry-After: '.$e->retryAfter);Helpers::json(['success'=>false,'message'=>$e->getMessage()],429);}
catch(Throwable$e){$message=($e instanceof RuntimeException && !($e instanceof \PDOException))?$e->getMessage():'دریافت ساعت‌ها ممکن نشد.';Helpers::json(['success'=>false,'message'=>$message],422);}
