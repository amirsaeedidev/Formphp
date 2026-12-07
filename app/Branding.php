<?php
declare(strict_types=1);

namespace App;

final class Branding
{
    public static function profilePath(): ?string
    {
        return self::safePath((string)Settings::get('profile_image_path',''),'brand-profile');
    }

    public static function faviconPath(): ?string
    {
        return self::safePath((string)Settings::get('favicon_path',''),'favicon');
    }

    public static function profileUrl(): string
    {
        $path=self::profilePath();
        return $path!==null?self::versionedUrl($path):'';
    }

    public static function faviconUrl(): string
    {
        $path=self::faviconPath();
        return $path!==null?self::versionedUrl($path):app_url('/assets/favicon.svg');
    }

    private static function versionedUrl(string $path): string
    {
        $mtime=@filemtime(dirname(__DIR__).'/'.$path)?:0;
        return app_url('/'.$path).($mtime>0?'?v='.$mtime:'');
    }

    public static function safePath(string $path,string $prefix): ?string
    {
        $path=trim(str_replace('\\','/',$path));
        if(!in_array($prefix,['brand-profile','favicon'],true))return null;
        if(!preg_match('~\Aassets/uploads/'.preg_quote($prefix,'~').'-[a-f0-9]{32}\.(?:png|jpg|webp)\z~D',$path))return null;
        return is_file(dirname(__DIR__).'/'.$path)?$path:null;
    }
}
