<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\Auth;
use App\Database;
use App\Helpers;
use App\Jalali;

Auth::requirePermission('payments.manage');
$pdo=Database::connection();$activePage='payments';$pageTitle='مرکز نهایی‌سازی نوبت';$pageSubtitle='لیست انتظار، بررسی پرداخت و تغییر زمان';
$status=trim((string)($_GET['status']??''));$allowed=['pending','approved','rejected','refunded'];if(!in_array($status,$allowed,true))$status='';
$method=trim((string)($_GET['method']??''));$allowedMethods=['card_transfer','bale_pay'];if(!in_array($method,$allowedMethods,true))$method='';
$q=mb_substr(trim((string)($_GET['q']??'')),0,80);$queueActive=(string)($_GET['queue']??'')==='1';
$statusLabels=['pending'=>'در انتظار بررسی','approved'=>'تأیید شده','rejected'=>'رد شده','refunded'=>'بازگشت داده‌شده'];
$methodLabels=['card_transfer'=>'کارت‌به‌کارت','bale_pay'=>'بله‌پی','cash'=>'نقدی','gateway'=>'درگاه','other'=>'سایر','none'=>'بدون پرداخت'];

$conditions=[];$params=[];
if($status!==''){$conditions[]='p.status=:status';$params['status']=$status;}
if($method!==''){$conditions[]='p.method=:method';$params['method']=$method;}
if($q!==''){$conditions[]='(c.name LIKE :search OR c.phone LIKE :search OR a.tracking_code LIKE :search)';$params['search']='%'.$q.'%';}
$where=$conditions?'WHERE '.implode(' AND ',$conditions):'';
$stmt=$pdo->prepare("SELECT p.id,p.appointment_id,p.amount_toman,p.type,p.method,p.status,p.reference_code,p.created_at,
 a.service_id,a.tracking_code,a.appointment_date,a.start_time,a.end_time,a.status appointment_status,
 c.name customer_name,c.phone,r.id receipt_id,r.status receipt_status,r.is_suspicious,r.review_note,r.reviewed_at,r.file_deleted_at,r.file_delete_reason
 FROM payments p JOIN appointments a ON a.id=p.appointment_id JOIN customers c ON c.id=p.customer_id
 LEFT JOIN payment_receipts r ON r.payment_id=p.id $where
 ORDER BY CASE WHEN p.status='pending' THEN 0 ELSE 1 END,p.created_at DESC LIMIT 200");
$stmt->execute($params);$rows=$stmt->fetchAll();

$queueConditions=["a.status='pending_review'"];$queueParams=[];
if($q!==''){$queueConditions[]='(c.name LIKE :queue_search OR c.phone LIKE :queue_search OR a.tracking_code LIKE :queue_search)';$queueParams['queue_search']='%'.$q.'%';}
$queueStmt=$pdo->prepare("SELECT a.id appointment_id,a.service_id,a.tracking_code,a.appointment_date,a.start_time,a.end_time,a.status appointment_status,
 a.payment_method,a.deposit_toman_snapshot,a.service_name_snapshot,c.name customer_name,c.phone,
 p.id payment_id,p.amount_toman,p.status payment_status,p.method payment_record_method,
 r.id receipt_id,r.status receipt_status,r.is_suspicious,r.review_note,r.file_deleted_at
 FROM appointments a JOIN customers c ON c.id=a.customer_id
 LEFT JOIN payments p ON p.appointment_id=a.id AND p.type='deposit'
 LEFT JOIN payment_receipts r ON r.payment_id=p.id
 WHERE ".implode(' AND ',$queueConditions)."
 ORDER BY a.appointment_date,a.start_time,a.created_at LIMIT 200");
$queueStmt->execute($queueParams);$queueRows=$queueStmt->fetchAll();
$queueCount=(int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE status='pending_review'")->fetchColumn();
$counts=array_fill_keys($allowed,0);foreach($pdo->query('SELECT status,COUNT(*) count FROM payments GROUP BY status')->fetchAll()as$x)$counts[$x['status']]=(int)$x['count'];
$searchQuery=$q!==''?'&q='.rawurlencode($q):'';
?>
<!doctype html><html lang="fa" dir="rtl" data-theme="light"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="app-base" content="<?=Helpers::e(app_base_path())?>"><meta name="csrf-token" content="<?=Helpers::e(Helpers::csrfToken())?>"><title>مرکز نهایی‌سازی نوبت</title><link rel="icon" href="<?=Helpers::e(brand_favicon_url())?>"><link rel="stylesheet" href="<?=app_url('/admin/assets/admin.css?v=3.7.0')?>"><link rel="stylesheet" href="<?=app_url('/admin/assets/admin-enhancements.css?v=1.2.0')?>"></head>
<body class="admin-body" data-page="payments"><?php require __DIR__.'/partials/sidebar.php';?><div class="admin-main"><?php require __DIR__.'/partials/topbar.php';?><main class="dashboard-content payments-content">
<section class="page-intro finalization-intro"><div><span class="heading-icon blue waiting-list-heading"><img src="<?=app_url('/assets/icons/waiting-list-icon.svg')?>" width="36" height="36" alt=""></span><div><span class="intro-kicker">گردش کار یکپارچه</span><h2>مرکز نهایی‌سازی نوبت</h2><p>جستجو، بررسی پرداخت، ثبت نهایی مشتری و تغییر زمان از همین صفحه انجام می‌شود.</p></div></div><a class="primary-link" href="<?=app_url('/admin/payments.php?queue=1')?>">لیست انتظار: <?=Helpers::faNumber($queueCount)?></a></section>

<form class="payment-search" method="get" role="search">
  <?php if($queueActive):?><input type="hidden" name="queue" value="1"><?php endif;?>
  <?php if($status!==''):?><input type="hidden" name="status" value="<?=Helpers::e($status)?>"><?php endif;?>
  <?php if($method!==''):?><input type="hidden" name="method" value="<?=Helpers::e($method)?>"><?php endif;?>
  <span class="payment-search-icon"><svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg></span>
  <label for="paymentSearch"><span>جستجو در مرکز نهایی‌سازی</span><input id="paymentSearch" name="q" type="search" value="<?=Helpers::e($q)?>" placeholder="نام مشتری، شماره موبایل یا کد پیگیری" autocomplete="off"></label>
  <?php if($q!==''):?><a class="clear-payment-search" href="<?=app_url('/admin/payments.php'.($queueActive?'?queue=1':''))?>">پاک‌کردن</a><?php endif;?>
  <button type="submit">جستجو</button>
</form>

<nav class="filter-tabs payment-tabs" aria-label="بخش‌های مرکز نهایی‌سازی">
  <a class="<?=$queueActive?'is-active':''?>" href="<?=app_url('/admin/payments.php?queue=1'.$searchQuery)?>"><span>لیست انتظار</span><b><?=Helpers::faNumber($queueCount)?></b></a>
  <a class="<?=!$queueActive&&$status===''?'is-active':''?>" href="<?=app_url('/admin/payments.php'.($q!==''?'?q='.rawurlencode($q):''))?>"><span>همه پرداخت‌ها</span><b><?=Helpers::faNumber(array_sum($counts))?></b></a>
  <?php foreach($allowed as$key):?><a class="<?=!$queueActive&&$status===$key?'is-active':''?>" href="<?=app_url('/admin/payments.php?status='.$key.$searchQuery)?>"><span><?=$statusLabels[$key]?></span><b><?=Helpers::faNumber($counts[$key])?></b></a><?php endforeach;?>
</nav>

<?php if($queueActive):?>
<section class="panel finalization-queue">
  <div class="panel-heading"><div><span class="heading-icon pink waiting-list-heading"><img src="<?=app_url('/assets/icons/waiting-list-icon.svg')?>" width="34" height="34" alt=""></span><span><h2>لیست انتظار</h2><p>تأیید موفق، نوبت مشتری را نهایی می‌کند؛ اطلاعات مشتری و پرداخت حفظ می‌شوند.</p></span></div><span class="queue-live"><i></i><?=Helpers::faNumber(count($queueRows))?> مورد نمایش داده شده</span></div>
  <div class="table-wrap"><?php if(!$queueRows):?><div class="page-empty"><strong><?=$q!==''?'نتیجه‌ای برای جستجوی شما پیدا نشد.':'لیست انتظار خالی است.'?></strong><span><?=$q!==''?'نام، موبایل یا کد پیگیری را دوباره بررسی کنید.':'همه درخواست‌ها نهایی‌سازی شده‌اند.'?></span></div><?php else:?><table class="admin-table responsive-table payment-review-table finalization-table"><thead><tr><th>مشتری</th><th>نوبت درخواستی</th><th>پرداخت</th><th>وضعیت</th><th>عملیات نهایی‌سازی</th></tr></thead><tbody>
  <?php foreach($queueRows as$row):$hasPayment=!empty($row['payment_id']);$receiptAvailable=!empty($row['receipt_id'])&&empty($row['file_deleted_at']);$noDeposit=(int)$row['deposit_toman_snapshot']===0;$paymentApproved=($row['payment_status']??'')==='approved';?>
  <tr data-payment-id="<?=$hasPayment?(int)$row['payment_id']:''?>" data-appointment-id="<?=(int)$row['appointment_id']?>" data-service-id="<?=(int)$row['service_id']?>" data-receipt-id="<?=$row['receipt_id']?(int)$row['receipt_id']:''?>" data-receipt-status="<?=Helpers::e((string)$row['receipt_status'])?>" data-customer="<?=Helpers::e($row['customer_name'])?>" data-phone="<?=Helpers::e($row['phone'])?>" data-tracking="<?=Helpers::e($row['tracking_code'])?>" data-amount="<?=Helpers::e(Helpers::money((int)($row['amount_toman']??0)))?>" data-appointment="<?=Helpers::e(Jalali::formatIso($row['appointment_date']).'، ساعت '.substr($row['start_time'],0,5))?>" data-note="<?=Helpers::e((string)($row['review_note']??''))?>">
    <td data-label="مشتری"><strong><?=Helpers::e($row['customer_name'])?></strong><small dir="ltr"><?=Helpers::e($row['phone'])?></small><small>کد: <?=Helpers::e($row['tracking_code'])?></small></td>
    <td data-label="نوبت درخواستی"><strong><?=Helpers::e(Jalali::formatIso($row['appointment_date']))?></strong><small>ساعت <?=Helpers::e(substr($row['start_time'],0,5))?> · <?=Helpers::e($row['service_name_snapshot'])?></small></td>
    <td data-label="پرداخت"><?php if($noDeposit):?><span class="payment-state no-payment">بدون بیعانه</span><small>آماده تأیید مستقیم</small><?php else:?><strong><?=Helpers::money((int)$row['amount_toman'])?></strong><small><?=Helpers::e($methodLabels[$row['payment_record_method']]??$row['payment_method'])?></small><?php if($receiptAvailable):?><button class="receipt-thumb-button open-receipt" type="button"><img src="<?=app_url('/admin/receipt.php')?>?id=<?=(int)$row['receipt_id']?>" alt="تصویر رسید <?=Helpers::e($row['tracking_code'])?>" loading="lazy"><span>مشاهده رسید</span></button><?php endif;?><?php endif;?></td>
    <td data-label="وضعیت"><span class="status-badge status-pending_review">در انتظار نهایی‌سازی</span><small><?=$paymentApproved?'پرداخت تأیید شده':'نیازمند اقدام مدیر'?></small></td>
    <td data-label="عملیات نهایی‌سازی"><div class="inline-actions finalization-actions">
      <?php if($noDeposit||$paymentApproved):?><button class="mini-button success finalize-appointment" type="button">تأیید و ثبت نهایی</button>
      <?php elseif($receiptAvailable):?><button class="mini-button success review-payment" data-status="approved" type="button">تأیید رسید و نوبت</button><button class="mini-button danger review-payment" data-status="rejected" type="button">رد رسید</button>
      <?php elseif(($row['payment_record_method']??'')==='bale_pay'):?><button class="mini-button success review-direct-payment" data-status="approved" type="button">تأیید پرداخت و نوبت</button><button class="mini-button danger review-direct-payment" data-status="rejected" type="button">رد پرداخت</button>
      <?php else:?><span class="muted-value">مدرک پرداخت موجود نیست</span><?php endif;?>
      <button class="mini-button reschedule-finalization" type="button">تغییر زمان</button><?php if($noDeposit):?><button class="mini-button danger reject-finalization" type="button">رد درخواست</button><?php endif;?>
    </div></td>
  </tr><?php endforeach;?></tbody></table><?php endif;?></div>
</section>
<?php endif;?>

<section class="panel"><div class="panel-heading"><div><span class="heading-icon lilac"><?=sideIcon('wallet')?></span><span><h2>تراکنش‌های ثبت‌شده</h2><p><?=$q!==''?'نتایج منطبق با جستجوی فعلی':'کارت‌به‌کارت با تصویر رسید و بله‌پی با تأیید مستقیم مدیر بررسی می‌شود.'?></p></span></div></div><div class="table-wrap"><?php if(!$rows):?><div class="page-empty"><strong>تراکنشی با این وضعیت پیدا نشد.</strong><span><?=$q!==''?'عبارت جستجو یا فیلتر را تغییر دهید.':'این وضعیت مستقیماً بر اساس دیتابیس خالی است.'?></span></div><?php else:?><table class="admin-table responsive-table payment-review-table"><thead><tr><th>مشتری</th><th>نوبت</th><th>روش و مبلغ</th><th>وضعیت</th><th>مدرک پرداخت</th><th>عملیات</th></tr></thead><tbody><?php foreach($rows as$row):?><tr data-payment-id="<?=(int)$row['id']?>" data-appointment-id="<?=(int)$row['appointment_id']?>" data-service-id="<?=(int)$row['service_id']?>" data-receipt-id="<?=$row['receipt_id']?(int)$row['receipt_id']:''?>" data-receipt-status="<?=Helpers::e((string)$row['receipt_status'])?>" data-customer="<?=Helpers::e($row['customer_name'])?>" data-phone="<?=Helpers::e($row['phone'])?>" data-tracking="<?=Helpers::e($row['tracking_code'])?>" data-amount="<?=Helpers::e(Helpers::money((int)$row['amount_toman']))?>" data-appointment="<?=Helpers::e(Jalali::formatIso($row['appointment_date']).'، ساعت '.substr($row['start_time'],0,5))?>" data-note="<?=Helpers::e((string)($row['review_note']??''))?>"><td data-label="مشتری"><strong><?=Helpers::e($row['customer_name'])?></strong><small dir="ltr"><?=Helpers::e($row['phone'])?></small></td><td data-label="نوبت"><strong><?=Helpers::e(Jalali::formatIso($row['appointment_date']))?></strong><small>کد: <?=Helpers::e($row['tracking_code'])?></small></td><td data-label="روش و مبلغ"><strong><?=Helpers::e($methodLabels[$row['method']]??$row['method'])?></strong><small><?=Helpers::money((int)$row['amount_toman'])?></small></td><td data-label="وضعیت"><span class="status-badge status-<?=$row['status']==='approved'?'confirmed':($row['status']==='pending'?'pending_review':'rejected')?>"><?=$statusLabels[$row['status']]??$row['status']?></span></td><td data-label="مدرک"><?php if($row['receipt_id']&&empty($row['file_deleted_at'])):?><button class="receipt-thumb-button open-receipt" type="button"><img src="<?=app_url('/admin/receipt.php')?>?id=<?=(int)$row['receipt_id']?>" alt="تصویر رسید <?=Helpers::e($row['tracking_code'])?>" loading="lazy"><span>نمایش بزرگ</span></button><?php elseif($row['receipt_id']):?><span class="muted-value">تصویر طبق سیاست نگهداری حذف شده است<small><?=Helpers::e(Helpers::jalaliDateTime((string)$row['file_deleted_at']))?></small></span><?php elseif($row['method']==='bale_pay'):?><span class="muted-value">پرداخت بله‌پی؛ بدون آپلود رسید</span><?php else:?><span class="muted-value">بدون رسید</span><?php endif;?></td><td data-label="عملیات"><div class="inline-actions"><?php if($row['receipt_id']&&!empty($row['file_deleted_at'])):?><span class="muted-value">فایل حذف شده؛ تصمیم رسید قفل است</span><?php elseif($row['receipt_id']):?><button class="mini-button success review-payment <?=$row['receipt_status']==='approved'?'is-current':''?>" data-status="approved" type="button" <?=$row['receipt_status']==='approved'?'disabled':''?>>تأیید</button><button class="mini-button danger review-payment <?=$row['receipt_status']==='rejected'?'is-current':''?>" data-status="rejected" type="button" <?=$row['receipt_status']==='rejected'?'disabled':''?>>رد</button><?php elseif($row['method']==='bale_pay'):?><button class="mini-button success review-direct-payment" data-status="approved" type="button" <?=$row['status']==='approved'?'disabled':''?>>تأیید پرداخت</button><button class="mini-button danger review-direct-payment" data-status="rejected" type="button" <?=$row['status']==='rejected'?'disabled':''?>>رد پرداخت</button><?php else:?><span class="muted-value">مدرک قابل بررسی موجود نیست</span><?php endif;?><?php if(!in_array($row['appointment_status'],['rejected','cancelled','expired'],true)):?><button class="mini-button reschedule-finalization" type="button">تغییر زمان</button><?php endif;?></div><small><?=!empty($row['file_deleted_at'])?'سابقه متنی در دیتابیس باقی مانده است.':($row['status']==='pending'?'هنوز بررسی نشده':'تصمیم قابل اصلاح است')?></small></td></tr><?php endforeach;?></tbody></table><?php endif;?></div></section>
</main></div>

<dialog id="receiptReviewDialog" class="receipt-review-dialog"><form method="dialog" class="receipt-dialog-shell"><header><div><h2>بررسی تصویر رسید</h2><p id="receiptDialogSubtitle"></p></div><button class="modal-close" value="close" aria-label="بستن"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button></header><div class="receipt-dialog-grid"><div class="receipt-preview-large"><img id="receiptDialogImage" src="" alt="تصویر بزرگ رسید"></div><aside><dl class="receipt-details"><div><dt>مشتری</dt><dd id="receiptCustomer"></dd></div><div><dt>نوبت</dt><dd id="receiptAppointment"></dd></div><div><dt>مبلغ</dt><dd id="receiptAmount"></dd></div><div><dt>وضعیت فعلی</dt><dd id="receiptCurrentStatus"></dd></div></dl><label class="dialog-label">یادداشت بررسی<textarea id="receiptReviewNote" class="review-note" maxlength="500"></textarea></label><p class="correction-warning" id="receiptCorrectionWarning" hidden>این تصمیم جایگزین وضعیت قبلی می‌شود و پرداخت و نوبت مرتبط نیز هماهنگ خواهند شد.</p><div class="modal-actions"><button class="mini-button success dialog-review" data-status="approved" type="button">تأیید رسید و نوبت</button><button class="mini-button danger dialog-review" data-status="rejected" type="button">رد رسید</button></div></aside></div></form></dialog>

<dialog id="paymentRescheduleDialog" class="payment-reschedule-dialog"><form method="dialog" id="paymentRescheduleForm"><header><div><span>لیست انتظار</span><h2>تغییر زمان نوبت</h2><p id="rescheduleSubtitle">ظرفیت جدید به‌صورت زنده بررسی می‌شود.</p></div><button class="modal-close" value="cancel" aria-label="بستن"><svg viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></svg></button></header><div class="reschedule-fields"><label>تاریخ جدید<select id="paymentRescheduleDate" required><option value="">در حال دریافت تاریخ‌ها…</option></select></label><label>ساعت آزاد<select id="paymentRescheduleTime" required><option value="">ابتدا تاریخ را انتخاب کنید</option></select></label></div><div id="rescheduleFeedback" class="reschedule-feedback" aria-live="polite"></div><footer><button class="outline-action" value="cancel">انصراف</button><button id="savePaymentReschedule" class="form-submit" type="submit">ثبت تغییر زمان</button></footer></form></dialog>
<div id="toast" class="admin-toast" role="status" aria-live="polite" aria-atomic="true"></div><script src="<?=app_url('/admin/assets/admin.js?v=3.7.0')?>" defer></script><script src="<?=app_url('/admin/assets/payment-review.js?v=3.7.0')?>" defer></script></body></html>
