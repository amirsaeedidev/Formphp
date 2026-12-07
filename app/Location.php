<?php
declare(strict_types=1);

namespace App;

final class Location
{
    public const APPS = [
        'google' => 'گوگل مپ',
        'neshan' => 'نشان',
        'balad' => 'بلد',
        'waze' => 'ویز',
        'snapp' => 'اسنپ',
        'tapsi' => 'تپسی',
    ];

    public const APP_ICONS = [
        'google' => 'assets/icons/nav/google.png',
        'neshan' => 'assets/icons/nav/neshan.png',
        'balad' => 'assets/icons/nav/balad.png',
        'waze' => 'assets/icons/nav/waze.png',
        'snapp' => 'assets/icons/nav/snapp.png',
        'tapsi' => 'assets/icons/nav/tapsi.jpeg',
    ];

    public static function settings(): array
    {
        $rawApps = Settings::get('location_navigation_apps', []);
        if (!is_array($rawApps)) $rawApps = [];
        $apps = [];
        foreach (self::APPS as $key => $_label) $apps[$key] = array_key_exists($key, $rawApps) ? (bool)$rawApps[$key] : true;
        $latitude = trim((string)Settings::get('location_latitude', ''));
        $longitude = trim((string)Settings::get('location_longitude', ''));
        $validCoordinates = self::validLatitude($latitude) && self::validLongitude($longitude);
        return [
            'enabled' => (bool)Settings::get('location_enabled', false),
            'address' => trim((string)Settings::get('location_address', '')),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'valid_coordinates' => $validCoordinates,
            'apps' => $apps,
            'image_path' => self::imagePath(),
            'image_url' => self::imageUrl(),
        ];
    }

    public static function publicData(): ?array
    {
        $settings = self::settings();
        if (!$settings['enabled'] || $settings['address'] === '' || !$settings['valid_coordinates'] || $settings['image_url'] === '') return null;
        $links = self::navigationLinks($settings['latitude'], $settings['longitude'], $settings['apps']);
        if (!$links) return null;
        return [
            'address' => $settings['address'],
            'latitude' => $settings['latitude'],
            'longitude' => $settings['longitude'],
            'image_url' => $settings['image_url'],
            'links' => $links,
        ];
    }

    public static function navigationLinks(string $latitude, string $longitude, array $enabled): array
    {
        if (!self::validLatitude($latitude) || !self::validLongitude($longitude)) return [];
        $coordinates = $latitude . ',' . $longitude;
        $links = [
            'google' => ['url'=>'https://www.google.com/maps/dir/?api=1&destination='.rawurlencode($coordinates).'&travelmode=driving&dir_action=navigate','copy_destination'=>false],
            'neshan' => ['url'=>'https://nshn.ir/?lat='.rawurlencode($latitude).'&lng='.rawurlencode($longitude),'copy_destination'=>false],
            'balad' => ['url'=>'https://balad.ir/location?latitude='.rawurlencode($latitude).'&longitude='.rawurlencode($longitude).'&zoom=16.5','copy_destination'=>false],
            'waze' => ['url'=>'https://waze.com/ul?ll='.rawurlencode($coordinates).'&navigate=yes','copy_destination'=>false],
            // Snapp and Tapsi do not publish a stable coordinate deep-link contract. Their official
            // passenger web apps are used, and the destination is copied before opening them.
            'snapp' => ['url'=>'https://app.snapp.taxi/','copy_destination'=>true],
            'tapsi' => ['url'=>'https://app.tapsi.cab/','copy_destination'=>true],
        ];
        $result = [];
        foreach (self::APPS as $key=>$label) if (!empty($enabled[$key]) && isset($links[$key])) {
            $iconPath = self::APP_ICONS[$key] ?? null;
            $iconUrl = $iconPath ? app_url('/' . $iconPath) : '';
            $result[] = ['key'=>$key,'label'=>$label,'icon_url'=>$iconUrl] + $links[$key];
        }
        return $result;
    }

    public static function imagePath(): ?string
    {
        $path = trim(str_replace('\\', '/', (string)Settings::get('location_map_image_path', '')));
        if (!preg_match('~\Aassets/uploads/location-map-[a-f0-9]{32}\.(?:png|jpg|webp)\z~D', $path)) return null;
        return is_file(dirname(__DIR__) . '/' . $path) ? $path : null;
    }

    public static function imageUrl(): string
    {
        $path = self::imagePath();
        if ($path === null) return '';
        $mtime = @filemtime(dirname(__DIR__) . '/' . $path) ?: 0;
        return app_url('/' . $path) . ($mtime > 0 ? '?v=' . $mtime : '');
    }

    public static function validLatitude(string $value): bool
    {
        return self::coordinate($value, -90.0, 90.0);
    }

    public static function validLongitude(string $value): bool
    {
        return self::coordinate($value, -180.0, 180.0);
    }

    private static function coordinate(string $value, float $min, float $max): bool
    {
        if (!preg_match('/^-?(?:\d{1,3})(?:\.\d{1,8})?$/D', $value)) return false;
        $number = (float)$value;
        return is_finite($number) && $number >= $min && $number <= $max;
    }
}
