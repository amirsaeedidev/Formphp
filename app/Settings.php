<?php
declare(strict_types=1);

namespace App;

use PDO;

final class Settings
{
    private static ?array $cache = null;

    public static function clearCache(): void { self::$cache = null; }

    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $rows = Database::connection()->query('SELECT setting_key, setting_value, value_type FROM settings')->fetchAll();
        $settings = [];
        foreach ($rows as $row) {
            $value = $row['setting_value'];
            $settings[$row['setting_key']] = match ($row['value_type']) {
                'integer' => (int) $value,
                'boolean' => (bool) ((int) $value),
                'json' => json_decode((string) $value, true) ?? [],
                default => $value,
            };
        }
        self::$cache = $settings;
        return $settings;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::all()[$key] ?? $default;
    }

    public static function setMany(array $values, ?int $adminId = null, ?PDO $connection = null): void
    {
        $pdo = $connection ?? Database::connection();
        $stmt = $pdo->prepare(
            'INSERT INTO settings(setting_key, setting_value, value_type, updated_by, updated_at)
             VALUES(:key, :value, :type, :admin, :now)
             ON DUPLICATE KEY UPDATE
                setting_value = VALUES(setting_value),
                value_type = VALUES(value_type),
                updated_by = VALUES(updated_by),
                updated_at = VALUES(updated_at)'
        );
        foreach ($values as $key => $data) {
            $type = is_array($data) && array_key_exists('type', $data) ? (string) $data['type'] : 'string';
            $value = is_array($data) && array_key_exists('value', $data) ? $data['value'] : $data;
            if ($type === 'json') {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } elseif ($type === 'boolean') {
                $value = $value ? '1' : '0';
            } else {
                $value = (string) $value;
            }
            $stmt->execute([
                'key' => (string) $key,
                'value' => $value,
                'type' => $type,
                'admin' => $adminId,
                'now' => date('Y-m-d H:i:s'),
            ]);
        }
        self::$cache = null;
    }
}
