<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Audit;
use App\Auth;
use App\Database;

final class OverrideController
{
    public static function index(): void
    {
        Auth::requireUser();
        $from = trim((string)($_GET['from'] ?? date('Y-m-01')));
        $to = trim((string)($_GET['to'] ?? date('Y-m-t')));
        $empId = isset($_GET['employee_id']) && $_GET['employee_id'] !== '' ? (int)$_GET['employee_id'] : null;
        $reqSrv = isset($_GET['server_id']) && $_GET['server_id'] !== '' ? (int)$_GET['server_id'] : null;
        $scopedSrv = Auth::scopedServerId($reqSrv);
        $branchId = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;

        $sql = 'SELECT o.*, e.full_name, e.department_name, s.name AS server_name, b.name AS branch_name
                FROM employee_day_overrides o
                JOIN employees e ON e.id = o.employee_id
                LEFT JOIN departments d ON d.id = e.department_id
                LEFT JOIN branches b ON b.id = COALESCE(e.branch_id, d.branch_id)
                LEFT JOIN stopnet_servers s ON s.id = e.server_id
                WHERE o.work_date >= ? AND o.work_date <= ?';
        $params = [$from, $to];
        if ($scopedSrv !== null) {
            $sql .= ' AND e.server_id = ?';
            $params[] = $scopedSrv;
        }
        if ($branchId !== null && $branchId > 0) {
            $sql .= ' AND COALESCE(e.branch_id, d.branch_id) = ?';
            $params[] = $branchId;
        }
        if ($empId !== null && $empId > 0) {
            $sql .= ' AND o.employee_id = ?';
            $params[] = $empId;
        }
        $sql .= ' ORDER BY o.work_date DESC, e.full_name ASC';
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        json_response(['overrides' => $stmt->fetchAll()]);
    }

    public static function save(): void
    {
        $user = Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        $b = read_json_body();

        $empId = (int)($b['employee_id'] ?? 0);
        $type = trim((string)($b['override_type'] ?? ''));
        $dateFrom = trim((string)($b['date_from'] ?? $b['work_date'] ?? ''));
        $dateTo = trim((string)($b['date_to'] ?? $dateFrom));

        $allowed = ['vacation', 'sick', 'business_trip', 'day_off', 'custom_shift', 'manual_attendance', 'excused_late'];
        if ($empId <= 0 || !in_array($type, $allowed, true) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            json_response(['error' => 'Укажите сотрудника, тип исключения и дату'], 422);
        }
        Auth::assertEmployeeAccess($empId);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) || $dateTo < $dateFrom) {
            $dateTo = $dateFrom;
        }

        $startTs = strtotime($dateFrom);
        $endTs = strtotime($dateTo);
        if (($endTs - $startTs) / 86400 > 90) {
            json_response(['error' => 'Период за один раз не может превышать 90 дней'], 422);
        }

        $customStart = !empty($b['custom_start']) ? trim((string)$b['custom_start']) : null;
        $customEnd = !empty($b['custom_end']) ? trim((string)$b['custom_end']) : null;
        $customBreak = isset($b['custom_break_min']) && $b['custom_break_min'] !== '' ? (int)$b['custom_break_min'] : null;
        $overnight = !empty($b['overnight']) ? 1 : 0;
        if ($type === 'custom_shift' && $customStart !== null && $customEnd !== null && $customEnd <= $customStart) {
            $overnight = 1;
        }
        $manualIn = !empty($b['manual_first_in']) ? trim((string)$b['manual_first_in']) : null;
        $manualOut = !empty($b['manual_last_out']) ? trim((string)$b['manual_last_out']) : null;
        $comment = trim((string)($b['comment'] ?? ''));

        $pdo = Database::pdo();
        $now = Database::now();
        $find = $pdo->prepare('SELECT id FROM employee_day_overrides WHERE employee_id = ? AND work_date = ?');
        $ins = $pdo->prepare(
            'INSERT INTO employee_day_overrides (employee_id, work_date, override_type, custom_start, custom_end, custom_break_min, overnight, manual_first_in, manual_last_out, comment, created_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $upd = $pdo->prepare(
            'UPDATE employee_day_overrides SET override_type = ?, custom_start = ?, custom_end = ?, custom_break_min = ?, overnight = ?, manual_first_in = ?, manual_last_out = ?, comment = ?, updated_at = ? WHERE id = ?'
        );

        $pdo->beginTransaction();
        $count = 0;
        for ($ts = $startTs; $ts <= $endTs; $ts += 86400) {
            $wd = date('Y-m-d', $ts);
            $find->execute([$empId, $wd]);
            if ($row = $find->fetch()) {
                $upd->execute([$type, $customStart, $customEnd, $customBreak, $overnight, $manualIn, $manualOut, $comment, $now, (int)$row['id']]);
            } else {
                $ins->execute([$empId, $wd, $type, $customStart, $customEnd, $customBreak, $overnight, $manualIn, $manualOut, $comment, (int)$user['id'], $now, $now]);
            }
            $count++;
        }
        $pdo->commit();
        Audit::log('override_save', "Исключение $type для emp#$empId ($dateFrom..$dateTo)");

        json_response(['ok' => true, 'days_saved' => $count]);
    }

    public static function delete(int $id): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        $st = Database::pdo()->prepare('SELECT employee_id, work_date, override_type FROM employee_day_overrides WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        if ($row) {
            Auth::assertEmployeeAccess((int)$row['employee_id']);
            Database::pdo()->prepare('DELETE FROM employee_day_overrides WHERE id = ?')->execute([$id]);
            Audit::log('override_delete', "Удалено исключение {$row['override_type']} для emp#{$row['employee_id']} ({$row['work_date']})");
        }
        json_response(['ok' => true]);
    }
}
