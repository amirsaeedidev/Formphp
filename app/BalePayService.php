<?php
declare(strict_types=1);

namespace App;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class BalePayService
{
    private const ACTIVE_HOLD_STATUSES = ['created','sending','sent'];

    public function __construct(private readonly PDO $pdo) {}

    public static function isConfigured(): bool
    {
        $username = trim((string)Settings::get('bale_bot_username', ''));
        return (bool)Settings::get('bale_pay_enabled', false)
            && preg_match('/^[A-Za-z0-9_]{5,64}$/', $username) === 1
            && trim((string)Settings::get('bale_bot_token', '')) !== ''
            && trim((string)Settings::get('bale_provider_token', '')) !== '';
    }

    public static function webhookSecret(): string
    {
        $secret = strtolower(trim((string)Settings::get('bale_webhook_secret', '')));
        return preg_match('/^[a-f0-9]{64}$/', $secret) ? $secret : '';
    }

    public static function webhookUrl(): string
    {
        $base = rtrim(trim((string)Settings::get('bale_site_url', '')), '/');
        $secret = self::webhookSecret();
        if ($base === '' || $secret === '') return '';
        if (!filter_var($base, FILTER_VALIDATE_URL) || strtolower((string)parse_url($base, PHP_URL_SCHEME)) !== 'https') return '';
        if (parse_url($base, PHP_URL_USER) !== null || parse_url($base, PHP_URL_QUERY) !== null || parse_url($base, PHP_URL_FRAGMENT) !== null) return '';
        return $base . '/api/bale-webhook.php/' . rawurlencode($secret);
    }

    public function initiate(string $name, string $phone, string $date, string $time, int $serviceId): array
    {
        if (!self::isConfigured()) throw new RuntimeException('پرداخت بله‌پی در حال حاضر فعال یا کامل پیکربندی نشده است.');
        $username = trim((string)Settings::get('bale_bot_username', ''));
        $deadline = max(5, min(1440, (int)Settings::get('bale_payment_deadline_minutes', 30)));
        $availability = new AvailabilityService($this->pdo);

        try {
            $created = Database::transaction(function(PDO $pdo) use ($availability,$name,$phone,$date,$time,$serviceId,$deadline): array {
                $this->expireStaleIntents($pdo);
                $slot = $availability->assertSlotAvailable($date, $time, $serviceId, true);
                $deposit = (int)$slot['deposit_toman'];
                if ($deposit <= 0) throw new RuntimeException('برای این نوبت مبلغی جهت پرداخت با بله‌پی وجود ندارد.');

                $nowLocal = date('Y-m-d H:i:s');
                $nowUtc = gmdate('Y-m-d H:i:s');
                $expires = gmdate('Y-m-d H:i:s', time() + $deadline * 60);
                $hourBucket = Helpers::now()->format('Y-m-d-H');
                $guard = $pdo->prepare('INSERT INTO booking_guards(phone_hash,hour_bucket,appointment_id,created_at) VALUES(:phone,:bucket,NULL,:now)');
                $guard->execute(['phone'=>Security::fingerprint($phone),'bucket'=>$hourBucket,'now'=>$nowLocal]);
                $guardId = (int)$pdo->lastInsertId();

                do {
                    $publicId = 'ebp_' . bin2hex(random_bytes(20));
                    $check = $pdo->prepare('SELECT 1 FROM bale_payment_intents WHERE public_id=:id');
                    $check->execute(['id'=>$publicId]);
                } while ($check->fetchColumn());
                do {
                    $linkCode = strtoupper(bin2hex(random_bytes(10)));
                    $check = $pdo->prepare('SELECT 1 FROM bale_payment_intents WHERE link_code=:code');
                    $check->execute(['code'=>$linkCode]);
                } while ($check->fetchColumn());
                $statusToken = bin2hex(random_bytes(24));

                $insert = $pdo->prepare("INSERT INTO bale_payment_intents(
                    public_id,status_token_hash,link_code,name,phone,service_id,appointment_date,start_time,end_time,
                    service_name_snapshot,price_toman_snapshot,deposit_toman_snapshot,amount_rial,status,guard_id,
                    expires_at,created_at,updated_at
                ) VALUES(
                    :public,:token,:link,:name,:phone,:service,:date,:start,:end,:service_name,:price,:deposit,:rial,
                    'created',:guard,:expires,:now,:now
                )");
                $insert->execute([
                    'public'=>$publicId,'token'=>Security::fingerprint($statusToken),'link'=>$linkCode,
                    'name'=>$name,'phone'=>$phone,'service'=>$slot['service_id'],'date'=>$date,'start'=>$slot['time'],'end'=>$slot['end_time'],
                    'service_name'=>$slot['service'],'price'=>$slot['price_toman'],'deposit'=>$deposit,'rial'=>$deposit * 10,
                    'guard'=>$guardId,'expires'=>$expires,'now'=>$nowUtc,
                ]);
                return [
                    'intent_id'=>(int)$pdo->lastInsertId(),'public_id'=>$publicId,'status_token'=>$statusToken,
                    'link_code'=>$linkCode,'expires_at'=>$expires,'deposit_toman'=>$deposit,
                ];
            }, true);
        } catch (PDOException $exception) {
            $lower = strtolower($exception->getMessage());
            if (Database::isDuplicate($exception) && str_contains($lower, 'booking_guards')) throw new RuntimeException('برای این شماره موبایل در این ساعت یک درخواست ثبت شده است؛ لطفاً همان پرداخت را تکمیل کنید یا بعداً دوباره تلاش کنید.');
            if (Database::isDuplicate($exception) && (str_contains($lower, 'bale_payment_intents') || str_contains($lower, 'active_slot'))) throw new RuntimeException('این ساعت هم‌زمان در فرایند پرداخت مشتری دیگری است؛ ساعت دیگری انتخاب کنید.');
            throw $exception;
        }

        Audit::log('create','bale_payment_intent',(int)$created['intent_id'],null,[
            'public_id'=>$created['public_id'],'date'=>$date,'time'=>$time,'service_id'=>$serviceId,
            'amount_toman'=>$created['deposit_toman'],'status'=>'created',
        ],'customer',null);
        $created['redirect_url'] = 'https://ble.ir/' . rawurlencode($username) . '?start=' . rawurlencode($created['link_code']);
        unset($created['link_code'], $created['intent_id']);
        return $created;
    }

    public function status(string $publicId, string $statusToken): array
    {
        if (!preg_match('/^ebp_[a-f0-9]{40}$/', $publicId) || !preg_match('/^[a-f0-9]{48}$/', $statusToken)) {
            throw new RuntimeException('شناسه پیگیری پرداخت معتبر نیست.');
        }
        $stmt = $this->pdo->prepare('SELECT status,status_token_hash,appointment_id,expires_at,failure_reason FROM bale_payment_intents WHERE public_id=:id LIMIT 1');
        $stmt->execute(['id'=>$publicId]);
        $intent = $stmt->fetch();
        if (!$intent || !hash_equals((string)$intent['status_token_hash'], Security::fingerprint($statusToken))) {
            throw new RuntimeException('دسترسی به وضعیت این پرداخت مجاز نیست.');
        }
        if (in_array($intent['status'], self::ACTIVE_HOLD_STATUSES, true) && (string)$intent['expires_at'] < gmdate('Y-m-d H:i:s')) {
            $this->pdo->prepare("UPDATE bale_payment_intents SET status='expired',updated_at=:now WHERE public_id=:id AND status IN ('created','sending','sent')")->execute(['now'=>gmdate('Y-m-d H:i:s'),'id'=>$publicId]);
            $intent['status'] = 'expired';
        }
        $tracking = null;
        if (!empty($intent['appointment_id'])) {
            $find = $this->pdo->prepare('SELECT tracking_code FROM appointments WHERE id=:id');
            $find->execute(['id'=>$intent['appointment_id']]);
            $tracking = $find->fetchColumn() ?: null;
        }
        return [
            'status'=>(string)$intent['status'],
            'paid'=>in_array($intent['status'], ['paid','finalized'], true),
            'finalized'=>$intent['status'] === 'finalized' && $tracking !== null,
            'booking_id'=>$tracking,
            'expires_at'=>$intent['expires_at'],
            'message'=>$this->statusMessage((string)$intent['status']),
        ];
    }

    public function handleStart(string $code, string $chatId, string $fromId, array $profile = []): array
    {
        $code = strtoupper(trim($code));
        if (!preg_match('/^[A-F0-9]{20}$/', $code) || $chatId === '' || $fromId === '' || !hash_equals($chatId, $fromId)) {
            throw new RuntimeException('کد اتصال پرداخت معتبر نیست.');
        }

        $claim = Database::transaction(function(PDO $pdo) use ($code,$chatId,$fromId): array {
            $this->expireStaleIntents($pdo);
            $stmt = $pdo->prepare('SELECT * FROM bale_payment_intents WHERE link_code=:code LIMIT 1');
            $stmt->execute(['code'=>$code]);
            $intent = $stmt->fetch();
            if (!$intent) throw new RuntimeException('کد اتصال پرداخت نامعتبر یا منقضی شده است.');
            if ($intent['status'] === 'finalized') return ['state'=>'finalized','intent'=>$intent];
            if ($intent['status'] === 'sent') {
                if (!hash_equals((string)$intent['chat_id'], $chatId)) throw new RuntimeException('این درخواست پرداخت قبلاً به حساب بله دیگری متصل شده است.');
                return ['state'=>'sent','intent'=>$intent];
            }
            if (!in_array($intent['status'], ['created','failed'], true)) throw new RuntimeException($this->statusMessage((string)$intent['status']));
            if ((string)$intent['expires_at'] < gmdate('Y-m-d H:i:s')) throw new RuntimeException('مهلت این درخواست پرداخت پایان یافته است.');

            (new AvailabilityService($pdo))->assertSlotAvailable(
                (string)$intent['appointment_date'], (string)$intent['start_time'], (int)$intent['service_id'], true, (int)$intent['id']
            );
            $now = gmdate('Y-m-d H:i:s');
            $update = $pdo->prepare("UPDATE bale_payment_intents SET status='sending',chat_id=:chat,bale_user_id=:user,linked_at=COALESCE(linked_at,:now),failure_reason=NULL,updated_at=:now WHERE id=:id AND status IN ('created','failed')");
            $update->execute(['chat'=>$chatId,'user'=>$fromId,'now'=>$now,'id'=>$intent['id']]);
            if ($update->rowCount() !== 1) throw new RuntimeException('این درخواست پرداخت هم‌اکنون در حال پردازش است.');
            $intent['chat_id']=$chatId;$intent['bale_user_id']=$fromId;$intent['status']='sending';
            return ['state'=>'send','intent'=>$intent];
        }, true);

        $intent = $claim['intent'];
        if ($claim['state'] === 'finalized') {
            return ['state'=>'finalized','tracking_code'=>$this->trackingForIntent((int)$intent['id'])];
        }
        if ($claim['state'] === 'sent') return ['state'=>'sent'];

        try {
            $description = 'بیعانه ' . $intent['service_name_snapshot'] . '، ' . Jalali::formatIso((string)$intent['appointment_date']) . ' ساعت ' . substr((string)$intent['start_time'],0,5);
            (new BaleApi())->sendInvoice(
                $chatId,
                'پرداخت بیعانه نوبت',
                $description,
                (string)$intent['public_id'],
                (int)$intent['amount_rial']
            );
            $now = gmdate('Y-m-d H:i:s');
            $this->pdo->prepare("UPDATE bale_payment_intents SET status='sent',updated_at=:now WHERE id=:id AND status='sending'")->execute(['now'=>$now,'id'=>$intent['id']]);
            Audit::log('send','bale_payment_intent',(int)$intent['id'],['status'=>'sending'],['status'=>'sent'],'system',null);
            return ['state'=>'sent'];
        } catch (Throwable $exception) {
            $reason = mb_substr(ErrorHandler::publicMessage($exception),0,300);
            $this->pdo->prepare("UPDATE bale_payment_intents SET status='failed',failure_reason=:reason,updated_at=:now WHERE id=:id AND status='sending'")->execute(['reason'=>$reason,'now'=>gmdate('Y-m-d H:i:s'),'id'=>$intent['id']]);
            Security::event('bale_invoice_send_failed','warning',(string)$intent['id'],['type'=>$exception::class]);
            throw new RuntimeException('ارسال فاکتور بله‌پی انجام نشد؛ دوباره از همان لینک وارد شوید.');
        }
    }

    public function validatePreCheckout(array $query): array
    {
        $intent = $this->findByPublicId((string)($query['invoice_payload'] ?? ''));
        $error = $this->validateEvent(
            $intent,
            (string)($query['from']['id'] ?? ''),
            (string)($query['currency'] ?? ''),
            isset($query['total_amount']) ? (int)$query['total_amount'] : -1,
            false
        );
        if ($error === null && $intent) {
            try {
                (new AvailabilityService($this->pdo))->assertSlotAvailable(
                    (string)$intent['appointment_date'], (string)$intent['start_time'], (int)$intent['service_id'], true, (int)$intent['id']
                );
            } catch (Throwable) {
                $error = 'ساعت انتخاب‌شده دیگر قابل رزرو نیست و پرداخت انجام نشد.';
            }
        }
        return ['ok'=>$error === null,'message'=>$error ?? 'آماده پرداخت','intent'=>$intent];
    }

    public function finalizeSuccessfulPayment(array $message): array
    {
        $success = is_array($message['successful_payment'] ?? null) ? $message['successful_payment'] : [];
        $intent = $this->findByPublicId((string)($success['invoice_payload'] ?? ''));
        $chargeId = trim((string)($success['telegram_payment_charge_id'] ?? $success['provider_payment_charge_id'] ?? ''));
        $baleUserId = (string)($message['from']['id'] ?? $message['chat']['id'] ?? '');
        $error = $this->validateEvent(
            $intent,
            $baleUserId,
            (string)($success['currency'] ?? ''),
            isset($success['total_amount']) ? (int)$success['total_amount'] : -1,
            true
        );
        if (!$intent) throw new RuntimeException($error ?? 'درخواست پرداخت پیدا نشد.');

        if ($intent['status'] === 'finalized') {
            if ($chargeId !== '' && hash_equals((string)$intent['charge_id'], $chargeId)) {
                return ['finalized'=>true,'duplicate'=>true,'appointment_id'=>(int)$intent['appointment_id'],'tracking_code'=>$this->trackingForIntent((int)$intent['id'])];
            }
            throw new RuntimeException('رویداد پرداخت تکراری با شناسه ناسازگار دریافت شد.');
        }
        if ($error !== null || $chargeId === '') {
            $this->markNeedsReview((int)$intent['id'], $chargeId, $error ?? 'شناسه تراکنش بله خالی است.');
            throw new RuntimeException($error ?? 'شناسه تراکنش بله معتبر نیست.');
        }

        try {
            $result = Database::transaction(function(PDO $pdo) use ($intent,$chargeId): array {
                $currentStmt = $pdo->prepare('SELECT * FROM bale_payment_intents WHERE id=:id LIMIT 1');
                $currentStmt->execute(['id'=>$intent['id']]);
                $current = $currentStmt->fetch();
                if (!$current) throw new RuntimeException('درخواست پرداخت پیدا نشد.');
                if ($current['status'] === 'finalized' && hash_equals((string)$current['charge_id'], $chargeId)) {
                    return ['appointment_id'=>(int)$current['appointment_id'],'tracking_code'=>$this->trackingForIntent((int)$current['id']),'duplicate'=>true];
                }
                if ($current['status'] !== 'sent') throw new RuntimeException('وضعیت درخواست پرداخت برای نهایی‌سازی معتبر نیست.');
                if ((string)$current['expires_at'] < gmdate('Y-m-d H:i:s')) throw new RuntimeException('پرداخت پس از پایان مهلت دریافت شده است.');

                $nowUtc = gmdate('Y-m-d H:i:s');
                $claim = $pdo->prepare("UPDATE bale_payment_intents SET status='paid',charge_id=:charge,paid_at=:now,updated_at=:now WHERE id=:id AND status='sent'");
                $claim->execute(['charge'=>$chargeId,'now'=>$nowUtc,'id'=>$current['id']]);
                if ($claim->rowCount() !== 1) throw new RuntimeException('پرداخت قبلاً پردازش شده است.');

                $slot = (new AvailabilityService($pdo))->assertSlotAvailable(
                    (string)$current['appointment_date'], (string)$current['start_time'], (int)$current['service_id'], true
                );
                $nowLocal = date('Y-m-d H:i:s');
                $customer = $pdo->prepare('INSERT INTO customers(name,phone,created_at,updated_at) VALUES(:name,:phone,:now,:now) ON DUPLICATE KEY UPDATE name=VALUES(name),updated_at=VALUES(updated_at)');
                $customer->execute(['name'=>$current['name'],'phone'=>$current['phone'],'now'=>$nowLocal]);
                $findCustomer = $pdo->prepare('SELECT id FROM customers WHERE phone=:phone');
                $findCustomer->execute(['phone'=>$current['phone']]);
                $customerId = (int)$findCustomer->fetchColumn();

                do {
                    $tracking = Helpers::trackingCode();
                    $check = $pdo->prepare('SELECT 1 FROM appointments WHERE tracking_code=:code');
                    $check->execute(['code'=>$tracking]);
                } while ($check->fetchColumn());

                $appointment = $pdo->prepare("INSERT INTO appointments(
                    tracking_code,customer_id,service_id,appointment_date,start_time,end_time,timezone,status,status_updated_at,
                    payment_method,service_name_snapshot,price_toman_snapshot,deposit_toman_snapshot,created_at,updated_at
                ) VALUES(
                    :tracking,:customer,:service,:date,:start,:end,'Asia/Tehran','confirmed',:now,'bale_pay',:service_name,:price,:deposit,:now,:now
                )");
                $appointment->execute([
                    'tracking'=>$tracking,'customer'=>$customerId,'service'=>$current['service_id'],'date'=>$current['appointment_date'],
                    'start'=>$current['start_time'],'end'=>$current['end_time'],'now'=>$nowLocal,
                    'service_name'=>$current['service_name_snapshot'],'price'=>$current['price_toman_snapshot'],'deposit'=>$current['deposit_toman_snapshot'],
                ]);
                $appointmentId = (int)$pdo->lastInsertId();

                $payment = $pdo->prepare("INSERT INTO payments(appointment_id,customer_id,amount_toman,type,method,status,reference_code,approved_by,approved_at,created_at,updated_at)
                    VALUES(:appointment,:customer,:amount,'deposit','bale_pay','approved',:reference,NULL,:approved,:now,:now)");
                $payment->execute([
                    'appointment'=>$appointmentId,'customer'=>$customerId,'amount'=>$current['deposit_toman_snapshot'],
                    'reference'=>$chargeId,'approved'=>$nowLocal,'now'=>$nowLocal,
                ]);
                $paymentId = (int)$pdo->lastInsertId();

                if (!empty($current['guard_id'])) {
                    $pdo->prepare('UPDATE booking_guards SET appointment_id=:appointment WHERE id=:id AND appointment_id IS NULL')->execute(['appointment'=>$appointmentId,'id'=>$current['guard_id']]);
                }
                $pdo->prepare("UPDATE bale_payment_intents SET status='finalized',appointment_id=:appointment,finalized_at=:now,updated_at=:now WHERE id=:id AND status='paid'")->execute([
                    'appointment'=>$appointmentId,'now'=>$nowUtc,'id'=>$current['id'],
                ]);
                $pdo->prepare("INSERT INTO notifications(admin_id,type,title,body,entity_type,entity_id,created_at) VALUES(NULL,'appointment_created',:title,:body,'appointment',:id,:now)")->execute([
                    'title'=>'نوبت پرداخت‌شده بله‌پی',
                    'body'=>$current['name'].' برای '.Jalali::formatIso((string)$current['appointment_date']).' ساعت '.$current['start_time'].' پرداخت و ثبت نهایی شد.',
                    'id'=>$appointmentId,'now'=>$nowLocal,
                ]);
                return ['appointment_id'=>$appointmentId,'payment_id'=>$paymentId,'tracking_code'=>$tracking,'customer_id'=>$customerId,'duplicate'=>false];
            }, true);
        } catch (Throwable $exception) {
            $this->markNeedsReview((int)$intent['id'], $chargeId, ErrorHandler::publicMessage($exception));
            throw $exception;
        }

        if (empty($result['duplicate'])) {
            Audit::log('finalize','appointment',(int)$result['appointment_id'],null,[
                'tracking_code'=>$result['tracking_code'],'payment_method'=>'bale_pay','payment_id'=>$result['payment_id'],
                'bale_intent_id'=>(int)$intent['id'],'status'=>'confirmed',
            ],'system',null);
            try { SmsService::notifyAdminNewAppointment((int)$result['appointment_id']); } catch (Throwable $e) { Security::event('sms_dispatch_exception','warning',(string)$result['appointment_id'],['purpose'=>'admin_new_booking','type'=>$e::class]); }
            try { SmsService::notifyCustomerConfirmed((int)$result['appointment_id']); } catch (Throwable $e) { Security::event('sms_dispatch_exception','warning',(string)$result['appointment_id'],['purpose'=>'customer_confirmation','type'=>$e::class]); }
        }
        return ['finalized'=>true] + $result;
    }

    private function validateEvent(array|false $intent, string $baleUserId, string $currency, int $amountRial, bool $allowFinalized): ?string
    {
        if (!$intent) return 'درخواست پرداخت معتبر نیست.';
        if ($allowFinalized && $intent['status'] === 'finalized') return null;
        if ($intent['status'] !== 'sent') return 'این درخواست پرداخت قابل استفاده نیست.';
        if ((string)$intent['expires_at'] < gmdate('Y-m-d H:i:s')) return 'مهلت پرداخت پایان یافته است.';
        if ($intent['chat_id'] === null || !hash_equals((string)$intent['chat_id'], $baleUserId)) return 'این فاکتور متعلق به حساب بله دیگری است.';
        if (strtoupper($currency) !== 'IRR' || (int)$intent['amount_rial'] !== $amountRial) return 'مبلغ یا واحد پول فاکتور با نوبت مطابقت ندارد.';
        return null;
    }

    private function findByPublicId(string $publicId): array|false
    {
        if (!preg_match('/^ebp_[a-f0-9]{40}$/', $publicId)) return false;
        $stmt = $this->pdo->prepare('SELECT * FROM bale_payment_intents WHERE public_id=:id LIMIT 1');
        $stmt->execute(['id'=>$publicId]);
        return $stmt->fetch();
    }

    private function trackingForIntent(int $intentId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT a.tracking_code FROM bale_payment_intents i LEFT JOIN appointments a ON a.id=i.appointment_id WHERE i.id=:id');
        $stmt->execute(['id'=>$intentId]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string)$value;
    }

    private function markNeedsReview(int $intentId, string $chargeId, string $reason): void
    {
        $reason = mb_substr(trim($reason),0,500);
        try {
            $stmt = $this->pdo->prepare("UPDATE bale_payment_intents SET status='needs_review',charge_id=CASE WHEN :charge='' THEN charge_id ELSE :charge END,failure_reason=:reason,updated_at=:now WHERE id=:id AND status<>'finalized'");
            $stmt->execute(['charge'=>$chargeId,'reason'=>$reason,'now'=>gmdate('Y-m-d H:i:s'),'id'=>$intentId]);
            $this->pdo->prepare("INSERT INTO notifications(admin_id,type,title,body,entity_type,entity_id,created_at) VALUES(NULL,'payment_reviewed',:title,:body,'bale_payment_intent',:id,:now)")->execute([
                'title'=>'پرداخت بله‌پی نیازمند بررسی',
                'body'=>'یک رویداد پرداخت بله‌پی دریافت شد اما نوبت خودکار ثبت نشد: '.$reason,
                'id'=>$intentId,'now'=>date('Y-m-d H:i:s'),
            ]);
            Security::event('bale_payment_needs_review','warning',(string)$intentId,['reason'=>$reason]);
        } catch (Throwable $exception) {
            Security::event('bale_payment_review_record_failed','critical',(string)$intentId,['type'=>$exception::class]);
        }
    }

    private function expireStaleIntents(PDO $pdo): void
    {
        $pdo->prepare("UPDATE bale_payment_intents SET status='expired',updated_at=:now WHERE status IN ('created','sending','sent') AND expires_at<:now")->execute(['now'=>gmdate('Y-m-d H:i:s')]);
    }

    private function statusMessage(string $status): string
    {
        return match($status) {
            'created'=>'برای دریافت فاکتور، ربات بله را باز کنید.',
            'sending'=>'فاکتور در حال ارسال به بله است.',
            'sent'=>'فاکتور در بله ارسال شده و در انتظار پرداخت است.',
            'paid'=>'پرداخت تأیید شده و ثبت نوبت در حال نهایی‌شدن است.',
            'finalized'=>'پرداخت تأیید و نوبت با موفقیت ثبت شد.',
            'expired'=>'مهلت پرداخت پایان یافته است؛ یک درخواست تازه ثبت کنید.',
            'failed'=>'ارسال فاکتور ناموفق بود؛ دوباره از همان لینک وارد شوید.',
            'needs_review'=>'پرداخت دریافت شده اما برای حفاظت از اطلاعات نیازمند بررسی مدیر است.',
            default=>'وضعیت پرداخت مشخص نیست.',
        };
    }
}
