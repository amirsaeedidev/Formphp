<?php
declare(strict_types=1);

require __DIR__.'/mysql-test-bootstrap.php';


use App\AvailabilityService;
use App\BalePayService;
use App\Database;
use App\Helpers;
use App\ScheduleService;
use App\Settings;

function verify(bool $condition,string $message):void{if(!$condition)throw new RuntimeException('FAIL: '.$message);echo "PASS: $message\n";}

$pdo=Database::connection();
$now=date('Y-m-d H:i:s');
Settings::setMany([
    'bale_pay_enabled'=>['value'=>true,'type'=>'boolean'],
    'bale_bot_username'=>'test_booking_bot',
    'bale_bot_token'=>['value'=>'123456789:abcdefghijklmnopqrstuvwxyzABCDE','type'=>'secret'],
    'bale_provider_token'=>['value'=>'WALLET-TEST-1111111111111111','type'=>'secret'],
    'bale_payment_deadline_minutes'=>['value'=>30,'type'=>'integer'],
    'bale_site_url'=>'https://example.test/booking',
    'public_booking_days'=>['value'=>7,'type'=>'integer'],
]);
$serviceId=(int)$pdo->query("SELECT id FROM services WHERE active=1 AND deleted_at IS NULL ORDER BY id LIMIT 1")->fetchColumn();
$pdo->prepare('UPDATE services SET price_toman=100000,deposit_percent=20,duration_minutes=60,buffer_minutes=0,updated_at=:now WHERE id=:id')->execute(['now'=>$now,'id'=>$serviceId]);
$days=[];for($day=0;$day<7;$day++)$days[$day]=['active'=>true,'start'=>'09:00','end'=>'18:00','interval'=>60];
(new ScheduleService($pdo))->saveWeekly([
    'days'=>$days,'default_start'=>'09:00','default_end'=>'18:00','default_interval'=>60,
    'advance_days'=>60,'public_booking_days'=>7,
],true,null);

$date=Helpers::now()->modify('+1 day')->format('Y-m-d');
$availability=new AvailabilityService($pdo);
$slot=$availability->getSlots($date,$serviceId,false,true)[0]??null;
verify(is_array($slot),'a public slot exists for Bale Pay regression');

$bale=new BalePayService($pdo);
$intent=$bale->initiate('کاربر آزمایشی','09121111111',$date,(string)$slot['time'],$serviceId);
verify(str_starts_with($intent['public_id'],'ebp_'),'Bale Pay intent uses an opaque public id');
verify((int)$pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn()===0,'initiating Bale Pay does not register a customer');
verify((int)$pdo->query('SELECT COUNT(*) FROM appointments')->fetchColumn()===0,'initiating Bale Pay does not register an appointment');
verify((int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn()===0,'initiating Bale Pay does not register a payment row');
$held=array_values(array_filter($availability->getSlots($date,$serviceId,true,true),static fn(array$row):bool=>$row['time']===$slot['time']));
verify(isset($held[0])&&!$held[0]['available'],'pending Bale Pay intent safely holds its exact slot');

$pdo->prepare("UPDATE bale_payment_intents SET status='sent',chat_id='778899',bale_user_id='778899',updated_at=:now WHERE public_id=:id")->execute(['now'=>gmdate('Y-m-d H:i:s'),'id'=>$intent['public_id']]);
$pre=$bale->validatePreCheckout([
    'id'=>'precheckout-1','from'=>['id'=>'778899'],'currency'=>'IRR','total_amount'=>200000,'invoice_payload'=>$intent['public_id'],
]);
verify($pre['ok']===true,'pre-checkout validates bound Bale user, IRR amount, state and held slot');

$result=$bale->finalizeSuccessfulPayment([
    'from'=>['id'=>'778899'],'chat'=>['id'=>'778899'],'successful_payment'=>[
        'currency'=>'IRR','total_amount'=>200000,'invoice_payload'=>$intent['public_id'],
        'telegram_payment_charge_id'=>'charge-regression-001','provider_payment_charge_id'=>'provider-001',
    ],
]);
verify($result['finalized']===true&&!empty($result['tracking_code']),'verified successful payment returns the booking tracking code');
verify((int)$pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn()===1,'verified payment creates the customer once');
verify((int)$pdo->query('SELECT COUNT(*) FROM appointments')->fetchColumn()===1,'verified payment creates the appointment once');
verify((string)$pdo->query('SELECT status FROM appointments')->fetchColumn()==='confirmed','Bale-paid appointment is finalized as confirmed');
verify((int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn()===1,'verified payment creates one payment row');
verify((string)$pdo->query('SELECT status FROM payments')->fetchColumn()==='approved','verified Bale payment is stored as approved');
verify((string)$pdo->query('SELECT reference_code FROM payments')->fetchColumn()==='charge-regression-001','Bale charge id is retained as payment reference');

$status=$bale->status($intent['public_id'],$intent['status_token']);
verify($status['finalized']===true&&$status['booking_id']===$result['tracking_code'],'private status token reveals tracking code only after finalization');
$duplicate=$bale->finalizeSuccessfulPayment([
    'from'=>['id'=>'778899'],'chat'=>['id'=>'778899'],'successful_payment'=>[
        'currency'=>'IRR','total_amount'=>200000,'invoice_payload'=>$intent['public_id'],
        'telegram_payment_charge_id'=>'charge-regression-001',
    ],
]);
verify(!empty($duplicate['duplicate']),'duplicate successful_payment is idempotent');
verify((int)$pdo->query('SELECT COUNT(*) FROM appointments')->fetchColumn()===1&&(int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn()===1,'duplicate webhook creates no duplicate booking or payment');

$lastVisible=Helpers::now()->modify('+6 days')->format('Y-m-d');
verify(is_array($availability->getSlots($lastVisible,$serviceId,true,true)),'configured seven-day public window accepts its last displayed day');
$outside=Helpers::now()->modify('+7 days')->format('Y-m-d');
try{$availability->getSlots($outside,$serviceId,true,true);$rejected=false;}catch(RuntimeException){$rejected=true;}
verify($rejected,'server rejects the day immediately outside the configured public window');

echo "All Bale Pay and configurable-day regression checks passed.\n";
