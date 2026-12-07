<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!preg_match('/^booking_test_[a-z0-9_]+$/D',(string)getenv('DB_NAME'))){http_response_code(404);exit;}
require dirname(__DIR__,2).'/scripts/mysql-bootstrap.php';
require dirname(__DIR__,2).'/app/bootstrap.php';
require __DIR__.'/sms_fake_factory.php';
$path=(string)($argv[2]??'');if(dirname($path)!==realpath(dirname(__DIR__,2).'/storage/logs')||!str_starts_with(basename($path),'sms-concurrency-'))throw new RuntimeException('Invalid test counter');
App\Sms\ProviderFactory::make([]);
App\Sms\ProviderFactory::$http->onCall=static function()use($path):void{file_put_contents($path,"send\n",FILE_APPEND|LOCK_EX);usleep(300000);};
echo json_encode(App\SmsService::notifyCustomerConfirmed((int)($argv[1]??0)),JSON_THROW_ON_ERROR);
