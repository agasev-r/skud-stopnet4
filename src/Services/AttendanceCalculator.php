<?php
declare(strict_types=1);

namespace App\Services;

use App\Database;
use PDO;

final class AttendanceCalculator
{
    public static function loadStructure(PDO $pdo): array
    {
        $branches = [];
        foreach ($pdo->query('SELECT * FROM branches ORDER BY sort_order ASC, name ASC')->fetchAll() as $b) {
            $branches[(int)$b['id']] = $b;
        }

        $accessPoints = [];
        foreach ($pdo->query('SELECT * FROM server_access_points ORDER BY server_id ASC, is_kpp DESC, point_name ASC')->fetchAll() as $ap) {
            $accessPoints[(int)$ap['server_id']][trim((string)$ap['point_name'])] = $ap;
        }

        return [
            'branches' => $branches,
            'access_points' => $accessPoints,
        ];
    }

    public static function isKppEvent(array $ev, array $accessPointsMap): bool
    {
        $sid = (int)($ev['server_id'] ?? 0);
        $pt = trim((string)($ev['access_point'] ?? ''));
        if ($sid <= 0 || $pt === '' || !isset($accessPointsMap[$sid]) || !isset($accessPointsMap[$sid][$pt])) {
            return true;
        }
        return !empty($accessPointsMap[$sid][$pt]['is_kpp']);
    }

    public static function formatAccessPointLabel(int $serverId, string $pointName, array $accessPointsMap): string
    {
        $pt = trim($pointName);
        if ($pt === '') {
            return 'Турникет';
        }
        $row = $accessPointsMap[$serverId][$pt] ?? null;
        if ($row && !empty($row['display_label'])) {
            return (string)$row['display_label'];
        }
        return $pt;
    }

    public static function resolveEmployeeBranch(array $employee, array $departments, array $branches, array $kppEvents = [], array $accessPointsMap = []): array
    {
        $bid = null;
        if (!empty($employee['branch_id'])) {
            $bid = (int)$employee['branch_id'];
        } elseif (!empty($employee['department_id']) && !empty($departments[(int)$employee['department_id']]['branch_id'])) {
            $bid = (int)$departments[(int)$employee['department_id']]['branch_id'];
        } else {
            $sid = (int)($employee['server_id'] ?? 0);
            foreach ($kppEvents as $ev) {
                $pt = trim((string)($ev['access_point'] ?? ''));
                if ($pt !== '' && !empty($accessPointsMap[$sid][$pt]['branch_id'])) {
                    $bid = (int)$accessPointsMap[$sid][$pt]['branch_id'];
                    break;
                }
            }
        }
        $bName = ($bid !== null && isset($branches[$bid])) ? (string)$branches[$bid]['name'] : '';
        return [$bid, $bName];
    }

    public static function loadContext(
        string $startDate,
        string $endDate,
        ?int $serverId = null,
        ?int $departmentId = null,
        ?string $search = null,
        bool $onlyTracked = true,
        ?int $branchId = null
    ): array {
        $pdo = Database::pdo();

        $schedules = [];
        foreach ($pdo->query('SELECT * FROM schedules ORDER BY id')->fetchAll() as $s) {
            $s['rules'] = json_decode((string)$s['rules_json'], true) ?: [];
            $schedules[(int)$s['id']] = $s;
        }

        $servers = [];
        foreach ($pdo->query('SELECT * FROM stopnet_servers ORDER BY id')->fetchAll() as $srv) {
            $servers[(int)$srv['id']] = $srv;
        }

        $structure = self::loadStructure($pdo);
        $branches = $structure['branches'];
        $accessPoints = $structure['access_points'];

        $departments = [];
        foreach ($pdo->query('SELECT * FROM departments ORDER BY name')->fetchAll() as $d) {
            $departments[(int)$d['id']] = $d;
        }

        $holidays = [];
        $hStmt = $pdo->prepare('SELECT * FROM holidays WHERE holiday_date >= ? AND holiday_date <= ?');
        $prevDate = date('Y-m-d', strtotime($startDate . ' -1 day'));
        $nextDate = date('Y-m-d', strtotime($endDate . ' +1 day'));
        $hStmt->execute([$prevDate, $nextDate]);
        foreach ($hStmt->fetchAll() as $h) {
            $holidays[(string)$h['holiday_date']] = $h;
        }

        $sql = 'SELECT e.*, s.name AS server_name FROM employees e LEFT JOIN stopnet_servers s ON s.id = e.server_id WHERE e.is_active = 1';
        $params = [];
        if ($onlyTracked) {
            $sql .= ' AND e.is_tracked = 1';
        }
        if ($serverId !== null && $serverId > 0) {
            $sql .= ' AND e.server_id = ?';
            $params[] = $serverId;
        }
        if ($departmentId !== null && $departmentId > 0) {
            $sql .= ' AND e.department_id = ?';
            $params[] = $departmentId;
        }
        $sql .= ' ORDER BY e.full_name ASC';
        $empStmt = $pdo->prepare($sql);
        $empStmt->execute($params);
        $employees = $empStmt->fetchAll();

        if ($search !== null && trim($search) !== '') {
            $q = str_lower(trim($search));
            $employees = array_values(array_filter($employees, static function ($e) use ($q) {
                $hay = str_lower(($e['full_name'] ?? '') . ' ' . ($e['tab_number'] ?? '') . ' ' . ($e['department_name'] ?? '') . ' ' . ($e['position'] ?? ''));
                return str_contains($hay, $q);
            }));
        }

        $empIds = array_map(static fn($e) => (int)$e['id'], $employees);
        $historyByEmp = [];
        $overridesByEmp = [];
        $eventsByEmpDate = [];
        $kppEventsFlatByEmp = [];
        $notesByEmpDate = [];

        if ($empIds !== []) {
            $placeholders = implode(',', array_fill(0, count($empIds), '?'));

            $histStmt = $pdo->prepare("SELECT * FROM employee_schedule_history WHERE employee_id IN ($placeholders) ORDER BY effective_from DESC, id DESC");
            $histStmt->execute($empIds);
            foreach ($histStmt->fetchAll() as $hr) {
                $historyByEmp[(int)$hr['employee_id']][] = $hr;
            }

            $ovrStmt = $pdo->prepare("SELECT * FROM employee_day_overrides WHERE employee_id IN ($placeholders) AND work_date >= ? AND work_date <= ?");
            $ovrStmt->execute([...$empIds, $prevDate, $nextDate]);
            foreach ($ovrStmt->fetchAll() as $or) {
                $overridesByEmp[(int)$or['employee_id']][(string)$or['work_date']] = $or;
            }

            $evStmt = $pdo->prepare("SELECT * FROM raw_events WHERE employee_id IN ($placeholders) AND event_time >= ? AND event_time <= ? ORDER BY event_time ASC");
            $evStmt->execute([...$empIds, $prevDate . ' 00:00:00', $nextDate . ' 23:59:59']);
            foreach ($evStmt->fetchAll() as $ev) {
                if (!self::isKppEvent($ev, $accessPoints)) {
                    continue;
                }
                $eid = (int)$ev['employee_id'];
                $d = substr((string)$ev['event_time'], 0, 10);
                $eventsByEmpDate[$eid][$d][] = $ev;
                $kppEventsFlatByEmp[$eid][] = $ev;
            }

            $noteStmt = $pdo->prepare("SELECT * FROM employee_notes WHERE employee_id IN ($placeholders) AND work_date >= ? AND work_date <= ? ORDER BY created_at DESC, id DESC");
            $noteStmt->execute([...$empIds, $prevDate, $nextDate]);
            foreach ($noteStmt->fetchAll() as $nr) {
                $notesByEmpDate[(int)$nr['employee_id']][(string)$nr['work_date']][] = $nr;
            }
        }

        // Resolve effective branch for every employee and filter by $branchId if requested
        $resolvedEmployees = [];
        foreach ($employees as $emp) {
            $eid = (int)$emp['id'];
            [$effBranchId, $effBranchName] = self::resolveEmployeeBranch(
                $emp,
                $departments,
                $branches,
                $kppEventsFlatByEmp[$eid] ?? [],
                $accessPoints
            );
            $emp['effective_branch_id'] = $effBranchId;
            $emp['branch_name'] = $effBranchName;
            if ($branchId !== null && $branchId > 0 && $effBranchId !== $branchId) {
                continue;
            }
            $resolvedEmployees[] = $emp;
        }

        return [
            'schedules' => $schedules,
            'servers' => $servers,
            'branches' => $branches,
            'access_points' => $accessPoints,
            'departments' => $departments,
            'holidays' => $holidays,
            'employees' => $resolvedEmployees,
            'history' => $historyByEmp,
            'overrides' => $overridesByEmp,
            'events' => $eventsByEmpDate,
            'notes' => $notesByEmpDate,
        ];
    }

    private static function calcBreakDuration(?string $start, ?string $end, int $fallback): int
    {
        $s = trim((string)$start);
        $e = trim((string)$end);
        if (!preg_match('/^\d{1,2}:\d{2}$/', $s) || !preg_match('/^\d{1,2}:\d{2}$/', $e)) {
            return max(0, $fallback);
        }
        [$sh, $sm] = array_map('intval', explode(':', $s));
        [$eh, $em] = array_map('intval', explode(':', $e));
        $diff = ($eh * 60 + $em) - ($sh * 60 + $sm);
        if ($diff < 0) {
            $diff += 1440;
        }
        return max(0, min(360, $diff));
    }

    private static function hmToMinutes(?string $hm): ?int
    {
        $v = trim((string)$hm);
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $v, $m)) {
            return null;
        }
        $h = (int)$m[1];
        $min = (int)$m[2];
        if ($h < 0 || $h > 23 || $min < 0 || $min > 59) {
            return null;
        }
        return $h * 60 + $min;
    }

    private static function normalizeHm(?string $hm, ?string $fallback = null): ?string
    {
        $v = trim((string)$hm);
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $v, $m)) {
            return $fallback;
        }
        $h = (int)$m[1];
        $min = (int)$m[2];
        if ($h < 0 || $h > 23 || $min < 0 || $min > 59) {
            return $fallback;
        }
        return sprintf('%02d:%02d', $h, $min);
    }

    public static function defaultAutoConfig(): array
    {
        return [
            'shift_8' => [
                'enabled' => true,
                'label' => '8ч',
                'start' => '08:00',
                'end' => '16:30',
                'break_start' => '12:00',
                'break_end' => '12:30',
                'break' => 30,
                'overnight' => false,
            ],
            'shift_12_day' => [
                'enabled' => true,
                'label' => '12ч (день)',
                'start' => '08:00',
                'end' => '20:00',
                'break_start' => '12:00',
                'break_end' => '13:00',
                'break' => 60,
                'overnight' => false,
            ],
            'shift_12_night' => [
                'enabled' => true,
                'label' => '12ч (ночь)',
                'start' => '20:00',
                'end' => '08:00',
                'break_start' => null,
                'break_end' => null,
                'break' => 0,
                'overnight' => true,
            ],
            'shift_24' => [
                'enabled' => true,
                'label' => '24ч (сутки)',
                'start' => '08:00',
                'end' => '08:00',
                'break_start' => null,
                'break_end' => null,
                'break' => 0,
                'overnight' => true,
            ],
        ];
    }

    public static function normalizeAutoConfig(array $raw): array
    {
        $defaults = self::defaultAutoConfig();
        $src = (isset($raw['shifts']) && is_array($raw['shifts'])) ? $raw['shifts'] : $raw;
        $out = [];
        foreach ($defaults as $key => $def) {
            $item = (isset($src[$key]) && is_array($src[$key])) ? $src[$key] : [];
            $enabled = array_key_exists('enabled', $item) ? !empty($item['enabled']) : $def['enabled'];
            $start = self::normalizeHm($item['start'] ?? null, $def['start']) ?? $def['start'];
            $end = self::normalizeHm($item['end'] ?? null, $def['end']) ?? $def['end'];
            $bs = self::normalizeHm($item['break_start'] ?? null, null);
            $be = self::normalizeHm($item['break_end'] ?? null, null);
            if ($bs === null || $be === null) {
                if (!array_key_exists('break_start', $item) && !array_key_exists('break_end', $item)) {
                    $bs = $def['break_start'];
                    $be = $def['break_end'];
                } else {
                    $bs = null;
                    $be = null;
                }
            }
            $fallbackBreak = array_key_exists('break', $item) ? max(0, (int)$item['break']) : $def['break'];
            $brk = ($bs !== null && $be !== null) ? self::calcBreakDuration($bs, $be, $fallbackBreak) : $fallbackBreak;
            $label = trim((string)($item['label'] ?? ''));
            if ($label === '') {
                $label = $def['label'];
            }
            $overnight = in_array($key, ['shift_12_night', 'shift_24'], true) ? true : ($end <= $start);
            $out[$key] = [
                'enabled' => $enabled,
                'label' => $label,
                'start' => $start,
                'end' => $end,
                'break_start' => $bs,
                'break_end' => $be,
                'break' => max(0, min(360, $brk)),
                'overnight' => $overnight,
            ];
        }
        return $out;
    }

    /**
     * Split morning events belonging to a previous open overnight/24h shift from today's own shift events.
     * @return array{0: array, 1: array}
     */
    private static function splitOvernightPrefix(array $events, bool $prevEndedOpenIn): array
    {
        if (!$prevEndedOpenIn || $events === []) {
            return [[], $events];
        }
        $first = $events[0];
        $firstTime = substr((string)$first['event_time'], 11, 8);
        if ((string)$first['direction'] !== 'out' && $firstTime >= '06:00:00') {
            return [[], $events];
        }

        $hasAfternoonEvents = false;
        foreach ($events as $ev) {
            if (substr((string)$ev['event_time'], 11, 8) >= '13:00:00') {
                $hasAfternoonEvents = true;
                break;
            }
        }

        $belongsToPrev = [];
        $splitIdx = 0;
        $count = count($events);
        for ($i = 0; $i < $count; $i++) {
            $ev = $events[$i];
            $t = substr((string)$ev['event_time'], 11, 8);
            if ($t >= '13:00:00') {
                break;
            }
            $belongsToPrev[] = $ev;
            $splitIdx = $i + 1;

            if ((string)$ev['direction'] === 'out' && $t >= '05:00:00') {
                $next = $events[$i + 1] ?? null;
                if ($next === null || substr((string)$next['event_time'], 11, 8) >= '13:00:00') {
                    break;
                }
                $nextTime = substr((string)$next['event_time'], 11, 8);
                if ((string)$next['direction'] !== 'out' && $nextTime >= '06:30:00' && $hasAfternoonEvents) {
                    break;
                }
            }
        }

        return [$belongsToPrev, array_slice($events, $splitIdx)];
    }

    private static function detectAutoShift(
        string $date,
        string $firstIn,
        ?string $lastOut,
        array $autoCfg,
        int $nowTs,
        string $todayDate
    ): array {
        $defaults = self::defaultAutoConfig();
        $cfg = self::normalizeAutoConfig($autoCfg);
        $inTs = strtotime($firstIn);
        $inHm = substr($firstIn, 11, 5);
        $inMin = self::hmToMinutes($inHm);
        $outTs = $lastOut !== null ? strtotime($lastOut) : null;
        $outHm = $lastOut !== null ? substr($lastOut, 11, 5) : null;
        $crossedMidnight = ($lastOut !== null && substr($lastOut, 0, 10) > $date);

        $grossMin = ($outTs !== null && $outTs > $inTs) ? (int)round(($outTs - $inTs) / 60) : null;
        $elapsedMin = ($outTs === null && $date === $todayDate && $nowTs > $inTs) ? (int)round(($nowTs - $inTs) / 60) : null;
        $dur = $grossMin ?? $elapsedMin;

        $nightStartMin = self::hmToMinutes($cfg['shift_12_night']['start'] ?? '20:00') ?? 1200;
        $nightThresholdMin = max(15 * 60, $nightStartMin - 5 * 60);

        $fallbackFirstEnabled = static function (array $cfg, array $defaults): array {
            $order = [
                'shift_12_day' => '12h_day',
                'shift_24' => '24h',
                'shift_12_night' => '12h_night',
                'shift_8' => '8h',
            ];
            foreach ($order as $k => $kind) {
                if (!empty($cfg[$k]['enabled'])) {
                    return array_merge($cfg[$k], ['kind' => $kind]);
                }
            }
            return array_merge($defaults['shift_8'], ['kind' => '8h']);
        };

        if ($inMin !== null && $inMin >= $nightThresholdMin) {
            if (!empty($cfg['shift_24']['enabled']) && $grossMin !== null && $grossMin >= 17 * 60) {
                $nStart = $cfg['shift_12_night']['start'];
                return array_merge($cfg['shift_24'], [
                    'kind' => '24h',
                    'start' => $nStart,
                    'end' => $nStart,
                    'overnight' => true,
                ]);
            }
            if (!empty($cfg['shift_12_night']['enabled'])) {
                return array_merge($cfg['shift_12_night'], ['kind' => '12h_night']);
            }
            return $fallbackFirstEnabled($cfg, $defaults);
        }

        if (
            !empty($cfg['shift_24']['enabled'])
            && (($crossedMidnight && $dur !== null && $dur >= 16 * 60) || ($lastOut === null && $date === $todayDate && $elapsedMin !== null && $elapsedMin >= 16 * 60))
        ) {
            return array_merge($cfg['shift_24'], ['kind' => '24h']);
        }
        if (
            !empty($cfg['shift_12_day']['enabled'])
            && (($dur !== null && $dur >= 615) || ($outHm !== null && !$crossedMidnight && (self::hmToMinutes($outHm) ?? 0) >= 18 * 60 + 45) || $crossedMidnight)
        ) {
            return array_merge($cfg['shift_12_day'], ['kind' => '12h_day']);
        }
        if (!empty($cfg['shift_8']['enabled'])) {
            return array_merge($cfg['shift_8'], ['kind' => '8h']);
        }
        return $fallbackFirstEnabled($cfg, $defaults);
    }

    public static function resolveDayPlan(array $employee, string $date, array $ctx): array
    {
        $empId = (int)$employee['id'];
        $ovr = $ctx['overrides'][$empId][$date] ?? null;

        if ($ovr !== null && in_array($ovr['override_type'], ['vacation', 'sick', 'business_trip', 'day_off'], true)) {
            $labels = [
                'vacation' => 'Отпуск',
                'sick' => 'Больничный',
                'business_trip' => 'Командировка',
                'day_off' => 'Выходной (отгул)',
            ];
            return [
                'is_work' => false,
                'leave_type' => $ovr['override_type'],
                'schedule_id' => null,
                'schedule_name' => $labels[$ovr['override_type']],
                'schedule_color' => '#3b82f6',
                'start' => null,
                'end' => null,
                'break_start' => null,
                'break_end' => null,
                'break_minutes' => 0,
                'grace_late' => 0,
                'grace_early' => 0,
                'overnight' => false,
                'override' => $ovr,
            ];
        }

        if ($ovr !== null && $ovr['override_type'] === 'custom_shift' && !empty($ovr['custom_start']) && !empty($ovr['custom_end'])) {
            $ovrStart = self::normalizeHm((string)$ovr['custom_start'], (string)$ovr['custom_start']) ?? (string)$ovr['custom_start'];
            $ovrEnd = self::normalizeHm((string)$ovr['custom_end'], (string)$ovr['custom_end']) ?? (string)$ovr['custom_end'];
            return [
                'is_work' => true,
                'leave_type' => null,
                'schedule_id' => null,
                'schedule_name' => 'Разовая смена',
                'schedule_color' => '#8b5cf6',
                'start' => $ovrStart,
                'end' => $ovrEnd,
                'break_start' => null,
                'break_end' => null,
                'break_minutes' => (int)($ovr['custom_break_min'] ?? 30),
                'grace_late' => 5,
                'grace_early' => 5,
                'overnight' => ((int)($ovr['overnight'] ?? 0) === 1) || ($ovrEnd <= $ovrStart),
                'override' => $ovr,
            ];
        }

        $attMode = (string)($employee['attendance_mode'] ?? 'schedule');
        $customCfg = !empty($employee['custom_schedule_json'])
            ? (json_decode((string)$employee['custom_schedule_json'], true) ?: [])
            : [];

        if ($attMode === 'free') {
            $freeBreak = max(0, (int)($customCfg['break_minutes'] ?? 0));
            return [
                'is_work' => false,
                'is_free' => true,
                'leave_type' => null,
                'schedule_id' => null,
                'schedule_name' => 'Свободное посещение',
                'schedule_color' => '#0284c7',
                'start' => null,
                'end' => null,
                'break_start' => null,
                'break_end' => null,
                'break_minutes' => $freeBreak,
                'grace_late' => 0,
                'grace_early' => 0,
                'overnight' => false,
                'override' => $ovr,
            ];
        }

        if ($attMode === 'auto') {
            $autoCfg = self::normalizeAutoConfig(isset($customCfg['auto']) && is_array($customCfg['auto']) ? $customCfg['auto'] : $customCfg);
            return [
                'is_work' => false,
                'is_auto' => true,
                'auto_config' => $autoCfg,
                'leave_type' => null,
                'schedule_id' => null,
                'schedule_name' => 'Автоопределение (8ч / 12ч / 24ч)',
                'schedule_color' => '#0891b2',
                'start' => null,
                'end' => null,
                'break_start' => null,
                'break_end' => null,
                'break_minutes' => 0,
                'grace_late' => max(0, (int)($customCfg['grace_late_minutes'] ?? 5)),
                'grace_early' => max(0, (int)($customCfg['grace_early_minutes'] ?? 5)),
                'overnight' => false,
                'override' => $ovr,
                'holiday' => $ctx['holidays'][$date] ?? null,
            ];
        }

        if ($attMode === 'custom' && !empty($customCfg['start']) && !empty($customCfg['end'])) {
            $daysAllowed = array_map('intval', $customCfg['days'] ?? [1, 2, 3, 4, 5]);
            $dowInt = (int)date('N', strtotime($date));
            $isWork = in_array($dowInt, $daysAllowed, true);
            $cStart = (string)$customCfg['start'];
            $cEnd = (string)$customCfg['end'];
            $cBStart = !empty($customCfg['break_start']) ? (string)$customCfg['break_start'] : null;
            $cBEnd = !empty($customCfg['break_end']) ? (string)$customCfg['break_end'] : null;
            if ($cBStart === null || $cBEnd === null) {
                $cBStart = null;
                $cBEnd = null;
            }
            $cBreakMin = self::calcBreakDuration($cBStart, $cBEnd, (int)($customCfg['break_minutes'] ?? 60));
            $cGraceLate = max(0, (int)($customCfg['grace_late_minutes'] ?? 5));
            $cGraceEarly = max(0, (int)($customCfg['grace_early_minutes'] ?? 5));
            $cOvernight = !empty($customCfg['overnight']) || ($cEnd <= $cStart);

            $holiday = $ctx['holidays'][$date] ?? null;
            if ($holiday !== null) {
                if ((int)$holiday['is_working_day'] === 0) {
                    return [
                        'is_work' => false,
                        'leave_type' => 'holiday',
                        'schedule_id' => null,
                        'schedule_name' => 'Праздник: ' . $holiday['name'],
                        'schedule_color' => '#64748b',
                        'start' => null,
                        'end' => null,
                        'break_start' => null,
                        'break_end' => null,
                        'break_minutes' => 0,
                        'grace_late' => $cGraceLate,
                        'grace_early' => $cGraceEarly,
                        'overnight' => false,
                        'override' => $ovr,
                    ];
                }
                $isWork = true;
                $short = (int)($holiday['shortened_minutes'] ?? 0);
                if ($short > 0) {
                    $cEnd = date('H:i', strtotime($date . ' ' . $cEnd . ':00') - $short * 60);
                }
            }

            return [
                'is_work' => $isWork,
                'leave_type' => null,
                'schedule_id' => null,
                'schedule_name' => 'Индивидуальный (' . $cStart . '–' . $cEnd . ')',
                'schedule_color' => '#0d9488',
                'start' => $isWork ? $cStart : null,
                'end' => $isWork ? $cEnd : null,
                'break_start' => $isWork ? $cBStart : null,
                'break_end' => $isWork ? $cBEnd : null,
                'break_minutes' => $isWork ? $cBreakMin : 0,
                'grace_late' => $cGraceLate,
                'grace_early' => $cGraceEarly,
                'overnight' => $isWork && $cOvernight,
                'override' => $ovr,
            ];
        }

        // Resolve base schedule from history -> employee -> department -> branch -> server
        $schedId = null;
        $anchorDate = $employee['cycle_anchor_date'] ?? null;

        foreach ($ctx['history'][$empId] ?? [] as $hist) {
            $from = (string)$hist['effective_from'];
            $to = $hist['effective_to'] !== null ? (string)$hist['effective_to'] : null;
            if ($from <= $date && ($to === null || $to >= $date)) {
                $schedId = (int)$hist['schedule_id'];
                if (!empty($hist['cycle_anchor_date'])) {
                    $anchorDate = (string)$hist['cycle_anchor_date'];
                }
                break;
            }
        }

        if ($schedId === null && !empty($employee['schedule_id'])) {
            $schedId = (int)$employee['schedule_id'];
        }
        if ($schedId === null && !empty($employee['department_id']) && !empty($ctx['departments'][(int)$employee['department_id']]['default_schedule_id'])) {
            $schedId = (int)$ctx['departments'][(int)$employee['department_id']]['default_schedule_id'];
        }
        if ($schedId === null && !empty($employee['effective_branch_id']) && !empty($ctx['branches'][(int)$employee['effective_branch_id']]['default_schedule_id'])) {
            $schedId = (int)$ctx['branches'][(int)$employee['effective_branch_id']]['default_schedule_id'];
        }
        if ($schedId === null && !empty($ctx['servers'][(int)$employee['server_id']]['default_schedule_id'])) {
            $schedId = (int)$ctx['servers'][(int)$employee['server_id']]['default_schedule_id'];
        }

        $sched = ($schedId !== null && isset($ctx['schedules'][$schedId])) ? $ctx['schedules'][$schedId] : null;
        if ($sched === null) {
            return [
                'is_work' => false,
                'leave_type' => null,
                'schedule_id' => null,
                'schedule_name' => 'График не назначен',
                'schedule_color' => '#64748b',
                'start' => null,
                'end' => null,
                'break_start' => null,
                'break_end' => null,
                'break_minutes' => 0,
                'grace_late' => 5,
                'grace_early' => 5,
                'overnight' => false,
                'override' => $ovr,
            ];
        }

        $rules = $sched['rules'] ?? [];
        $graceLate = (int)($sched['grace_late_minutes'] ?? 5);
        $graceEarly = (int)($sched['grace_early_minutes'] ?? 5);
        $defaultBreak = (int)($sched['break_minutes'] ?? 30);

        if ($sched['type'] === 'auto') {
            return [
                'is_work' => false,
                'is_auto' => true,
                'auto_config' => self::normalizeAutoConfig($rules),
                'leave_type' => null,
                'schedule_id' => (int)$sched['id'],
                'schedule_name' => $sched['name'],
                'schedule_color' => $sched['color'] ?: '#0891b2',
                'start' => null,
                'end' => null,
                'break_start' => null,
                'break_end' => null,
                'break_minutes' => 0,
                'grace_late' => $graceLate,
                'grace_early' => $graceEarly,
                'overnight' => false,
                'override' => $ovr,
                'holiday' => $ctx['holidays'][$date] ?? null,
            ];
        }

        if ($sched['type'] === 'cycle') {
            $cycle = $rules['cycle'] ?? [];
            if ($cycle === []) {
                $isWork = false;
                $slot = [];
            } else {
                $anchor = !empty($anchorDate) ? $anchorDate : '2026-01-01';
                $diffDays = (int)round((strtotime($date . ' 12:00:00') - strtotime($anchor . ' 12:00:00')) / 86400);
                $len = count($cycle);
                $idx = (($diffDays % $len) + $len) % $len;
                $slot = $cycle[$idx] ?? [];
                $isWork = !empty($slot['work']);
            }
            $bStart = $isWork ? (!empty($slot['break_start']) ? (string)$slot['break_start'] : (!empty($rules['break_start']) ? (string)$rules['break_start'] : null)) : null;
            $bEnd = $isWork ? (!empty($slot['break_end']) ? (string)$slot['break_end'] : (!empty($rules['break_end']) ? (string)$rules['break_end'] : null)) : null;
            if ($bStart === null || $bEnd === null) {
                $bStart = null;
                $bEnd = null;
            }
            $bMin = $isWork ? self::calcBreakDuration($bStart, $bEnd, (int)($slot['break'] ?? $defaultBreak)) : 0;
            $slotStart = $isWork ? (self::normalizeHm($slot['start'] ?? null, '08:00') ?? '08:00') : null;
            $slotEnd = $isWork ? (self::normalizeHm($slot['end'] ?? null, '20:00') ?? '20:00') : null;
            return [
                'is_work' => $isWork,
                'leave_type' => null,
                'schedule_id' => (int)$sched['id'],
                'schedule_name' => $sched['name'] . (!empty($slot['label']) ? ' · ' . $slot['label'] : ''),
                'schedule_color' => $sched['color'] ?: '#7c3aed',
                'start' => $slotStart,
                'end' => $slotEnd,
                'break_start' => $bStart,
                'break_end' => $bEnd,
                'break_minutes' => $bMin,
                'grace_late' => $graceLate,
                'grace_early' => $graceEarly,
                'overnight' => $isWork && (!empty($slot['overnight']) || ($slotStart !== null && $slotEnd !== null && $slotEnd <= $slotStart)),
                'override' => $ovr,
            ];
        }

        // Weekly schedule
        $dow = (string)date('N', strtotime($date));
        $dayRule = $rules['days'][$dow] ?? ['work' => false];
        $isWork = !empty($dayRule['work']);
        $start = $isWork ? ($dayRule['start'] ?? '08:00') : null;
        $end = $isWork ? ($dayRule['end'] ?? '16:30') : null;
        $bStart = $isWork ? (!empty($dayRule['break_start']) ? (string)$dayRule['break_start'] : (!empty($rules['break_start']) ? (string)$rules['break_start'] : null)) : null;
        $bEnd = $isWork ? (!empty($dayRule['break_end']) ? (string)$dayRule['break_end'] : (!empty($rules['break_end']) ? (string)$rules['break_end'] : null)) : null;
        if ($bStart === null || $bEnd === null) {
            $bStart = null;
            $bEnd = null;
        }
        $breakMin = $isWork ? self::calcBreakDuration($bStart, $bEnd, (int)($dayRule['break'] ?? $defaultBreak)) : 0;

        $holiday = $ctx['holidays'][$date] ?? null;
        if ($holiday !== null) {
            if ((int)$holiday['is_working_day'] === 0) {
                return [
                    'is_work' => false,
                    'leave_type' => 'holiday',
                    'schedule_id' => (int)$sched['id'],
                    'schedule_name' => 'Праздник: ' . $holiday['name'],
                    'schedule_color' => '#64748b',
                    'start' => null,
                    'end' => null,
                    'break_start' => null,
                    'break_end' => null,
                    'break_minutes' => 0,
                    'grace_late' => $graceLate,
                    'grace_early' => $graceEarly,
                    'overnight' => false,
                    'override' => $ovr,
                ];
            } else {
                $isWork = true;
                if ($start === null) {
                    $fallbackRule = $rules['days']['1'] ?? ['start' => '08:00', 'end' => '16:30', 'break' => $defaultBreak];
                    $start = $fallbackRule['start'] ?? '08:00';
                    $end = $fallbackRule['end'] ?? '16:30';
                    $bStart = !empty($fallbackRule['break_start']) ? (string)$fallbackRule['break_start'] : (!empty($rules['break_start']) ? (string)$rules['break_start'] : null);
                    $bEnd = !empty($fallbackRule['break_end']) ? (string)$fallbackRule['break_end'] : (!empty($rules['break_end']) ? (string)$rules['break_end'] : null);
                    if ($bStart === null || $bEnd === null) {
                        $bStart = null;
                        $bEnd = null;
                    }
                    $breakMin = self::calcBreakDuration($bStart, $bEnd, (int)($fallbackRule['break'] ?? $defaultBreak));
                }
                $short = (int)($holiday['shortened_minutes'] ?? 0);
                if ($short > 0 && $end !== null) {
                    $end = date('H:i', strtotime($date . ' ' . $end . ':00') - $short * 60);
                }
            }
        }

        return [
            'is_work' => $isWork,
            'leave_type' => null,
            'schedule_id' => (int)$sched['id'],
            'schedule_name' => $sched['name'],
            'schedule_color' => $sched['color'] ?: '#2563eb',
            'start' => $start,
            'end' => $end,
            'break_start' => $isWork ? $bStart : null,
            'break_end' => $isWork ? $bEnd : null,
            'break_minutes' => $isWork ? $breakMin : 0,
            'grace_late' => $graceLate,
            'grace_early' => $graceEarly,
            'overnight' => $isWork && $start !== null && $end !== null && (!empty($dayRule['overnight']) || ($end <= $start)),
            'override' => $ovr,
        ];
    }

    public static function calculateDay(array $employee, string $date, array $ctx, ?string $nowStr = null): array
    {
        $empId = (int)$employee['id'];
        $prevDate = date('Y-m-d', strtotime($date . ' -1 day'));
        $nextDate = date('Y-m-d', strtotime($date . ' +1 day'));
        $nowTs = strtotime($nowStr ?? date('Y-m-d H:i:s'));
        $todayDate = date('Y-m-d', $nowTs);

        $plan = self::resolveDayPlan($employee, $date, $ctx);
        $prevPlan = self::resolveDayPlan($employee, $prevDate, $ctx);

        // Gather relevant events, respecting overnight shifts
        $dayEvents = [];
        $evPrev = $ctx['events'][$empId][$prevDate] ?? [];
        $evToday = $ctx['events'][$empId][$date] ?? [];
        $evNext = $ctx['events'][$empId][$nextDate] ?? [];
        $prevEndedOpenIn = ($evPrev !== [] && (string)$evPrev[count($evPrev) - 1]['direction'] === 'in');

        if (!empty($plan['is_auto'])) {
            [, $todayOwn] = self::splitOvernightPrefix($evToday, $prevEndedOpenIn);
            $dayEvents = $todayOwn;
            if ($dayEvents !== []) {
                $lastToday = $dayEvents[count($dayEvents) - 1];
                $todayEndedOpenIn = ((string)$lastToday['direction'] === 'in')
                    || (count($dayEvents) === 1 && (string)$lastToday['direction'] === 'unknown' && substr((string)$lastToday['event_time'], 11, 8) >= '15:00:00');
                if ($todayEndedOpenIn && $evNext !== []) {
                    [$nextPrefix, ] = self::splitOvernightPrefix($evNext, true);
                    foreach ($nextPrefix as $nev) {
                        $dayEvents[] = $nev;
                    }
                }
            }
        } elseif (!empty($plan['is_work']) && !empty($plan['overnight'])) {
            $planStartHm = (string)($plan['start'] ?? '20:00');
            if ($planStartHm < '14:00') {
                // 24-hour shift (e.g., 08:00–08:00): keep today's own events and attach next morning exit prefix
                [, $todayOwn] = self::splitOvernightPrefix($evToday, $prevEndedOpenIn);
                $dayEvents = $todayOwn;
                if ($dayEvents !== [] && $evNext !== []) {
                    [$nextPrefix, ] = self::splitOvernightPrefix($evNext, true);
                    foreach ($nextPrefix as $nev) {
                        $dayEvents[] = $nev;
                    }
                }
            } else {
                // Evening/night shift (e.g., 20:00–08:00)
                foreach ($evToday as $ev) {
                    if (substr((string)$ev['event_time'], 11, 8) >= '12:00:00') {
                        $dayEvents[] = $ev;
                    }
                }
                if ($evNext !== []) {
                    [$nextPrefix, ] = self::splitOvernightPrefix($evNext, true);
                    foreach ($nextPrefix as $ev) {
                        if (substr((string)$ev['event_time'], 11, 8) < '13:00:00') {
                            $dayEvents[] = $ev;
                        }
                    }
                }
            }
        } else {
            if (!empty($prevPlan['is_work']) && !empty($prevPlan['overnight'])) {
                if (!empty($plan['is_work']) && $plan['start'] !== null && $plan['start'] < '12:00') {
                    [, $dayEvents] = self::splitOvernightPrefix($evToday, $prevEndedOpenIn);
                } else {
                    foreach ($evToday as $ev) {
                        if (substr((string)$ev['event_time'], 11, 8) >= '12:00:00') {
                            $dayEvents[] = $ev;
                        }
                    }
                }
            } else {
                [, $dayEvents] = self::splitOvernightPrefix($evToday, $prevEndedOpenIn);
            }
            if ($dayEvents !== [] && substr((string)$dayEvents[0]['event_time'], 11, 8) >= '15:00:00' && (string)$dayEvents[count($dayEvents) - 1]['direction'] === 'in') {
                foreach ($evNext as $ev) {
                    if ((string)$ev['direction'] === 'out' && substr((string)$ev['event_time'], 11, 8) < '13:00:00') {
                        $dayEvents[] = $ev;
                        break;
                    }
                }
            }
        }

        // Apply manual attendance override if present
        $ovr = $plan['override'] ?? null;
        $firstIn = null;
        $lastOut = null;

        if ($dayEvents !== []) {
            $firstInIdx = null;
            foreach ($dayEvents as $idx => $ev) {
                if ((string)$ev['direction'] !== 'out') {
                    $firstInIdx = $idx;
                    break;
                }
            }
            if ($firstInIdx !== null) {
                $firstIn = (string)$dayEvents[$firstInIdx]['event_time'];
                if (count($dayEvents) > $firstInIdx + 1) {
                    $lastOut = (string)$dayEvents[count($dayEvents) - 1]['event_time'];
                }
            }
        }

        if ($ovr !== null) {
            if (!empty($ovr['manual_first_in'])) {
                $firstIn = self::normalizeManualTime($date, (string)$ovr['manual_first_in'], false);
            }
            if (!empty($ovr['manual_last_out'])) {
                $manOutStr = (string)$ovr['manual_last_out'];
                $isNext = (!empty($plan['overnight']) || !empty($plan['is_auto']))
                    && strlen($manOutStr) <= 5
                    && (($plan['start'] !== null && $manOutStr <= $plan['start']) || ($firstIn !== null && $manOutStr <= substr($firstIn, 11, 5)));
                $lastOut = self::normalizeManualTime($isNext ? $nextDate : $date, $manOutStr, false);
            }
        }

        $detectedShift = null;
        if (!empty($plan['is_auto'])) {
            if ($firstIn !== null) {
                $det = self::detectAutoShift($date, $firstIn, $lastOut, $plan['auto_config'] ?? self::defaultAutoConfig(), $nowTs, $todayDate);
                $detectedShift = $det['kind'];
                $plan['is_work'] = true;
                $plan['start'] = $det['start'];
                $plan['end'] = $det['end'];
                $plan['overnight'] = (bool)$det['overnight'];
                $plan['break_start'] = $det['break_start'];
                $plan['break_end'] = $det['break_end'];
                $plan['break_minutes'] = (int)$det['break'];
                $plan['schedule_name'] = 'Авто · ' . $det['label'];
            } else {
                $holiday = $plan['holiday'] ?? null;
                if ($holiday !== null && (int)$holiday['is_working_day'] === 0) {
                    $plan['leave_type'] = 'holiday';
                    $plan['schedule_name'] = 'Праздник: ' . $holiday['name'];
                }
            }
        }

        $plannedMinutes = 0;
        $planStartTs = null;
        $planEndTs = null;

        if ($plan['is_work'] && $plan['start'] !== null && $plan['end'] !== null) {
            $planStartTs = strtotime($date . ' ' . $plan['start'] . ':00');
            $endBaseDate = $plan['overnight'] ? $nextDate : $date;
            $planEndTs = strtotime($endBaseDate . ' ' . $plan['end'] . ':00');
            if ($planEndTs <= $planStartTs) {
                $planEndTs += 86400;
            }
            $grossPlan = (int)round(($planEndTs - $planStartTs) / 60);
            $plannedMinutes = max(0, $grossPlan - (int)$plan['break_minutes']);
        }

        $workedMinutes = 0;
        $missingExit = false;
        if ($firstIn !== null && $lastOut !== null) {
            $inTs = strtotime($firstIn);
            $outTs = strtotime($lastOut);
            if ($outTs > $inTs) {
                $grossWorked = (int)round(($outTs - $inTs) / 60);
                $brk = (int)$plan['break_minutes'];
                if (!empty($plan['break_start']) && !empty($plan['break_end'])) {
                    $brkBaseDate = (!empty($plan['overnight']) && $plan['start'] !== null && $plan['break_start'] < $plan['start'])
                        ? $nextDate
                        : $date;
                    $brkStartTs = strtotime($brkBaseDate . ' ' . $plan['break_start'] . ':00');
                    $brkEndTs = strtotime($brkBaseDate . ' ' . $plan['break_end'] . ':00');
                    if ($brkEndTs <= $brkStartTs) {
                        $brkEndTs += 86400;
                    }
                    $overlapSec = max(0, min($outTs, $brkEndTs) - max($inTs, $brkStartTs));
                    $deductMin = (int)round($overlapSec / 60);
                    $workedMinutes = max(0, $grossWorked - $deductMin);
                } elseif ($grossWorked > 240 && $brk > 0) {
                    $workedMinutes = max(0, $grossWorked - $brk);
                } else {
                    $workedMinutes = $grossWorked;
                }
            }
        } elseif ($firstIn !== null) {
            $missingExit = true;
        }

        $lateMinutes = 0;
        $earlyLeaveMinutes = 0;
        $overtimeMinutes = 0;

        $isExcusedLate = $ovr !== null && $ovr['override_type'] === 'excused_late';

        if (!$plan['is_work']) {
            if (!empty($plan['is_free'])) {
                $status = $firstIn !== null ? 'free_visit' : 'free_off';
            } elseif ($plan['leave_type'] !== null && $plan['leave_type'] !== 'holiday') {
                $status = $plan['leave_type'];
            } elseif ($firstIn !== null) {
                $status = 'overtime_weekend';
                $overtimeMinutes = $workedMinutes;
            } else {
                $status = $plan['leave_type'] === 'holiday' ? 'holiday' : 'weekend';
            }
        } else {
            if ($date > $todayDate) {
                $status = 'scheduled';
            } elseif ($firstIn === null) {
                if ($date === $todayDate && $planStartTs !== null && $nowTs < ($planStartTs + ((int)$plan['grace_late'] * 60))) {
                    $status = 'scheduled';
                } else {
                    $status = 'absent';
                }
            } else {
                $inTs = strtotime($firstIn);
                if ($planStartTs !== null && !$isExcusedLate) {
                    $diffLate = (int)floor(($inTs - $planStartTs) / 60);
                    if ($diffLate > (int)$plan['grace_late']) {
                        $lateMinutes = $diffLate;
                    }
                }

                $shiftStillOpen = ($date === $todayDate && $planEndTs !== null && $nowTs < $planEndTs);
                if ($lastOut !== null && $planEndTs !== null) {
                    $outTs = strtotime($lastOut);
                    if (!$shiftStillOpen) {
                        $diffEarly = (int)floor(($planEndTs - $outTs) / 60);
                        if ($diffEarly > (int)$plan['grace_early']) {
                            $earlyLeaveMinutes = $diffEarly;
                        }
                    }
                    if ($workedMinutes > $plannedMinutes + 15) {
                        $overtimeMinutes = $workedMinutes - $plannedMinutes;
                    }
                }

                if ($lateMinutes > 0 && $earlyLeaveMinutes > 0) {
                    $status = 'late_and_early';
                } elseif ($lateMinutes > 0) {
                    $status = 'late';
                } elseif ($earlyLeaveMinutes > 0) {
                    $status = 'early_leave';
                } elseif ($shiftStillOpen && $lastOut === null) {
                    $status = 'working_now';
                } else {
                    $status = 'on_time';
                }
            }
        }

        return [
            'employee_id' => $empId,
            'external_id' => $employee['external_id'],
            'tab_number' => $employee['tab_number'] ?? '',
            'full_name' => $employee['full_name'],
            'server_id' => (int)$employee['server_id'],
            'server_name' => $employee['server_name'] ?? '',
            'branch_id' => $employee['effective_branch_id'] ?? (!empty($employee['branch_id']) ? (int)$employee['branch_id'] : null),
            'branch_name' => $employee['branch_name'] ?? '',
            'department_id' => $employee['department_id'] ? (int)$employee['department_id'] : null,
            'department_name' => $employee['department_name'] ?? 'Без отдела',
            'position' => $employee['position'] ?? '',
            'date' => $date,
            'is_workday' => (bool)$plan['is_work'],
            'overnight' => (bool)$plan['overnight'],
            'detected_shift' => $detectedShift,
            'attendance_mode' => (string)($employee['attendance_mode'] ?? 'schedule'),
            'schedule_id' => $plan['schedule_id'],
            'schedule_name' => $plan['schedule_name'],
            'schedule_color' => $plan['schedule_color'],
            'planned_start' => $plan['start'],
            'planned_end' => $plan['end'],
            'break_start' => $plan['break_start'] ?? null,
            'break_end' => $plan['break_end'] ?? null,
            'break_minutes' => (int)($plan['break_minutes'] ?? 0),
            'planned_minutes' => $plannedMinutes,
            'first_in' => $firstIn ? substr($firstIn, 11, 5) : null,
            'last_out' => $lastOut ? substr($lastOut, 11, 5) : null,
            'first_in_full' => $firstIn,
            'last_out_full' => $lastOut,
            'passes_count' => count($dayEvents),
            'worked_minutes' => $workedMinutes,
            'late_minutes' => $lateMinutes,
            'early_leave_minutes' => $earlyLeaveMinutes,
            'overtime_minutes' => $overtimeMinutes,
            'missing_exit' => $missingExit,
            'status' => $status,
            'status_label' => self::statusLabel($status),
            'override_type' => $ovr['override_type'] ?? null,
            'override_comment' => $ovr['comment'] ?? null,
            'notes' => $ctx['notes'][$empId][$date] ?? [],
            'notes_count' => count($ctx['notes'][$empId][$date] ?? []),
        ];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'on_time' => 'Вовремя',
            'working_now' => 'На месте',
            'late' => 'Опоздание',
            'early_leave' => 'Ранний уход',
            'late_and_early' => 'Опозд. + ранний уход',
            'absent' => 'Отсутствует',
            'vacation' => 'Отпуск',
            'sick' => 'Больничный',
            'business_trip' => 'Командировка',
            'day_off' => 'Отгул',
            'holiday' => 'Праздник',
            'weekend' => 'Выходной',
            'overtime_weekend' => 'Выход в вых.',
            'free_visit' => 'Индив. визит',
            'free_off' => 'Свободный',
            'scheduled' => 'По плану',
            default => $status,
        };
    }

    public static function getDashboardData(string $date, ?int $serverId = null, ?int $departmentId = null, int $trendDays = 14, ?int $branchId = null): array
    {
        $trendStart = date('Y-m-d', strtotime($date . ' -' . max(1, $trendDays - 1) . ' days'));
        $thirtyStart = date('Y-m-d', strtotime($date . ' -29 days'));
        $loadStart = min($trendStart, $thirtyStart);

        $ctx = self::loadContext($loadStart, $date, $serverId, $departmentId, null, true, $branchId);
        $employees = $ctx['employees'];

        $todayRows = [];
        $kpi = [
            'total_employees' => count($employees),
            'scheduled_today' => 0,
            'on_time' => 0,
            'working_now' => 0,
            'late' => 0,
            'early_leave' => 0,
            'absent' => 0,
            'leaves' => 0,
            'weekend' => 0,
            'total_late_minutes' => 0,
            'total_worked_minutes' => 0,
        ];

        $deptStats = [];
        foreach ($employees as $emp) {
            $row = self::calculateDay($emp, $date, $ctx);
            $todayRows[] = $row;

            if ($row['is_workday']) {
                $kpi['scheduled_today']++;
            }
            $st = $row['status'];
            if (in_array($st, ['on_time', 'free_visit'], true)) {
                $kpi['on_time']++;
            } elseif ($st === 'working_now') {
                $kpi['working_now']++;
            } elseif ($st === 'late') {
                $kpi['late']++;
            } elseif ($st === 'early_leave') {
                $kpi['early_leave']++;
            } elseif ($st === 'late_and_early') {
                $kpi['late']++;
                $kpi['early_leave']++;
            } elseif ($st === 'absent') {
                $kpi['absent']++;
            } elseif (in_array($st, ['vacation', 'sick', 'business_trip', 'day_off'], true)) {
                $kpi['leaves']++;
            } elseif (in_array($st, ['weekend', 'holiday', 'free_off'], true)) {
                $kpi['weekend']++;
            }

            $kpi['total_late_minutes'] += $row['late_minutes'];
            $kpi['total_worked_minutes'] += $row['worked_minutes'];

            $dName = $row['department_name'];
            if (!isset($deptStats[$dName])) {
                $deptStats[$dName] = ['department' => $dName, 'on_time' => 0, 'late' => 0, 'absent' => 0, 'late_minutes' => 0];
            }
            if (in_array($st, ['on_time', 'working_now', 'early_leave', 'free_visit'], true)) {
                $deptStats[$dName]['on_time']++;
            } elseif (in_array($st, ['late', 'late_and_early'], true)) {
                $deptStats[$dName]['late']++;
                $deptStats[$dName]['late_minutes'] += $row['late_minutes'];
            } elseif ($st === 'absent') {
                $deptStats[$dName]['absent']++;
            }
        }

        // 14-day trend
        $trend = [];
        for ($i = $trendDays - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime($date . " -$i days"));
            $tOnTime = 0;
            $tLate = 0;
            $tAbsent = 0;
            $tLateMin = 0;
            foreach ($employees as $emp) {
                $r = self::calculateDay($emp, $d, $ctx);
                if (in_array($r['status'], ['on_time', 'working_now', 'early_leave', 'free_visit'], true)) {
                    $tOnTime++;
                } elseif (in_array($r['status'], ['late', 'late_and_early'], true)) {
                    $tLate++;
                    $tLateMin += $r['late_minutes'];
                } elseif ($r['status'] === 'absent') {
                    $tAbsent++;
                }
            }
            $trend[] = [
                'date' => $d,
                'label' => date('d.m', strtotime($d)),
                'on_time' => $tOnTime,
                'late' => $tLate,
                'absent' => $tAbsent,
                'late_minutes' => $tLateMin,
            ];
        }

        // Top-10 latecomers over last 30 days
        $lateMap = [];
        foreach ($employees as $emp) {
            $eid = (int)$emp['id'];
            $lateCnt = 0;
            $lateMin = 0;
            for ($i = 0; $i < 30; $i++) {
                $d = date('Y-m-d', strtotime($date . " -$i days"));
                $r = self::calculateDay($emp, $d, $ctx);
                if ($r['late_minutes'] > 0) {
                    $lateCnt++;
                    $lateMin += $r['late_minutes'];
                }
            }
            if ($lateCnt > 0) {
                $lateMap[] = [
                    'employee_id' => $eid,
                    'full_name' => $emp['full_name'],
                    'department_name' => $emp['department_name'] ?? 'Без отдела',
                    'late_count' => $lateCnt,
                    'late_minutes' => $lateMin,
                ];
            }
        }
        usort($lateMap, static fn($a, $b) => ($b['late_minutes'] <=> $a['late_minutes']) ?: ($b['late_count'] <=> $a['late_count']));
        $topLate = array_slice($lateMap, 0, 10);

        return [
            'date' => $date,
            'kpi' => $kpi,
            'trend' => $trend,
            'top_late' => $topLate,
            'departments_chart' => array_values($deptStats),
            'rows' => $todayRows,
        ];
    }

    public static function getPeriodReport(string $startDate, string $endDate, ?int $serverId = null, ?int $departmentId = null, ?string $search = null, ?int $branchId = null): array
    {
        $ctx = self::loadContext($startDate, $endDate, $serverId, $departmentId, $search, true, $branchId);
        $dates = [];
        $cur = strtotime($startDate);
        $endTs = strtotime($endDate);
        while ($cur <= $endTs) {
            $d = date('Y-m-d', $cur);
            $dow = (int)date('N', $cur);
            $dayNames = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];
            $dates[] = [
                'date' => $d,
                'day_num' => date('d', $cur),
                'short' => date('d.m', $cur),
                'dow' => $dayNames[$dow],
                'is_weekend' => $dow >= 6,
            ];
            $cur += 86400;
        }

        $dailySummary = [];
        foreach ($dates as $dt) {
            $dailySummary[$dt['date']] = [
                'date' => $dt['date'],
                'label' => $dt['short'],
                'on_time' => 0,
                'late' => 0,
                'absent' => 0,
                'late_minutes' => 0,
            ];
        }

        $reportRows = [];
        $totals = [
            'employees' => count($ctx['employees']),
            'workdays' => 0,
            'attended' => 0,
            'late_count' => 0,
            'late_minutes' => 0,
            'early_leave_count' => 0,
            'early_leave_minutes' => 0,
            'absent_count' => 0,
            'leave_days' => 0,
            'planned_minutes' => 0,
            'worked_minutes' => 0,
        ];

        foreach ($ctx['employees'] as $emp) {
            $cells = [];
            $sum = [
                'workdays' => 0,
                'attended' => 0,
                'late_count' => 0,
                'late_minutes' => 0,
                'early_leave_count' => 0,
                'early_leave_minutes' => 0,
                'absent_count' => 0,
                'leave_days' => 0,
                'planned_minutes' => 0,
                'worked_minutes' => 0,
                'overtime_minutes' => 0,
            ];

            foreach ($dates as $dt) {
                $d = $dt['date'];
                $day = self::calculateDay($emp, $d, $ctx);
                $st = $day['status'];

                if ($day['is_workday']) {
                    $sum['workdays']++;
                    $sum['planned_minutes'] += $day['planned_minutes'];
                }
                if (in_array($st, ['on_time', 'working_now', 'late', 'early_leave', 'late_and_early', 'overtime_weekend', 'free_visit'], true)) {
                    $sum['attended']++;
                }
                if ($day['late_minutes'] > 0) {
                    $sum['late_count']++;
                    $sum['late_minutes'] += $day['late_minutes'];
                }
                if ($day['early_leave_minutes'] > 0) {
                    $sum['early_leave_count']++;
                    $sum['early_leave_minutes'] += $day['early_leave_minutes'];
                }
                if ($st === 'absent') {
                    $sum['absent_count']++;
                }
                if (in_array($st, ['vacation', 'sick', 'business_trip', 'day_off'], true)) {
                    $sum['leave_days']++;
                }
                $sum['worked_minutes'] += $day['worked_minutes'];
                $sum['overtime_minutes'] += $day['overtime_minutes'];

                if (in_array($st, ['on_time', 'working_now', 'early_leave', 'free_visit'], true)) {
                    $dailySummary[$d]['on_time']++;
                } elseif (in_array($st, ['late', 'late_and_early'], true)) {
                    $dailySummary[$d]['late']++;
                    $dailySummary[$d]['late_minutes'] += $day['late_minutes'];
                } elseif ($st === 'absent') {
                    $dailySummary[$d]['absent']++;
                }

                $cells[$d] = [
                    'status' => $st,
                    'status_label' => $day['status_label'],
                    'first_in' => $day['first_in'],
                    'last_out' => $day['last_out'],
                    'planned_start' => $day['planned_start'],
                    'planned_end' => $day['planned_end'],
                    'late_minutes' => $day['late_minutes'],
                    'early_leave_minutes' => $day['early_leave_minutes'],
                    'worked_minutes' => $day['worked_minutes'],
                    'schedule_name' => $day['schedule_name'],
                    'missing_exit' => $day['missing_exit'],
                    'notes_count' => $day['notes_count'],
                ];
            }

            foreach (['workdays', 'attended', 'late_count', 'late_minutes', 'early_leave_count', 'early_leave_minutes', 'absent_count', 'leave_days', 'planned_minutes', 'worked_minutes'] as $k) {
                $totals[$k] += $sum[$k];
            }

            $reportRows[] = [
                'employee_id' => (int)$emp['id'],
                'tab_number' => $emp['tab_number'] ?? '',
                'full_name' => $emp['full_name'],
                'server_name' => $emp['server_name'] ?? '',
                'branch_name' => $emp['branch_name'] ?? '',
                'department_name' => $emp['department_name'] ?? 'Без отдела',
                'position' => $emp['position'] ?? '',
                'summary' => $sum,
                'days' => $cells,
            ];
        }

        return [
            'start_date' => $startDate,
            'end_date' => $endDate,
            'dates' => $dates,
            'totals' => $totals,
            'daily_chart' => array_values($dailySummary),
            'rows' => $reportRows,
        ];
    }

    public static function getEmployeeDayPasses(int $employeeId, string $date): array
    {
        $pdo = Database::pdo();
        $empStmt = $pdo->prepare('SELECT e.*, s.name AS server_name FROM employees e LEFT JOIN stopnet_servers s ON s.id = e.server_id WHERE e.id = ?');
        $empStmt->execute([$employeeId]);
        $emp = $empStmt->fetch();
        if (!$emp) {
            return ['error' => 'Сотрудник не найден'];
        }

        $ctx = self::loadContext($date, $date, null, null, null, false);
        $ctx['employees'] = [$emp];
        $calc = self::calculateDay($emp, $date, $ctx);

        $nextDate = date('Y-m-d', strtotime($date . ' +1 day'));
        $evStmt = $pdo->prepare('SELECT * FROM raw_events WHERE employee_id = ? AND event_time >= ? AND event_time <= ? ORDER BY event_time ASC');
        $evStmt->execute([$employeeId, $date . ' 00:00:00', $nextDate . ' 13:00:00']);
        $passes = [];
        $apMap = $ctx['access_points'] ?? [];
        $brMap = $ctx['branches'] ?? [];
        foreach ($evStmt->fetchAll() as $p) {
            $sid = (int)($p['server_id'] ?? 0);
            $pt = trim((string)($p['access_point'] ?? ''));
            $apRow = $apMap[$sid][$pt] ?? null;
            $p['is_kpp'] = self::isKppEvent($p, $apMap);
            $p['display_point'] = ($apRow && !empty($apRow['display_label'])) ? (string)$apRow['display_label'] : $pt;
            $p['branch_name'] = ($apRow && !empty($apRow['branch_id']) && isset($brMap[(int)$apRow['branch_id']]))
                ? (string)$brMap[(int)$apRow['branch_id']]['name']
                : '';
            $passes[] = $p;
        }

        $ovrStmt = $pdo->prepare('SELECT * FROM employee_day_overrides WHERE employee_id = ? AND work_date = ?');
        $ovrStmt->execute([$employeeId, $date]);
        $override = $ovrStmt->fetch() ?: null;

        return [
            'employee' => $emp,
            'day' => $calc,
            'passes' => $passes,
            'override' => $override,
        ];
    }

    public static function getOnsiteData(
        ?int $serverId = null,
        ?int $departmentId = null,
        ?string $search = null,
        string $mode = 'inside',
        ?string $date = null,
        ?string $asOfTime = null,
        ?int $branchId = null
    ): array {
        $pdo = Database::pdo();
        $today = date('Y-m-d');
        $date = ($date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) ? $date : $today;
        $asOfTime = ($asOfTime !== null && preg_match('/^\d{2}:\d{2}$/', $asOfTime))
            ? $asOfTime
            : ($date === $today ? date('H:i') : '23:59');

        $cutoffDt = $date . ' ' . $asOfTime . ':59';
        $windowStart = date('Y-m-d 05:00:00', strtotime($date . ' -1 day'));

        $structure = self::loadStructure($pdo);
        $branches = $structure['branches'];
        $accessPoints = $structure['access_points'];
        $departments = [];
        foreach ($pdo->query('SELECT * FROM departments')->fetchAll() as $d) {
            $departments[(int)$d['id']] = $d;
        }

        $sql = 'SELECT e.*, s.name AS server_name FROM employees e LEFT JOIN stopnet_servers s ON s.id = e.server_id WHERE e.is_active = 1';
        $params = [];
        if ($serverId !== null && $serverId > 0) {
            $sql .= ' AND e.server_id = ?';
            $params[] = $serverId;
        }
        if ($departmentId !== null && $departmentId > 0) {
            $sql .= ' AND e.department_id = ?';
            $params[] = $departmentId;
        }
        $sql .= ' ORDER BY e.department_name ASC, e.full_name ASC';
        $empStmt = $pdo->prepare($sql);
        $empStmt->execute($params);
        $employees = $empStmt->fetchAll();

        if ($search !== null && trim($search) !== '') {
            $q = str_lower(trim($search));
            $employees = array_values(array_filter($employees, static function ($e) use ($q) {
                $hay = str_lower(($e['full_name'] ?? '') . ' ' . ($e['tab_number'] ?? '') . ' ' . ($e['department_name'] ?? '') . ' ' . ($e['position'] ?? '') . ' ' . ($e['card_number'] ?? ''));
                return str_contains($hay, $q);
            }));
        }

        $empIds = array_map(static fn($e) => (int)$e['id'], $employees);
        $eventsByEmp = [];
        $notesByEmp = [];

        if ($empIds !== []) {
            $ph = implode(',', array_fill(0, count($empIds), '?'));
            $evStmt = $pdo->prepare("SELECT * FROM raw_events WHERE employee_id IN ($ph) AND event_time >= ? AND event_time <= ? ORDER BY event_time ASC");
            $evStmt->execute([...$empIds, $windowStart, $cutoffDt]);
            foreach ($evStmt->fetchAll() as $ev) {
                // Only KPP / turnstile events count toward on-site presence & times
                if (!self::isKppEvent($ev, $accessPoints)) {
                    continue;
                }
                $eventsByEmp[(int)$ev['employee_id']][] = $ev;
            }

            $nStmt = $pdo->prepare("SELECT * FROM employee_notes WHERE employee_id IN ($ph) AND work_date = ? ORDER BY created_at DESC");
            $nStmt->execute([...$empIds, $date]);
            foreach ($nStmt->fetchAll() as $nr) {
                $notesByEmp[(int)$nr['employee_id']][] = $nr;
            }
        }

        $nowTs = min(time(), strtotime($cutoffDt));
        $calcCtx = self::loadContext($date, $date, $serverId, $departmentId, $search, false, $branchId);

        $serversById = [];
        foreach ($pdo->query('SELECT id, name FROM stopnet_servers')->fetchAll() as $srvRow) {
            $serversById[(int)$srvRow['id']] = (string)$srvRow['name'];
        }

        $coStmt = $pdo->prepare('SELECT * FROM canteen_overrides WHERE work_date = ? ORDER BY id ASC');
        $coStmt->execute([$date]);
        $overrideByEmp = [];
        $manualEntries = [];
        foreach ($coStmt->fetchAll() as $co) {
            if (!empty($co['employee_id'])) {
                $overrideByEmp[(int)$co['employee_id']] = $co;
            } elseif ((int)$co['include_in_canteen'] === 1) {
                $coSrvId = $co['server_id'] !== null ? (int)$co['server_id'] : null;
                if ($serverId !== null && $serverId > 0 && $coSrvId !== null && $coSrvId !== $serverId) {
                    continue;
                }
                $manualEntries[] = $co;
            }
        }

        $kpi = [
            'date' => $date,
            'as_of' => $asOfTime,
            'inside_now' => 0,
            'canteen_count' => 0,
            'passed_today_total' => 0,
            'exited_today' => 0,
            'late_today' => 0,
            'early_leave_today' => 0,
            'violations_today' => 0,
            'on_field_trip' => 0,
        ];

        $deptMap = [];
        $branchMap = [];
        $allMatchedRows = [];
        $empById = [];
        $matchedEmpIds = [];

        $touchMaps = static function (?int $effBranchId, string $effBranchName, string $sName, string $dName, bool $isPass, bool $isIn, bool $isCanteen, bool $isLate) use (&$deptMap, &$branchMap): void {
            $bName = $effBranchName !== '' ? $effBranchName : 'Без филиала';
            $dKey = $sName . '||' . $bName . '||' . $dName;
            if (!isset($deptMap[$dKey])) {
                $deptMap[$dKey] = [
                    'department_name' => $dName,
                    'branch_name' => $effBranchName,
                    'server_name' => $sName,
                    'inside_count' => 0,
                    'passed_today_count' => 0,
                    'canteen_count' => 0,
                ];
            }
            if ($isPass) {
                $deptMap[$dKey]['passed_today_count']++;
            }
            if ($isIn) {
                $deptMap[$dKey]['inside_count']++;
            }
            if ($isCanteen) {
                $deptMap[$dKey]['canteen_count']++;
            }

            $bKey = $sName . '||' . $bName;
            if (!isset($branchMap[$bKey])) {
                $branchMap[$bKey] = [
                    'branch_id' => $effBranchId,
                    'branch_name' => $bName,
                    'server_name' => $sName,
                    'inside_count' => 0,
                    'passed_today_count' => 0,
                    'canteen_count' => 0,
                    'late_count' => 0,
                ];
            }
            if ($isPass) {
                $branchMap[$bKey]['passed_today_count']++;
            }
            if ($isIn) {
                $branchMap[$bKey]['inside_count']++;
            }
            if ($isCanteen) {
                $branchMap[$bKey]['canteen_count']++;
            }
            if ($isLate) {
                $branchMap[$bKey]['late_count']++;
            }
        };

        foreach ($employees as $emp) {
            $eid = (int)$emp['id'];
            $empById[$eid] = $emp;
            $evs = $eventsByEmp[$eid] ?? [];
            if ($evs === []) {
                continue;
            }

            [$effBranchId, $effBranchName] = self::resolveEmployeeBranch($emp, $departments, $branches, $evs, $accessPoints);
            if ($branchId !== null && $branchId > 0 && $effBranchId !== $branchId) {
                continue;
            }
            $emp['effective_branch_id'] = $effBranchId;
            $emp['branch_name'] = $effBranchName;

            $todayEvs = [];
            $yestEvs = [];
            foreach ($evs as $ev) {
                if (substr((string)$ev['event_time'], 0, 10) === $date) {
                    $todayEvs[] = $ev;
                } else {
                    $yestEvs[] = $ev;
                }
            }

            $lastYestDir = $yestEvs !== [] ? (string)$yestEvs[count($yestEvs) - 1]['direction'] : null;
            $fromNightShift = ($lastYestDir === 'in');
            $hasTodayEntry = false;
            foreach ($todayEvs as $te) {
                if ((string)$te['direction'] !== 'out') {
                    $hasTodayEntry = true;
                    break;
                }
            }
            $isNightShiftContinuation = ($fromNightShift && !$hasTodayEntry);

            if ($todayEvs === [] && !$fromNightShift) {
                continue;
            }

            $lastEv = $evs[count($evs) - 1];
            $lastDir = (string)$lastEv['direction'];
            if ($lastDir === 'in') {
                $isInside = true;
            } elseif ($lastDir === 'out') {
                $isInside = false;
            } else {
                $isInside = (count($todayEvs) % 2 === 1);
            }

            // Earliest KPP entry relevant for today
            $firstInEv = null;
            if ($fromNightShift && $yestEvs !== []) {
                foreach ($yestEvs as $ye) {
                    if ($ye['direction'] === 'in') {
                        $firstInEv = $ye;
                    }
                }
            }
            if ($firstInEv === null && $todayEvs !== []) {
                $firstInEv = $todayEvs[0];
            }
            if ($firstInEv === null) {
                $firstInEv = $evs[0];
            }

            $firstInTs = strtotime((string)$firstInEv['event_time']);
            $lastTs = strtotime((string)$lastEv['event_time']);
            $endRefTs = $isInside ? max($nowTs, $lastTs) : $lastTs;
            $minutesOnsite = max(0, (int)round(($endRefTs - $firstInTs) / 60));

            $empNotes = $notesByEmp[$eid] ?? [];
            $hasFieldTrip = false;
            $noteComment = '';
            foreach ($empNotes as $nr) {
                if ($noteComment === '') {
                    $noteComment = (string)$nr['comment'];
                }
                if ($nr['category'] === 'field_trip') {
                    $hasFieldTrip = true;
                }
            }

            $dayCalc = ($todayEvs !== [] && !$isNightShiftContinuation) ? self::calculateDay($emp, $date, $calcCtx, $cutoffDt) : null;
            $lateMinutes = $dayCalc ? (int)$dayCalc['late_minutes'] : 0;
            $earlyLeaveMinutes = $dayCalc ? (int)$dayCalc['early_leave_minutes'] : 0;
            $hasViolation = ($lateMinutes > 0 || $earlyLeaveMinutes > 0);

            if ($isInside) {
                $kpi['inside_now']++;
            } else {
                $kpi['exited_today']++;
            }
            $kpi['passed_today_total']++;
            if ($lateMinutes > 0) {
                $kpi['late_today']++;
            }
            if ($earlyLeaveMinutes > 0) {
                $kpi['early_leave_today']++;
            }
            if ($hasViolation) {
                $kpi['violations_today']++;
            }
            if ($hasFieldTrip) {
                $kpi['on_field_trip']++;
            }

            $dName = (string)($emp['department_name'] ?: 'Без отдела');
            $sName = (string)($emp['server_name'] ?: '');

            $canteenIncluded = $isInside;
            $canteenManual = false;
            $canteenOverrideId = null;
            if (isset($overrideByEmp[$eid])) {
                $canteenIncluded = ((int)$overrideByEmp[$eid]['include_in_canteen'] === 1);
                $canteenManual = true;
                $canteenOverrideId = (int)$overrideByEmp[$eid]['id'];
            }
            if ($canteenIncluded) {
                $kpi['canteen_count']++;
            }

            $touchMaps($effBranchId, $effBranchName, $sName, $dName, true, $isInside, $canteenIncluded, $lateMinutes > 0);
            $matchedEmpIds[$eid] = true;

            $sid = (int)$emp['server_id'];
            $ptRaw = (string)($firstInEv['access_point'] ?: $lastEv['access_point'] ?: 'Турникет');
            $ptLabel = self::formatAccessPointLabel($sid, $ptRaw, $accessPoints);

            $onLunch = false;
            if ($isNightShiftContinuation && !$hasFieldTrip) {
                $statusLabel = $isInside ? 'На территории (ноч.)' : 'Вышел (ноч.)';
            } else {
                $statusLabel = $isInside
                    ? ($hasFieldTrip ? 'Выезд / на территории' : 'На территории')
                    : ($hasFieldTrip ? 'Выехал (вне КПП)' : 'Вышел');
            }

            if (!$isInside && !$hasFieldTrip && $dayCalc && !empty($dayCalc['break_start']) && !empty($dayCalc['break_end'])) {
                $bs = (string)$dayCalc['break_start'];
                $be = (string)$dayCalc['break_end'];
                $inLunchWindow = ($bs <= $be)
                    ? ($asOfTime >= $bs && $asOfTime <= $be)
                    : ($asOfTime >= $bs || $asOfTime <= $be);
                if ($inLunchWindow) {
                    $lastHm = substr((string)$lastEv['event_time'], 11, 5);
                    $lastTsCheck = strtotime($date . ' ' . $lastHm . ':00');
                    $bsTsCheck = strtotime($date . ' ' . $bs . ':00');
                    if ($lastTsCheck >= $bsTsCheck - 1800) {
                        $onLunch = true;
                        $statusLabel = 'На обеде (' . $bs . '–' . $be . ')';
                    }
                }
            }

            $allMatchedRows[] = [
                'employee_id' => $eid,
                'server_id' => $sid,
                'tab_number' => (string)($emp['tab_number'] ?? ''),
                'full_name' => (string)$emp['full_name'],
                'position' => (string)($emp['position'] ?? ''),
                'department_name' => $dName,
                'branch_id' => $effBranchId,
                'branch_name' => $effBranchName,
                'server_name' => $sName,
                'access_point' => $ptLabel,
                'first_in' => substr((string)$firstInEv['event_time'], 11, 5),
                'first_in_date' => substr((string)$firstInEv['event_time'], 0, 10),
                'last_event_time' => substr((string)$lastEv['event_time'], 11, 5),
                'last_direction' => $lastDir,
                'passes_count' => count($todayEvs) > 0 ? count($todayEvs) : 1,
                'minutes_onsite' => $minutesOnsite,
                'late_minutes' => $lateMinutes,
                'early_leave_minutes' => $earlyLeaveMinutes,
                'planned_start' => $dayCalc['planned_start'] ?? null,
                'planned_end' => $dayCalc['planned_end'] ?? null,
                'attendance_mode' => (string)($emp['attendance_mode'] ?? 'schedule'),
                'is_inside' => $isInside,
                'on_lunch' => $onLunch,
                'from_night_shift' => $isNightShiftContinuation,
                'has_field_trip' => $hasFieldTrip,
                'note_comment' => $noteComment,
                'status_label' => $statusLabel,
                'canteen_included' => $canteenIncluded,
                'canteen_manual' => $canteenManual,
                'canteen_override_id' => $canteenOverrideId,
                'is_manual_entry' => false,
            ];
        }

        // Manual canteen additions for employees who have no KPP pass today
        foreach ($overrideByEmp as $eid => $ov) {
            if (isset($matchedEmpIds[$eid]) || (int)$ov['include_in_canteen'] !== 1) {
                continue;
            }
            $emp = $empById[$eid] ?? null;
            if (!$emp) {
                continue;
            }
            [$effBranchId, $effBranchName] = self::resolveEmployeeBranch($emp, $departments, $branches, [], $accessPoints);
            if ($branchId !== null && $branchId > 0 && $effBranchId !== $branchId) {
                continue;
            }
            $dName = (string)($emp['department_name'] ?: 'Без отдела');
            $sName = (string)($emp['server_name'] ?: '');
            $kpi['canteen_count']++;
            $touchMaps($effBranchId, $effBranchName, $sName, $dName, false, false, true, false);

            $allMatchedRows[] = [
                'employee_id' => $eid,
                'server_id' => (int)$emp['server_id'],
                'tab_number' => (string)($emp['tab_number'] ?? ''),
                'full_name' => (string)$emp['full_name'],
                'position' => (string)($emp['position'] ?? ''),
                'department_name' => $dName,
                'branch_id' => $effBranchId,
                'branch_name' => $effBranchName,
                'server_name' => $sName,
                'access_point' => 'Добавлен вручную',
                'first_in' => '—',
                'first_in_date' => $date,
                'last_event_time' => '—',
                'last_direction' => 'none',
                'passes_count' => 0,
                'minutes_onsite' => 0,
                'late_minutes' => 0,
                'early_leave_minutes' => 0,
                'planned_start' => null,
                'planned_end' => null,
                'attendance_mode' => (string)($emp['attendance_mode'] ?? 'schedule'),
                'is_inside' => false,
                'on_lunch' => false,
                'from_night_shift' => false,
                'has_field_trip' => false,
                'note_comment' => (string)($ov['comment'] ?? ''),
                'status_label' => 'Добавлен в столовую вручную',
                'canteen_included' => true,
                'canteen_manual' => true,
                'canteen_override_id' => (int)$ov['id'],
                'is_manual_entry' => true,
            ];
        }

        // Manual guest/contractor entries without an employee record
        if (($departmentId === null || $departmentId <= 0) && ($branchId === null || $branchId <= 0)) {
            $qSearch = ($search !== null && trim($search) !== '') ? str_lower(trim($search)) : '';
            foreach ($manualEntries as $me) {
                $mName = (string)($me['manual_name'] ?? '');
                $mDept = (string)($me['manual_department'] ?: 'Вне штата / Гости');
                $mComment = (string)($me['comment'] ?? '');
                if ($qSearch !== '') {
                    $hay = str_lower($mName . ' ' . $mDept . ' ' . $mComment);
                    if (!str_contains($hay, $qSearch)) {
                        continue;
                    }
                }
                $mSrvId = $me['server_id'] !== null ? (int)$me['server_id'] : null;
                $sName = $mSrvId !== null ? ($serversById[$mSrvId] ?? '') : '';
                $kpi['canteen_count']++;
                $touchMaps(null, '', $sName, $mDept, false, false, true, false);

                $allMatchedRows[] = [
                    'employee_id' => null,
                    'server_id' => $mSrvId,
                    'tab_number' => '',
                    'full_name' => $mName,
                    'position' => 'Вручную',
                    'department_name' => $mDept,
                    'branch_id' => null,
                    'branch_name' => '',
                    'server_name' => $sName,
                    'access_point' => 'Ручной ввод',
                    'first_in' => '—',
                    'first_in_date' => $date,
                    'last_event_time' => '—',
                    'last_direction' => 'none',
                    'passes_count' => 0,
                    'minutes_onsite' => 0,
                    'late_minutes' => 0,
                    'early_leave_minutes' => 0,
                    'planned_start' => null,
                    'planned_end' => null,
                    'attendance_mode' => 'free',
                    'is_inside' => false,
                    'on_lunch' => false,
                    'from_night_shift' => false,
                    'has_field_trip' => false,
                    'note_comment' => $mComment,
                    'status_label' => 'Добавлен вручную',
                    'canteen_included' => true,
                    'canteen_manual' => true,
                    'canteen_override_id' => (int)$me['id'],
                    'is_manual_entry' => true,
                ];
            }
        }

        $filteredRows = array_values(array_filter($allMatchedRows, static function ($r) use ($mode) {
            if ($mode === 'canteen') {
                return $r['canteen_included'] === true;
            }
            if ($mode === 'inside') {
                return $r['is_inside'] === true;
            }
            if ($mode === 'exited') {
                return $r['is_inside'] === false && empty($r['is_manual_entry']);
            }
            if ($mode === 'passed_today') {
                return empty($r['is_manual_entry']);
            }
            if ($mode === 'late_today') {
                return $r['late_minutes'] > 0;
            }
            if ($mode === 'early_leave') {
                return $r['early_leave_minutes'] > 0;
            }
            if ($mode === 'violations') {
                return $r['late_minutes'] > 0 || $r['early_leave_minutes'] > 0;
            }
            return true;
        }));

        $canteenRows = array_values(array_filter($allMatchedRows, static fn($r) => $r['canteen_included'] === true));

        $byDepartment = array_values($deptMap);
        usort($byDepartment, static fn($a, $b) => strcmp($a['department_name'], $b['department_name']));
        $byBranch = array_values($branchMap);
        usort($byBranch, static fn($a, $b) => strcmp($a['server_name'] . $a['branch_name'], $b['server_name'] . $b['branch_name']));

        return [
            'mode' => $mode,
            'kpi' => $kpi,
            'by_branch' => $byBranch,
            'by_department' => $byDepartment,
            'rows' => $filteredRows,
            'canteen_rows' => $canteenRows,
        ];
    }

    private static function normalizeManualTime(string $date, string $val, bool $allowFull): string
    {
        $val = trim($val);
        if (preg_match('/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}/', $val)) {
            return strlen($val) === 16 ? $val . ':00' : $val;
        }
        if (preg_match('/^\d{1,2}:\d{2}$/', $val)) {
            if (strlen($val) === 4) {
                $val = '0' . $val;
            }
            return $date . ' ' . $val . ':00';
        }
        return $date . ' 08:00:00';
    }
}
