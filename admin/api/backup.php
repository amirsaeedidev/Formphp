<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/app/bootstrap.php';

use App\Audit;
use App\Auth;
use App\BackupService;
use App\Database;
use App\Helpers;
use App\RateLimiter;
use App\Security;

Auth::requirePermission('settings.manage',true);
if(Auth::role()!=='owner')Helpers::json(['success'=>false,'message'=>'فقط مالک سامانه می‌تواند پشتیبان را بازیابی کند.'],403);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')Helpers::json(['success'=>false,'message'=>'روش درخواست معتبر نیست.'],405);
if(!Helpers::verifyCsrf($_SERVER['HTTP_X_CSRF_TOKEN']??null))Helpers::json(['success'=>false,'message'=>'درخواست امنیتی معتبر نیست.'],419);

try{
    RateLimiter::enforce('admin_backup_restore','admin:'.Auth::id(),5,3600,3600);
    $data=Helpers::requestData();$action=(string)($data['action']??($_POST['action']??''));
    $password=(string)($data['current_password']??($_POST['current_password']??''));
    $stmt=Database::connection()->prepare('SELECT password_hash FROM admins WHERE id=:id');$stmt->execute(['id'=>Auth::id()]);
    if(!password_verify($password,(string)$stmt->fetchColumn()))throw new RuntimeException('رمز فعلی حساب درست نیست.');

    if($action==='restore_existing'){
        $path=BackupService::pathForName((string)($data['file']??''));
    }elseif($action==='upload_restore'){
        $path=BackupService::storeUploaded($_FILES['backup_file']??[]);
    }elseif($action==='delete'){
        $path=BackupService::pathForName((string)($data['file']??''));
        if(!@unlink($path))throw new RuntimeException('حذف فایل پشتیبان ممکن نشد.');
        Audit::log('delete','database_backup',null,null,['file'=>basename($path)]);
        Helpers::json(['success'=>true,'message'=>'فایل پشتیبان از پوشه امن حذف شد.','backups'=>BackupService::catalog()]);
    }else throw new RuntimeException('عملیات پشتیبان معتبر نیست.');

    Audit::log('restore_start','database',null,null,['source'=>basename($path),'uploaded'=>$action==='upload_restore']);
    $result=BackupService::restore(Database::connection(),$path);
    Auth::logout();
    Helpers::json(['success'=>true,'message'=>'بازیابی با موفقیت و کنترل یکپارچگی انجام شد. برای ورود دوباره هدایت می‌شوید.','result'=>$result,'redirect'=>app_url('/admin/login.php')]);
}catch(Throwable$exception){
    if(!(($exception instanceof RuntimeException && !($exception instanceof \PDOException))))Security::event('backup_restore_error','critical',(string)Auth::id(),['type'=>$exception::class]);
    Helpers::json(['success'=>false,'message'=>($exception instanceof RuntimeException && !($exception instanceof \PDOException))?$exception->getMessage():'عملیات پشتیبان انجام نشد.'],($exception instanceof RuntimeException && !($exception instanceof \PDOException))?422:500);
}
