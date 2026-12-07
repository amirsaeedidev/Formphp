<?php
declare(strict_types=1);

require __DIR__.'/mysql-test-bootstrap.php';
$createdFiles=[];$createdBackups=[];register_shutdown_function(static function()use(&$createdFiles,&$createdBackups):void{foreach(array_merge($createdFiles,$createdBackups) as $p)if(is_file($p))@unlink($p);});


use App\AvailabilityService;
use App\BackupService;
use App\Branding;
use App\Database;
use App\Helpers;
use App\Location;
use App\ReceiptRetentionService;
use App\ScheduleRules;
use App\ScheduleService;
use App\Settings;
use App\SmsService;

function ok(bool$condition,string$message):void{if(!$condition)throw new RuntimeException('FAIL: '.$message);echo"PASS: $message\n";}

$pdo=Database::connection();$now=date('Y-m-d H:i:s');
ok((int)$pdo->query('SELECT MAX(version) FROM schema_migrations')->fetchColumn()>=15,'schema migration 15+ is active');
ok(in_array('pricing_mode',array_column($pdo->query('SHOW COLUMNS FROM services')->fetchAll(),'Field'),true),'service pricing mode column exists');
ok(in_array('auto_confirmed',array_column($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll(),'Field'),true),'automatic-confirmation provenance column exists');
ok((int)Settings::get('sms_admin_reminder_minutes',0)===30&&(bool)Settings::get('auto_confirm_bookings',true)===false,'new booking-flow and reminder defaults are registered');

$split=['active'=>true,'mode'=>'split','shifts'=>[['start'=>'09:00','end'=>'12:00'],['start'=>'14:00','end'=>'20:00']],'interval'=>60];
$days=[];for($day=0;$day<7;$day++)$days[$day]=$split;
$schedule=new ScheduleService($pdo);
$schedule->saveWeekly(['days'=>$days,'default_start'=>'09:00','default_end'=>'20:00','default_interval'=>60,'advance_days'=>60,'public_booking_days'=>5],true,null);
$weekly=$schedule->weekly();
ok($weekly['days'][0]['mode']==='split'&&count($weekly['days'][0]['shifts'])===2,'weekly schedule stores two non-overlapping shifts');
$serviceId=(int)$pdo->query("SELECT id FROM services WHERE active=1 AND deleted_at IS NULL ORDER BY id LIMIT 1")->fetchColumn();
$date=Helpers::now()->modify('+1 day')->format('Y-m-d');
$slots=(new AvailabilityService($pdo))->getSlots($date,$serviceId,true);
ok(count($slots)===9,'split 09–12 and 14–20 schedule produces both booking windows without lunch-gap slots');
ok(!in_array('12:00',array_column($slots,'time'),true)&&in_array('14:00',array_column($slots,'time'),true),'split schedule preserves the closed gap');
$copy=$schedule->copyWeekly(0,[1,2],true,null,['active'=>true,'mode'=>'split','shifts'=>[['start'=>'08:00','end'=>'11:00'],['start'=>'15:00','end'=>'19:00']],'interval'=>30]);
ok($copy['success']&&$copy['weekly']['days'][1]['start']==='08:00'&&$copy['weekly']['days'][1]['second_start']==='15:00','copy-day uses current source values and persists both shifts');
ok((int)$pdo->query('SELECT COUNT(*) FROM business_hours WHERE day_of_week=1 AND active=1')->fetchColumn()===2,'copy-day creates exactly two destination ranges');
try{$schedule->copyWeekly(0,[3],true,null,['active'=>true,'mode'=>'split','shifts'=>[['start'=>'09:00','end'=>'15:00'],['start'=>'14:00','end'=>'20:00']],'interval'=>60]);$overlapRejected=false;}catch(RuntimeException){$overlapRejected=true;}
ok($overlapRejected,'overlapping split shifts are rejected server-side');

$pdo->prepare("UPDATE services SET pricing_mode='call',price_toman=450000,deposit_percent=40,updated_at=:now WHERE id=:id")->execute(['now'=>$now,'id'=>$serviceId]);
$callSlot=(new AvailabilityService($pdo))->getSlots($date,$serviceId,true)[0];
ok($callSlot['pricing_mode']==='call'&&$callSlot['price_toman']===0&&$callSlot['deposit_toman']===0,'call-for-coordination service never calculates a deposit');
ok($callSlot['price_label']==='برای هماهنگی تماس بگیرید','call-for-coordination label is returned to the public form');
$catalogSource=(string)file_get_contents(dirname(__DIR__).'/admin/api/catalog.php');
ok(substr_count($catalogSource,"compact('name','price','pricingMode'")===2,'service create and update both bind required pricing_mode values');

$pdo->prepare('INSERT INTO customers(name,phone,created_at,updated_at)VALUES(?,?,?,?)')->execute(['Cleanup Customer','09123334444',$now,$now]);$customerId=(int)$pdo->lastInsertId();
$old=$pdo->query('SELECT * FROM services WHERE id='.$serviceId)->fetch();
$appointmentDate=Helpers::now()->modify('+10 days')->format('Y-m-d');
$pdo->prepare("INSERT INTO appointments(tracking_code,customer_id,service_id,appointment_date,start_time,end_time,status,payment_method,service_name_snapshot,price_toman_snapshot,deposit_toman_snapshot,created_at,updated_at)VALUES(?,?,?,?,?,?,'confirmed','card_transfer',?,?,10000,?,?)")
    ->execute(['ENH-CLEAN-1',$customerId,$serviceId,$appointmentDate,'10:00','11:00',$old['name'],100000,$now,$now]);$appointmentId=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO payments(appointment_id,customer_id,amount_toman,type,method,status,created_at,updated_at)VALUES(?,?,10000,'deposit','card_transfer','approved',?,?)")->execute([$appointmentId,$customerId,$now,$now]);$paymentId=(int)$pdo->lastInsertId();
$fileName='enhancement-'.bin2hex(random_bytes(8)).'.png';$receiptPath=dirname(__DIR__).'/storage/receipts/'.$fileName;file_put_contents($receiptPath,"\x89PNG\r\n\x1a\nretention-test");$createdFiles[]=$receiptPath;
$oldDate=Helpers::now()->modify('-5 days')->format('Y-m-d H:i:s');
$pdo->prepare("INSERT INTO payment_receipts(payment_id,appointment_id,customer_id,storage_path,original_name,mime_type,size_bytes,status,reviewed_at,created_at,updated_at)VALUES(?,?,?,?,?,'image/png',20,'approved',?,?,?)")
    ->execute([$paymentId,$appointmentId,$customerId,'receipts/'.$fileName,$fileName,$oldDate,$oldDate,$oldDate]);
Settings::setMany(['receipt_retention_approved_days'=>['value'=>1,'type'=>'integer']],null);
$status=ReceiptRetentionService::status();ok($status['eligible']===1,'receipt cleanup status reports an eligible file before deletion');
$cleanup=ReceiptRetentionService::cleanup();
ok($cleanup['purged']===1&&$cleanup['failed']===0&&!is_file($receiptPath),'receipt cleanup physically deletes the eligible receipt');
ok((string)$pdo->query('SELECT file_deleted_at FROM payment_receipts')->fetchColumn()!=='','receipt cleanup records deletion metadata');
ok((string)Settings::get('receipt_cleanup_last_run_at','')!=='','receipt cleanup records its last successful run');

$pdo->prepare("UPDATE appointments SET status='cancelled',status_reason='لغو آزمایشی',status_updated_at=:now WHERE id=:id")->execute(['now'=>$now,'id'=>$appointmentId]);
Settings::setMany(['sms_enabled'=>['value'=>false,'type'=>'boolean'],'sms_customer_cancellations_enabled'=>['value'=>true,'type'=>'boolean'],'sms_customer_reschedules_enabled'=>['value'=>true,'type'=>'boolean']],null);
SmsService::notifyCustomerCancelled($appointmentId,$now);
ok((int)$pdo->query("SELECT COUNT(*) FROM sms_logs WHERE purpose='customer_cancelled' AND status='disabled'")->fetchColumn()===1,'cancellation SMS flow is logged safely when global SMS is off');
$pdo->prepare("UPDATE appointments SET status='confirmed',status_reason=NULL,appointment_date=:date,start_time='11:00',end_time='12:00' WHERE id=:id")->execute(['date'=>$appointmentDate,'id'=>$appointmentId]);
SmsService::notifyCustomerRescheduled($appointmentId,'old>new@'.$now);
ok((int)$pdo->query("SELECT COUNT(*) FROM sms_logs WHERE purpose='customer_rescheduled' AND status='disabled'")->fetchColumn()===1,'reschedule SMS flow is independently configurable and logged');

$reminderStart=Helpers::now()->modify('+70 minutes');$reminderEnd=$reminderStart->modify('+20 minutes');
$pdo->prepare("INSERT INTO appointments(tracking_code,customer_id,service_id,appointment_date,start_time,end_time,status,payment_method,service_name_snapshot,price_toman_snapshot,deposit_toman_snapshot,created_at,updated_at)VALUES(?,?,?,?,?,?,'confirmed','none',?,0,0,?,?)")
    ->execute(['ENH-REMIND-1',$customerId,$serviceId,$reminderStart->format('Y-m-d'),$reminderStart->format('H:i'),$reminderEnd->format('H:i'),$old['name'],$now,$now]);
Settings::setMany(['sms_enabled'=>['value'=>true,'type'=>'boolean'],'sms_admin_reminder_enabled'=>['value'=>true,'type'=>'boolean'],'sms_admin_reminder_minutes'=>['value'=>30,'type'=>'integer'],'sms_admin_recipient'=>'09121112222','sms_provider'=>''],null);
ok(SmsService::queueDueAdminReminders()===0,'appointment outside the configured thirty-minute lead window is not queued');
Settings::setMany(['sms_admin_reminder_minutes'=>['value'=>90,'type'=>'integer']],null);
$queued=SmsService::queueDueAdminReminders();
ok($queued>=1&&(int)$pdo->query("SELECT COUNT(*) FROM sms_logs WHERE purpose='admin_reminder'")->fetchColumn()>=1,'admin reminder honors the configured ninety-minute lead window');
$reminderMessage=(string)$pdo->query("SELECT message FROM sms_logs WHERE purpose='admin_reminder' LIMIT 1")->fetchColumn();
ok(str_contains($reminderMessage,Helpers::faNumber(90)),'reminder template renders the configured [دقایق یادآوری] token');
ok(SmsService::queueDueAdminReminders()===0,'admin reminder scheduling is idempotent');

$profileName='brand-profile-'.bin2hex(random_bytes(16)).'.png';$faviconName='favicon-'.bin2hex(random_bytes(16)).'.webp';
foreach([$profileName,$faviconName]as$assetName){$assetFile=dirname(__DIR__).'/assets/uploads/'.$assetName;if(!is_dir(dirname($assetFile)))mkdir(dirname($assetFile),0755,true);file_put_contents($assetFile,'branding-fixture');$createdFiles[]=$assetFile;}
Settings::setMany(['profile_image_path'=>'assets/uploads/'.$profileName,'favicon_path'=>'assets/uploads/'.$faviconName],null);
ok(str_contains(Branding::profileUrl(),'?v=')&&str_contains(Branding::faviconUrl(),'?v='),'profile and favicon helpers return cache-busted URLs for every render point');

$locationName='location-map-'.bin2hex(random_bytes(16)).'.webp';$locationFile=dirname(__DIR__).'/assets/uploads/'.$locationName;if(!is_dir(dirname($locationFile)))mkdir(dirname($locationFile),0755,true);file_put_contents($locationFile,'location-fixture');$createdFiles[]=$locationFile;
Settings::setMany(['location_enabled'=>['value'=>true,'type'=>'boolean'],'location_address'=>'تهران، خیابان آزمون، پلاک ۱۲','location_latitude'=>'35.689200','location_longitude'=>'51.389000','location_map_image_path'=>'assets/uploads/'.$locationName,'location_navigation_apps'=>['value'=>['google'=>true,'neshan'=>false,'balad'=>false,'waze'=>true,'snapp'=>false,'tapsi'=>false],'type'=>'json']],null);
$publicLocation=Location::publicData();
ok($publicLocation!==null&&count($publicLocation['links'])===2,'public location data hides every disabled navigation provider');
ok(str_contains($publicLocation['links'][0]['url'],'destination=35.689200%2C51.389000'),'Google navigation uses a coordinate universal destination URL');

$brandBefore=(string)Settings::get('brand_name','');$backup=BackupService::create($pdo,'enhancement-test');$createdBackups[]=$backup;
$pdo->prepare("UPDATE settings SET setting_value='CHANGED-AFTER-BACKUP' WHERE setting_key='brand_name'")->execute();
$restore=BackupService::restore($pdo,$backup);$createdBackups[]=BackupService::directory().'/'.$restore['pre_restore_backup'];
$brandAfter=(string)$pdo->query("SELECT setting_value FROM settings WHERE setting_key='brand_name'")->fetchColumn();
ok($restore['integrity']==='ok'&&$brandAfter===$brandBefore,'validated backup restores the live MySQL database');
ok(is_file(BackupService::directory().'/'.$restore['pre_restore_backup']),'restore automatically creates a pre-restore safety backup');

echo"All platform enhancement regression checks passed.\n";
