<?php
declare(strict_types=1);
require __DIR__.'/mysql-bootstrap.php';
$path=$argv[1]??dirname(__DIR__).'/migration/source-v16.mbbackup';
try{$report=App\Installer::migrate(App\Database::connection(),$path);echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),PHP_EOL;}
catch(Throwable $e){fwrite(STDERR,'Migration stopped: '.($e instanceof PDOException?'MySQL rejected data/schema; no data transaction was committed.':$e->getMessage()).PHP_EOL);exit(1);}
