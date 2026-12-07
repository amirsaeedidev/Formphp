<?php
declare(strict_types=1);

namespace App;

final class Audit
{
    public static function log(
        string $action,
        string $entityType,
        ?int $entityId,
        ?array $oldValues = null,
        ?array $newValues = null,
        string $actorType = 'admin',
        ?int $adminId = null
    ): void {
        $adminId ??= isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null;
        $stmt = Database::connection()->prepare(
            'INSERT INTO activity_logs
             (admin_id, actor_type, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent, created_at)
             VALUES(:admin, :actor, :action, :type, :id, :old, :new, :ip, :ua, :created)'
        );
        $stmt->execute([
            'admin' => $adminId,
            'actor' => $actorType,
            'action' => $action,
            'type' => $entityType,
            'id' => $entityId,
            'old' => $oldValues ? json_encode($oldValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'new' => $newValues ? json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            'ua' => isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr($_SERVER['HTTP_USER_AGENT'], 0, 500) : null,
            'created' => date('Y-m-d H:i:s'),
        ]);
    }
}
