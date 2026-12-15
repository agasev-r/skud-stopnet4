<?php
declare(strict_types=1);

namespace App;

final class Auth
{
    public static function user(): ?array
    {
        $uid = $_SESSION['user_id'] ?? null;
        if (!$uid) {
            return null;
        }
        $stmt = Database::pdo()->prepare(
            'SELECT u.id, u.username, u.full_name, u.role, u.allowed_server_id, u.is_active, u.last_login_at,
                    s.name AS allowed_server_name
             FROM app_users u
             LEFT JOIN stopnet_servers s ON s.id = u.allowed_server_id
             WHERE u.id = ?'
        );
        $stmt->execute([(int)$uid]);
        $row = $stmt->fetch();
        if (!$row || (int)$row['is_active'] !== 1) {
            self::logout();
            return null;
        }
        $row['allowed_server_id'] = $row['allowed_server_id'] !== null ? (int)$row['allowed_server_id'] : null;
        return $row;
    }

    public static function attempt(string $username, string $password): ?array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT u.*, s.name AS allowed_server_name
             FROM app_users u
             LEFT JOIN stopnet_servers s ON s.id = u.allowed_server_id
             WHERE u.username = ? LIMIT 1'
        );
        $stmt->execute([trim($username)]);
        $user = $stmt->fetch();
        if (!$user || (int)$user['is_active'] !== 1) {
            return null;
        }
        if (!password_verify($password, (string)$user['password_hash'])) {
            return null;
        }
        if (PHP_SAPI !== 'cli') {
            session_regenerate_id(true);
        }
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(24));

        $upd = Database::pdo()->prepare('UPDATE app_users SET last_login_at = ? WHERE id = ?');
        $upd->execute([Database::now(), (int)$user['id']]);

        unset($user['password_hash']);
        $user['allowed_server_id'] = $user['allowed_server_id'] !== null ? (int)$user['allowed_server_id'] : null;
        return $user;
    }

    public static function logout(): void
    {
        unset($_SESSION['user_id'], $_SESSION['csrf_token']);
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
        }
        return (string)$_SESSION['csrf_token'];
    }

    public static function verifyCsrf(): void
    {
        $header = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        $expected = (string)($_SESSION['csrf_token'] ?? '');
        if ($expected === '' || !hash_equals($expected, (string)$header)) {
            json_response(['error' => 'Недействительный CSRF-токен. Обновите страницу.'], 403);
        }
    }

    public static function requireUser(?array $roles = null): array
    {
        $user = self::user();
        if ($user === null) {
            json_response(['error' => 'Требуется авторизация'], 401);
        }
        if ($roles !== null && !in_array($user['role'], $roles, true)) {
            json_response(['error' => 'Недостаточно прав для этого действия'], 403);
        }
        return $user;
    }

    public static function isSuperAdmin(?array $user = null): bool
    {
        $u = $user ?? self::user();
        return $u !== null && $u['role'] === 'admin' && empty($u['allowed_server_id']);
    }

    public static function scopedServerId(?int $requested = null, ?array $user = null): ?int
    {
        $u = $user ?? self::user();
        if ($u !== null && !empty($u['allowed_server_id'])) {
            return (int)$u['allowed_server_id'];
        }
        return ($requested !== null && $requested > 0) ? $requested : null;
    }

    public static function assertServerAccess(int $serverId, ?array $user = null): void
    {
        $u = $user ?? self::user();
        if ($u !== null && !empty($u['allowed_server_id']) && (int)$u['allowed_server_id'] !== $serverId) {
            json_response(['error' => 'Нет доступа к этому предприятию / серверу STOP-Net'], 403);
        }
    }

    public static function assertEmployeeAccess(int $employeeId, ?array $user = null): void
    {
        $u = $user ?? self::user();
        if ($u === null || empty($u['allowed_server_id'])) {
            return;
        }
        $st = Database::pdo()->prepare('SELECT server_id FROM employees WHERE id = ?');
        $st->execute([$employeeId]);
        $srvId = $st->fetchColumn();
        if ($srvId === false) {
            json_response(['error' => 'Сотрудник не найден'], 404);
        }
        if ((int)$srvId !== (int)$u['allowed_server_id']) {
            json_response(['error' => 'Нет доступа к сотрудникам другого предприятия'], 403);
        }
    }
}
