<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/app/bootstrap.php';

use App\Auth;
use App\CalendarService;
use App\Database;
use App\Helpers;
use App\Jalali;
use App\Settings;

Auth::requirePermission('appointments.manage',true);
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')Helpers::json(['success'=>false,'message'=>'روش درخواست معتبر نیست.'],405);
$calendar=new CalendarService(Database::connection());
$filters=[
 'service_id'=>filter_var($_GET['service_id']??null,FILTER_VALIDATE_INT)?:null,
 'status'=>(string)($_GET['status']??''),
 'search'=>trim((string)($_GET['search']??'')),
];
try{
 $action=(string)($_GET['action']??'month');
 if($action==='filters')Helpers::json(['success'=>true,'filters'=>$calendar->filters()]);
 if($action==='options'){
  $today=Helpers::now()->setTime(0,0);$horizon=max(2,min(365,(int)Settings::get('advance_booking_days',60)));$dates=[];
  for($i=0;$i<=$horizon;$i++){$date=$today->modify('+'.$i.' days')->format('Y-m-d');$dates[]=['iso'=>$date,'label'=>$i===0?'امروز':Jalali::weekdayFromIso($date),'jalali'=>Jalali::formatIso($date)];}
  Helpers::json(['success'=>true,'dates'=>$dates]);
 }
 if($action==='day')Helpers::json(['success'=>true,'data'=>$calendar->day((string)($_GET['date']??''),$filters)]);
 $today=Jalali::isoToJalali(Helpers::today());
 $jy=filter_var($_GET['jy']??$today[0],FILTER_VALIDATE_INT)?:$today[0];
 $jm=filter_var($_GET['jm']??$today[1],FILTER_VALIDATE_INT)?:$today[1];
 if($jy<1200||$jy>1600||$jm<1||$jm>12)throw new RuntimeException('ماه یا سال معتبر نیست.');
 Helpers::json(['success'=>true,'data'=>$calendar->month((int)$jy,(int)$jm,$filters),'filters'=>$calendar->filters()]);
}catch(Throwable $e){Helpers::json(['success'=>false,'message'=>\App\ErrorHandler::publicMessage($e)],422);}
