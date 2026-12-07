<?php
declare(strict_types=1);

namespace App;

final class Security
{
    public static function isHttps(): bool
    {
        if(!empty($_SERVER['HTTPS'])&&strtolower((string)$_SERVER['HTTPS'])!=='off')return true;
        if((string)getenv('TRUST_PROXY_HEADERS')!=='1')return false;
        return strtolower(trim(explode(',',(string)($_SERVER['HTTP_X_FORWARDED_PROTO']??''))[0]))==='https';
    }

    public static function clientIp(): string
    {
        $ip=(string)($_SERVER['REMOTE_ADDR']??'unknown');
        if((string)getenv('TRUST_PROXY_HEADERS')==='1'){$forwarded=trim(explode(',',(string)($_SERVER['HTTP_X_FORWARDED_FOR']??''))[0]);if(filter_var($forwarded,FILTER_VALIDATE_IP))$ip=$forwarded;}
        return filter_var($ip,FILTER_VALIDATE_IP)?$ip:'unknown';
    }

    public static function fingerprint(string $value): string
    {
        return hash_hmac('sha256', $value, self::applicationKey());
    }

    private static function applicationKey(): string
    {
        static $key=null;if(is_string($key))return $key;
        $environment=trim((string)(getenv('APP_KEY')?:''));if(strlen($environment)>=32)return $key=$environment;
        $path=APP_ROOT.'/storage/.app-key';if(is_file($path)){$stored=trim((string)file_get_contents($path));if(strlen($stored)>=32)return $key=$stored;}
        if(!is_dir(dirname($path))&&!mkdir(dirname($path),0750,true)&&!is_dir(dirname($path)))throw new \RuntimeException('محل امن کلید برنامه قابل ایجاد نیست.');
        $generated=base64_encode(random_bytes(48));$handle=@fopen($path,'x');if($handle){fwrite($handle,$generated);fflush($handle);fclose($handle);@chmod($path,0600);return $key=$generated;}
        $stored=is_file($path)?trim((string)file_get_contents($path)):'';if(strlen($stored)<32)throw new \RuntimeException('کلید امن برنامه در دسترس نیست.');return $key=$stored;
    }

    public static function event(string $type, string $severity = 'info', ?string $subject = null, array $details = []): void
    {
        try {
            $safe = [];
            foreach ($details as $key => $value) {
                if (preg_match('/password|secret|token|api.?key|authorization/i', (string)$key)) continue;
                $safe[(string)$key] = is_scalar($value) || $value === null ? $value : '[complex]';
            }
            $stmt = Database::connection()->prepare('INSERT INTO security_events(event_type,subject_hash,severity,details,ip_address,created_at) VALUES(:type,:subject,:severity,:details,:ip,:now)');
            $stmt->execute([
                'type'=>mb_substr($type,0,80),
                'subject'=>$subject !== null ? self::fingerprint($subject) : null,
                'severity'=>in_array($severity,['info','warning','critical'],true)?$severity:'info',
                'details'=>$safe ? json_encode($safe,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : null,
                'ip'=>self::clientIp(),
                'now'=>date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // Security logging must never disclose or interrupt the main request.
        }
    }
}
