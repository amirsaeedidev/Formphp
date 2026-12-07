<?php
declare(strict_types=1);

namespace App;

final class SecurityHeaders
{
    public static function send(): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) return;

        // Non-blocking baseline headers remain active to prevent unsafe caching and MIME guessing.
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        if (str_starts_with(Url::requestPath(), '/admin')) {
            header('Cache-Control: no-store, private');
        }

        if (!SecurityOptions::enabled('strict_headers')) return;

        header('X-Frame-Options: DENY');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Cross-Origin-Resource-Policy: same-origin');
        if (Security::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }
}
