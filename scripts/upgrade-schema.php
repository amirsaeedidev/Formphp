<?php
declare(strict_types=1);
require __DIR__.'/mysql-bootstrap.php';

use App\Database;
use App\SchemaUpgrades;

// Additive upgrade only: adds services.allowed_time_ranges and records version 17.
// Safe to run twice; never drops tables, columns or rows.
// Disable the automatic bootstrap upgrade with DB_AUTO_UPGRADE=0 if you prefer CLI-only control.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
try{
    $pdo=Database::connection();
    $before=SchemaUpgrades::version($pdo);
    if($before===0)throw new RuntimeException('دیتابیس خالی است؛ ابتدا نصب یا انتقال را انجام دهید.');
    if($before<SchemaUpgrades::BASE_VERSION)throw new RuntimeException('نسخه ساختار '.$before.' قدیمی‌تر از ۱۶ است؛ این اسکریپت فقط ۱۶ را به '.SchemaUpgrades::VERSION.' ارتقا می‌دهد.');
    SchemaUpgrades::ensure($pdo);
    $after=SchemaUpgrades::version($pdo);
    Database::assertReady();
    echo json_encode([
        'ok'=>true,
        'version_before'=>$before,
        'version_after'=>$after,
        'applied'=>SchemaUpgrades::applied(),
        'services_columns'=>array_column($pdo->query('SHOW COLUMNS FROM services')->fetchAll(),'Field'),
    ],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),PHP_EOL;
}
catch(Throwable $e){fwrite(STDERR,'Upgrade stopped: '.($e instanceof PDOException?'MySQL rejected the change; no data transaction was committed.':$e->getMessage()).PHP_EOL);exit(1);}
