<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Auth;
use App\Helpers;
use App\Url;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && Helpers::verifyCsrf($_POST['csrf'] ?? null)) {
    Auth::logout();
}
header('Location: '.Url::to('/admin/login.php'));
exit;
