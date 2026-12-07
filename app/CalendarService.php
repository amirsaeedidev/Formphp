<?php
declare(strict_types=1);
namespace App;

use DateTimeImmutable;use PDO;

final class CalendarService
{
 public function __construct(private readonly PDO$pdo){}
 public function filters():array{return['services'=>$this->pdo->query("SELECT id,name FROM services WHERE active=1 AND deleted_at IS NULL ORDER BY name")->fetchAll()];}
 public function month(int$jy,int$jm,array$filters=[]):array
 {
  [$start,$end]=Jalali::monthRange($jy,$jm);$params=['start'=>$start,'end'=>$end];$where=['a.appointment_date>=:start','a.appointment_date<:end'];$this->applyFilters($where,$params,$filters);
  $statusCases=[];foreach(['confirmed','pending_review','rejected','cancelled','completed','no_show','expired']as$status)$statusCases[]="SUM(CASE WHEN a.status='$status' THEN 1 ELSE 0 END) $status";
  $stmt=$this->pdo->prepare('SELECT a.appointment_date d,COUNT(*) total,'.implode(',',$statusCases).' FROM appointments a JOIN customers c ON c.id=a.customer_id WHERE '.implode(' AND ',$where).' GROUP BY a.appointment_date');$stmt->execute($params);$counts=[];foreach($stmt->fetchAll()as$row)$counts[$row['d']]=$row;
  $first=new DateTimeImmutable($start);$offset=((int)$first->format('w')+1)%7;$today=Helpers::today();$serviceId=$this->capacityService($filters);$days=[];$empty=array_fill_keys(['total','confirmed','pending_review','rejected','cancelled','completed','no_show','expired'],0);
  for($day=1,$max=Jalali::daysInMonth($jy,$jm);$day<=$max;$day++){$iso=Jalali::jalaliToIso($jy,$jm,$day);$row=$counts[$iso]??$empty;$capacity=['status'=>'closed','total'=>0,'available'=>0];if($serviceId&&$iso>=$today){try{$capacity=(new AvailabilityService($this->pdo))->capacityStatus($iso,$serviceId);}catch(\Throwable){}}elseif($iso<$today)$capacity['status']='past';$dayCounts=[];foreach(array_keys($empty)as$key)$dayCounts[$key]=(int)($row[$key]??0);$days[]=['day'=>$day,'iso'=>$iso,'weekday'=>Jalali::weekdayFromIso($iso),'is_today'=>$iso===$today,'counts'=>$dayCounts,'capacity'=>$capacity];}
  return['year'=>$jy,'month'=>$jm,'month_name'=>Jalali::MONTHS[$jm],'start_offset'=>$offset,'days'=>$days,'today'=>$today];
 }
 public function day(string$date,array$filters=[]):array
 {
  $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);if(!$parsed||$parsed->format('Y-m-d')!==$date)throw new \RuntimeException('تاریخ معتبر نیست.');$params=['date'=>$date];$where=['a.appointment_date=:date'];$this->applyFilters($where,$params,$filters);
  $stmt=$this->pdo->prepare("SELECT a.id,a.tracking_code,a.appointment_date,a.service_id,a.start_time,a.end_time,a.status,a.status_reason,a.notes,a.price_toman_snapshot,a.deposit_toman_snapshot,a.payment_method,a.created_at,c.name customer_name,c.phone,a.service_name_snapshot service_name,p.status payment_status,(SELECT status FROM sms_logs l WHERE l.appointment_id=a.id AND l.purpose='customer_confirmation' ORDER BY l.id DESC LIMIT 1) sms_status FROM appointments a JOIN customers c ON c.id=a.customer_id LEFT JOIN payments p ON p.appointment_id=a.id WHERE ".implode(' AND ',$where).' ORDER BY a.start_time');$stmt->execute($params);$appointments=$stmt->fetchAll();$stats=array_fill_keys(['confirmed','pending_review','rejected','cancelled','completed','no_show','expired'],0);$stats['total']=count($appointments);$stats['revenue']=0;foreach($appointments as$a)$stats[$a['status']]++;
  $r=$this->pdo->prepare("SELECT COALESCE(SUM(p.amount_toman),0) FROM payments p JOIN appointments a ON a.id=p.appointment_id WHERE a.appointment_date=:date AND p.status='approved'");$r->execute(['date'=>$date]);$stats['revenue']=(int)$r->fetchColumn();return['date'=>$date,'jalali'=>Jalali::formatIso($date),'weekday'=>Jalali::weekdayFromIso($date),'stats'=>$stats,'appointments'=>$appointments];
 }
 private function applyFilters(array&$where,array&$params,array$filters):void
 {
  if(!empty($filters['service_id'])){$where[]='a.service_id=:service';$params['service']=(int)$filters['service_id'];}
  if(!empty($filters['status'])&&in_array($filters['status'],['confirmed','pending_review','rejected','cancelled','completed','no_show','expired'],true)){$where[]='a.status=:status';$params['status']=$filters['status'];}
  if(!empty($filters['search'])){$where[]='(c.name LIKE :search OR c.phone LIKE :search OR a.tracking_code LIKE :search)';$params['search']='%'.mb_substr($filters['search'],0,60).'%';}
 }
 private function capacityService(array$filters):?int
 {
  if(!empty($filters['service_id']))return(int)$filters['service_id'];$id=$this->pdo->query("SELECT id FROM services WHERE active=1 AND deleted_at IS NULL ORDER BY id LIMIT 1")->fetchColumn();return$id?(int)$id:null;
 }
}
