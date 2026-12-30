<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Services\AttendanceCalculator;
use App\Services\ExcelExporter;

final class ReportController
{
    public static function weekly(): void
    {
        Auth::requireUser();
        [$start, $end] = self::resolveWeekRange((string)($_GET['week_date'] ?? date('Y-m-d')));
        $serverId = Auth::scopedServerId(self::optInt('server_id'));
        $deptId = self::optInt('department_id');
        $branchId = self::optInt('branch_id');
        $search = $_GET['search'] ?? null;

        $report = AttendanceCalculator::getPeriodReport($start, $end, $serverId, $deptId, $search, $branchId);
        json_response($report);
    }

    public static function monthly(): void
    {
        Auth::requireUser();
        [$start, $end] = self::resolveMonthRange((string)($_GET['month'] ?? date('Y-m')));
        $serverId = Auth::scopedServerId(self::optInt('server_id'));
        $deptId = self::optInt('department_id');
        $branchId = self::optInt('branch_id');
        $search = $_GET['search'] ?? null;

        $report = AttendanceCalculator::getPeriodReport($start, $end, $serverId, $deptId, $search, $branchId);
        json_response($report);
    }

    public static function export(): void
    {
        Auth::requireUser();
        $type = (string)($_GET['type'] ?? 'weekly');
        $format = strtolower((string)($_GET['format'] ?? 'xlsx'));
        $serverId = Auth::scopedServerId(self::optInt('server_id'));
        $deptId = self::optInt('department_id');
        $branchId = self::optInt('branch_id');
        $search = $_GET['search'] ?? null;

        if ($type === 'onsite') {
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
            $onsite = AttendanceCalculator::getOnsiteData($serverId, $deptId, $search, $mode, $date, $asOf, $branchId);

            $headers1 = ['№', 'В столовую', 'Таб. №', 'ФИО', 'Должность', 'Подразделение', 'Филиал / группа', 'Сервер', 'Точка входа (КПП)', 'Первый вход', 'Последний проход', 'На территории', 'Статус', 'Комментарий / Выезд'];
            $rows1 = [];
            foreach ($onsite['rows'] as $i => $r) {
                $style = !empty($r['is_inside']) ? 2 : (!empty($r['has_field_trip']) ? 5 : 6);
                $inCanteen = !empty($r['canteen_included']);
                $rows1[] = [
                    $i + 1,
                    ['v' => $inCanteen ? 'Да' : 'Нет', 'style' => $inCanteen ? 2 : 6],
                    $r['tab_number'],
                    $r['full_name'],
                    $r['position'],
                    $r['department_name'],
                    $r['branch_name'] ?: '—',
                    $r['server_name'] ?: '—',
                    $r['access_point'],
                    $r['first_in'],
                    $r['last_event_time'],
                    self::fmtHoursMin((int)$r['minutes_onsite']),
                    ['v' => $r['status_label'], 'style' => $style],
                    $r['note_comment'] ?: '—',
                ];
            }
            $rows1[] = ['', '', '', 'ИТОГО: ' . count($onsite['rows']) . ' чел.', '', '', '', '', '', '', '', '', '', 'На время: ' . $onsite['kpi']['as_of']];

            $headers2 = ['Подразделение', 'Филиал / группа', 'Сервер', 'Сейчас на территории (чел.)', 'В столовую (чел.)', 'Всего прошли сегодня (чел.)'];
            $rows2 = [];
            $sumIn = 0;
            $sumCanteen = 0;
            $sumPass = 0;
            foreach ($onsite['by_department'] as $d) {
                $sumIn += (int)$d['inside_count'];
                $sumCanteen += (int)($d['canteen_count'] ?? 0);
                $sumPass += (int)$d['passed_today_count'];
                $rows2[] = [
                    $d['department_name'],
                    ($d['branch_name'] ?? '') ?: '—',
                    $d['server_name'] ?: '—',
                    (int)$d['inside_count'],
                    ['v' => (int)($d['canteen_count'] ?? 0), 'style' => 2],
                    (int)$d['passed_today_count'],
                ];
            }
            $rows2[] = ['ВСЕГО ПО ПРЕДПРИЯТИЮ', '', '', ['v' => $sumIn, 'style' => 2], ['v' => $sumCanteen, 'style' => 2], ['v' => $sumPass, 'style' => 2]];

            $canteenRows = $onsite['canteen_rows'] ?? [];
            $headers3 = ['№', 'Таб. №', 'ФИО', 'Должность', 'Подразделение', 'Филиал / группа', 'Сервер', 'Основание / Статус', 'Комментарий'];
            $rows3 = [];
            foreach ($canteenRows as $i => $cr) {
                $reason = !empty($cr['is_manual_entry'])
                    ? 'Добавлен вручную'
                    : (!empty($cr['canteen_manual']) ? 'Подтверждён вручную' : 'На территории (КПП)');
                $rows3[] = [
                    $i + 1,
                    $cr['tab_number'] ?: '—',
                    $cr['full_name'],
                    $cr['position'] ?: '—',
                    $cr['department_name'],
                    $cr['branch_name'] ?: '—',
                    $cr['server_name'] ?: '—',
                    ['v' => $reason, 'style' => !empty($cr['is_manual_entry']) || !empty($cr['canteen_manual']) ? 5 : 2],
                    $cr['note_comment'] ?: '—',
                ];
            }
            $rows3[] = ['', '', 'ИТОГО ПОРЦИЙ: ' . count($canteenRows), '', '', '', '', '', 'На дату: ' . $date];

            $fname = "skud_onsite_{$date}_{$mode}.{$format}";
            if ($format === 'csv') {
                ExcelExporter::outputCsv($fname, $headers1, $rows1);
            }
            ExcelExporter::outputXlsx($fname, [
                ['name' => 'На предприятии', 'headers' => $headers1, 'rows' => $rows1, 'col_widths' => [6, 12, 10, 30, 22, 24, 20, 20, 22, 12, 14, 14, 18, 28]],
                ['name' => 'Для столовой — итоги', 'headers' => $headers2, 'rows' => $rows2, 'col_widths' => [32, 22, 22, 24, 20, 24]],
                ['name' => 'Список в столовую', 'headers' => $headers3, 'rows' => $rows3, 'col_widths' => [6, 12, 30, 22, 26, 20, 20, 24, 28]],
            ]);
        }

        if ($type === 'daily') {
            $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $date = date('Y-m-d');
            }
            $dash = AttendanceCalculator::getDashboardData($date, $serverId, $deptId, 1, $branchId);
            $headers = ['Таб. №', 'ФИО', 'Сервер', 'Филиал', 'Подразделение', 'График', 'План', 'Приход', 'Уход', 'Опоздание (мин)', 'Ранний уход (мин)', 'Отработано', 'Статус'];
            $rows = [];
            foreach ($dash['rows'] as $r) {
                $planStr = $r['planned_start'] ? ($r['planned_start'] . '–' . $r['planned_end']) : 'Выходной';
                $workedStr = self::fmtHoursMin((int)$r['worked_minutes']);
                $style = self::styleForStatus($r['status']);
                $rows[] = [
                    $r['tab_number'],
                    $r['full_name'],
                    $r['server_name'],
                    ($r['branch_name'] ?? '') ?: '—',
                    $r['department_name'],
                    $r['schedule_name'],
                    $planStr,
                    $r['first_in'] ?? '—',
                    $r['last_out'] ?? '—',
                    (int)$r['late_minutes'],
                    (int)$r['early_leave_minutes'],
                    $workedStr,
                    ['v' => $r['status_label'], 'style' => $style],
                ];
            }
            $fname = "skud_daily_{$date}.{$format}";
            if ($format === 'csv') {
                ExcelExporter::outputCsv($fname, $headers, $rows);
            }
            ExcelExporter::outputXlsx($fname, [['name' => 'Сводка ' . $date, 'headers' => $headers, 'rows' => $rows, 'col_widths' => [10, 30, 22, 18, 24, 24, 14, 10, 10, 14, 14, 14, 18]]]);
        }

        if ($type === 'monthly') {
            [$start, $end] = self::resolveMonthRange((string)($_GET['month'] ?? date('Y-m')));
            $label = substr($start, 0, 7);
        } else {
            [$start, $end] = self::resolveWeekRange((string)($_GET['week_date'] ?? date('Y-m-d')));
            $label = $start . '_' . $end;
        }

        $report = AttendanceCalculator::getPeriodReport($start, $end, $serverId, $deptId, $search, $branchId);

        // Sheet 1: Matrix
        $headers1 = ['Таб. №', 'ФИО', 'Подразделение', 'Филиал', 'Сервер'];
        $widths1 = [10, 28, 24, 18, 18];
        foreach ($report['dates'] as $dt) {
            $headers1[] = $dt['short'] . ' ' . $dt['dow'];
            $widths1[] = $type === 'monthly' ? 9 : 14;
        }
        array_push($headers1, 'План дн.', 'Явок', 'Опозданий', 'Мин. опозд.', 'Прогулов', 'Отпуск/Бол.', 'План (ч)', 'Факт (ч)', 'Разница (ч)');
        array_push($widths1, 10, 9, 11, 12, 10, 12, 10, 10, 12);

        $rows1 = [];
        foreach ($report['rows'] as $row) {
            $line = [$row['tab_number'], $row['full_name'], $row['department_name'], ($row['branch_name'] ?? '') ?: '—', $row['server_name']];
            foreach ($report['dates'] as $dt) {
                $c = $row['days'][$dt['date']];
                $text = self::formatCellForExport($c, $type === 'monthly');
                $line[] = ['v' => $text, 'style' => self::styleForStatus($c['status'])];
            }
            $s = $row['summary'];
            array_push(
                $line,
                (int)$s['workdays'],
                (int)$s['attended'],
                (int)$s['late_count'],
                (int)$s['late_minutes'],
                (int)$s['absent_count'],
                (int)$s['leave_days'],
                round($s['planned_minutes'] / 60, 1),
                round($s['worked_minutes'] / 60, 1),
                round(($s['worked_minutes'] - $s['planned_minutes']) / 60, 1)
            );
            $rows1[] = $line;
        }

        $fname = "skud_{$type}_{$label}.{$format}";
        if ($format === 'csv') {
            ExcelExporter::outputCsv($fname, $headers1, $rows1);
        }

        // Sheet 2: Summary table for XLSX
        $headers2 = ['Таб. №', 'ФИО', 'Подразделение', 'Филиал', 'Сервер', 'Должность', 'План дн.', 'Явок', 'Опозданий', 'Минут опоздания', 'Ранних уходов', 'Прогулов', 'Отпуск/Бол.', 'План ч.', 'Факт ч.', 'Перераб. ч.', 'Разница ч.'];
        $rows2 = [];
        foreach ($report['rows'] as $row) {
            $s = $row['summary'];
            $planH = round($s['planned_minutes'] / 60, 1);
            $workH = round($s['worked_minutes'] / 60, 1);
            $overH = round($s['overtime_minutes'] / 60, 1);
            $rows2[] = [
                $row['tab_number'],
                $row['full_name'],
                $row['department_name'],
                ($row['branch_name'] ?? '') ?: '—',
                $row['server_name'],
                $row['position'],
                (int)$s['workdays'],
                (int)$s['attended'],
                (int)$s['late_count'],
                (int)$s['late_minutes'],
                (int)$s['early_leave_count'],
                (int)$s['absent_count'],
                (int)$s['leave_days'],
                $planH,
                $workH,
                $overH,
                round($workH - $planH, 1),
            ];
        }

        ExcelExporter::outputXlsx($fname, [
            ['name' => 'Табель', 'headers' => $headers1, 'rows' => $rows1, 'col_widths' => $widths1],
            ['name' => 'Итоги', 'headers' => $headers2, 'rows' => $rows2, 'col_widths' => [10, 28, 24, 18, 18, 22, 10, 9, 11, 14, 14, 10, 12, 10, 10, 12, 12]],
        ]);
    }

    private static function optInt(string $key): ?int
    {
        return isset($_GET[$key]) && $_GET[$key] !== '' ? (int)$_GET[$key] : null;
    }

    /** @return array{0:string,1:string} */
    private static function resolveWeekRange(string $anchor): array
    {
        $ts = preg_match('/^\d{4}-\d{2}-\d{2}$/', $anchor) ? strtotime($anchor) : time();
        $dow = (int)date('N', $ts);
        $mon = $ts - ($dow - 1) * 86400;
        $sun = $mon + 6 * 86400;
        return [date('Y-m-d', $mon), date('Y-m-d', $sun)];
    }

    /** @return array{0:string,1:string} */
    private static function resolveMonthRange(string $ym): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            $ym = date('Y-m');
        }
        $start = $ym . '-01';
        $end = date('Y-m-t', strtotime($start));
        return [$start, $end];
    }

    private static function fmtHoursMin(int $mins): string
    {
        if ($mins <= 0) {
            return '0ч';
        }
        return intdiv($mins, 60) . 'ч ' . ($mins % 60) . 'м';
    }

    private static function styleForStatus(string $status): int
    {
        return match ($status) {
            'on_time', 'working_now', 'overtime_weekend', 'free_visit' => 2,
            'late', 'early_leave', 'late_and_early' => 3,
            'absent' => 4,
            'vacation', 'sick', 'business_trip', 'day_off' => 5,
            'weekend', 'holiday', 'free_off' => 6,
            default => 0,
        };
    }

    private static function formatCellForExport(array $c, bool $compact): string|int|float
    {
        $st = $c['status'];
        if ($st === 'weekend' || $st === 'free_off') {
            return $st === 'free_off' ? '—' : 'В';
        }
        if ($st === 'holiday') {
            return 'ПР';
        }
        if ($st === 'vacation') {
            return 'ОТ';
        }
        if ($st === 'sick') {
            return 'Б';
        }
        if ($st === 'business_trip') {
            return 'К';
        }
        if ($st === 'day_off') {
            return 'ОГ';
        }
        if ($st === 'absent') {
            return 'НН';
        }
        if ($st === 'scheduled') {
            return '—';
        }
        $in = $c['first_in'] ?? '?';
        $out = $c['last_out'] ?? '?';
        if ($compact) {
            $wm = (int)($c['worked_minutes'] ?? 0);
            if ($wm > 0) {
                $hrs = round($wm / 60, 1);
                return (fmod($hrs, 1.0) === 0.0) ? (int)$hrs : $hrs;
            }
            if ($st === 'working_now') {
                return 'Вх';
            }
            if (!empty($c['missing_exit']) || !empty($c['first_in'])) {
                return '?';
            }
            if ($st === 'free_visit') {
                return 'И';
            }
            return '—';
        }
        $late = $c['late_minutes'] > 0 ? (' (+' . $c['late_minutes'] . 'м)') : '';
        return $in . '–' . $out . $late;
    }
}
