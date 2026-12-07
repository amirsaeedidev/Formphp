<?php
declare(strict_types=1);

namespace App;

use RuntimeException;

final class AntiBot
{
    /**
     * Built-in honeypot plus an optional deploy-time verifier extension.
     * Set ANTIBOT_VERIFIER_CLASS to an autoloadable AntiBotVerifier implementation.
     */
    public static function assertHuman(array $payload): void
    {
        if (!SecurityOptions::enabled('antibot')) return;

        if (trim((string)($payload['website'] ?? '')) !== '') {
            Security::event('booking_honeypot_triggered', 'warning', Security::clientIp());
            throw new RuntimeException('درخواست رزرو قابل پردازش نیست.');
        }

        $class = trim((string)(getenv('ANTIBOT_VERIFIER_CLASS') ?: ''));
        if ($class === '') return;
        if (!class_exists($class)) {
            Security::event('antibot_configuration_error', 'critical', Security::clientIp());
            throw new RuntimeException('سامانه کنترل درخواست موقتاً در دسترس نیست.');
        }
        $verifier = new $class();
        if (!$verifier instanceof AntiBotVerifier) {
            Security::event('antibot_configuration_error', 'critical', Security::clientIp());
            throw new RuntimeException('سامانه کنترل درخواست درست پیکربندی نشده است.');
        }
        if (!$verifier->verify($payload, Security::clientIp())) {
            Security::event('antibot_verification_failed', 'warning', Security::clientIp());
            throw new RuntimeException('اعتبارسنجی ضدربات ناموفق بود؛ لطفاً دوباره تلاش کنید.');
        }
    }
}
