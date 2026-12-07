<?php
declare(strict_types=1);
namespace App\Sms;
final class TransportException extends \RuntimeException
{
    public function __construct(public readonly string $kind,public readonly bool $uncertain=false)
    { parent::__construct($kind==='timeout'?'مهلت ارتباط با سرویس پیامک پایان یافت.':'ارتباط امن با سرویس پیامک برقرار نشد.'); }
}
