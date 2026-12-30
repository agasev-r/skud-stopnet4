<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Database;
use App\Services\AttendanceCalculator;

final class ScheduleController
{
    public static function index(): void
    {
        Auth::requireUser();
        $rows = Database::pdo()->query('SELECT * FROM schedules ORDER BY id')->fetchAll();
        foreach ($rows as &$r) {
            $r['rules'] = json_decode((string)$r['rules_json'], true) ?: [];
        }
        json_response(['schedules' => $rows]);
    }

    public static function create(): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        $b = read_json_body();
        $data = self::validate($b);
        $now = Database::now();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO schedules (name, type, rules_json, grace_late_minutes, grace_early_minutes, break_minutes, color, description, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $data['name'],
            $data['type'],
            $data['rules_json'],
            $data['grace_late_minutes'],
            $data['grace_early_minutes'],
            $data['break_minutes'],
            $data['color'],
            $data['description'],
            $now,
            $now,
        ]);
        json_response(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
    }

    public static function update(int $id): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        $b = read_json_body();
        $data = self::validate($b);
        Database::pdo()->prepare(
            'UPDATE schedules SET name = ?, type = ?, rules_json = ?, grace_late_minutes = ?, grace_early_minutes = ?, break_minutes = ?, color = ?, description = ?, updated_at = ? WHERE id = ?'
        )->execute([
            $data['name'],
            $data['type'],
            $data['rules_json'],
            $data['grace_late_minutes'],
            $data['grace_early_minutes'],
            $data['break_minutes'],
            $data['color'],
            $data['description'],
            Database::now(),
            $id,
        ]);
        json_response(['ok' => true]);
    }

    public static function delete(int $id): void
    {
        Auth::requireUser(['admin']);
        Auth::verifyCsrf();
        $pdo = Database::pdo();
        $count = (int)$pdo->query('SELECT COUNT(*) FROM schedules')->fetchColumn();
        if ($count <= 1) {
            json_response(['error' => 'Нельзя удалить единственный график в системе'], 422);
        }
        $pdo->prepare('DELETE FROM schedules WHERE id = ?')->execute([$id]);
        json_response(['ok' => true]);
    }

    public static function listHolidays(): void
    {
        Auth::requireUser();
        $rows = Database::pdo()->query('SELECT * FROM holidays ORDER BY holiday_date DESC')->fetchAll();
        json_response(['holidays' => $rows]);
    }

    public static function saveHoliday(): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        $b = read_json_body();
        $date = trim((string)($b['holiday_date'] ?? ''));
        $name = trim((string)($b['name'] ?? ''));
        $isWork = !empty($b['is_working_day']) ? 1 : 0;
        $shortMin = max(0, (int)($b['shortened_minutes'] ?? 0));

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $name === '') {
            json_response(['error' => 'Укажите дату и название праздника/переноса'], 422);
        }

        $pdo = Database::pdo();
        $ex = $pdo->prepare('SELECT id FROM holidays WHERE holiday_date = ?');
        $ex->execute([$date]);
        if ($row = $ex->fetch()) {
            $pdo->prepare('UPDATE holidays SET name = ?, is_working_day = ?, shortened_minutes = ? WHERE id = ?')
                ->execute([$name, $isWork, $shortMin, (int)$row['id']]);
        } else {
            $pdo->prepare('INSERT INTO holidays (holiday_date, name, is_working_day, shortened_minutes) VALUES (?, ?, ?, ?)')
                ->execute([$date, $name, $isWork, $shortMin]);
        }
        json_response(['ok' => true]);
    }

    public static function deleteHoliday(int $id): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        Database::pdo()->prepare('DELETE FROM holidays WHERE id = ?')->execute([$id]);
        json_response(['ok' => true]);
    }

    private static function calcBreakMinutes(?string $start, ?string $end, int $fallback): int
    {
        $s = trim((string)$start);
        $e = trim((string)$end);
        if (!preg_match('/^\d{1,2}:\d{2}$/', $s) || !preg_match('/^\d{1,2}:\d{2}$/', $e)) {
            return max(0, $fallback);
        }
        [$sh, $sm] = array_map('intval', explode(':', $s));
        [$eh, $em] = array_map('intval', explode(':', $e));
        $startMin = $sh * 60 + $sm;
        $endMin = $eh * 60 + $em;
        $diff = $endMin - $startMin;
        if ($diff < 0) {
            $diff += 1440;
        }
        return max(0, min(360, $diff));
    }

    private static function normalizeHm(?string $val): ?string
    {
        $v = trim((string)$val);
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $v, $m)) {
            return null;
        }
        $h = (int)$m[1];
        $min = (int)$m[2];
        if ($h > 23 || $min > 59) {
            return null;
        }
        return sprintf('%02d:%02d', $h, $min);
    }

    private static function validate(array $b): array
    {
        $name = trim((string)($b['name'] ?? ''));
        $type = (string)($b['type'] ?? 'weekly');
        $rules = $b['rules'] ?? null;
        if ($name === '' || !in_array($type, ['weekly', 'cycle', 'auto'], true) || !is_array($rules)) {
            json_response(['error' => 'Заполните название, тип и правила графика'], 422);
        }

        if ($type === 'auto') {
            $normalized = AttendanceCalculator::normalizeAutoConfig($rules);
            $rules = ['shifts' => $normalized];
            $defaultBreakMin = (int)($normalized['shift_8']['break'] ?? 0);
            return [
                'name' => $name,
                'type' => 'auto',
                'rules_json' => json_encode($rules, JSON_UNESCAPED_UNICODE),
                'grace_late_minutes' => max(0, (int)($b['grace_late_minutes'] ?? 5)),
                'grace_early_minutes' => max(0, (int)($b['grace_early_minutes'] ?? 5)),
                'break_minutes' => max(0, $defaultBreakMin),
                'color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string)($b['color'] ?? '')) ? (string)$b['color'] : '#0891b2',
                'description' => trim((string)($b['description'] ?? '')),
            ];
        }

        $rootBreakStart = self::normalizeHm($rules['break_start'] ?? ($b['break_start'] ?? null));
        $rootBreakEnd = self::normalizeHm($rules['break_end'] ?? ($b['break_end'] ?? null));
        if ($rootBreakStart !== null && $rootBreakEnd !== null) {
            $rules['break_start'] = $rootBreakStart;
            $rules['break_end'] = $rootBreakEnd;
        } else {
            unset($rules['break_start'], $rules['break_end']);
        }
        $defaultBreakMin = self::calcBreakMinutes($rootBreakStart, $rootBreakEnd, max(0, (int)($b['break_minutes'] ?? 30)));

        if ($type === 'weekly' && isset($rules['days']) && is_array($rules['days'])) {
            foreach ($rules['days'] as $k => $dRule) {
                if (!is_array($dRule) || empty($dRule['work'])) {
                    continue;
                }
                $st = self::normalizeHm($dRule['start'] ?? null) ?? '08:00';
                $en = self::normalizeHm($dRule['end'] ?? null) ?? '16:30';
                $dRule['start'] = $st;
                $dRule['end'] = $en;
                $dRule['overnight'] = !empty($dRule['overnight']) || ($en <= $st);
                $bs = self::normalizeHm($dRule['break_start'] ?? $rootBreakStart);
                $be = self::normalizeHm($dRule['break_end'] ?? $rootBreakEnd);
                if ($bs !== null && $be !== null) {
                    $dRule['break_start'] = $bs;
                    $dRule['break_end'] = $be;
                    $dRule['break'] = self::calcBreakMinutes($bs, $be, (int)($dRule['break'] ?? $defaultBreakMin));
                } else {
                    unset($dRule['break_start'], $dRule['break_end']);
                    $dRule['break'] = max(0, (int)($dRule['break'] ?? $defaultBreakMin));
                }
                $rules['days'][$k] = $dRule;
            }
        } elseif ($type === 'cycle' && isset($rules['cycle']) && is_array($rules['cycle'])) {
            foreach ($rules['cycle'] as $idx => $slot) {
                if (!is_array($slot) || empty($slot['work'])) {
                    continue;
                }
                $st = self::normalizeHm($slot['start'] ?? null) ?? '08:00';
                $en = self::normalizeHm($slot['end'] ?? null) ?? '20:00';
                $slot['start'] = $st;
                $slot['end'] = $en;
                $slot['overnight'] = !empty($slot['overnight']) || ($en <= $st);
                $bs = self::normalizeHm($slot['break_start'] ?? $rootBreakStart);
                $be = self::normalizeHm($slot['break_end'] ?? $rootBreakEnd);
                if ($bs !== null && $be !== null) {
                    $slot['break_start'] = $bs;
                    $slot['break_end'] = $be;
                    $slot['break'] = self::calcBreakMinutes($bs, $be, (int)($slot['break'] ?? $defaultBreakMin));
                } else {
                    unset($slot['break_start'], $slot['break_end']);
                    $slot['break'] = max(0, (int)($slot['break'] ?? $defaultBreakMin));
                }
                $rules['cycle'][$idx] = $slot;
            }
        }

        return [
            'name' => $name,
            'type' => $type,
            'rules_json' => json_encode($rules, JSON_UNESCAPED_UNICODE),
            'grace_late_minutes' => max(0, (int)($b['grace_late_minutes'] ?? 5)),
            'grace_early_minutes' => max(0, (int)($b['grace_early_minutes'] ?? 5)),
            'break_minutes' => $defaultBreakMin,
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string)($b['color'] ?? '')) ? (string)$b['color'] : '#2563eb',
            'description' => trim((string)($b['description'] ?? '')),
        ];
    }
}
