<?php
declare(strict_types=1);

namespace App;

use Throwable;

final class Audit
{
    public static function log(string $action, string $details, ?array $actor = null): void
    {
        try {
            $user = $actor ?? Auth::user();
            $uid = $user ? (int)$user['id'] : null;
            $uname = $user ? (string)($user['username'] ?? 'system') : 'system';
            Database::pdo()->prepare('INSERT INTO audit_logs (user_id, username, action, details, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$uid, $uname, $action, $details, Database::now()]);
        } catch (Throwable) {
            // Do not break user operations if audit write fails
        }
    }
}
