<?php
declare(strict_types=1);

namespace App;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Additive, idempotent schema upgrades.
 *
 * Every step only ADDS structure (never drops or rewrites data), so an upgrade
 * can run safely on a live database and can run twice without effect.
 * `database/schema.sql` always describes a fully upgraded (fresh) database.
 */
final class SchemaUpgrades
{
    /** Current structural version; must match Database::assertReady and DataArchive. */
    public const VERSION = 17;

    /** Last version a fresh `database/schema.sql` install writes. */
    public const BASE_VERSION = 16;

    private const SERVICE_TIME_RANGE_COLUMN = 'allowed_time_ranges';

    /** @var array<int, string> Human-readable log of what this request changed. */
    private static array $applied = [];

    public static function applied(): array
    {
        return self::$applied;
    }

    public static function version(PDO $pdo): int
    {
        try {
            return (int)$pdo->query('SELECT MAX(version) FROM schema_migrations')->fetchColumn();
        } catch (PDOException) {
            return 0;
        }
    }

    public static function needsUpgrade(PDO $pdo): bool
    {
        $version = self::version($pdo);
        return $version >= self::BASE_VERSION && ($version < self::VERSION || !self::hasServiceTimeRanges($pdo));
    }

    /**
     * Brings a version 16 database to the current version. Called on bootstrap
     * (see app/bootstrap.php) and from `php scripts/upgrade-schema.php`.
     */
    public static function ensure(PDO $pdo): void
    {
        if (!self::needsUpgrade($pdo)) return;
        Database::exclusive(static function () use ($pdo): void {
            if (!self::needsUpgrade($pdo)) return;
            self::upgradeTo17($pdo);
        });
    }

    private static function upgradeTo17(PDO $pdo): void
    {
        if (!self::hasServiceTimeRanges($pdo)) {
            // NULL means "no time restriction": the service keeps using all working hours.
            $pdo->exec('ALTER TABLE `services` ADD COLUMN `' . self::SERVICE_TIME_RANGE_COLUMN . '` LONGTEXT NULL');
            self::$applied[] = 'services.' . self::SERVICE_TIME_RANGE_COLUMN;
        }
        self::recordVersion($pdo, self::VERSION);
    }

    private static function hasServiceTimeRanges(PDO $pdo): bool
    {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='services' AND COLUMN_NAME=:column"
        );
        $stmt->execute(['column' => self::SERVICE_TIME_RANGE_COLUMN]);
        return (int)$stmt->fetchColumn() === 1;
    }

    /** Records every missing version up to $version; never rewrites history. */
    private static function recordVersion(PDO $pdo, int $version): void
    {
        $current = self::version($pdo);
        if ($current >= $version) return;
        $now = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare('INSERT INTO schema_migrations(version,applied_at) VALUES(:v,:now)');
        for ($next = max(self::BASE_VERSION, $current) + 1; $next <= $version; $next++) {
            $stmt->execute(['v' => $next, 'now' => $now]);
            self::$applied[] = 'schema_migrations:' . $next;
        }
    }

    /** Shared guard for CLI scripts and the request bootstrap. */
    public static function assertSupportedVersion(PDO $pdo): void
    {
        $version = self::version($pdo);
        if ($version === 0) {
            throw new RuntimeException('دیتابیس آماده نیست؛ راهنمای نصب و انتقال MySQL را اجرا کنید.');
        }
        if ($version > self::VERSION) {
            throw new RuntimeException('نسخه ساختار دیتابیس (' . Helpers::faNumber($version) . ') از این بسته کد (' . Helpers::faNumber(self::VERSION) . ') جدیدتر است؛ کد را به‌روز کنید.');
        }
        if ($version < self::BASE_VERSION) {
            throw new RuntimeException('ساختار دیتابیس قدیمی است (نسخه ' . Helpers::faNumber($version) . ')؛ ابتدا بسته نسخه ۱۶ را بازیابی کنید و سپس ارتقا دهید.');
        }
        if ($version < self::VERSION && (string)getenv('DB_AUTO_UPGRADE') === '0') {
            throw new RuntimeException('ساختار دیتابیس نسخه ' . Helpers::faNumber($version) . ' است و ارتقای خودکار غیرفعال شده؛ دستور php scripts/upgrade-schema.php را اجرا کنید.');
        }
    }
}
