<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Audit;
use App\Auth;
use App\Crypto;
use App\Database;
use App\Services\StopNetClient;
use App\Services\SyncService;
use Throwable;

final class ServerController
{
    public static function index(): void
    {
        Auth::requireUser();
        $scopedSrv = Auth::scopedServerId(null);
        $sql = 'SELECT s.*, sc.name AS default_schedule_name
                FROM stopnet_servers s
                LEFT JOIN schedules sc ON sc.id = s.default_schedule_id';
        $params = [];
        if ($scopedSrv !== null) {
            $sql .= ' WHERE s.id = ?';
            $params[] = $scopedSrv;
        }
        $sql .= ' ORDER BY s.id';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll();
        $pdo = Database::pdo();
        $branchesBySrv = [];
        foreach ($pdo->query('SELECT b.*, sc.name AS default_schedule_name FROM branches b LEFT JOIN schedules sc ON sc.id = b.default_schedule_id ORDER BY b.sort_order ASC, b.name ASC')->fetchAll() as $b) {
            $branchesBySrv[(int)$b['server_id']][] = $b;
        }
        $apBySrv = [];
        foreach ($pdo->query('SELECT ap.*, b.name AS branch_name FROM server_access_points ap LEFT JOIN branches b ON b.id = ap.branch_id ORDER BY ap.is_kpp DESC, ap.point_name ASC')->fetchAll() as $ap) {
            $apBySrv[(int)$ap['server_id']][] = $ap;
        }
        foreach ($rows as &$r) {
            $sid = (int)$r['id'];
            $r['has_password'] = !empty($r['password_enc']);
            unset($r['password_enc']);
            $r['branches'] = $branchesBySrv[$sid] ?? [];
            $aps = $apBySrv[$sid] ?? [];
            $r['access_points'] = $aps;
            $kppNames = [];
            $ignoredNames = [];
            foreach ($aps as $ap) {
                $lbl = !empty($ap['display_label']) ? (string)$ap['display_label'] : (string)$ap['point_name'];
                if (!empty($ap['is_kpp'])) {
                    $kppNames[] = $lbl;
                } else {
                    $ignoredNames[] = $lbl;
                }
            }
            $r['kpp_points'] = $kppNames;
            $r['ignored_points'] = $ignoredNames;
        }
        json_response(['servers' => $rows]);
    }

    public static function create(): void
    {
        $me = Auth::requireUser(['admin']);
        if (!Auth::isSuperAdmin($me)) {
            json_response(['error' => 'Добавлять новые серверы STOP-Net может только глобальный администратор'], 403);
        }
        Auth::verifyCsrf();
        $b = read_json_body();
        $name = trim((string)($b['name'] ?? ''));
        $host = trim((string)($b['host'] ?? ''));
        if ($name === '' || $host === '') {
            json_response(['error' => 'Укажите название и IP/адрес сервера STOP-Net'], 422);
        }
        $code = trim((string)($b['code'] ?? ''));
        if ($code === '') {
            $code = 'srv_' . substr(sha1($name . $host . microtime(true)), 0, 8);
        }
        $passEnc = !empty($b['password']) ? Crypto::encrypt((string)$b['password']) : '';
        $now = Database::now();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO stopnet_servers (name, code, host, port, instance_name, database_name, db_driver, username, password_enc, default_schedule_id, employees_query, events_query, entry_keywords, exit_keywords, sync_enabled, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $name,
            $code,
            $host,
            (int)($b['port'] ?? 1433),
            trim((string)($b['instance_name'] ?? '')),
            trim((string)($b['database_name'] ?? 'StopNet4')),
            trim((string)($b['db_driver'] ?? 'auto')),
            trim((string)($b['username'] ?? '')),
            $passEnc,
            !empty($b['default_schedule_id']) ? (int)$b['default_schedule_id'] : null,
            (string)($b['employees_query'] ?? ''),
            (string)($b['events_query'] ?? ''),
            trim((string)($b['entry_keywords'] ?? 'вход,in,enter,приход,1')),
            trim((string)($b['exit_keywords'] ?? 'выход,out,exit,уход,2')),
            !empty($b['sync_enabled']) ? 1 : 0,
            $now,
            $now,
        ]);
        json_response(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
    }

    public static function update(int $id): void
    {
        Auth::requireUser(['admin']);
        Auth::verifyCsrf();
        Auth::assertServerAccess($id);
        $b = read_json_body();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM stopnet_servers WHERE id = ?');
        $st->execute([$id]);
        $srv = $st->fetch();
        if (!$srv) {
            json_response(['error' => 'Сервер не найден'], 404);
        }

        if (!empty($b['employees_query'])) {
            try {
                StopNetClient::assertReadOnlyQuery((string)$b['employees_query']);
            } catch (Throwable $e) {
                json_response(['error' => 'SQL сотрудников: ' . $e->getMessage()], 422);
            }
        }
        if (!empty($b['events_query'])) {
            try {
                StopNetClient::assertReadOnlyQuery((string)$b['events_query']);
            } catch (Throwable $e) {
                json_response(['error' => 'SQL событий: ' . $e->getMessage()], 422);
            }
        }

        $passEnc = $srv['password_enc'];
        if (array_key_exists('password', $b) && (string)$b['password'] !== '') {
            $passEnc = Crypto::encrypt((string)$b['password']);
        }

        $pdo->prepare(
            'UPDATE stopnet_servers
             SET name = ?, host = ?, port = ?, instance_name = ?, database_name = ?, db_driver = ?,
                 username = ?, password_enc = ?, default_schedule_id = ?, employees_query = ?, events_query = ?,
                 entry_keywords = ?, exit_keywords = ?, sync_enabled = ?, updated_at = ?
             WHERE id = ?'
        )->execute([
            trim((string)($b['name'] ?? $srv['name'])),
            trim((string)($b['host'] ?? $srv['host'])),
            (int)($b['port'] ?? $srv['port']),
            trim((string)($b['instance_name'] ?? $srv['instance_name'])),
            trim((string)($b['database_name'] ?? $srv['database_name'])),
            trim((string)($b['db_driver'] ?? $srv['db_driver'])),
            trim((string)($b['username'] ?? $srv['username'])),
            $passEnc,
            array_key_exists('default_schedule_id', $b) ? ($b['default_schedule_id'] ? (int)$b['default_schedule_id'] : null) : $srv['default_schedule_id'],
            array_key_exists('employees_query', $b) ? (string)$b['employees_query'] : $srv['employees_query'],
            array_key_exists('events_query', $b) ? (string)$b['events_query'] : $srv['events_query'],
            trim((string)($b['entry_keywords'] ?? $srv['entry_keywords'])),
            trim((string)($b['exit_keywords'] ?? $srv['exit_keywords'])),
            array_key_exists('sync_enabled', $b) ? (!empty($b['sync_enabled']) ? 1 : 0) : (int)$srv['sync_enabled'],
            Database::now(),
            $id,
        ]);

        json_response(['ok' => true]);
    }

    public static function delete(int $id): void
    {
        $me = Auth::requireUser(['admin']);
        if (!Auth::isSuperAdmin($me)) {
            json_response(['error' => 'Удалять серверы может только глобальный администратор'], 403);
        }
        Auth::verifyCsrf();
        Database::pdo()->prepare('DELETE FROM stopnet_servers WHERE id = ?')->execute([$id]);
        Audit::log('server_delete', "Удалён сервер #$id");
        json_response(['ok' => true]);
    }

    public static function test(int $id): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        Auth::assertServerAccess($id);
        $b = read_json_body();
        $st = Database::pdo()->prepare('SELECT * FROM stopnet_servers WHERE id = ?');
        $st->execute([$id]);
        $srv = $st->fetch();
        if (!$srv) {
            json_response(['error' => 'Сервер не найден'], 404);
        }
        $overrideUser = isset($b['username']) && trim((string)$b['username']) !== '' ? trim((string)$b['username']) : null;
        $overridePass = isset($b['password']) && (string)$b['password'] !== '' ? (string)$b['password'] : null;

        try {
            $res = StopNetClient::testAndInspect($srv, $overrideUser, $overridePass);
            json_response($res);
        } catch (Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 400);
        }
    }

    public static function previewQuery(int $id): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        Auth::assertServerAccess($id);
        $b = read_json_body();
        $sql = (string)($b['sql'] ?? '');
        $st = Database::pdo()->prepare('SELECT * FROM stopnet_servers WHERE id = ?');
        $st->execute([$id]);
        $srv = $st->fetch();
        if (!$srv) {
            json_response(['error' => 'Сервер не найден'], 404);
        }
        $overrideUser = isset($b['username']) && trim((string)$b['username']) !== '' ? trim((string)$b['username']) : null;
        $overridePass = isset($b['password']) && (string)$b['password'] !== '' ? (string)$b['password'] : null;

        try {
            $res = StopNetClient::previewQuery($srv, $sql, 10, $overrideUser, $overridePass);
            json_response($res);
        } catch (Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 400);
        }
    }

    public static function sync(int $id): void
    {
        Auth::requireUser(['admin', 'manager', 'guard']);
        Auth::verifyCsrf();
        Auth::assertServerAccess($id);
        $b = read_json_body();
        $days = max(1, min(365, (int)($b['days'] ?? 7)));
        $res = SyncService::syncServer($id, $days);
        json_response($res, $res['ok'] ? 200 : 400);
    }

    public static function syncAll(): void
    {
        Auth::requireUser(['admin', 'manager', 'guard']);
        Auth::verifyCsrf();
        $b = read_json_body();
        $days = max(1, min(365, (int)($b['days'] ?? 7)));
        $scopedSrv = Auth::scopedServerId(null);
        $results = SyncService::syncAll($days, $scopedSrv);
        json_response([
            'ok' => true,
            'results' => $results,
            'enabled_count' => count($results),
        ]);
    }

    public static function structure(int $id): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::assertServerAccess($id);
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id, name, code, host, port FROM stopnet_servers WHERE id = ?');
        $st->execute([$id]);
        $srv = $st->fetch();
        if (!$srv) {
            json_response(['error' => 'Сервер не найден'], 404);
        }

        SyncService::discoverAccessPoints($id, $pdo);

        $brSt = $pdo->prepare(
            'SELECT b.*, sc.name AS default_schedule_name
             FROM branches b
             LEFT JOIN schedules sc ON sc.id = b.default_schedule_id
             WHERE b.server_id = ?
             ORDER BY b.sort_order ASC, b.name ASC'
        );
        $brSt->execute([$id]);
        $branches = $brSt->fetchAll();

        $apSt = $pdo->prepare(
            'SELECT ap.*, b.name AS branch_name,
                    (SELECT COUNT(*) FROM raw_events re WHERE re.server_id = ap.server_id AND re.access_point = ap.point_name) AS pass_count,
                    (SELECT MAX(re.event_time) FROM raw_events re WHERE re.server_id = ap.server_id AND re.access_point = ap.point_name) AS last_pass_at
             FROM server_access_points ap
             LEFT JOIN branches b ON b.id = ap.branch_id
             WHERE ap.server_id = ?
             ORDER BY ap.is_kpp DESC, ap.point_name ASC'
        );
        $apSt->execute([$id]);
        $accessPoints = $apSt->fetchAll();

        $depSt = $pdo->prepare(
            'SELECT d.*, b.name AS branch_name
             FROM departments d
             LEFT JOIN branches b ON b.id = d.branch_id
             WHERE d.server_id = ?
             ORDER BY d.name ASC'
        );
        $depSt->execute([$id]);
        $departments = $depSt->fetchAll();

        json_response([
            'server' => $srv,
            'branches' => $branches,
            'access_points' => $accessPoints,
            'departments' => $departments,
        ]);
    }

    public static function createBranch(int $serverId): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        Auth::assertServerAccess($serverId);
        $b = read_json_body();
        $name = trim((string)($b['name'] ?? ''));
        if ($name === '') {
            json_response(['error' => 'Укажите название филиала или группы'], 422);
        }
        $color = trim((string)($b['color'] ?? '#0d9488')) ?: '#0d9488';
        $schedId = !empty($b['default_schedule_id']) ? (int)$b['default_schedule_id'] : null;
        $sortOrder = (int)($b['sort_order'] ?? 0);
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO branches (server_id, name, color, default_schedule_id, sort_order, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$serverId, $name, $color, $schedId, $sortOrder, Database::now()]);
        $newId = (int)$pdo->lastInsertId();
        Audit::log('branch_create', "Создан филиал «$name» (#$newId) на сервере #$serverId");
        json_response(['ok' => true, 'id' => $newId]);
    }

    public static function updateBranch(int $branchId): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM branches WHERE id = ?');
        $st->execute([$branchId]);
        $br = $st->fetch();
        if (!$br) {
            json_response(['error' => 'Филиал не найден'], 404);
        }
        Auth::assertServerAccess((int)$br['server_id']);
        $b = read_json_body();
        $name = array_key_exists('name', $b) ? trim((string)$b['name']) : (string)$br['name'];
        if ($name === '') {
            json_response(['error' => 'Название филиала не может быть пустым'], 422);
        }
        $color = array_key_exists('color', $b) ? (trim((string)$b['color']) ?: '#0d9488') : (string)$br['color'];
        $schedId = array_key_exists('default_schedule_id', $b)
            ? ($b['default_schedule_id'] ? (int)$b['default_schedule_id'] : null)
            : ($br['default_schedule_id'] !== null ? (int)$br['default_schedule_id'] : null);
        $sortOrder = array_key_exists('sort_order', $b) ? (int)$b['sort_order'] : (int)$br['sort_order'];

        $pdo->prepare('UPDATE branches SET name = ?, color = ?, default_schedule_id = ?, sort_order = ? WHERE id = ?')
            ->execute([$name, $color, $schedId, $sortOrder, $branchId]);
        json_response(['ok' => true]);
    }

    public static function deleteBranch(int $branchId): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM branches WHERE id = ?');
        $st->execute([$branchId]);
        $br = $st->fetch();
        if (!$br) {
            json_response(['error' => 'Филиал не найден'], 404);
        }
        Auth::assertServerAccess((int)$br['server_id']);
        // Clear FKs explicitly for SQLite environments where ON DELETE SET NULL might vary
        $pdo->prepare('UPDATE server_access_points SET branch_id = NULL WHERE branch_id = ?')->execute([$branchId]);
        $pdo->prepare('UPDATE departments SET branch_id = NULL WHERE branch_id = ?')->execute([$branchId]);
        $pdo->prepare('UPDATE employees SET branch_id = NULL WHERE branch_id = ?')->execute([$branchId]);
        $pdo->prepare('DELETE FROM branches WHERE id = ?')->execute([$branchId]);
        Audit::log('branch_delete', "Удалён филиал «{$br['name']}» (#$branchId)");
        json_response(['ok' => true]);
    }

    public static function saveAccessPoints(int $serverId): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        Auth::assertServerAccess($serverId);
        $b = read_json_body();
        $pdo = Database::pdo();

        $points = $b['points'] ?? [];
        if (is_array($points)) {
            $upd = $pdo->prepare('UPDATE server_access_points SET is_kpp = ?, branch_id = ?, display_label = ? WHERE id = ? AND server_id = ?');
            foreach ($points as $pt) {
                $apId = (int)($pt['id'] ?? 0);
                if ($apId <= 0) {
                    continue;
                }
                $isKpp = !empty($pt['is_kpp']) ? 1 : 0;
                $brId = !empty($pt['branch_id']) ? (int)$pt['branch_id'] : null;
                $lbl = trim((string)($pt['display_label'] ?? ''));
                $upd->execute([$isKpp, $brId, $lbl !== '' ? $lbl : null, $apId, $serverId]);
            }
        }

        $newName = trim((string)($b['new_point_name'] ?? ''));
        if ($newName !== '') {
            $newIsKpp = array_key_exists('new_is_kpp', $b) ? (!empty($b['new_is_kpp']) ? 1 : 0) : 1;
            $newBrId = !empty($b['new_branch_id']) ? (int)$b['new_branch_id'] : null;
            $newLbl = trim((string)($b['new_display_label'] ?? ''));
            $insSql = Database::isMysql()
                ? 'INSERT IGNORE INTO server_access_points (server_id, point_name, display_label, branch_id, is_kpp, created_at) VALUES (?, ?, ?, ?, ?, ?)'
                : 'INSERT OR IGNORE INTO server_access_points (server_id, point_name, display_label, branch_id, is_kpp, created_at) VALUES (?, ?, ?, ?, ?, ?)';
            $pdo->prepare($insSql)->execute([$serverId, $newName, $newLbl !== '' ? $newLbl : null, $newBrId, $newIsKpp, Database::now()]);
        }

        Audit::log('access_points_update', "Обновлены проходные (КПП) и привязка к филиалам сервера #$serverId");
        json_response(['ok' => true]);
    }
}
