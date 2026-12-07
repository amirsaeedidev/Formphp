<?php
declare(strict_types=1);
namespace App;
use PDO;
use RuntimeException;
final class Installer
{
    public static function schema(PDO $pdo): void
    {
        $version=(string)$pdo->query('SELECT VERSION()')->fetchColumn();
        $minimum=str_contains($version,'MariaDB')?'10.6.0':'8.0.16';
        if(version_compare(explode('-',$version)[0],$minimum,'<'))throw new RuntimeException('نسخه سرور پشتیبانی نمی‌شود؛ MariaDB 10.6+ یا MySQL 8.0.16+ لازم است.');
        if(DataArchive::tables($pdo))throw new RuntimeException('برای نصب ساختار، یک دیتابیس کاملاً خالی لازم است؛ هیچ جدول موجودی حذف نمی‌شود.');
        $schema=(string)file_get_contents(dirname(__DIR__).'/database/schema.sql');
        $schema=preg_replace('/^--[^\n]*$/m','',$schema);
        // This file is trusted project SQL, never an upload. DDL cannot be rolled back in MySQL.
        foreach(explode(';',$schema) as $sql)if(trim($sql)!=='')$pdo->exec($sql);
        DataArchive::assertSchema($pdo);
    }
    public static function migrate(PDO $pdo,string $archive): array
    {
        return Database::exclusive(static function()use($pdo,$archive):array{
            DataArchive::inspect($archive);
            if(!DataArchive::tables($pdo))self::schema($pdo);
            $report=DataArchive::load($pdo,$archive);
            file_put_contents(dirname(__DIR__).'/storage/mysql-import-report.json',json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),LOCK_EX);
            @chmod(dirname(__DIR__).'/storage/mysql-import-report.json',0600);
            return $report;
        });
    }
    public static function fresh(PDO $pdo,string $username,string $password,string $name): void
    {
        if(strlen($password)<12||!preg_match('/[A-Za-z]/',$password)||!preg_match('/\d/',$password))throw new RuntimeException('رمز اولیه باید حداقل ۱۲ نویسه همراه حرف و عدد باشد.');
        self::schema($pdo);
        $now=date('Y-m-d H:i:s');$pdo->beginTransaction();
        try {
    if ((int)$pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn() === 0) {
        $stmt = $pdo->prepare("INSERT INTO admins(name,username,password_hash,role,must_change_password,created_at,updated_at) VALUES(:name,:username,:hash,'owner',0,:now,:now)");
        $stmt->execute([
            'name'=>$name,
            'username'=>$username,
            'hash'=>password_hash($password, PASSWORD_DEFAULT),
            'now'=>$now,
        ]);
    }

    if ((int)$pdo->query("SELECT COUNT(*) FROM settings WHERE setting_key='brand_name'")->fetchColumn() === 0) {
        Settings::setMany([
            'brand_name'=>'امیر',
            'brand_subtitle'=>'',
            'instagram_url'=>'',
            'admin_display_name'=>$name,
            'admin_phone'=>'',
            'card_number'=>['value'=>'','type'=>'secret'],
            'card_holder'=>'',
            'card_label'=>'کارت‌بانکی',
            'card_logo_path'=>'',
            'default_deposit_percent'=>['value'=>0,'type'=>'integer'],
            'receipt_retention_rejected_days'=>['value'=>30,'type'=>'integer'],
            'receipt_retention_approved_days'=>['value'=>60,'type'=>'integer'],
            'receipt_retention_pending_days'=>['value'=>60,'type'=>'integer'],
            'bale_pay_enabled'=>['value'=>false,'type'=>'boolean'],
            'bale_bot_username'=>'',
            'bale_bot_token'=>['value'=>'','type'=>'secret'],
            'bale_provider_token'=>['value'=>'','type'=>'secret'],
            'bale_payment_deadline_minutes'=>['value'=>30,'type'=>'integer'],
            'bale_site_url'=>'',
            'bale_webhook_secret'=>['value'=>bin2hex(random_bytes(32)),'type'=>'secret'],
            'slot_interval_minutes'=>['value'=>20,'type'=>'integer'],
            'advance_booking_days'=>['value'=>60,'type'=>'integer'],
            'public_booking_days'=>['value'=>3,'type'=>'integer'],
            'sms_enabled'=>['value'=>false,'type'=>'boolean'],
            'sms_admin_recipient'=>'',
            'sms_admin_notifications_enabled'=>['value'=>true,'type'=>'boolean'],
            'sms_customer_confirmations_enabled'=>['value'=>true,'type'=>'boolean'],
            'sms_provider'=>'',
            'sms_endpoint'=>'',
            'sms_api_key'=>['value'=>'','type'=>'secret'],
            'sms_username'=>['value'=>'','type'=>'secret'],
            'sms_password'=>['value'=>'','type'=>'secret'],
            'sms_sender'=>'',
            'sms_timeout_seconds'=>['value'=>12,'type'=>'integer'],
            'sms_max_attempts'=>['value'=>3,'type'=>'integer'],
            'sms_extra_params'=>['value'=>[],'type'=>'json'],
            'sms_customer_template'=>SmsService::CUSTOMER_TEMPLATE,
            'sms_admin_template'=>SmsService::ADMIN_TEMPLATE,
            ...SecurityOptions::defaults(),
        ], null, $pdo);
    }


            Settings::setMany([
                'sms_admin_reminder_minutes'=>['value'=>30,'type'=>'integer'],
                'auto_confirm_bookings'=>['value'=>false,'type'=>'boolean'],
                'sms_admin_reminder_enabled'=>['value'=>false,'type'=>'boolean'],
                'sms_customer_cancellations_enabled'=>['value'=>false,'type'=>'boolean'],
                'sms_customer_reschedules_enabled'=>['value'=>false,'type'=>'boolean'],
                'sms_customer_cancelled_template'=>SmsService::CANCELLED_TEMPLATE,
                'sms_customer_rescheduled_template'=>'[نام مشتری] عزیز، زمان نوبت شما با کد [کد پیگیری] به تاریخ [تاریخ] ساعت [ساعت] تغییر کرد.',
                'sms_admin_reminder_template'=>'[نام ادمین] عزیز، یادآوری نوبت [نام مشتری] در تاریخ [تاریخ] ساعت [ساعت]؛ حدود [دقایق یادآوری] دقیقه دیگر. کد: [کد پیگیری]',
                'sms_admin_recipient_2'=>'','sms_admin_recipient_3'=>'',
                'schedule_default_start'=>'09:00','schedule_default_end'=>'22:00','schedule_default_interval'=>['value'=>60,'type'=>'integer'],
                'profile_image_path'=>'','favicon_path'=>'','receipt_cleanup_last_run_at'=>'',
                'receipt_cleanup_last_result'=>['value'=>[],'type'=>'json'],
                'location_enabled'=>['value'=>false,'type'=>'boolean'],
                'location_address'=>'','location_latitude'=>'','location_longitude'=>'','location_map_image_path'=>'',
                'location_navigation_apps'=>['value'=>array_fill_keys(['google','neshan','balad','waze','snapp','tapsi'],true),'type'=>'json'],
            ], null, $pdo);
            $pdo->prepare("INSERT INTO services(name,price_toman,duration_minutes,buffer_minutes,created_at,updated_at) VALUES('اصلاح سر',300000,60,0,:now,:now)")->execute(['now'=>$now]);
            $stmt=$pdo->prepare('INSERT INTO schema_migrations(version,applied_at) VALUES(:v,:now)');
            for($v=1;$v<=SchemaUpgrades::VERSION;$v++)$stmt->execute(['v'=>$v,'now'=>$now]);
            $pdo->commit();
        } catch (\Throwable $e) { if($pdo->inTransaction())$pdo->rollBack();throw $e; }
    }
}
