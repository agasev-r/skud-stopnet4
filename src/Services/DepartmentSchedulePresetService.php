<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Enterprise schedule presets and automatic department/position assignment.
 */
final class DepartmentSchedulePresetService
{
    public const PRESET_DEFINITIONS = [
        'five_day_0800' => [
            'name' => 'Пятидневка 08:00–16:30',
            'type' => 'weekly',
            'grace_late_minutes' => 5,
            'grace_early_minutes' => 5,
            'break_minutes' => 30,
            'color' => '#2563eb',
            'description' => 'Стандартный 5-дневный график (Пн–Пт 08:00–16:30, обед 12:00–12:30)',
        ],
        'cleaner_0600' => [
            'name' => 'Уборщики 06:00–14:30',
            'type' => 'weekly',
            'grace_late_minutes' => 5,
            'grace_early_minutes' => 5,
            'break_minutes' => 30,
            'color' => '#0891b2',
            'description' => '5-дневный график уборщиков (Пн–Пт 06:00–14:30, обед 10:00–10:30)',
        ],
        'duty_24h' => [
            'name' => 'Суточный 08:00–08:00 (авто)',
            'type' => 'auto',
            'grace_late_minutes' => 5,
            'grace_early_minutes' => 5,
            'break_minutes' => 60,
            'color' => '#9333ea',
            'description' => 'Автоопределение: 8ч (08:00–16:30), 12ч день (08:00–20:00), 12ч ночь (20:00–08:00), сутки (08:00–08:00)',
        ],
        'mixed_8_24' => [
            'name' => 'Смешанный 8ч / 12ч / 24ч (авто)',
            'type' => 'auto',
            'grace_late_minutes' => 5,
            'grace_early_minutes' => 5,
            'break_minutes' => 30,
            'color' => '#ea580c',
            'description' => 'Смешанное подразделение: 8ч (08:00–16:30), 12ч день (08:00–20:00), 12ч ночь (20:00–08:00), сутки (08:00–08:00) — автоопределение',
        ],
        'shift_12h' => [
            'name' => 'Сменный 12ч: 08–20 / 20–08 (авто)',
            'type' => 'auto',
            'grace_late_minutes' => 5,
            'grace_early_minutes' => 5,
            'break_minutes' => 60,
            'color' => '#d97706',
            'description' => 'Автоопределение: 8ч (08:00–16:30), 12ч день (08:00–20:00), 12ч ночь (20:00–08:00), сутки (08:00–08:00)',
        ],
        'plant_auto' => [
            'name' => 'Сменный цех (08–16:30 / 08–20 / 20–08 / Сутки, авто)',
            'type' => 'auto',
            'grace_late_minutes' => 5,
            'grace_early_minutes' => 5,
            'break_minutes' => 60,
            'color' => '#7c3aed',
            'description' => 'Заводские смены: 08:00–20:00, 20:00–08:00, сутки 08:00–08:00, при простое 08:00–16:30',
        ],
        'guard_pso_24h' => [
            'name' => 'Охрана / ПСО (сутки 08:00–08:00, своб. КПП)',
            'type' => 'auto',
            'grace_late_minutes' => 15,
            'grace_early_minutes' => 15,
            'break_minutes' => 0,
            'color' => '#475569',
            'description' => 'Пожарно-сторожевая охрана / ПСО: сутки 08:00–08:00 (1/3), свободные проходы через КПП',
        ],
    ];

    /**
     * Build JSON rules array for a preset code.
     */
    public static function buildRulesForCode(string $code): array
    {
        return match ($code) {
            'five_day_0800' => [
                'break_start' => '12:00',
                'break_end' => '12:30',
                'days' => [
                    '1' => ['work' => true, 'start' => '08:00', 'end' => '16:30', 'break_start' => '12:00', 'break_end' => '12:30', 'break' => 30],
                    '2' => ['work' => true, 'start' => '08:00', 'end' => '16:30', 'break_start' => '12:00', 'break_end' => '12:30', 'break' => 30],
                    '3' => ['work' => true, 'start' => '08:00', 'end' => '16:30', 'break_start' => '12:00', 'break_end' => '12:30', 'break' => 30],
                    '4' => ['work' => true, 'start' => '08:00', 'end' => '16:30', 'break_start' => '12:00', 'break_end' => '12:30', 'break' => 30],
                    '5' => ['work' => true, 'start' => '08:00', 'end' => '16:30', 'break_start' => '12:00', 'break_end' => '12:30', 'break' => 30],
                    '6' => ['work' => false],
                    '7' => ['work' => false],
                ],
            ],
            'cleaner_0600' => [
                'break_start' => '10:00',
                'break_end' => '10:30',
                'days' => [
                    '1' => ['work' => true, 'start' => '06:00', 'end' => '14:30', 'break_start' => '10:00', 'break_end' => '10:30', 'break' => 30],
                    '2' => ['work' => true, 'start' => '06:00', 'end' => '14:30', 'break_start' => '10:00', 'break_end' => '10:30', 'break' => 30],
                    '3' => ['work' => true, 'start' => '06:00', 'end' => '14:30', 'break_start' => '10:00', 'break_end' => '10:30', 'break' => 30],
                    '4' => ['work' => true, 'start' => '06:00', 'end' => '14:30', 'break_start' => '10:00', 'break_end' => '10:30', 'break' => 30],
                    '5' => ['work' => true, 'start' => '06:00', 'end' => '14:30', 'break_start' => '10:00', 'break_end' => '10:30', 'break' => 30],
                    '6' => ['work' => false],
                    '7' => ['work' => false],
                ],
            ],
            'duty_24h' => [
                'off_day_behavior' => 'shift_off',
                'free_passes' => false,
                'break_start' => '12:00',
                'break_end' => '13:00',
                'shifts' => [
                    [
                        'label' => 'День 08:00–16:30',
                        'start' => '08:00',
                        'end' => '16:30',
                        'overnight' => false,
                        'is_24h' => false,
                        'break_start' => '12:00',
                        'break_end' => '12:30',
                        'break' => 30,
                    ],
                    [
                        'label' => 'Смена 08:00–20:00',
                        'start' => '08:00',
                        'end' => '20:00',
                        'overnight' => false,
                        'is_24h' => false,
                        'break_start' => '12:00',
                        'break_end' => '13:00',
                        'break' => 60,
                    ],
                    [
                        'label' => 'Ночь 20:00–08:00',
                        'start' => '20:00',
                        'end' => '08:00',
                        'overnight' => true,
                        'is_24h' => false,
                        'break_start' => '01:00',
                        'break_end' => '02:00',
                        'break' => 60,
                    ],
                    [
                        'label' => 'Сутки 08:00–08:00',
                        'start' => '08:00',
                        'end' => '08:00',
                        'overnight' => true,
                        'is_24h' => true,
                        'break_start' => '12:00',
                        'break_end' => '13:00',
                        'break' => 60,
                    ],
                ],
            ],
            'mixed_8_24' => [
                'off_day_behavior' => 'infer_from_history',
                'free_passes' => false,
                'break_start' => '12:00',
                'break_end' => '12:30',
                'shifts' => [
                    [
                        'label' => 'День 08:00–16:30',
                        'start' => '08:00',
                        'end' => '16:30',
                        'overnight' => false,
                        'is_24h' => false,
                        'break_start' => '12:00',
                        'break_end' => '12:30',
                        'break' => 30,
                    ],
                    [
                        'label' => 'Смена 08:00–20:00',
                        'start' => '08:00',
                        'end' => '20:00',
                        'overnight' => false,
                        'is_24h' => false,
                        'break_start' => '12:00',
                        'break_end' => '13:00',
                        'break' => 60,
                    ],
                    [
                        'label' => 'Ночь 20:00–08:00',
                        'start' => '20:00',
                        'end' => '08:00',
                        'overnight' => true,
                        'is_24h' => false,
                        'break_start' => '01:00',
                        'break_end' => '02:00',
                        'break' => 60,
                    ],
                    [
                        'label' => 'Сутки 08:00–08:00',
                        'start' => '08:00',
                        'end' => '08:00',
                        'overnight' => true,
                        'is_24h' => true,
                        'break_start' => '12:00',
                        'break_end' => '13:00',
                        'break' => 60,
                    ],
                ],
            ],
            'shift_12h' => [
                'off_day_behavior' => 'shift_off',
                'free_passes' => false,
                'break_start' => '12:00',
                'break_end' => '13:00',
                'shifts' => [
                    [
                        'label' => 'День 08:00–16:30',
                        'start' => '08:00',
                        'end' => '16:30',
                        'overnight' => false,
                        'is_24h' => false,
                        'break_start' => '12:00',
                        'break_end' => '12:30',
                        'break' => 30,
                    ],
                    [
                        'label' => 'Смена 08:00–20:00',
                        'start' => '08:00',
                        'end' => '20:00',
                        'overnight' => false,
                        'is_24h' => false,
                        'break_start' => '12:00',
                        'break_end' => '13:00',
                        'break' => 60,
                    ],
                    [
                        'label' => 'Ночь 20:00–08:00',
                        'start' => '20:00',
                        'end' => '08:00',
                        'overnight' => true,
                        'is_24h' => false,
                        'break_start' => '01:00',
                        'break_end' => '02:00',
                        'break' => 60,
                    ],
                    [
                        'label' => 'Сутки 08:00–08:00',
                        'start' => '08:00',
                        'end' => '08:00',
                        'overnight' => true,
                        'is_24h' => true,
                        'break_start' => '12:00',
                        'break_end' => '13:00',
                        'break' => 60,
                    ],
                ],
            ],
            'plant_auto' => [
                'off_day_behavior' => 'shift_off',
                'free_passes' => false,
                'break_start' => '12:00',
                'break_end' => '13:00',
                'shifts' => [
                    [
                        'label' => 'День 08:00–16:30',
                        'start' => '08:00',
                        'end' => '16:30',
                        'overnight' => false,
                        'is_24h' => false,
                        'break_start' => '12:00',
                        'break_end' => '12:30',
                        'break' => 30,
                    ],
                    [
                        'label' => 'Смена 08:00–20:00',
                        'start' => '08:00',
                        'end' => '20:00',
                        'overnight' => false,
                        'is_24h' => false,
                        'break_start' => '12:00',
                        'break_end' => '13:00',
                        'break' => 60,
                    ],
                    [
                        'label' => 'Ночь 20:00–08:00',
                        'start' => '20:00',
                        'end' => '08:00',
                        'overnight' => true,
                        'is_24h' => false,
                        'break_start' => '01:00',
                        'break_end' => '02:00',
                        'break' => 60,
                    ],
                    [
                        'label' => 'Сутки 08:00–08:00',
                        'start' => '08:00',
                        'end' => '08:00',
                        'overnight' => true,
                        'is_24h' => true,
                        'break_start' => '12:00',
                        'break_end' => '13:00',
                        'break' => 60,
                    ],
                ],
            ],
            'guard_pso_24h' => [
                'off_day_behavior' => 'shift_off',
                'free_passes' => true,
                'shifts' => [
                    [
                        'label' => 'Сутки 08:00–08:00',
                        'start' => '08:00',
                        'end' => '08:00',
                        'overnight' => true,
                        'is_24h' => true,
                        'break' => 0,
                    ],
                ],
            ],
            default => [],
        };
    }

    /**
     * Ensure all enterprise schedule presets exist in `schedules`, matching by name.
     *
     * @return array<string, int> Map of preset code => schedule id
     */
    public static function ensurePresetSchedules(PDO $pdo, int &$createdCount = 0): array
    {
        $existingByName = [];
        foreach ($pdo->query('SELECT id, name FROM schedules ORDER BY id')->fetchAll() as $row) {
            $existingByName[mb_strtolower(trim((string)$row['name']), 'UTF-8')] = (int)$row['id'];
        }

        $now = date('Y-m-d H:i:s');
        $ins = $pdo->prepare(
            'INSERT INTO schedules (name, type, rules_json, grace_late_minutes, grace_early_minutes, break_minutes, color, description, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $map = [];
        $createdCount = 0;
        foreach (self::PRESET_DEFINITIONS as $code => $def) {
            $key = mb_strtolower(trim($def['name']), 'UTF-8');
            if (isset($existingByName[$key])) {
                $map[$code] = $existingByName[$key];
                continue;
            }
            $rulesJson = json_encode(self::buildRulesForCode($code), JSON_UNESCAPED_UNICODE);
            $ins->execute([
                $def['name'],
                $def['type'],
                $rulesJson,
                $def['grace_late_minutes'],
                $def['grace_early_minutes'],
                $def['break_minutes'],
                $def['color'],
                $def['description'],
                $now,
                $now,
            ]);
            $id = (int)$pdo->lastInsertId();
            $map[$code] = $id;
            $existingByName[$key] = $id;
            $createdCount++;
        }

        return $map;
    }

    /**
     * Match a department name to a preset code (case-insensitive UTF-8).
     * Checks occupational safety ("охорона праці") before guard ("пожежно-сторожева охорона" / "ПСО").
     */
    public static function matchDepartmentScheduleCode(string $deptName): ?string
    {
        $name = trim($deptName);
        if ($name === '') {
            return null;
        }

        if (preg_match('/(прибиральн|уборщ)/iu', $name)) {
            return 'cleaner_0600';
        }

        if (preg_match('/(виробничого\s+цех|производственного\s+цех)/iu', $name)) {
            return 'mixed_8_24';
        }

        if (preg_match('/(адміністрац|администрац|бухгалтер|відділ\s+збут|отдел\s+сбыт|відділ\s+логист|відділ\s+логіст|отдел\s+логист|відділ\s+постачан|отдел\s+снабж|постачан|керівник|руководител|охорона\s+прац|охрана\s+труд|специалист|спеціаліст|основное\s+подразделение|основний\s+підрозділ)/iu', $name)) {
            return 'five_day_0800';
        }

        if (preg_match('/(пожежно[- ]?сторож|пожарно[- ]?сторож|(^|\s|[-–—\/,(])псо($|\s|[-–—\/,)]))/iu', $name)) {
            return 'guard_pso_24h';
        }

        if (preg_match('/(мереж\s+та\s+підстанц|сетей\s+и\s+подстанц|підстанц|подстанц)/iu', $name)) {
            return 'duty_24h';
        }

        if (preg_match('/(елеватор|элеватор|приймання,\s*підготовки|зберігання\s+сировини)/iu', $name)) {
            return 'shift_12h';
        }

        if (preg_match('/(енергетичн|энергетич|котельн|лаборатор|механічн|механич)/iu', $name)) {
            return 'mixed_8_24';
        }

        if (preg_match('/(олійноекстракц|маслоэкстракц|олійнопресов|маслопрессов|производство|виробництво|складське\s+господарство|склад\s+готової|склад\s+готовой)/iu', $name)) {
            return 'plant_auto';
        }

        return null;
    }

    /**
     * Match an employee position to an individual schedule override preset code.
     */
    public static function matchPositionScheduleCode(string $position): ?string
    {
        $pos = trim($position);
        if ($pos === '') {
            return null;
        }

        if (preg_match('/(прибиральн|уборщ)/iu', $pos)) {
            return 'cleaner_0600';
        }

        if (preg_match('/(начальник\s+цех|нач\.?\s*цех)/iu', $pos)) {
            return 'five_day_0800';
        }

        if (preg_match('/(майстер\s+змін|мастер\s+смен|енергетик\s+цех|энергетик\s+цех)/iu', $pos)) {
            return 'plant_auto';
        }

        return null;
    }

    /**
     * Ensure presets exist and assign them to matching departments and special positions.
     */
    public static function applyToDatabase(PDO $pdo, bool $overwrite = false, ?int $serverId = null): array
    {
        $createdCount = 0;
        $presetMap = self::ensurePresetSchedules($pdo, $createdCount);

        $deptSql = 'SELECT id, server_id, name, default_schedule_id FROM departments';
        $deptParams = [];
        if ($serverId !== null && $serverId > 0) {
            $deptSql .= ' WHERE server_id = ?';
            $deptParams[] = $serverId;
        }
        $deptStmt = $pdo->prepare($deptSql);
        $deptStmt->execute($deptParams);
        $departments = $deptStmt->fetchAll();

        $deptUpd = $pdo->prepare('UPDATE departments SET default_schedule_id = ? WHERE id = ?');
        $deptsUpdated = 0;
        $deptDetails = [];

        foreach ($departments as $d) {
            $code = self::matchDepartmentScheduleCode((string)$d['name']);
            if ($code === null || !isset($presetMap[$code])) {
                continue;
            }
            $targetId = $presetMap[$code];
            $currentId = $d['default_schedule_id'] !== null ? (int)$d['default_schedule_id'] : null;
            if (!$overwrite && $currentId !== null) {
                continue;
            }
            if ($currentId === $targetId) {
                continue;
            }
            $deptUpd->execute([$targetId, (int)$d['id']]);
            $deptsUpdated++;
            $deptDetails[] = [
                'department' => (string)$d['name'],
                'schedule_code' => $code,
                'schedule_name' => self::PRESET_DEFINITIONS[$code]['name'],
            ];
        }

        $empSql = 'SELECT id, full_name, position, schedule_id FROM employees WHERE is_active = 1';
        $empParams = [];
        if ($serverId !== null && $serverId > 0) {
            $empSql .= ' AND server_id = ?';
            $empParams[] = $serverId;
        }
        $empStmt = $pdo->prepare($empSql);
        $empStmt->execute($empParams);
        $employees = $empStmt->fetchAll();

        $now = date('Y-m-d H:i:s');
        $empUpd = $pdo->prepare('UPDATE employees SET schedule_id = ?, updated_at = ? WHERE id = ?');
        $empsUpdated = 0;
        $empDetails = [];

        foreach ($employees as $e) {
            $code = self::matchPositionScheduleCode((string)($e['position'] ?? ''));
            if ($code === null || !isset($presetMap[$code])) {
                continue;
            }
            $targetId = $presetMap[$code];
            $currentId = $e['schedule_id'] !== null ? (int)$e['schedule_id'] : null;
            if (!$overwrite && $currentId !== null) {
                continue;
            }
            if ($currentId === $targetId) {
                continue;
            }
            $empUpd->execute([$targetId, $now, (int)$e['id']]);
            $empsUpdated++;
            $empDetails[] = [
                'employee' => (string)$e['full_name'],
                'position' => (string)($e['position'] ?? ''),
                'schedule_code' => $code,
                'schedule_name' => self::PRESET_DEFINITIONS[$code]['name'],
            ];
        }

        return [
            'ok' => true,
            'schedules_created' => $createdCount,
            'departments_updated' => $deptsUpdated,
            'employees_updated' => $empsUpdated,
            'preset_map' => $presetMap,
            'details' => [
                'departments' => $deptDetails,
                'employees' => $empDetails,
            ],
        ];
    }
}
