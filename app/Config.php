<?php
declare(strict_types=1);
namespace App;
use RuntimeException;
final class Config
{
    private static ?array $values = null;
    public static function filePath(): string
    {
        $environment=getenv('APP_CONFIG_FILE');if($environment)return $environment;
        $pointer=dirname(__DIR__).'/storage/.config-location.json';
        if(is_file($pointer)){
            if(is_link($pointer)||filesize($pointer)>4096)throw new RuntimeException('مسیر فایل خصوصی اتصال معتبر نیست.');
            $data=json_decode((string)file_get_contents($pointer),true);$path=$data['path']??null;
            if(!is_string($path)||!str_starts_with($path,'/')||preg_match('/[\\x00-\\x1f]/',$path))throw new RuntimeException('مسیر فایل خصوصی اتصال معتبر نیست.');
            return $path;
        }
        return dirname(__DIR__,2).'/booking-config.php';
    }
    public static function reload(): void { self::$values=null; }
    public static function get(string $key, string $default = ''): string
    {
        if (self::$values === null) {
            $path = self::filePath();
            self::$values = [];
            if (is_file($path)) {
                $real = realpath($path);
                $public = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: null;
                if (PHP_SAPI !== 'cli' && $public && $real && str_starts_with($real, $public.DIRECTORY_SEPARATOR)) {
                    throw new RuntimeException('فایل مشخصات دیتابیس باید خارج از public_html باشد.');
                }
                $data = require $path;
                if (!is_array($data)) throw new RuntimeException('ساختار فایل تنظیمات صحیح نیست.');
                self::$values = $data;
            }
        }
        $env = getenv($key);
        return $env !== false ? $env : (string)(self::$values[$key] ?? $default);
    }
}
