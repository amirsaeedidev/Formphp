<?php
declare(strict_types=1);
namespace App\Sms;
interface HttpTransport
{
    public function post(string $url,array $payload,array $headers=[],bool $json=true): array;
    public function postXml(string $url,string $xml,array $headers=[]): array;
}
