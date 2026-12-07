<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;

final class Helpers
{
    public static function faNumber(int|float|string $value): string
    {
        return strtr((string) $value, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    }

    public static function enNumber(string $value): string
    {
        return strtr($value, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    }

    public static function money(int $amount): string
    {
        return self::faNumber(number_format($amount, 0, '.', '٬')) . ' تومان';
    }

    public static function jalaliDateTime(?string $dateTime): string
    {
        if (!$dateTime || strlen($dateTime) < 10) return '—';
        try {
            $date = Jalali::formatIso(substr($dateTime, 0, 10));
            $time = strlen($dateTime) >= 16 ? substr($dateTime, 11, 5) : '';
            return $date . ($time !== '' ? '، ' . self::faNumber($time) : '');
        } catch (\Throwable) {
            return '—';
        }
    }

    public static function normalizePhone(string $phone): ?string
    {
        $phone = preg_replace('/\D+/', '', self::enNumber(trim($phone))) ?? '';
        if (str_starts_with($phone, '0098')) $phone = '0' . substr($phone, 4);
        elseif (str_starts_with($phone, '98') && strlen($phone) === 12) $phone = '0' . substr($phone, 2);
        elseif (str_starts_with($phone, '9') && strlen($phone) === 10) $phone = '0' . $phone;
        return preg_match('/^09\d{9}$/', $phone) ? $phone : null;
    }

    public static function maskPhone(string $phone): string
    {
        return strlen($phone) === 11 ? substr($phone, 0, 4) . '*******' : $phone;
    }

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran'));
    }

    public static function today(): string
    {
        return self::now()->format('Y-m-d');
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
        }
        return (string) $_SESSION['csrf_token'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        return is_string($token) && isset($_SESSION['csrf_token']) && hash_equals((string) $_SESSION['csrf_token'], $token);
    }

    public static function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function json(array $payload, int $status = 200): never
    {
        // Apache/mod_php needs an explicit reason phrase for the non-standard CSRF status.
        if($status===419)header('HTTP/1.1 419 Page Expired');else http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function requestData(): array
    {
        $type = $_SERVER['CONTENT_TYPE'] ?? '';
        if (str_contains($type, 'application/json')) {
            $decoded = json_decode((string) file_get_contents('php://input'), true);
            return is_array($decoded) ? $decoded : [];
        }
        return $_POST;
    }

    public static function trackingCode(): string
    {
        return 'AP-' . strtoupper(substr(strtr(base64_encode(random_bytes(6)), '+/=', 'XYZ'), 0, 6));
    }
}
