<?php
declare(strict_types=1);

namespace App\Sms;

interface SmsProvider
{
    public function send(string $recipient, string $message): SmsResult;
}
