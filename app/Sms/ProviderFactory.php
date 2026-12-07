<?php
declare(strict_types=1);

namespace App\Sms;

use RuntimeException;

final class ProviderFactory
{
    public static function make(array $config):SmsProvider
    {
        $http=new HttpClient((int)($config['timeout']??12));
        return match((string)($config['provider']??'')){
            'generic_json'=>new GenericJsonProvider($config,$http),
            'kavenegar'=>new KavenegarProvider($config,$http),
            'melipayamak'=>new MelipayamakProvider($config,$http),
            'ippanel'=>new IpPanelProvider($config,$http),
            default=>throw new RuntimeException('سرویس‌دهنده پیامک انتخاب یا پشتیبانی نشده است.'),
        };
    }
}
