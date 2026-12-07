<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

final class ReceiptRetentionService
{
    public static function policy(): array
    {
        return[
            'rejected'=>self::days('receipt_retention_rejected_days',30),
            'approved'=>self::days('receipt_retention_approved_days',60),
            'pending'=>self::days('receipt_retention_pending_days',60),
        ];
    }

    public static function status(): array
    {
        $policy=self::policy();$cutoffs=self::cutoffs($policy);$pdo=Database::connection();
        $query=$pdo->prepare("SELECT
            COUNT(*) AS total_records,
            SUM(CASE WHEN file_deleted_at IS NULL THEN 1 ELSE 0 END) AS files_expected,
            SUM(CASE WHEN file_deleted_at IS NOT NULL THEN 1 ELSE 0 END) AS deleted_records,
            SUM(CASE WHEN file_deleted_at IS NULL AND (
              (status='rejected' AND COALESCE(reviewed_at,updated_at,created_at)<=:rejected) OR
              (status='approved' AND COALESCE(reviewed_at,updated_at,created_at)<=:approved) OR
              (status='pending' AND created_at<=:pending)
            ) THEN 1 ELSE 0 END) AS eligible
            FROM payment_receipts");
        $query->execute($cutoffs);$row=$query->fetch()?:[];
        $directory=dirname(__DIR__).'/storage/receipts';$bytes=0;$physical=0;
        foreach(glob($directory.'/*')?:[]as$file)if(is_file($file)&&basename($file)!=='.gitkeep'){$physical++;$bytes+=(int)(filesize($file)?:0);}
        return[
            'total_records'=>(int)($row['total_records']??0),'files_expected'=>(int)($row['files_expected']??0),
            'deleted_records'=>(int)($row['deleted_records']??0),'eligible'=>(int)($row['eligible']??0),
            'physical_files'=>$physical,'physical_bytes'=>$bytes,'policy'=>$policy,
            'last_run_at'=>(string)Settings::get('receipt_cleanup_last_run_at',''),
            'last_result'=>Settings::get('receipt_cleanup_last_result',[]),
        ];
    }

    public static function cleanup(int$limit=500): array
    {
        $limit=max(1,min(2000,$limit));$policy=self::policy();$cutoffs=self::cutoffs($policy);$pdo=Database::connection();
        self::purgeStaleQuarantineFiles();
        $query=$pdo->prepare("SELECT id FROM payment_receipts WHERE file_deleted_at IS NULL AND (
            (status='rejected' AND COALESCE(reviewed_at,updated_at,created_at)<=:rejected) OR
            (status='approved' AND COALESCE(reviewed_at,updated_at,created_at)<=:approved) OR
            (status='pending' AND created_at<=:pending)
        ) ORDER BY created_at,id LIMIT $limit");
        $query->execute($cutoffs);$ids=array_map('intval',array_column($query->fetchAll(),'id'));
        $result=['eligible'=>count($ids),'checked'=>count($ids),'purged'=>0,'pending_expired'=>0,'missing_files'=>0,'orphan_purged'=>0,'freed_bytes'=>0,'skipped'=>0,'failed'=>0,'errors'=>[]];

        foreach($ids as$id){
            $quarantine=null;$original=null;
            try{
                $outcome=Database::transaction(function(PDO$pdo)use($id,$policy,&$quarantine,&$original):array{
                    $stmt=$pdo->prepare("SELECT r.*,p.status payment_status,a.status appointment_status,a.tracking_code
                        FROM payment_receipts r JOIN payments p ON p.id=r.payment_id JOIN appointments a ON a.id=r.appointment_id WHERE r.id=:id");
                    $stmt->execute(['id'=>$id]);$row=$stmt->fetch();
                    if(!$row||$row['file_deleted_at']!==null)return['skipped'=>true];
                    $status=(string)$row['status'];if(!isset($policy[$status]))return['skipped'=>true];
                    $reference=$status==='pending'?(string)$row['created_at']:(string)($row['reviewed_at']?:$row['updated_at']?:$row['created_at']);
                    try{$referenceDate=new DateTimeImmutable($reference,new DateTimeZone('Asia/Tehran'));}catch(Throwable){throw new RuntimeException('تاریخ رسید برای پاک‌سازی معتبر نیست.');}
                    if($referenceDate>Helpers::now()->modify('-'.$policy[$status].' days'))return['skipped'=>true];

                    $relative=str_replace('\\','/',trim((string)$row['storage_path']));
                    if(!preg_match('~\Areceipts/[a-z0-9][a-z0-9-]*\.(?:png|jpe?g)\z~D',$relative))throw new RuntimeException('مسیر فایل رسید خارج از الگوی امن است.');
                    $original=dirname(__DIR__).'/storage/'.$relative;$missing=!is_file($original);$size=$missing?0:(int)(filesize($original)?:0);
                    if(!$missing){$quarantine=$original.'.purging-'.$id.'-'.bin2hex(random_bytes(3));if(!@rename($original,$quarantine))throw new RuntimeException('انتقال امن فایل رسید برای حذف ممکن نشد.');}

                    $deletedAt=Helpers::now()->format('Y-m-d H:i:s');$reason='retention_'.$status.'_'.$policy[$status].'_days';$expired=false;
                    if($status==='pending'){
                        $note='رد خودکار: رسید پس از '.$policy['pending'].' روز بدون بررسی، طبق سیاست نگهداری حذف شد.';
                        $pdo->prepare("UPDATE payment_receipts SET status='rejected',review_note=:note,reviewed_by=NULL,reviewed_at=:now,file_deleted_at=:now,file_delete_reason=:reason,updated_at=:now WHERE id=:id")
                            ->execute(['note'=>$note,'now'=>$deletedAt,'reason'=>$reason,'id'=>$id]);
                        $pdo->prepare("UPDATE payments SET status='rejected',approved_by=NULL,approved_at=NULL,updated_at=:now WHERE id=:id AND status='pending'")
                            ->execute(['now'=>$deletedAt,'id'=>$row['payment_id']]);
                        $appointment=$pdo->prepare("UPDATE appointments SET status='expired',status_reason=:reason,status_updated_at=:now,status_updated_by=NULL,updated_at=:now WHERE id=:id AND status='pending_review'");
                        $appointment->execute(['reason'=>'انقضای خودکار پس از حذف رسید بررسی‌نشده '.$policy['pending'].'روزه','now'=>$deletedAt,'id'=>$row['appointment_id']]);$expired=$appointment->rowCount()>0;
                        $pdo->prepare("INSERT INTO notifications(admin_id,type,title,body,entity_type,entity_id,created_at) VALUES(NULL,'receipt_retention','رسید منقضی شد',:body,'receipt',:id,:now)")
                            ->execute(['body'=>'رسید نوبت '.$row['tracking_code'].' پس از '.$policy['pending'].' روز بدون بررسی حذف و پرداخت رد شد.','id'=>$id,'now'=>$deletedAt]);
                    }else{
                        $pdo->prepare('UPDATE payment_receipts SET file_deleted_at=:now,file_delete_reason=:reason,updated_at=:now WHERE id=:id')
                            ->execute(['now'=>$deletedAt,'reason'=>$reason,'id'=>$id]);
                    }
                    Audit::log('file_purge','payment_receipt',$id,['status'=>$status,'file_deleted'=>false],['status'=>$status==='pending'?'rejected':$status,'file_deleted'=>true,'retention_days'=>$policy[$status],'appointment_expired'=>$expired],'system',null);
                    return['skipped'=>false,'missing'=>$missing,'pending_expired'=>$status==='pending'&&$expired,'size'=>$size];
                },true);
                if(!empty($outcome['skipped'])){$result['skipped']++;continue;}
                if($quarantine!==null&&is_file($quarantine)&&!@unlink($quarantine)){
                    $result['failed']++;if(count($result['errors'])<5)$result['errors'][]=['receipt_id'=>$id,'message'=>'حذف نهایی فایل قرنطینه‌شده ممکن نشد؛ اجرای بعدی دوباره تلاش می‌کند.'];
                }else{$result['freed_bytes']+=(int)($outcome['size']??0);}
                $result['purged']++;
                if(!empty($outcome['missing']))$result['missing_files']++;
                if(!empty($outcome['pending_expired']))$result['pending_expired']++;
            }catch(Throwable$exception){
                if($quarantine!==null&&is_file($quarantine)&&$original!==null&&!is_file($original))@rename($quarantine,$original);
                $result['failed']++;if(count($result['errors'])<5)$result['errors'][]=['receipt_id'=>$id,'message'=>($exception instanceof RuntimeException && !($exception instanceof \PDOException))?$exception->getMessage():'خطای داخلی پاک‌سازی'];
                Security::event('receipt_cleanup_failed','warning',(string)$id,['type'=>$exception::class]);
            }
        }
        $result['orphan_purged']=self::purgeOrphans($policy,$result['freed_bytes']);
        $runAt=Helpers::now()->format('Y-m-d H:i:s');
        Settings::setMany(['receipt_cleanup_last_run_at'=>$runAt,'receipt_cleanup_last_result'=>['value'=>$result,'type'=>'json']],null);
        return$result;
    }

    private static function cutoffs(array$policy): array
    {
        $now=Helpers::now();return[
            'rejected'=>$now->modify('-'.$policy['rejected'].' days')->format('Y-m-d H:i:s'),
            'approved'=>$now->modify('-'.$policy['approved'].' days')->format('Y-m-d H:i:s'),
            'pending'=>$now->modify('-'.$policy['pending'].' days')->format('Y-m-d H:i:s'),
        ];
    }

    private static function purgeOrphans(array$policy,int&$freedBytes): int
    {
        $directory=dirname(__DIR__).'/storage/receipts';if(!is_dir($directory))return 0;
        $known=[];foreach(Database::connection()->query("SELECT storage_path FROM payment_receipts WHERE file_deleted_at IS NULL")->fetchAll()as$row)$known[(string)$row['storage_path']]=true;
        $olderThan=time()-max($policy)*86400;$count=0;
        foreach(glob($directory.'/*')?:[]as$file){
            if(!is_file($file)||!preg_match('/^[a-z0-9][a-z0-9-]*\.(?:png|jpe?g)$/',basename($file)))continue;
            $relative='receipts/'.basename($file);if(isset($known[$relative])||(filemtime($file)?:time())>$olderThan)continue;
            $size=(int)(filesize($file)?:0);if(@unlink($file)){$count++;$freedBytes+=$size;Audit::log('file_purge','orphan_receipt',null,['path_hash'=>hash('sha256',$relative)],['deleted'=>true],'system',null);}
        }
        return$count;
    }

    private static function purgeStaleQuarantineFiles(): void
    {
        $directory=dirname(__DIR__).'/storage/receipts';$cutoff=time()-3600;
        foreach(glob($directory.'/*.purging-*')?:[]as$file)if(is_file($file)&&(filemtime($file)?:time())<$cutoff)@unlink($file);
    }

    private static function days(string$key,int$default): int
    {
        return max(1,min(3650,(int)Settings::get($key,$default)));
    }
}
