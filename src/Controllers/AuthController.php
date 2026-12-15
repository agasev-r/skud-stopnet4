<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Audit;
use App\Auth;
use App\Database;

final class AuthController
{
    public static function me(): void
    {
        $user = Auth::user();
        if ($user === null) {
            json_response(['authenticated' => false, 'user' => null]);
        }
        $isDefaultAdminPass = false;
        if ($user['username'] === 'admin') {
            $st = Database::pdo()->prepare('SELECT password_hash FROM app_users WHERE id = ?');
            $st->execute([(int)$user['id']]);
            $hash = (string)$st->fetchColumn();
            $isDefaultAdminPass = password_verify('admin123', $hash);
        }
        json_response([
            'authenticated' => true,
            'user' => $user,
            'csrf_token' => Auth::csrfToken(),
            'default_password_active' => $isDefaultAdminPass,
        ]);
    }

    public static function login(): void
    {
        $body = read_json_body();
        $username = trim((string)($body['username'] ?? ''));
        $password = (string)($body['password'] ?? '');
        if ($username === '' || $password === '') {
            json_response(['error' => 'Укажите логин и пароль'], 422);
        }
        $user = Auth::attempt($username, $password);
        if ($user === null) {
            json_response(['error' => 'Неверный логин или пароль'], 401);
        }
        json_response([
            'ok' => true,
            'user' => $user,
            'csrf_token' => Auth::csrfToken(),
        ]);
    }

    public static function logout(): void
    {
        Auth::logout();
        json_response(['ok' => true]);
    }

    public static function changePassword(): void
    {
        $user = Auth::requireUser();
        Auth::verifyCsrf();
        $body = read_json_body();
        $current = (string)($body['current_password'] ?? '');
        $next = (string)($body['new_password'] ?? '');
        if (strlen($next) < 6) {
            json_response(['error' => 'Новый пароль должен содержать минимум 6 символов'], 422);
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT password_hash FROM app_users WHERE id = ?');
        $st->execute([(int)$user['id']]);
        $hash = (string)$st->fetchColumn();
        if (!password_verify($current, $hash)) {
            json_response(['error' => 'Текущий пароль неверен'], 422);
        }
        $upd = $pdo->prepare('UPDATE app_users SET password_hash = ? WHERE id = ?');
        $upd->execute([password_hash($next, PASSWORD_DEFAULT), (int)$user['id']]);
        json_response(['ok' => true, 'message' => 'Пароль успешно изменён']);
    }

    public static function listUsers(): void
    {
        $me = Auth::requireUser(['admin']);
        $sql = 'SELECT u.id, u.username, u.full_name, u.role, u.allowed_server_id, u.is_active, u.created_at, u.last_login_at,
                       s.name AS allowed_server_name
                FROM app_users u
                LEFT JOIN stopnet_servers s ON s.id = u.allowed_server_id';
        $params = [];
        if (!Auth::isSuperAdmin($me)) {
            $sql .= ' WHERE u.allowed_server_id = ?';
            $params[] = (int)$me['allowed_server_id'];
        }
        $sql .= ' ORDER BY u.id';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        json_response(['users' => $st->fetchAll()]);
    }

    public static function createUser(): void
    {
        $me = Auth::requireUser(['admin']);
        Auth::verifyCsrf();
        $b = read_json_body();
        $username = trim((string)($b['username'] ?? ''));
        $fullName = trim((string)($b['full_name'] ?? ''));
        $password = (string)($b['password'] ?? '');
        $role = (string)($b['role'] ?? 'viewer');
        $allowedServerId = isset($b['allowed_server_id']) && $b['allowed_server_id'] !== '' && $b['allowed_server_id'] !== null
            ? (int)$b['allowed_server_id']
            : null;
        if (!Auth::isSuperAdmin($me)) {
            $allowedServerId = (int)$me['allowed_server_id'];
        }

        if ($username === '' || $fullName === '' || strlen($password) < 6) {
            json_response(['error' => 'Заполните логин, ФИО и пароль (от 6 символов)'], 422);
        }
        if (!in_array($role, ['admin', 'manager', 'guard', 'viewer'], true)) {
            $role = 'viewer';
        }
        $pdo = Database::pdo();
        $chk = $pdo->prepare('SELECT id FROM app_users WHERE username = ?');
        $chk->execute([$username]);
        if ($chk->fetch()) {
            json_response(['error' => 'Пользователь с таким логином уже существует'], 422);
        }
        $ins = $pdo->prepare('INSERT INTO app_users (username, password_hash, full_name, role, allowed_server_id, is_active, created_at) VALUES (?, ?, ?, ?, ?, 1, ?)');
        $ins->execute([$username, password_hash($password, PASSWORD_DEFAULT), $fullName, $role, $allowedServerId, Database::now()]);
        $newId = (int)$pdo->lastInsertId();
        Audit::log('user_create', "Создан пользователь $username (role=$role, server=" . ($allowedServerId ?? 'ALL') . ')', $me);
        json_response(['ok' => true, 'id' => $newId]);
    }

    public static function updateUser(int $id): void
    {
        $me = Auth::requireUser(['admin']);
        Auth::verifyCsrf();
        $b = read_json_body();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM app_users WHERE id = ?');
        $st->execute([$id]);
        $target = $st->fetch();
        if (!$target) {
            json_response(['error' => 'Пользователь не найден'], 404);
        }
        if (!Auth::isSuperAdmin($me) && (int)($target['allowed_server_id'] ?? 0) !== (int)$me['allowed_server_id']) {
            json_response(['error' => 'Нет прав на редактирование пользователя другого предприятия'], 403);
        }

        $username = trim((string)($b['username'] ?? $target['username']));
        if ($username === '') {
            json_response(['error' => 'Логин не может быть пустым'], 422);
        }
        if ($username !== $target['username']) {
            $chk = $pdo->prepare('SELECT id FROM app_users WHERE username = ? AND id != ?');
            $chk->execute([$username, $id]);
            if ($chk->fetch()) {
                json_response(['error' => 'Логин "' . $username . '" уже занят другим пользователем'], 422);
            }
        }

        $fullName = trim((string)($b['full_name'] ?? $target['full_name']));
        if ($fullName === '') {
            json_response(['error' => 'ФИО не может быть пустым'], 422);
        }

        $role = (string)($b['role'] ?? $target['role']);
        $isActive = isset($b['is_active']) ? ((int)$b['is_active'] ? 1 : 0) : (int)$target['is_active'];
        if ((int)$me['id'] === $id && $isActive === 0) {
            json_response(['error' => 'Нельзя заблокировать самого себя'], 422);
        }
        if (!in_array($role, ['admin', 'manager', 'guard', 'viewer'], true)) {
            $role = $target['role'];
        }

        $allowedServerId = array_key_exists('allowed_server_id', $b)
            ? ($b['allowed_server_id'] !== '' && $b['allowed_server_id'] !== null ? (int)$b['allowed_server_id'] : null)
            : ($target['allowed_server_id'] !== null ? (int)$target['allowed_server_id'] : null);
        if (!Auth::isSuperAdmin($me)) {
            $allowedServerId = (int)$me['allowed_server_id'];
        }

        if ($target['role'] === 'admin' && empty($target['allowed_server_id']) && ($role !== 'admin' || $isActive === 0 || $allowedServerId !== null)) {
            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM app_users WHERE role = 'admin' AND allowed_server_id IS NULL AND is_active = 1 AND id != ?");
            $cntStmt->execute([$id]);
            if ((int)$cntStmt->fetchColumn() === 0) {
                json_response(['error' => 'В системе должен оставаться хотя бы один активный глобальный суперадмин'], 422);
            }
        }

        $pdo->prepare('UPDATE app_users SET username = ?, full_name = ?, role = ?, allowed_server_id = ?, is_active = ? WHERE id = ?')
            ->execute([$username, $fullName, $role, $allowedServerId, $isActive, $id]);

        if (!empty($b['password'])) {
            $pw = (string)$b['password'];
            if (strlen($pw) < 6) {
                json_response(['error' => 'Пароль должен быть не короче 6 символов'], 422);
            }
            $pdo->prepare('UPDATE app_users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($pw, PASSWORD_DEFAULT), $id]);
        }
        Audit::log('user_update', "Обновлён пользователь $username (role=$role, server=" . ($allowedServerId ?? 'ALL') . ')', $me);
        json_response(['ok' => true, 'message' => 'Пользователь обновлён']);
    }

    public static function deleteUser(int $id): void
    {
        $me = Auth::requireUser(['admin']);
        Auth::verifyCsrf();
        if ((int)$me['id'] === $id) {
            json_response(['error' => 'Нельзя удалить текущего пользователя'], 422);
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT username, role, allowed_server_id FROM app_users WHERE id = ?');
        $st->execute([$id]);
        $target = $st->fetch();
        if ($target) {
            if (!Auth::isSuperAdmin($me) && (int)($target['allowed_server_id'] ?? 0) !== (int)$me['allowed_server_id']) {
                json_response(['error' => 'Нет прав на удаление пользователя другого предприятия'], 403);
            }
            $pdo->prepare('DELETE FROM app_users WHERE id = ?')->execute([$id]);
            Audit::log('user_delete', 'Удалён пользователь ' . $target['username'], $me);
        }
        json_response(['ok' => true]);
    }
}
