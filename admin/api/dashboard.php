<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Auth;
use App\DashboardService;
use App\Database;
use App\Helpers;

Auth::requirePermission('dashboard.view',true);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') Helpers::json(['success'=>false,'message'=>'روش درخواست معتبر نیست.'],405);
$range = filter_var($_GET['range'] ?? 7, FILTER_VALIDATE_INT) ?: 7;
$allowedRanges = [1,7,30,90,180,366];
if (!in_array($range,$allowedRanges,true)) $range=7;
$group = (string)($_GET['revenue_group'] ?? 'daily');
if (!in_array($group,['daily','weekly','monthly'],true)) $group='daily';
$date = isset($_GET['date']) ? (string)$_GET['date'] : null;
try {
    $data = (new DashboardService(Database::connection()))->payload($range,$group,$date);
    Helpers::json(['success'=>true,'data'=>$data]);
} catch (Throwable $e) {
    error_log($e->__toString());
    Helpers::json(['success'=>false,'message'=>'دریافت اطلاعات داشبورد ممکن نشد.'],500);
}
