<?php
declare(strict_types=1);
require __DIR__.'/mysql-bootstrap.php';
// Fresh installation ONLY. Existing project data: use migrate-mysql.php or setup-mysql.php.
define('APP_ROOT',dirname(__DIR__));
try {
    App\Installer::fresh(App\Database::connection(),getenv('ADMIN_INITIAL_USERNAME')?:'admin',getenv('ADMIN_INITIAL_PASSWORD')?:'',getenv('ADMIN_INITIAL_NAME')?:'مدیر سامانه');
    echo "Fresh MySQL installation complete.\n";
} catch(Throwable $e) { fwrite(STDERR,($e instanceof PDOException?'MySQL schema/data error; installation stopped.':$e->getMessage())."\n");exit(1); }
