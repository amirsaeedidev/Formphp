<?php
declare(strict_types=1);

require __DIR__.'/mysql-test-bootstrap.php';


use App\AvailabilityService;
use App\Database;
use App\Helpers;
use App\Jalali;
use App\ScheduleRules;
use App\ScheduleService;

function check(bool $condition,string$message):void{if(!$condition)throw new RuntimeException('FAIL: '.$message);echo "PASS: $message\n";}

$pdo=Database::connection();
$schedule=new ScheduleService($pdo);
$availability=new AvailabilityService($pdo);
$today=new DateTimeImmutable(Helpers::today(),new DateTimeZone('Asia/Tehran'));
$date=$today->modify('+1 day')->format('Y-m-d');
$disabledDate=$today->modify('+2 days')->format('Y-m-d');

$days=[];for($i=0;$i<7;$i++)$days[$i]=['active'=>true,'start'=>'09:00','end'=>'22:00','interval'=>60];
$result=$schedule->saveWeekly(['days'=>$days,'default_start'=>'09:00','default_end'=>'22:00','default_interval'=>60,'advance_days'=>60],true,null);
check(!empty($result['success']),'weekly schedule saves');
check(count(ScheduleRules::startTimes($date,'09:00','22:00',60))===13,'09:00–22:00 / 60 produces 13 starts');
check(ScheduleRules::startTimes($date,'09:00','22:00',60)[12]==='21:00','22:00 is an exclusive start boundary');
$service=(int)$pdo->query("SELECT id FROM services WHERE active=1 AND deleted_at IS NULL ORDER BY id LIMIT 1")->fetchColumn();
check(count($availability->getSlots($date,$service,true))===13,'public availability shares weekly interval rules');
$schedule->saveDateOverride(Helpers::today(),'00:00','23:00',60,true,null);
$todaySlots=$availability->getSlots(Helpers::today(),$service,true);
check(($todaySlots[0]['state']??'')==='past'&&!$todaySlots[0]['available'],'a passed start time today is gray-state and not bookable');
$schedule->resetDateOverride(Helpers::today(),true,null);

$disabledWeekday=ScheduleRules::weekday($disabledDate);$days[$disabledWeekday]['active']=false;
$schedule->saveWeekly(['days'=>$days,'default_start'=>'09:00','default_end'=>'22:00','default_interval'=>60,'advance_days'=>60],true,null);
check($availability->getSlots($disabledDate,$service,true)===[],'disabled weekday is not publicly bookable');

$result=$schedule->saveDateOverride($date,'10:00','12:00',30,true,null);
check(count($result['day']['slots'])===4,'temporary 10:00–12:00 / 30 creates four admin starts');
check(count($availability->getSlots($date,$service,true))===3,'service duration limits public starts inside temporary hours');
$schedule->blockSlots($date,['10:00','11:00'],false,null);
$available=array_values(array_filter($availability->getSlots($date,$service,true),static fn(array$slot):bool=>$slot['available']));$availableTimes=array_column($available,'time');
check(!in_array('10:00',$availableTimes,true)&&!in_array('11:00',$availableTimes,true),'bulk date slot block prevents public booking');
$schedule->unblockSlots($date,['10:00','11:00'],null);
$available=array_values(array_filter($availability->getSlots($date,$service,true),static fn(array$slot):bool=>$slot['available']));$availableTimes=array_column($available,'time');
check(in_array('10:00',$availableTimes,true)&&in_array('11:00',$availableTimes,true),'bulk slot blocks are reversible');

$now=date('Y-m-d H:i:s');
$pdo->prepare('INSERT INTO customers(name,phone,created_at,updated_at)VALUES(?,?,?,?)')->execute(['Test Customer','09120000000',$now,$now]);$customer=(int)$pdo->lastInsertId();
$serviceRow=$pdo->query('SELECT * FROM services WHERE id='.$service)->fetch();
$pdo->prepare("INSERT INTO appointments(tracking_code,customer_id,service_id,appointment_date,start_time,end_time,timezone,status,payment_method,service_name_snapshot,price_toman_snapshot,deposit_toman_snapshot,notes,created_at,updated_at)VALUES(?,?,?,?,?,?,'Asia/Tehran','confirmed','none',?,?,0,NULL,?,?)")
    ->execute(['TEST-SCHEDULE-1',$customer,$service,$date,'10:00','11:00',$serviceRow['name'],(int)$serviceRow['price_toman'],$now,$now]);
$confirmation=$schedule->blockSlots($date,['10:00'],false,null);
check(!empty($confirmation['requires_confirmation']),'blocking a booked slot requires explicit confirmation');
$schedule->blockSlots($date,['10:00'],true,null);
check((int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE tracking_code='TEST-SCHEDULE-1'")->fetchColumn()===1,'blocking booked slot preserves appointment data');

$closed=$schedule->closeDay($date,false,null);
check(!empty($closed['requires_confirmation']),'closing a booked day requires confirmation');
$schedule->closeDay($date,true,null);
check($availability->getSlots($date,$service,true)===[],'full-day closure stops public slot generation');
$schedule->openDay($date,null);
check(count($availability->getSlots($date,$service,true))===3,'full-day closure is reversible and restores temporary hours');
$rangeConfirmation=$schedule->blockRange($date,'10:30','11:30',false,null);
check(!empty($rangeConfirmation['requires_confirmation']),'arbitrary date range overlapping a booking requires confirmation');
$rangeResult=$schedule->blockRange($date,'10:30','11:30',true,null);
check(count($rangeResult['day']['custom_blocks'])===1&&$rangeResult['day']['custom_blocks'][0]['start']==='10:30','arbitrary date-specific closed range is stored and returned to Jalali editor');
check((int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE tracking_code='TEST-SCHEDULE-1'")->fetchColumn()===1,'arbitrary range closure preserves its existing appointment');
$rangeSlots=$availability->getSlots($date,$service,true);$eleven=array_values(array_filter($rangeSlots,static fn(array$slot):bool=>$slot['time']==='11:00'));
check(($eleven[0]['available']??true)===false,'arbitrary range closure prevents overlapping public slot booking');
$schedule->unblockRange($date,(int)$rangeResult['day']['custom_blocks'][0]['id'],null);
check($schedule->day($date)['custom_blocks']===[],'arbitrary date-specific range closure is reversible');

$schedule->blockSlots($date,['11:00'],false,null);
$otherDate=$today->modify('+8 days')->format('Y-m-d');
$otherTimes=array_column($availability->getSlots($otherDate,$service,true),'time');
check(in_array('11:00',$otherTimes,true),'slot closure affects only its exact ISO date');

[$jy,$jm,$jd]=Jalali::isoToJalali($date);
check(Jalali::jalaliToIso($jy,$jm,$jd)===$date,'Jalali ↔ ISO round-trip is exact');
check((new DateTimeImmutable($date.' 00:00',new DateTimeZone('Asia/Tehran')))->format('Y-m-d')===$date,'Tehran midnight has no day drift');

$before=(int)$pdo->query('SELECT COUNT(*) FROM appointments')->fetchColumn();
$schedule->copyDateToNextWeek($date,true,null);
check((int)$pdo->query('SELECT COUNT(*) FROM appointments')->fetchColumn()===$before,'copying schedule never creates or removes appointments');
check((int)$pdo->query('SELECT COUNT(*) FROM schedule_overrides')->fetchColumn()>=2,'date schedule can be copied to following week');

echo "All schedule regression checks passed.\n";
