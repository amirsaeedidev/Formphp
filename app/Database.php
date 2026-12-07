<?php
declare(strict_types=1);
namespace App;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;
final class Database
{
    private static ?PDO $connection = null;
    private static $requestLock = null;
    private static string $connectionIdentity = "";
    private static function identity(): string
    {
        $values=[];foreach(['DB_HOST'=>'localhost','DB_PORT'=>'3306','DB_NAME'=>'','DB_USER'=>'','DB_PASS'=>'','DB_CHARSET'=>'utf8mb4'] as $key=>$default)$values[]=Config::get($key,$default);
        return hash('sha256',serialize($values));
    }
    public static function connection(): PDO
    {
        if (self::$connection instanceof PDO) return self::$connection;
        // Shared request lock prevents live writers during restore, including cron and direct queries.
        $storage=dirname(__DIR__).'/storage';
        if (!is_dir($storage)) mkdir($storage,0750,true);
        self::$requestLock=fopen($storage.'/.mysql-maintenance.lock','c');
        if (!self::$requestLock || !flock(self::$requestLock, LOCK_SH)) throw new RuntimeException('قفل دیتابیس قابل ایجاد نیست.');
        // Read credentials only after the lock: waiting requests cannot reconnect with stale config.
        Config::reload();
        $host = Config::get('DB_HOST', 'localhost'); $port = Config::get('DB_PORT', '3306');
        $name = Config::get('DB_NAME'); $user = Config::get('DB_USER'); $pass = Config::get('DB_PASS');
        if ($name === '' || $user === '' || preg_match('/[;\x00-\x1f]/', $host.$name) || !ctype_digit($port) || Config::get('DB_CHARSET','utf8mb4') !== 'utf8mb4') {
            throw new RuntimeException('تنظیمات DB_HOST/DB_NAME/DB_USER/DB_CHARSET را در فایل امن بررسی کنید.');
        }
        if (!extension_loaded('pdo_mysql')) throw new RuntimeException('افزونه pdo_mysql فعال نیست.');
        try {
            $pdo = new MysqlPDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
                PDO::ATTR_STATEMENT_CLASS => [NativeStatement::class],
                PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
            ]);
        } catch (PDOException $e) {
            $code = (int)($e->errorInfo[1] ?? 0);
            throw new RuntimeException(match($code) {
                1049 => 'دیتابیس وجود ندارد؛ ابتدا در cPanel آن را بسازید.',
                1044,1045 => 'ورود MySQL یا دسترسی کاربر ناموفق است؛ مشخصات و اتصال کاربر به دیتابیس را بررسی کنید.',
                default => 'اتصال MySQL برقرار نشد؛ میزبان، پورت و فعال بودن سرویس را بررسی کنید.',
            });
        }
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY'");
        $pdo->exec("SET SESSION time_zone = '+03:30'");
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->exec('SET SESSION foreign_key_checks=1');
        self::$connectionIdentity=self::identity();
        self::$connection = $pdo;
        return $pdo;
    }
    public static function exclusive(callable $callback): mixed
    {
        self::connection();
        if (!flock(self::$requestLock, LOCK_EX)) throw new RuntimeException('دریافت قفل نگهداری ممکن نشد.');
        try {
            // Another exclusive operation may have switched config while this request waited.
            Config::reload();
            if(!hash_equals(self::$connectionIdentity,self::identity()))throw new RuntimeException('اتصال دیتابیس در زمان انتظار تغییر کرده؛ صفحه را تازه و عملیات را دوباره بررسی کنید.');
            return $callback();
        } finally { flock(self::$requestLock, LOCK_SH); }
    }
    public static function assertReady(): void
    {
        $pdo=self::connection();
        SchemaUpgrades::assertSupportedVersion($pdo);
        $version=SchemaUpgrades::version($pdo);
        if ($version !== SchemaUpgrades::VERSION || SchemaUpgrades::needsUpgrade($pdo)) {
            throw new RuntimeException('نسخه دیتابیس باید '.Helpers::faNumber(SchemaUpgrades::VERSION).' باشد؛ مهاجرت ناقص یا نسخه متفاوت است.');
        }
    }
    public static function transaction(callable $callback, bool $immediate = false): mixed
    {
        $pdo=self::connection();
        if ($pdo->inTransaction()) throw new RuntimeException('تراکنش تو در تو پشتیبانی نمی‌شود.');
        $lock='booking:'.substr(hash('sha256',Config::get('DB_NAME')),0,48);
        $stmt=$pdo->prepare('SELECT GET_LOCK(:name, 15)'); $stmt->execute(['name'=>$lock]);
        if ((int)$stmt->fetchColumn() !== 1) throw new RuntimeException('سامانه مشغول است؛ دوباره تلاش کنید.');
        try {
            $pdo->beginTransaction(); $result=$callback($pdo); $pdo->commit(); return $result;
        } catch (Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        finally { $pdo->prepare('SELECT RELEASE_LOCK(:name)')->execute(['name'=>$lock]); }
    }
    public static function isDuplicate(Throwable $e): bool { return $e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062; }
}
