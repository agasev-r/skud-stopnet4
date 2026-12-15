<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Database;
use App\Services\DemoDataService;

final class SettingsController
{
    public static function meta(): void
    {
        Auth::requireUser();
        $pdo = Database::pdo();
        $scopedSrv = Auth::scopedServerId(null);

        if ($scopedSrv !== null) {
            $srvSt = $pdo->prepare('SELECT id, name, code, host, port, default_schedule_id, sync_enabled, last_sync_at, last_sync_status, last_sync_message FROM stopnet_servers WHERE id = ? ORDER BY id');
            $srvSt->execute([$scopedSrv]);
            $servers = $srvSt->fetchAll();

            $brSt = $pdo->prepare('SELECT b.*, s.name AS server_name FROM branches b LEFT JOIN stopnet_servers s ON s.id = b.server_id WHERE b.server_id = ? ORDER BY b.sort_order ASC, b.name ASC');
            $brSt->execute([$scopedSrv]);
            $branches = $brSt->fetchAll();

            $apSt = $pdo->prepare('SELECT ap.*, b.name AS branch_name FROM server_access_points ap LEFT JOIN branches b ON b.id = ap.branch_id WHERE ap.server_id = ? ORDER BY ap.is_kpp DESC, ap.point_name ASC');
            $apSt->execute([$scopedSrv]);
            $accessPoints = $apSt->fetchAll();

            $depSt = $pdo->prepare('SELECT d.*, s.name AS server_name, b.name AS branch_name FROM departments d LEFT JOIN stopnet_servers s ON s.id = d.server_id LEFT JOIN branches b ON b.id = d.branch_id WHERE d.server_id = ? ORDER BY d.name');
            $depSt->execute([$scopedSrv]);
            $departments = $depSt->fetchAll();

            $demoSt = $pdo->prepare('SELECT COUNT(*) FROM employees WHERE is_demo = 1 AND server_id = ?');
            $demoSt->execute([$scopedSrv]);
            $demoCount = (int)$demoSt->fetchColumn();

            $pnSt = $pdo->prepare("SELECT COUNT(*) FROM employee_notes n JOIN employees e ON e.id = n.employee_id WHERE n.status = 'pending' AND e.server_id = ?");
            $pnSt->execute([$scopedSrv]);
            $pendingNotesCount = (int)$pnSt->fetchColumn();
        } else {
            $servers = $pdo->query('SELECT id, name, code, host, port, default_schedule_id, sync_enabled, last_sync_at, last_sync_status, last_sync_message FROM stopnet_servers ORDER BY id')->fetchAll();
            $branches = $pdo->query('SELECT b.*, s.name AS server_name FROM branches b LEFT JOIN stopnet_servers s ON s.id = b.server_id ORDER BY b.server_id ASC, b.sort_order ASC, b.name ASC')->fetchAll();
            $accessPoints = $pdo->query('SELECT ap.*, b.name AS branch_name FROM server_access_points ap LEFT JOIN branches b ON b.id = ap.branch_id ORDER BY ap.server_id ASC, ap.is_kpp DESC, ap.point_name ASC')->fetchAll();
            $departments = $pdo->query('SELECT d.*, s.name AS server_name, b.name AS branch_name FROM departments d LEFT JOIN stopnet_servers s ON s.id = d.server_id LEFT JOIN branches b ON b.id = d.branch_id ORDER BY d.name')->fetchAll();
            $demoCount = (int)$pdo->query('SELECT COUNT(*) FROM employees WHERE is_demo = 1')->fetchColumn();
            $pendingNotesCount = (int)$pdo->query("SELECT COUNT(*) FROM employee_notes WHERE status = 'pending'")->fetchColumn();
        }

        $schedules = $pdo->query('SELECT id, name, type, color, grace_late_minutes, grace_early_minutes, break_minutes FROM schedules ORDER BY id')->fetchAll();

        $settings = [];
        foreach ($pdo->query('SELECT setting_key, setting_value FROM app_settings')->fetchAll() as $row) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }
        $reqSrv = isset($_GET['server_id']) && $_GET['server_id'] !== '' ? (int)$_GET['server_id'] : null;
        $ctxSrv = Auth::scopedServerId($reqSrv);
        $ctxBranch = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;
        $onsiteNowCount = \App\Services\AttendanceCalculator::getOnsiteData($ctxSrv, null, null, 'inside', null, null, $ctxBranch)['kpi']['inside_now'];

        $syncWarnings = [];
        $staleThreshold = time() - 20 * 60;
        foreach ($servers as $srv) {
            if ((int)$srv['sync_enabled'] !== 1) {
                continue;
            }
            if ($srv['last_sync_status'] === 'error') {
                $syncWarnings[] = 'Сервер «' . $srv['name'] . '»: ошибка синхронизации (' . ($srv['last_sync_message'] ?: 'проверьте подключение') . ')';
            } elseif (empty($srv['last_sync_at']) || strtotime((string)$srv['last_sync_at']) < $staleThreshold) {
                $syncWarnings[] = 'Сервер «' . $srv['name'] . '»: давно не обновлялся (последняя синхр.: ' . ($srv['last_sync_at'] ?: 'никогда') . ')';
            }
        }

        json_response([
            'servers' => $servers,
            'branches' => $branches,
            'access_points' => $accessPoints,
            'departments' => $departments,
            'schedules' => $schedules,
            'settings' => $settings,
            'has_demo_data' => $demoCount > 0,
            'demo_employees_count' => $demoCount,
            'pending_notes_count' => $pendingNotesCount,
            'onsite_now_count' => $onsiteNowCount,
            'sync_warnings' => $syncWarnings,
            'db_driver' => Database::driver(),
        ]);
    }

    public static function get(): void
    {
        Auth::requireUser();
        $settings = [];
        foreach (Database::pdo()->query('SELECT setting_key, setting_value FROM app_settings')->fetchAll() as $row) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }
        json_response(['settings' => $settings]);
    }

    public static function save(): void
    {
        Auth::requireUser(['admin']);
        Auth::verifyCsrf();
        $b = read_json_body();
        $pdo = Database::pdo();
        $now = Database::now();
        $find = $pdo->prepare('SELECT setting_key FROM app_settings WHERE setting_key = ?');
        $ins = $pdo->prepare('INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)');
        $upd = $pdo->prepare('UPDATE app_settings SET setting_value = ?, updated_at = ? WHERE setting_key = ?');

        foreach ($b as $k => $v) {
            if (!is_string($k) || $k === '') {
                continue;
            }
            $val = (string)$v;
            $find->execute([$k]);
            if ($find->fetch()) {
                $upd->execute([$val, $now, $k]);
            } else {
                $ins->execute([$k, $val, $now]);
            }
        }
        json_response(['ok' => true]);
    }

    public static function updateDepartmentSchedule(int $id): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        $b = read_json_body();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM departments WHERE id = ?');
        $st->execute([$id]);
        $dept = $st->fetch();
        if (!$dept) {
            json_response(['error' => 'Подразделение не найдено'], 404);
        }
        Auth::assertServerAccess((int)$dept['server_id']);

        $schedId = array_key_exists('default_schedule_id', $b)
            ? (!empty($b['default_schedule_id']) ? (int)$b['default_schedule_id'] : null)
            : ($dept['default_schedule_id'] !== null ? (int)$dept['default_schedule_id'] : null);
        $branchId = array_key_exists('branch_id', $b)
            ? (!empty($b['branch_id']) ? (int)$b['branch_id'] : null)
            : ($dept['branch_id'] !== null ? (int)$dept['branch_id'] : null);

        $pdo->prepare('UPDATE departments SET default_schedule_id = ?, branch_id = ? WHERE id = ?')->execute([$schedId, $branchId, $id]);
        json_response(['ok' => true]);
    }

    public static function seedDemo(): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        $res = DemoDataService::seed(45);
        json_response($res);
    }

    public static function clearDemo(): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        $res = DemoDataService::clear();
        json_response($res);
    }

    public static function auditLogs(): void
    {
        Auth::requireUser(['admin']);
        $rows = Database::pdo()->query('SELECT * FROM audit_logs ORDER BY id DESC LIMIT 80')->fetchAll();
        json_response(['logs' => $rows]);
    }
}
