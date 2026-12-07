<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/app/bootstrap.php';

use App\SmsService;

$limit=max(1,min(100,(int)($argv[1]??20)));
$lockPath=dirname(__DIR__).'/storage/sms-retry.lock';$lock=fopen($lockPath,'c');
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){fwrite(STDOUT,"پردازش دیگری در حال اجرای صف پیامک است.\n");exit(0);}
try{
    $reminders=SmsService::queueDueAdminReminders(100);
    $processed=SmsService::runDueRetries($limit);
    fwrite(STDOUT,"یادآوری‌های جدید: $reminders؛ پیامک‌های پردازش‌شده: $processed\n");
}finally{flock($lock,LOCK_UN);fclose($lock);@unlink($lockPath);}
