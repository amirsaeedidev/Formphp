<?php
declare(strict_types=1);

namespace App;

use RuntimeException;

final class BaleApi
{
    private string $botToken;

    public function __construct(?string $botToken = null)
    {
        $this->botToken = trim($botToken ?? (string)Settings::get('bale_bot_token', ''));
    }

    public function sendMessage(string $chatId, string $text): mixed
    {
        return $this->call('sendMessage', [
            'chat_id'=>$chatId,
            'text'=>mb_substr(trim($text), 0, 4096),
        ]);
    }

    public function sendInvoice(string $chatId, string $title, string $description, string $payload, int $amountRial): mixed
    {
        $providerToken = trim((string)Settings::get('bale_provider_token', ''));
        if ($providerToken === '') throw new RuntimeException('توکن پذیرنده بله‌پی تنظیم نشده است.');
        if ($amountRial <= 0) throw new RuntimeException('مبلغ فاکتور بله‌پی معتبر نیست.');
        if ($payload === '' || strlen($payload) > 128) throw new RuntimeException('شناسه فاکتور بله‌پی معتبر نیست.');

        return $this->call('sendInvoice', [
            'chat_id'=>$chatId,
            'title'=>mb_substr(trim($title), 0, 32),
            'description'=>mb_substr(trim($description), 0, 255),
            'payload'=>$payload,
            'provider_token'=>$providerToken,
            'start_parameter'=>substr(preg_replace('/[^A-Za-z0-9_]/', '', $payload) ?? '', 0, 32),
            'currency'=>'IRR',
            'prices'=>[[
                'label'=>mb_substr(trim($title), 0, 32),
                'amount'=>$amountRial,
            ]],
        ]);
    }

    public function answerPreCheckout(string $queryId, bool $ok, string $errorMessage = ''): mixed
    {
        $params = ['pre_checkout_query_id'=>$queryId, 'ok'=>$ok];
        if (!$ok) $params['error_message'] = mb_substr(trim($errorMessage), 0, 200);
        return $this->call('answerPreCheckoutQuery', $params, 8);
    }

    public function setWebhook(string $url): mixed
    {
        if (!filter_var($url, FILTER_VALIDATE_URL) || strtolower((string)parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            throw new RuntimeException('نشانی وبهوک بله باید HTTPS و معتبر باشد.');
        }
        return $this->call('setWebhook', ['url'=>$url]);
    }

    public function getMe(): mixed
    {
        return $this->call('getMe');
    }

    public function getWebhookInfo(): mixed
    {
        return $this->call('getWebhookInfo');
    }

    public function call(string $method, array $params = [], int $timeout = 20): mixed
    {
        if ($this->botToken === '') throw new RuntimeException('توکن ربات بله تنظیم نشده است.');
        if (!preg_match('/^[A-Za-z0-9:_-]{20,200}$/', $this->botToken)) throw new RuntimeException('ساختار توکن ربات بله معتبر نیست.');
        if (!preg_match('/^[A-Za-z][A-Za-z0-9]*$/', $method)) throw new RuntimeException('متد درخواستی بله معتبر نیست.');

        $url = 'https://tapi.bale.ai/bot' . rawurlencode($this->botToken) . '/' . rawurlencode($method);
        $payload = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $status = 0;
        $body = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) throw new RuntimeException('آغاز ارتباط با بله ممکن نشد.');
            curl_setopt_array($ch, [
                CURLOPT_POST=>true,
                CURLOPT_POSTFIELDS=>$payload,
                CURLOPT_HTTPHEADER=>['Content-Type: application/json; charset=utf-8', 'Accept: application/json'],
                CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_CONNECTTIMEOUT=>5,
                CURLOPT_TIMEOUT=>max(6, min(25, $timeout)),
                CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_MAXREDIRS=>0,
                CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            ]);
            $result = curl_exec($ch);
            $error = curl_error($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($result === false) throw new RuntimeException('ارتباط امن با بله برقرار نشد' . ($error !== '' ? ': ' . mb_substr($error, 0, 160) : '.'));
            $body = (string)$result;
        } else {
            $context = stream_context_create(['http'=>[
                'method'=>'POST',
                'header'=>"Content-Type: application/json; charset=utf-8\r\nAccept: application/json\r\nConnection: close\r\n",
                'content'=>$payload,
                'timeout'=>max(6, min(25, $timeout)),
                'ignore_errors'=>true,
                'follow_location'=>0,
            ]]);
            $result = @file_get_contents($url, false, $context);
            if ($result === false) throw new RuntimeException('ارتباط امن با بله برقرار نشد.');
            $body = (string)$result;
            foreach ($http_response_header ?? [] as $header) {
                if (preg_match('~^HTTP/\S+\s+(\d{3})~i', $header, $match)) $status = (int)$match[1];
            }
        }

        $decoded = json_decode($body, true);
        if ($status !== 200 || !is_array($decoded) || empty($decoded['ok'])) {
            $description = is_array($decoded) ? trim((string)($decoded['description'] ?? '')) : '';
            throw new RuntimeException($description !== '' ? 'خطای بله: ' . mb_substr($description, 0, 220) : 'پاسخ معتبر از بله دریافت نشد.');
        }
        return $decoded['result'] ?? true;
    }
}
