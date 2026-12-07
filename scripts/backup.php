<?php
declare(strict_types=1);require dirname(__DIR__).'/app/bootstrap.php';
use App\BackupService;use App\Database;
try{$path=BackupService::create(Database::connection(),'cli');fwrite(STDOUT,"نسخه پشتیبان ساخته شد: {$path}\n");}catch(Throwable$e){fwrite(STDERR,"ساخت نسخه پشتیبان ناموفق بود: {$e->getMessage()}\n");exit(1);}
