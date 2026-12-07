<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/app/bootstrap.php';

use App\Auth;
use App\Database;
use App\Helpers;
use App\Jalali;
use App\ScheduleService;
use App\Security;

Auth::requirePermission('settings.manage',true);
$method=$_SERVER['REQUEST_METHOD']??'GET';
$service=new ScheduleService(Database::connection());

try{
    if($method==='GET'){
        $action=(string)($_GET['action']??'initial');
        $today=Jalali::isoToJalali(Helpers::today());
        $jy=filter_var($_GET['jy']??$today[0],FILTER_VALIDATE_INT)?:$today[0];
        $jm=filter_var($_GET['jm']??$today[1],FILTER_VALIDATE_INT)?:$today[1];
        if($action==='weekly')Helpers::json(['success'=>true,'weekly'=>$service->weekly()]);
        if($action==='month')Helpers::json(['success'=>true,'month'=>$service->month((int)$jy,(int)$jm)]);
        if($action==='day')Helpers::json(['success'=>true,'day'=>$service->day(trim((string)($_GET['date']??'')))]);
        if($action==='overview')Helpers::json(['success'=>true,'overview'=>$service->overview()]);
        if($action==='initial'){
            $selectedDate=trim((string)($_GET['date']??Helpers::today()));
            Helpers::json([
                'success'=>true,'weekly'=>$service->weekly(),'month'=>$service->month((int)$jy,(int)$jm),
                'overview'=>$service->overview(),'selected_day'=>$service->day($selectedDate),
            ]);
        }
        Helpers::json(['success'=>false,'message'=>'عملیات درخواستی شناخته نشد.'],404);
    }

    if($method!=='POST')Helpers::json(['success'=>false,'message'=>'روش درخواست معتبر نیست.'],405);
    if(!Helpers::verifyCsrf($_SERVER['HTTP_X_CSRF_TOKEN']??null)){
        Security::event('admin_schedule_csrf_failed','warning',(string)Auth::id(),['endpoint'=>'schedule']);
        Helpers::json(['success'=>false,'message'=>'اعتبار درخواست امنیتی پایان یافته است؛ صفحه را تازه کنید.'],419);
    }
    $data=Helpers::requestData();
    $action=(string)($data['action']??'');
    $date=trim((string)($data['date']??''));
    $confirmed=filter_var($data['confirm_existing']??false,FILTER_VALIDATE_BOOLEAN);
    $adminId=Auth::id();
    $result=match($action){
        'save_weekly'=>$service->saveWeekly(is_array($data['schedule']??null)?$data['schedule']:[],$confirmed,$adminId),
        'copy_weekly'=>$service->copyWeekly((int)($data['source_day']??-1),is_array($data['target_days']??null)?$data['target_days']:[],$confirmed,$adminId,is_array($data['source_schedule']??null)?$data['source_schedule']:null),
        'block_slots'=>$service->blockSlots($date,is_array($data['times']??null)?$data['times']:[],$confirmed,$adminId),
        'unblock_slots'=>$service->unblockSlots($date,is_array($data['times']??null)?$data['times']:[],$adminId),
        'block_range'=>$service->blockRange($date,trim((string)($data['start']??'')),trim((string)($data['end']??'')),$confirmed,$adminId),
        'unblock_range'=>$service->unblockRange($date,(int)($data['block_id']??0),$adminId),
        'close_day'=>$service->closeDay($date,$confirmed,$adminId),
        'open_day'=>$service->openDay($date,$adminId),
        'save_date_override'=>$service->saveDateOverride($date,trim((string)($data['start']??'')),trim((string)($data['end']??'')),(int)($data['interval']??0),$confirmed,$adminId),
        'reset_date_override'=>$service->resetDateOverride($date,$confirmed,$adminId),
        'copy_date_next_week'=>$service->copyDateToNextWeek($date,$confirmed,$adminId),
        default=>throw new RuntimeException('عملیات درخواستی شناخته نشد.'),
    };
    Helpers::json($result,!empty($result['requires_confirmation'])?409:200);
}catch(RuntimeException|InvalidArgumentException $exception){
    Helpers::json(['success'=>false,'message'=>\App\ErrorHandler::publicMessage($exception)],422);
}catch(Throwable $exception){
    error_log('schedule api: '.\App\ErrorHandler::publicMessage($exception));
    Helpers::json(['success'=>false,'message'=>'خطای غیرمنتظره‌ای رخ داد؛ دوباره تلاش کنید.'],500);
}
