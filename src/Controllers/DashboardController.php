<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Audit;
use App\Auth;
use App\Database;
use App\Services\AttendanceCalculator;

final class DashboardController
{
    public static function index(): void
    {
        Auth::requireUser();
        $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d');
        }
        $reqSrv = isset($_GET['server_id']) && $_GET['server_id'] !== '' ? (int)$_GET['server_id'] : null;
        $serverId = Auth::scopedServerId($reqSrv);
        $deptId = isset($_GET['department_id']) && $_GET['department_id'] !== '' ? (int)$_GET['department_id'] : null;
        $branchId = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;

        $data = AttendanceCalculator::getDashboardData($date, $serverId, $deptId, 14, $branchId);
        json_response($data);
    }

    public static function employeeDayPasses(): void
    {
        Auth::requireUser();
        $employeeId = (int)($_GET['employee_id'] ?? 0);
        $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
        if ($employeeId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            json_response(['error' => 'Некорректные параметры employee_id или date'], 422);
        }
        Auth::assertEmployeeAccess($employeeId);
        $res = AttendanceCalculator::getEmployeeDayPasses($employeeId, $date);
        if (isset($res['error'])) {
            json_response($res, 404);
        }
        json_response($res);
    }

    public static function onsite(): void
    {
        Auth::requireUser();
        $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d');
        }
        $asOf = trim((string)($_GET['as_of'] ?? ''));
        if (!preg_match('/^\d{2}:\d{2}$/', $asOf)) {
            $asOf = null;
        }
        $mode = trim((string)($_GET['mode'] ?? 'inside'));
        if (!in_array($mode, ['inside', 'canteen', 'passed_today', 'exited', 'late_today', 'early_leave', 'violations'], true)) {
            $mode = 'inside';
        }
        $reqSrv = isset($_GET['server_id']) && $_GET['server_id'] !== '' ? (int)$_GET['server_id'] : null;
        $serverId = Auth::scopedServerId($reqSrv);
        $deptId = isset($_GET['department_id']) && $_GET['department_id'] !== '' ? (int)$_GET['department_id'] : null;
        $branchId = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;
        $search = $_GET['search'] ?? null;

        $data = AttendanceCalculator::getOnsiteData($serverId, $deptId, $search, $mode, $date, $asOf, $branchId);
        json_response($data);
    }

    public static function toggleCanteen(): void
    {
        $user = Auth::requireUser(['admin', 'manager', 'guard']);
        Auth::verifyCsrf();
        $b = read_json_body();

        $employeeId = (int)($b['employee_id'] ?? 0);
        $date = trim((string)($b['work_date'] ?? date('Y-m-d')));
        if ($employeeId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            json_response(['error' => 'Укажите корректные employee_id и work_date'], 422);
        }
        Auth::assertEmployeeAccess($employeeId);

        $pdo = Database::pdo();
        $empStmt = $pdo->prepare('SELECT id, full_name, server_id FROM employees WHERE id = ? LIMIT 1');
        $empStmt->execute([$employeeId]);
        $emp = $empStmt->fetch();
        if (!$emp) {
            json_response(['error' => 'Сотрудник не найден'], 404);
        }

        $include = !empty($b['include']) ? 1 : 0;
        $comment = isset($b['comment']) ? trim((string)$b['comment']) : null;
        $now = Database::now();
        $srvId = (int)$emp['server_id'];

        $exStmt = $pdo->prepare('SELECT id FROM canteen_overrides WHERE work_date = ? AND employee_id = ? LIMIT 1');
        $exStmt->execute([$date, $employeeId]);
        $existingId = $exStmt->fetchColumn();

        if ($existingId) {
            $pdo->prepare('UPDATE canteen_overrides SET server_id = ?, include_in_canteen = ?, comment = COALESCE(?, comment), created_by = ?, updated_at = ? WHERE id = ?')
                ->execute([$srvId, $include, $comment !== '' ? $comment : null, (int)$user['id'], $now, (int)$existingId]);
        } else {
            $pdo->prepare('INSERT INTO canteen_overrides (server_id, work_date, employee_id, include_in_canteen, manual_name, manual_department, comment, created_by, updated_at) VALUES (?, ?, ?, ?, NULL, NULL, ?, ?, ?)')
                ->execute([$srvId, $date, $employeeId, $include, $comment !== '' ? $comment : null, (int)$user['id'], $now]);
        }

        Audit::log('canteen_toggle', "{$emp['full_name']} ({$date}): " . ($include ? 'включён' : 'исключён'));
        json_response(['ok' => true, 'include' => $include === 1]);
    }

    public static function addManualCanteen(): void
    {
        $user = Auth::requireUser(['admin', 'manager', 'guard']);
        Auth::verifyCsrf();
        $b = read_json_body();

        $date = trim((string)($b['work_date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            json_response(['error' => 'Укажите корректную дату (YYYY-MM-DD)'], 422);
        }

        $pdo = Database::pdo();
        $now = Database::now();
        $employeeId = isset($b['employee_id']) && $b['employee_id'] !== '' ? (int)$b['employee_id'] : null;
        $comment = trim((string)($b['comment'] ?? ''));

        if ($employeeId !== null && $employeeId > 0) {
            Auth::assertEmployeeAccess($employeeId);
            $empStmt = $pdo->prepare('SELECT id, full_name, server_id FROM employees WHERE id = ? LIMIT 1');
            $empStmt->execute([$employeeId]);
            $emp = $empStmt->fetch();
            if (!$emp) {
                json_response(['error' => 'Сотрудник не найден'], 404);
            }
            $srvId = (int)$emp['server_id'];

            $exStmt = $pdo->prepare('SELECT id FROM canteen_overrides WHERE work_date = ? AND employee_id = ? LIMIT 1');
            $exStmt->execute([$date, $employeeId]);
            $existingId = $exStmt->fetchColumn();
            if ($existingId) {
                $pdo->prepare('UPDATE canteen_overrides SET server_id = ?, include_in_canteen = 1, comment = ?, created_by = ?, updated_at = ? WHERE id = ?')
                    ->execute([$srvId, $comment !== '' ? $comment : null, (int)$user['id'], $now, (int)$existingId]);
                $id = (int)$existingId;
            } else {
                $pdo->prepare('INSERT INTO canteen_overrides (server_id, work_date, employee_id, include_in_canteen, manual_name, manual_department, comment, created_by, updated_at) VALUES (?, ?, ?, 1, NULL, NULL, ?, ?, ?)')
                    ->execute([$srvId, $date, $employeeId, $comment !== '' ? $comment : null, (int)$user['id'], $now]);
                $id = (int)$pdo->lastInsertId();
            }

            Audit::log('canteen_add_manual', "Сотрудник {$emp['full_name']} ({$date}) добавлен в столовую");
            json_response(['ok' => true, 'id' => $id]);
        }

        $manualName = trim((string)($b['manual_name'] ?? ''));
        $manualDept = trim((string)($b['manual_department'] ?? ''));
        if ($manualName === '') {
            json_response(['error' => 'Выберите сотрудника или введите ФИО гостя/водителя'], 422);
        }

        $reqSrv = isset($b['server_id']) && $b['server_id'] !== '' ? (int)$b['server_id'] : null;
        $srvId = Auth::scopedServerId($reqSrv);
        if ($srvId !== null && $srvId > 0) {
            Auth::assertServerAccess($srvId);
        }

        $pdo->prepare('INSERT INTO canteen_overrides (server_id, work_date, employee_id, include_in_canteen, manual_name, manual_department, comment, created_by, updated_at) VALUES (?, ?, NULL, 1, ?, ?, ?, ?, ?)')
            ->execute([$srvId, $date, $manualName, $manualDept !== '' ? $manualDept : 'Вне штата / Гости', $comment !== '' ? $comment : null, (int)$user['id'], $now]);
        $id = (int)$pdo->lastInsertId();

        Audit::log('canteen_add_manual', "Гость {$manualName} ({$date}) добавлен в столовую");
        json_response(['ok' => true, 'id' => $id]);
    }

    public static function deleteManualCanteen(int $id): void
    {
        Auth::requireUser(['admin', 'manager', 'guard']);
        Auth::verifyCsrf();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM canteen_overrides WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            json_response(['error' => 'Запись не найдена'], 404);
        }
        if (!empty($row['employee_id'])) {
            Auth::assertEmployeeAccess((int)$row['employee_id']);
        } elseif (!empty($row['server_id'])) {
            Auth::assertServerAccess((int)$row['server_id']);
        }

        $pdo->prepare('DELETE FROM canteen_overrides WHERE id = ?')->execute([$id]);
        $label = $row['manual_name'] ?: ('employee_id=' . $row['employee_id']);
        Audit::log('canteen_delete_manual', "Удалена запись столовой #{$id} ({$label})");
        json_response(['ok' => true]);
    }
}
