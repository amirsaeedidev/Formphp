<?php
declare(strict_types=1);

namespace App;

/**
 * Optional protective layers controlled by the owner in the admin settings.
 * Authentication, password hashing, authorization, CSRF, upload validation and
 * database consistency are core controls and intentionally are not switchable.
 */
final class SecurityOptions
{
    private const KEYS = [
        'rate_limits' => 'security_rate_limits_enabled',
        'antibot' => 'security_antibot_enabled',
        'strict_headers' => 'security_strict_headers_enabled',
        'session_binding' => 'security_session_binding_enabled',
        'session_timeout' => 'security_session_timeout_enabled',
        'forced_password_change' => 'security_forced_password_change_enabled',
        'strong_password_policy' => 'security_strong_password_policy_enabled',
    ];

    public static function enabled(string $option): bool
    {
        $key = self::KEYS[$option] ?? null;
        return $key !== null && (bool) Settings::get($key, false);
    }

    public static function defaults(): array
    {
        $values = [];
        foreach (self::KEYS as $key) {
            $values[$key] = ['value' => false, 'type' => 'boolean'];
        }
        return $values;
    }
}
