<?php
declare(strict_types=1);
namespace App\Sms;
final class SmsResult
{
    public function __construct(
        public readonly bool $success,
        public readonly ?string $messageId=null,
        public readonly ?string $errorCode=null,
        public readonly ?string $errorMessage=null,
        public readonly bool $retryable=true,
        public readonly bool $uncertain=false,
        public readonly ?array $response=null,
    ) {}
    public static function transportFailure(TransportException $e): self
    {
        return new self(false,null,$e->kind==='timeout'?'timeout':($e->uncertain?'delivery_uncertain':'transport'),$e->uncertain?'نتیجه ارسال مشخص نیست؛ پیش از تکرار پنل سرویس‌دهنده را بررسی کنید.':$e->getMessage(),!$e->uncertain,$e->uncertain);
    }
}
