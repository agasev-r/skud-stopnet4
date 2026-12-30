<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Audit;
use App\Auth;
use App\Database;
use App\Services\AttendanceCalculator;

final class EmployeeController
{
    public static function index(): void
    {
        Auth::requireUser();
        $pdo = Database::pdo();
        $reqSrv = isset($_GET['server_id']) && $_GET['server_id'] !== '' ? (int)$_GET['server_id'] : null;
        $serverId = Auth::scopedServerId($reqSrv);
        $deptId = isset($_GET['department_id']) && $_GET['department_id'] !== '' ? (int)$_GET['department_id'] : null;
        $branchId = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;
        $search = trim((string)($_GET['search'] ?? ''));

        $sql = 'SELECT e.*, s.name AS server_name, sc.name AS schedule_name, sc.color AS schedule_color,
                       d.default_schedule_id AS dept_schedule_id, s.default_schedule_id AS server_schedule_id,
                       d.branch_id AS dept_branch_id,
                       COALESCE(e.branch_id, d.branch_id) AS effective_branch_id,
                       b.name AS branch_name
                FROM employees e
                LEFT JOIN stopnet_servers s ON s.id = e.server_id
                LEFT JOIN departments d ON d.id = e.department_id
                LEFT JOIN branches b ON b.id = COALESCE(e.branch_id, d.branch_id)
                LEFT JOIN schedules sc ON sc.id = COALESCE(e.schedule_id, d.default_schedule_id, b.default_schedule_id, s.default_schedule_id)
                WHERE e.is_active = 1';
        $params = [];
        if ($serverId !== null && $serverId > 0) {
            $sql .= ' AND e.server_id = ?';
            $params[] = $serverId;
        }
        if ($deptId !== null && $deptId > 0) {
            $sql .= ' AND e.department_id = ?';
            $params[] = $deptId;
        }
        if ($branchId !== null && $branchId > 0) {
            $sql .= ' AND COALESCE(e.branch_id, d.branch_id) = ?';
            $params[] = $branchId;
        }
        $sql .= ' ORDER BY e.full_name ASC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        if ($search !== '') {
            $q = str_lower($search);
            $rows = array_values(array_filter($rows, static function ($r) use ($q) {
                $hay = str_lower(($r['full_name'] ?? '') . ' ' . ($r['tab_number'] ?? '') . ' ' . ($r['department_name'] ?? '') . ' ' . ($r['position'] ?? '') . ' ' . ($r['card_number'] ?? ''));
                return str_contains($hay, $q);
            }));
        }

        foreach ($rows as &$r) {
            $custom = !empty($r['custom_schedule_json']) ? (json_decode((string)$r['custom_schedule_json'], true) ?: null) : null;
            $r['custom_schedule'] = $custom;
            $mode = (string)($r['attendance_mode'] ?? 'schedule');
            $r['attendance_mode'] = $mode;
            if ($mode === 'free') {
                $r['schedule_name'] = 'Свободное посещение';
                $r['schedule_color'] = '#0284c7';
            } elseif ($mode === 'auto') {
                $r['schedule_name'] = 'Автоопределение (8ч / 12ч / 24ч)';
                $r['schedule_color'] = '#0891b2';
            } elseif ($mode === 'custom' && $custom && !empty($custom['start']) && !empty($custom['end'])) {
                $r['schedule_name'] = 'Индивидуальный (' . $custom['start'] . '–' . $custom['end'] . ')';
                $r['schedule_color'] = '#0d9488';
            }
        }

        json_response(['employees' => $rows]);
    }

    public static function update(int $id): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        Auth::assertEmployeeAccess($id);
        $b = read_json_body();
        $pdo = Database::pdo();

        $st = $pdo->prepare('SELECT * FROM employees WHERE id = ?');
        $st->execute([$id]);
        $emp = $st->fetch();
        if (!$emp) {
            json_response(['error' => 'Сотрудник не найден'], 404);
        }

        $scheduleId = array_key_exists('schedule_id', $b)
            ? ($b['schedule_id'] === null || $b['schedule_id'] === '' ? null : (int)$b['schedule_id'])
            : ($emp['schedule_id'] !== null ? (int)$emp['schedule_id'] : null);
        $anchor = array_key_exists('cycle_anchor_date', $b)
            ? ($b['cycle_anchor_date'] ?: null)
            : $emp['cycle_anchor_date'];
        $isTracked = array_key_exists('is_tracked', $b) ? ((int)$b['is_tracked'] ? 1 : 0) : (int)$emp['is_tracked'];
        $notes = array_key_exists('notes', $b) ? trim((string)$b['notes']) : (string)($emp['notes'] ?? '');
        $branchId = array_key_exists('branch_id', $b)
            ? ($b['branch_id'] === null || $b['branch_id'] === '' ? null : (int)$b['branch_id'])
            : ($emp['branch_id'] !== null ? (int)$emp['branch_id'] : null);
        $attMode = array_key_exists('attendance_mode', $b) && in_array((string)$b['attendance_mode'], ['schedule', 'auto', 'custom', 'free'], true)
            ? (string)$b['attendance_mode']
            : (string)($emp['attendance_mode'] ?? 'schedule');
        $customJson = $emp['custom_schedule_json'] ?? null;
        if (array_key_exists('custom_schedule', $b)) {
            if (is_array($b['custom_schedule'])) {
                $cs = $b['custom_schedule'];
                $normStart = preg_match('/^\d{1,2}:\d{2}$/', (string)($cs['start'] ?? '')) ? sprintf('%02d:%02d', ...(array_map('intval', explode(':', (string)$cs['start'])))) : '08:30';
                $normEnd = preg_match('/^\d{1,2}:\d{2}$/', (string)($cs['end'] ?? '')) ? sprintf('%02d:%02d', ...(array_map('intval', explode(':', (string)$cs['end'])))) : '17:30';
                $norm = [
                    'start' => $normStart,
                    'end' => $normEnd,
                    'break_start' => preg_match('/^\d{1,2}:\d{2}$/', (string)($cs['break_start'] ?? '')) ? sprintf('%02d:%02d', ...(array_map('intval', explode(':', (string)$cs['break_start'])))) : '',
                    'break_end' => preg_match('/^\d{1,2}:\d{2}$/', (string)($cs['break_end'] ?? '')) ? sprintf('%02d:%02d', ...(array_map('intval', explode(':', (string)$cs['break_end'])))) : '',
                    'break_minutes' => max(0, min(360, (int)($cs['break_minutes'] ?? 0))),
                    'grace_late_minutes' => max(0, min(180, (int)($cs['grace_late_minutes'] ?? 5))),
                    'grace_early_minutes' => max(0, min(180, (int)($cs['grace_early_minutes'] ?? 5))),
                    'overnight' => !empty($cs['overnight']) || ($normEnd <= $normStart),
                    'days' => array_values(array_filter(array_map('intval', (array)($cs['days'] ?? [1, 2, 3, 4, 5])), static fn($d) => $d >= 1 && $d <= 7)),
                ];
                if (isset($cs['auto']) && is_array($cs['auto'])) {
                    $norm['auto'] = AttendanceCalculator::normalizeAutoConfig($cs['auto']);
                }
                $customJson = json_encode($norm, JSON_UNESCAPED_UNICODE);
            } elseif ($b['custom_schedule'] === null) {
                $customJson = null;
            }
        }
        $effectiveFrom = trim((string)($b['effective_from'] ?? ''));

        $pdo->beginTransaction();
        $pdo->prepare('UPDATE employees SET schedule_id = ?, cycle_anchor_date = ?, branch_id = ?, attendance_mode = ?, custom_schedule_json = ?, is_tracked = ?, notes = ?, updated_at = ? WHERE id = ?')
            ->execute([$scheduleId, $anchor, $branchId, $attMode, $customJson, $isTracked, $notes, Database::now(), $id]);

        if ($scheduleId !== null && $effectiveFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveFrom)) {
            self::recordScheduleHistory($id, $scheduleId, $anchor, $effectiveFrom);
        }
        $pdo->commit();
        Audit::log('employee_update', 'Обновлён график сотрудника #' . $id . ' (' . $emp['full_name'] . ')');

        json_response(['ok' => true]);
    }

    public static function bulkSchedule(): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        $b = read_json_body();
        $ids = $b['employee_ids'] ?? [];
        $scheduleId = !empty($b['schedule_id']) ? (int)$b['schedule_id'] : null;
        $anchor = !empty($b['cycle_anchor_date']) ? (string)$b['cycle_anchor_date'] : null;
        $effectiveFrom = trim((string)($b['effective_from'] ?? ''));

        if (!is_array($ids) || $ids === [] || $scheduleId === null) {
            json_response(['error' => 'Выберите сотрудников и график работы'], 422);
        }

        foreach ($ids as $rawId) {
            if ((int)$rawId > 0) {
                Auth::assertEmployeeAccess((int)$rawId);
            }
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        $upd = $pdo->prepare("UPDATE employees SET schedule_id = ?, cycle_anchor_date = ?, attendance_mode = 'schedule', updated_at = ? WHERE id = ?");
        $now = Database::now();
        foreach ($ids as $rawId) {
            $eid = (int)$rawId;
            if ($eid <= 0) {
                continue;
            }
            $upd->execute([$scheduleId, $anchor, $now, $eid]);
            if ($effectiveFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveFrom)) {
                self::recordScheduleHistory($eid, $scheduleId, $anchor, $effectiveFrom);
            }
        }
        $pdo->commit();

        json_response(['ok' => true, 'updated' => count($ids)]);
    }

    public static function history(int $id): void
    {
        Auth::requireUser();
        Auth::assertEmployeeAccess($id);
        $stmt = Database::pdo()->prepare(
            'SELECT h.*, sc.name AS schedule_name, sc.color AS schedule_color
             FROM employee_schedule_history h
             JOIN schedules sc ON sc.id = h.schedule_id
             WHERE h.employee_id = ?
             ORDER BY h.effective_from DESC, h.id DESC'
        );
        $stmt->execute([$id]);
        json_response(['history' => $stmt->fetchAll()]);
    }

    public static function profile(int $id): void
    {
        Auth::requireUser();
        Auth::assertEmployeeAccess($id);
        $pdo = Database::pdo();
        $empStmt = $pdo->prepare(
            'SELECT e.*, s.name AS server_name, sc.name AS schedule_name, sc.color AS schedule_color
             FROM employees e
             LEFT JOIN stopnet_servers s ON s.id = e.server_id
             LEFT JOIN departments d ON d.id = e.department_id
             LEFT JOIN schedules sc ON sc.id = COALESCE(e.schedule_id, d.default_schedule_id, s.default_schedule_id)
             WHERE e.id = ?'
        );
        $empStmt->execute([$id]);
        $emp = $empStmt->fetch();
        if (!$emp) {
            json_response(['error' => 'Сотрудник не найден'], 404);
        }
        $empCustom = !empty($emp['custom_schedule_json']) ? (json_decode((string)$emp['custom_schedule_json'], true) ?: null) : null;
        $emp['custom_schedule'] = $empCustom;
        $emp['attendance_mode'] = (string)($emp['attendance_mode'] ?? 'schedule');
        if ($emp['attendance_mode'] === 'free') {
            $emp['schedule_name'] = 'Свободное посещение';
            $emp['schedule_color'] = '#0284c7';
        } elseif ($emp['attendance_mode'] === 'auto') {
            $emp['schedule_name'] = 'Автоопределение (8ч / 12ч / 24ч)';
            $emp['schedule_color'] = '#0891b2';
        } elseif ($emp['attendance_mode'] === 'custom' && $empCustom && !empty($empCustom['start']) && !empty($empCustom['end'])) {
            $emp['schedule_name'] = 'Индивидуальный (' . $empCustom['start'] . '–' . $empCustom['end'] . ')';
            $emp['schedule_color'] = '#0d9488';
        }

        $to = trim((string)($_GET['to'] ?? date('Y-m-d')));
        $from = trim((string)($_GET['from'] ?? date('Y-m-d', strtotime($to . ' -89 days'))));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $to = date('Y-m-d');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || $from > $to) {
            $from = date('Y-m-d', strtotime($to . ' -89 days'));
        }

        // Clamp max window to 366 days
        if ((strtotime($to) - strtotime($from)) / 86400 > 366) {
            $from = date('Y-m-d', strtotime($to . ' -365 days'));
        }

        $ctx = AttendanceCalculator::loadContext($from, $to, null, null, null, false);
        // Ensure target employee is in context even if is_tracked=0 or is_active=0
        $ctx['employees'] = [$emp];
        if (!isset($ctx['events'][$id])) {
            $evStmt = $pdo->prepare('SELECT * FROM raw_events WHERE employee_id = ? AND event_time >= ? AND event_time <= ? ORDER BY event_time ASC');
            $evStmt->execute([$id, date('Y-m-d 00:00:00', strtotime($from . ' -1 day')), date('Y-m-d 23:59:59', strtotime($to . ' +1 day'))]);
            foreach ($evStmt->fetchAll() as $ev) {
                if (!AttendanceCalculator::isKppEvent($ev, $ctx['access_points'] ?? [])) {
                    continue;
                }
                $ctx['events'][$id][substr((string)$ev['event_time'], 0, 10)][] = $ev;
            }
        }
        if (!isset($ctx['notes'][$id])) {
            $nStmt = $pdo->prepare('SELECT * FROM employee_notes WHERE employee_id = ? AND work_date >= ? AND work_date <= ? ORDER BY created_at DESC');
            $nStmt->execute([$id, $from, $to]);
            foreach ($nStmt->fetchAll() as $nr) {
                $ctx['notes'][$id][(string)$nr['work_date']][] = $nr;
            }
        }

        $days = [];
        $summary = [
            'workdays' => 0,
            'attended' => 0,
            'on_time' => 0,
            'late_count' => 0,
            'late_minutes' => 0,
            'early_leave_count' => 0,
            'early_leave_minutes' => 0,
            'absent_count' => 0,
            'leave_days' => 0,
            'planned_minutes' => 0,
            'worked_minutes' => 0,
            'punctuality_pct' => 100,
            'notes_count' => 0,
            'field_trips_count' => 0,
            'pending_notes_count' => 0,
        ];

        for ($ts = strtotime($to); $ts >= strtotime($from); $ts -= 86400) {
            $d = date('Y-m-d', $ts);
            $day = AttendanceCalculator::calculateDay($emp, $d, $ctx);
            $days[] = $day;

            if ($day['is_workday']) {
                $summary['workdays']++;
                $summary['planned_minutes'] += $day['planned_minutes'];
            }
            $st = $day['status'];
            if (in_array($st, ['on_time', 'working_now', 'late', 'early_leave', 'late_and_early', 'overtime_weekend', 'free_visit'], true)) {
                $summary['attended']++;
            }
            if (in_array($st, ['on_time', 'working_now', 'free_visit'], true)) {
                $summary['on_time']++;
            }
            if ($day['late_minutes'] > 0) {
                $summary['late_count']++;
                $summary['late_minutes'] += $day['late_minutes'];
            }
            if ($day['early_leave_minutes'] > 0) {
                $summary['early_leave_count']++;
                $summary['early_leave_minutes'] += $day['early_leave_minutes'];
            }
            if ($st === 'absent') {
                $summary['absent_count']++;
            }
            if (in_array($st, ['vacation', 'sick', 'business_trip', 'day_off'], true)) {
                $summary['leave_days']++;
            }
            $summary['worked_minutes'] += $day['worked_minutes'];
        }

        if ($summary['attended'] > 0) {
            $summary['punctuality_pct'] = (int)round((($summary['attended'] - $summary['late_count']) / $summary['attended']) * 100);
        }

        $notesStmt = $pdo->prepare(
            'SELECT n.*, u.full_name AS reviewer_name
             FROM employee_notes n
             LEFT JOIN app_users u ON u.id = n.reviewed_by
             WHERE n.employee_id = ?
             ORDER BY n.work_date DESC, n.created_at DESC'
        );
        $notesStmt->execute([$id]);
        $allNotes = $notesStmt->fetchAll();
        $addMap = NoteController::fetchAddendaMap(array_map(static fn($x) => (int)$x['id'], $allNotes));
        foreach ($allNotes as &$n) {
            $n['category_label'] = NoteController::categoryLabel((string)$n['category']);
            $n['addenda'] = $addMap[(int)$n['id']] ?? [];
            $summary['notes_count']++;
            if ($n['category'] === 'field_trip') {
                $summary['field_trips_count']++;
            }
            if ($n['status'] === 'pending') {
                $summary['pending_notes_count']++;
            }
        }

        $histStmt = $pdo->prepare(
            'SELECT h.*, sc.name AS schedule_name, sc.color AS schedule_color
             FROM employee_schedule_history h
             JOIN schedules sc ON sc.id = h.schedule_id
             WHERE h.employee_id = ?
             ORDER BY h.effective_from DESC, h.id DESC'
        );
        $histStmt->execute([$id]);

        $ovrStmt = $pdo->prepare('SELECT * FROM employee_day_overrides WHERE employee_id = ? ORDER BY work_date DESC LIMIT 100');
        $ovrStmt->execute([$id]);

        $linksStmt = $pdo->prepare(
            'SELECT l.*, u.full_name AS creator_name
             FROM employee_form_links l
             LEFT JOIN app_users u ON u.id = l.created_by
             WHERE l.employee_id = ?
             ORDER BY l.created_at DESC LIMIT 30'
        );
        $linksStmt->execute([$id]);
        $links = $linksStmt->fetchAll();
        $baseUrl = rtrim(trim((string)$pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'public_base_url'")->fetchColumn()), '/');
        if ($baseUrl === '') {
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
            $baseUrl = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8080');
        }
        foreach ($links as &$l) {
            $l['url'] = $baseUrl . '/form/' . $l['token'];
        }

        json_response([
            'employee' => $emp,
            'from' => $from,
            'to' => $to,
            'summary' => $summary,
            'days' => $days,
            'notes' => $allNotes,
            'schedule_history' => $histStmt->fetchAll(),
            'overrides' => $ovrStmt->fetchAll(),
            'form_links' => $links,
        ]);
    }

    private static function recordScheduleHistory(int $employeeId, int $scheduleId, ?string $anchor, string $effectiveFrom): void
    {
        $pdo = Database::pdo();
        $prevDay = date('Y-m-d', strtotime($effectiveFrom . ' -1 day'));
        // Close open-ended or overlapping records starting before effectiveFrom
        $pdo->prepare('UPDATE employee_schedule_history SET effective_to = ? WHERE employee_id = ? AND effective_from < ? AND (effective_to IS NULL OR effective_to >= ?)')
            ->execute([$prevDay, $employeeId, $effectiveFrom, $effectiveFrom]);
        // Remove any record starting on/after effectiveFrom so the new assignment becomes current cleanly
        $pdo->prepare('DELETE FROM employee_schedule_history WHERE employee_id = ? AND effective_from >= ?')
            ->execute([$employeeId, $effectiveFrom]);

        $pdo->prepare('INSERT INTO employee_schedule_history (employee_id, schedule_id, cycle_anchor_date, effective_from, effective_to, created_at) VALUES (?, ?, ?, ?, NULL, ?)')
            ->execute([$employeeId, $scheduleId, $anchor, $effectiveFrom, Database::now()]);
    }
}
