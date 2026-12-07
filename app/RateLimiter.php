<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use PDO;

final class RateLimiter
{
    public static function enforce(string $action, string $subject, int $limit, int $windowSeconds, int $blockSeconds = 300, bool $always = false): void
    {
        if (!$always && !SecurityOptions::enabled('rate_limits')) return;

        $limit = max(1, $limit);
        $windowSeconds = max(10, $windowSeconds);
        $blockSeconds = max(10, $blockSeconds);
        $hash = Security::fingerprint($subject);
        $now = Helpers::now();
        $retryAfter = 0;

        Database::transaction(function(PDO $pdo) use($action,$hash,$limit,$windowSeconds,$blockSeconds,$now,&$retryAfter): void {
            $stmt=$pdo->prepare('SELECT * FROM rate_limits WHERE action=:action AND subject_hash=:hash');
            $stmt->execute(['action'=>$action,'hash'=>$hash]);
            $row=$stmt->fetch();
            if ($row && !empty($row['blocked_until'])) {
                $blockedUntil = new DateTimeImmutable($row['blocked_until']);
                if ($blockedUntil > $now) {
                    $retryAfter = max(1, $blockedUntil->getTimestamp() - $now->getTimestamp());
                    return;
                }
            }
            $windowStart = $row ? new DateTimeImmutable($row['window_started_at']) : $now;
            $expired = !$row || ($windowStart->getTimestamp() + $windowSeconds <= $now->getTimestamp());
            $count = $expired ? 1 : ((int)$row['request_count'] + 1);
            $blockedUntil = null;
            if ($count > $limit) {
                $blockedUntil = $now->modify('+' . $blockSeconds . ' seconds')->format('Y-m-d H:i:s');
                $retryAfter = $blockSeconds;
            }
            $upsert=$pdo->prepare('INSERT INTO rate_limits(action,subject_hash,window_started_at,request_count,blocked_until,updated_at) VALUES(:action,:hash,:window,:count,:blocked,:now) ON DUPLICATE KEY UPDATE window_started_at=VALUES(window_started_at),request_count=VALUES(request_count),blocked_until=VALUES(blocked_until),updated_at=VALUES(updated_at)');
            $upsert->execute([
                'action'=>$action,'hash'=>$hash,'window'=>($expired?$now:$windowStart)->format('Y-m-d H:i:s'),
                'count'=>$count,'blocked'=>$blockedUntil,'now'=>$now->format('Y-m-d H:i:s'),
            ]);
        }, true);

        if ($retryAfter > 0) {
            Security::event('rate_limit_exceeded','warning',$subject,['action'=>$action,'retry_after'=>$retryAfter]);
            throw new RateLimitException('تعداد درخواست‌ها بیش از حد مجاز است؛ لطفاً کمی بعد دوباره تلاش کنید.', $retryAfter);
        }
        if (random_int(1,100) === 1) {
            Database::connection()->prepare("DELETE FROM rate_limits WHERE updated_at<:cutoff")->execute(['cutoff'=>$now->modify('-2 days')->format('Y-m-d H:i:s')]);
        }
    }
}
