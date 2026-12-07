<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Auth;
use App\Database;

Auth::requirePermission('payments.manage');
$id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT);
if(!$id){http_response_code(404);exit;}
$stmt=Database::connection()->prepare('SELECT storage_path,mime_type,original_name,file_deleted_at FROM payment_receipts WHERE id=:id');$stmt->execute(['id'=>$id]);$receipt=$stmt->fetch();
if(!$receipt){http_response_code(404);exit;}
if(!empty($receipt['file_deleted_at'])){http_response_code(410);header('Content-Type: text/plain; charset=utf-8');echo 'تصویر این رسید طبق سیاست نگهداری حذف شده است.';exit;}
$root=realpath(dirname(__DIR__).'/storage/receipts');$path=realpath(dirname(__DIR__).'/storage/'.$receipt['storage_path']);
if(!$root||!$path||!str_starts_with($path,$root.DIRECTORY_SEPARATOR)){http_response_code(404);exit;}
clearstatcache(true,$path);$size=is_file($path)&&is_readable($path)?filesize($path):false;if($size===false){http_response_code(404);exit;}
header('Content-Type: '.$receipt['mime_type']);header('Content-Length: '.$size);header('Content-Disposition: inline; filename="receipt-'.$id.'.'.($receipt['mime_type']==='image/png'?'png':'jpg').'"');header('X-Content-Type-Options: nosniff');header('Cache-Control: private, no-store');readfile($path);exit;
