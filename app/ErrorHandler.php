<?php
declare(strict_types=1);

namespace App;

use ErrorException;
use Throwable;

final class ErrorHandler
{
    private static bool $handling = false;
    public static function publicMessage(Throwable $e): string
    {
        return $e instanceof \RuntimeException && !($e instanceof \PDOException) ? $e->getMessage() : 'خطای داخلی رخ داد؛ دوباره تلاش کنید.';
    }

    public static function register(): void
    {
        error_reporting(E_ALL);
        ini_set('display_errors', getenv('APP_DEBUG') === '1' ? '1' : '0');
        ini_set('log_errors', '0');

        set_error_handler(static function(int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) return false;
            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        set_exception_handler([self::class, 'handleException']);
        register_shutdown_function(static function(): void {
            $error = error_get_last();
            if (!$error || !in_array($error['type'], [E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR], true)) return;
            self::handleException(new ErrorException($error['message'], 0, $error['type'], $error['file'], $error['line']));
        });
    }

    public static function handleException(Throwable $exception): never
    {
        if (self::$handling) {
            if(PHP_SAPI==='cli'){fwrite(STDERR,"خطای داخلی سامانه\n");exit(1);}
            http_response_code(500);exit('خطای داخلی سامانه');
        }
        self::$handling = true;
        $errorId = strtoupper(substr(bin2hex(random_bytes(6)), 0, 10));
        self::log($exception, $errorId);
        if(PHP_SAPI==='cli'){
            fwrite(STDERR,"ERROR [$errorId] {$exception->getMessage()} in {$exception->getFile()}:{$exception->getLine()}\n");
            exit(1);
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Cache-Control: no-store');
            header('X-Error-ID: ' . $errorId);
        }
        $debug = getenv('APP_DEBUG') === '1';
        if (self::expectsJson()) {
            if (!headers_sent()) header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'success' => false,
                'message' => $debug ? $exception->getMessage() : 'خطای داخلی رخ داد؛ دوباره تلاش کنید.',
                'error_id' => $errorId,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        if (!headers_sent()) header('Content-Type: text/html; charset=UTF-8');
        $message = $debug ? htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8') : 'در پردازش درخواست خطایی رخ داد. لطفاً دوباره تلاش کنید.';
        echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>خطای سامانه</title><body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#f7f8fc;font-family:Tahoma,sans-serif;color:#282631"><main style="width:min(440px,calc(100% - 32px));padding:28px;border:1px solid #e8e6ee;border-radius:18px;background:#fff;box-shadow:0 12px 35px #32294412;text-align:center"><div style="width:52px;height:52px;margin:auto;border-radius:16px;display:grid;place-items:center;color:#a53f59;background:#fff0f3;font-size:25px">!</div><h1 style="font-size:18px">خطای پیش‌بینی‌نشده</h1><p style="color:#7e7985;font-size:12px;line-height:2">'.$message.'</p><small style="display:block;color:#9c98a3">کد خطا: '.$errorId.'</small><a href="" style="margin-top:18px;padding:10px 18px;border-radius:10px;display:inline-block;color:#fff;background:#765586;text-decoration:none">تلاش دوباره</a></main></body></html>';
        exit;
    }

    private static function expectsJson(): bool
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        return str_contains($uri, '/api/') || str_contains($accept, 'application/json') || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
    }

    private static function log(Throwable $exception, string $errorId): void
    {
        try {
            $dir = dirname(__DIR__) . '/storage/logs';
            if (!is_dir($dir)) @mkdir($dir, 0750, true);@chmod($dir,0750);
            $line = json_encode([
                'id' => $errorId,
                'time' => date(DATE_ATOM),
                'type' => get_class($exception),
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'uri' => $_SERVER['REQUEST_URI'] ?? null,
                'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
            $path=$dir.'/app-'.date('Y-m-d').'.log';@file_put_contents($path,$line,FILE_APPEND|LOCK_EX);@chmod($path,0640);
        } catch (Throwable) {
            // Logging must never cause a second application failure.
        }
    }
}
