<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use App\BaleApi;
use App\BalePayService;
use App\Database;
use App\Helpers;
use App\Security;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    Helpers::json(['ok'=>false], 405);
}

$path = (string)($_SERVER['PATH_INFO'] ?? '');
if ($path === '') {
    $requestPath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
    $marker = '/api/bale-webhook.php/';
    $position = strpos($requestPath, $marker);
    if ($position !== false) $path = substr($requestPath, $position + strlen('/api/bale-webhook.php'));
}
$provided = strtolower(trim($path, '/'));
$expected = BalePayService::webhookSecret();
if ($expected === '' || !preg_match('/^[a-f0-9]{64}$/', $provided) || !hash_equals($expected, $provided)) {
    Security::event('bale_webhook_secret_failed', 'warning', Security::clientIp());
    Helpers::json(['ok'=>false], 403);
}

$contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 1048576) Helpers::json(['ok'=>false], 413);
$raw = file_get_contents('php://input');
$update = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($update)) Helpers::json(['ok'=>false], 400);

$service = new BalePayService(Database::connection());
$api = new BaleApi();

try {
    if (isset($update['pre_checkout_query']) && is_array($update['pre_checkout_query'])) {
        $query = $update['pre_checkout_query'];
        $validation = $service->validatePreCheckout($query);
        try {
            $api->answerPreCheckout(
                (string)($query['id'] ?? ''),
                (bool)$validation['ok'],
                (string)($validation['message'] ?? 'پرداخت قابل تأیید نیست.')
            );
        } catch (Throwable $exception) {
            Security::event('bale_precheckout_answer_failed','critical',(string)($query['id'] ?? ''),['type'=>$exception::class]);
        }
    } elseif (isset($update['message']['successful_payment']) && is_array($update['message']['successful_payment'])) {
        $message = $update['message'];
        $chatId = (string)($message['chat']['id'] ?? $message['from']['id'] ?? '');
        try {
            $result = $service->finalizeSuccessfulPayment($message);
            if ($chatId !== '' && !empty($result['tracking_code'])) {
                $api->sendMessage($chatId, "پرداخت شما تأیید و نوبت با موفقیت ثبت شد ✅\nکد پیگیری: " . $result['tracking_code']);
            }
        } catch (Throwable $exception) {
            Security::event('bale_successful_payment_finalize_failed','critical',$chatId,['type'=>$exception::class]);
            if ($chatId !== '') {
                try { $api->sendMessage($chatId, 'پرداخت دریافت شد اما ثبت خودکار نوبت نیازمند بررسی مدیر است. لطفاً رسید تراکنش را نگه دارید.'); }
                catch (Throwable) { /* The webhook still acknowledges the verified Bale update. */ }
            }
        }
    } elseif (isset($update['message']) && is_array($update['message'])) {
        $message = $update['message'];
        $text = trim((string)($message['text'] ?? ''));
        if (preg_match('/^\/start(?:\s+([A-Za-z0-9]+))?$/', $text, $matches)) {
            $chatId = (string)($message['chat']['id'] ?? '');
            $fromId = (string)($message['from']['id'] ?? '');
            $code = strtoupper((string)($matches[1] ?? ''));
            if ($code === '') {
                if ($chatId !== '') $api->sendMessage($chatId, 'برای پرداخت نوبت، از دکمه بله‌پی در فرم رزرو وارد شوید.');
            } else {
                try {
                    $result = $service->handleStart($code, $chatId, $fromId, [
                        'username'=>$message['from']['username'] ?? '',
                        'first_name'=>$message['from']['first_name'] ?? '',
                    ]);
                    if (($result['state'] ?? '') === 'sent') {
                        $api->sendMessage($chatId, 'فاکتور بیعانه ارسال شد. پس از پرداخت موفق، نوبت ثبت و کد پیگیری همین‌جا اعلام می‌شود.');
                    } elseif (($result['state'] ?? '') === 'finalized' && !empty($result['tracking_code'])) {
                        $api->sendMessage($chatId, 'این پرداخت قبلاً تکمیل شده است. کد پیگیری نوبت: ' . $result['tracking_code']);
                    }
                } catch (Throwable $exception) {
                    Security::event('bale_start_failed','warning',$fromId,['type'=>$exception::class]);
                    if ($chatId !== '') {
                        try { $api->sendMessage($chatId, \App\ErrorHandler::publicMessage($exception)); } catch (Throwable) {}
                    }
                }
            }
        }
    }
} catch (Throwable $exception) {
    Security::event('bale_webhook_processing_failed','critical',Security::clientIp(),['type'=>$exception::class]);
}

Helpers::json(['ok'=>true]);
