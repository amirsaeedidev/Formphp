<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$name=getenv('DB_TEST_NAME')?:'';
if(!preg_match('/^booking_test_[a-z0-9_]+$/D',$name))throw new RuntimeException('DB_TEST_NAME must name a dedicated EMPTY booking_test_* database. Never use production.');
putenv('DB_NAME='.$name);
require dirname(__DIR__).'/scripts/mysql-bootstrap.php';
// Install only into an empty schema; credentials need no global DROP/CREATE DATABASE grants.
App\Installer::fresh(App\Database::connection(),'test_owner','TestOwnerPassword8!','مدیر آزمون');
require dirname(__DIR__).'/app/bootstrap.php';
