<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\ReceiptRetentionService;

$limit = max(1, min(2000, (int) ($argv[1] ?? 500)));
$lockPath = dirname(__DIR__) . '/storage/receipt-cleanup.lock';
$lock = fopen($lockPath, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, "پاک‌سازی دیگری در حال اجرا است.\n");
    exit(0);
}

$exitCode = 0;
try {
    $result = ReceiptRetentionService::cleanup($limit);
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    $exitCode = $result['failed'] > 0 ? 1 : 0;
} catch (Throwable) {
    fwrite(STDERR, "پاک‌سازی رسیدها انجام نشد.\n");
    $exitCode = 1;
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
    @unlink($lockPath);
}
exit($exitCode);
