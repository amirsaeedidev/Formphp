<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\Auth;
use App\BackupService;

Auth::requirePermission('settings.manage');
if(Auth::role()!=='owner'){http_response_code(403);exit('دسترسی کافی نیست.');}
try{$path=BackupService::pathForName((string)($_GET['file']??''));}
catch(Throwable){http_response_code(404);exit('فایل پشتیبان پیدا نشد.');}
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="'.basename($path).'"');
header('Content-Length: '.(string)filesize($path));
header('X-Content-Type-Options: nosniff');
readfile($path);
