<?php
declare(strict_types=1);

namespace App\Services;

use App\Database;

final class DemoDataService
{
    public static function seed(int $daysBack = 45): array
    {
        $pdo = Database::pdo();
        self::clear();

        $now = Database::now();
        $servers = [];
        foreach ($pdo->query('SELECT id, code, default_schedule_id FROM stopnet_servers ORDER BY id')->fetchAll() as $s) {
            $servers[$s['code']] = $s;
        }
        $prodSrv = $servers['prod_main'] ?? reset($servers);
        $officeSrv = $servers['office_main'] ?? $prodSrv;

        $scheds = [];
        foreach ($pdo->query('SELECT id, name, type FROM schedules ORDER BY id')->fetchAll() as $sc) {
            $scheds[] = $sc;
        }
        $sched0800 = $scheds[0]['id'] ?? 1;
        $sched0830 = $scheds[1]['id'] ?? $sched0800;
        $sched22 = $scheds[2]['id'] ?? $sched0800;
        $schedDayNight = $scheds[3]['id'] ?? $sched0800;

        $pdo->beginTransaction();

        $deptUpsert = static function (int $srvId, string $extId, string $name, ?int $schedId) use ($pdo): int {
            $st = $pdo->prepare('SELECT id FROM departments WHERE server_id = ? AND external_id = ?');
            $st->execute([$srvId, $extId]);
            $row = $st->fetch();
            if ($row) {
                return (int)$row['id'];
            }
            $ins = $pdo->prepare('INSERT INTO departments (server_id, external_id, name, default_schedule_id) VALUES (?, ?, ?, ?)');
            $ins->execute([$srvId, $extId, $name, $schedId]);
            return (int)$pdo->lastInsertId();
        };

        $dProd1 = $deptUpsert((int)$prodSrv['id'], 'demo_ceh1', 'Производственный цех №1', $sched0800);
        $dProd2 = $deptUpsert((int)$prodSrv['id'], 'demo_smena', 'Сменная служба (КПП / Операторы)', $sched22);
        $dProd3 = $deptUpsert((int)$prodSrv['id'], 'demo_sklad', 'Склад и логистика', $sched0800);
        $dOff1 = $deptUpsert((int)$officeSrv['id'], 'demo_it', 'Офис — Бухгалтерия и IT', $sched0830);
        $dOff2 = $deptUpsert((int)$officeSrv['id'], 'demo_sales', 'Офис — Отдел продаж', $sched0830);

        $demoPeople = [
            // Производство 08:00-16:30
            ['srv' => (int)$prodSrv['id'], 'dept' => $dProd1, 'dname' => 'Производственный цех №1', 'sched' => $sched0800, 'anchor' => null, 'tab' => '1001', 'name' => 'Коваленко Андрей Викторович', 'pos' => 'Мастер участка', 'punctuality' => 'punctual'],
            ['srv' => (int)$prodSrv['id'], 'dept' => $dProd1, 'dname' => 'Производственный цех №1', 'sched' => $sched0800, 'anchor' => null, 'tab' => '1002', 'name' => 'Шевченко Дмитрий Сергеевич', 'pos' => 'Оператор ЧПУ', 'punctuality' => 'often_late'],
            ['srv' => (int)$prodSrv['id'], 'dept' => $dProd1, 'dname' => 'Производственный цех №1', 'sched' => $sched0800, 'anchor' => null, 'tab' => '1003', 'name' => 'Бондаренко Игорь Олегович', 'pos' => 'Слесарь-наладчик', 'punctuality' => 'punctual'],
            ['srv' => (int)$prodSrv['id'], 'dept' => $dProd1, 'dname' => 'Производственный цех №1', 'sched' => $sched0800, 'anchor' => null, 'tab' => '1004', 'name' => 'Мельник Сергей Петрович', 'pos' => 'Токарь', 'punctuality' => 'sometimes_late'],
            ['srv' => (int)$prodSrv['id'], 'dept' => $dProd1, 'dname' => 'Производственный цех №1', 'sched' => $sched0800, 'anchor' => null, 'tab' => '1005', 'name' => 'Ткаченко Владимир Иванович', 'pos' => 'Электрик', 'punctuality' => 'vacation'],
            ['srv' => (int)$prodSrv['id'], 'dept' => $dProd3, 'dname' => 'Склад и логистика', 'sched' => $sched0800, 'anchor' => null, 'tab' => '1006', 'name' => 'Кравченко Максим Юрьевич', 'pos' => 'Кладовщик', 'punctuality' => 'punctual'],
            ['srv' => (int)$prodSrv['id'], 'dept' => $dProd3, 'dname' => 'Склад и логистика', 'sched' => $sched0800, 'anchor' => null, 'tab' => '1007', 'name' => 'Олейник Артём Николаевич', 'pos' => 'Водитель погрузчика', 'punctuality' => 'often_late'],
            ['srv' => (int)$prodSrv['id'], 'dept' => $dProd3, 'dname' => 'Склад и логистика', 'sched' => $sched0800, 'anchor' => null, 'tab' => '1008', 'name' => 'Мороз Денис Александрович', 'pos' => 'Логист', 'punctuality' => 'sick'],
            ['srv' => (int)$prodSrv['id'], 'dept' => $dProd3, 'dname' => 'Склад и логистика', 'sched' => $sched0800, 'anchor' => null, 'tab' => '1009', 'name' => 'Савченко Павел Анатольевич', 'pos' => 'Комплектовщик', 'punctuality' => 'absent_once'],
            // Сменники 2/2 и День/Ночь
            ['srv' => (int)$prodSrv['id'], 'dept' => $dProd2, 'dname' => 'Сменная служба (КПП / Операторы)', 'sched' => $sched22, 'anchor' => date('Y-m-d', strtotime('-10 days')), 'tab' => '1010', 'name' => 'Гончарук Виталий Павлович', 'pos' => 'Оператор линии (смена А)', 'punctuality' => 'punctual'],
            ['srv' => (int)$prodSrv['id'], 'dept' => $dProd2, 'dname' => 'Сменная служба (КПП / Операторы)', 'sched' => $sched22, 'anchor' => date('Y-m-d', strtotime('-12 days')), 'tab' => '1011', 'name' => 'Лысенко Алексей Геннадьевич', 'pos' => 'Оператор линии (смена Б)', 'punctuality' => 'sometimes_late'],
            ['srv' => (int)$prodSrv['id'], 'dept' => $dProd2, 'dname' => 'Сменная служба (КПП / Операторы)', 'sched' => $schedDayNight, 'anchor' => date('Y-m-d', strtotime('-9 days')), 'tab' => '1012', 'name' => 'Полищук Роман Васильевич', 'pos' => 'Дежурный смены', 'punctuality' => 'punctual'],
            ['srv' => (int)$prodSrv['id'], 'dept' => $dProd2, 'dname' => 'Сменная служба (КПП / Операторы)', 'sched' => $schedDayNight, 'anchor' => date('Y-m-d', strtotime('-11 days')), 'tab' => '1013', 'name' => 'Марченко Юрий Тарасович', 'pos' => 'Дежурный смены', 'punctuality' => 'sometimes_late'],
            // Офис 08:30-17:30
            ['srv' => (int)$officeSrv['id'], 'dept' => $dOff1, 'dname' => 'Офис — Бухгалтерия и IT', 'sched' => $sched0830, 'anchor' => null, 'tab' => '2001', 'name' => 'Агаев Роман Романович', 'pos' => 'Руководитель IT', 'punctuality' => 'punctual'],
            ['srv' => (int)$officeSrv['id'], 'dept' => $dOff1, 'dname' => 'Офис — Бухгалтерия и IT', 'sched' => $sched0830, 'anchor' => null, 'tab' => '2002', 'name' => 'Уманская Юлия Петровна', 'pos' => 'Главный бухгалтер', 'punctuality' => 'punctual'],
            ['srv' => (int)$officeSrv['id'], 'dept' => $dOff1, 'dname' => 'Офис — Бухгалтерия и IT', 'sched' => $sched0830, 'anchor' => null, 'tab' => '2003', 'name' => 'Федосенко Григорий Онисимович', 'pos' => 'Системный администратор', 'punctuality' => 'sometimes_late'],
            ['srv' => (int)$officeSrv['id'], 'dept' => $dOff1, 'dname' => 'Офис — Бухгалтерия и IT', 'sched' => $sched0830, 'anchor' => null, 'tab' => '2004', 'name' => 'Литвин Елена Владимировна', 'pos' => 'Бухгалтер', 'punctuality' => 'punctual'],
            ['srv' => (int)$officeSrv['id'], 'dept' => $dOff2, 'dname' => 'Офис — Отдел продаж', 'sched' => $sched0830, 'anchor' => null, 'tab' => '2005', 'name' => 'Дяченко Ольга Васильевна', 'pos' => 'Руководитель продаж', 'punctuality' => 'punctual'],
            ['srv' => (int)$officeSrv['id'], 'dept' => $dOff2, 'dname' => 'Офис — Отдел продаж', 'sched' => $sched0830, 'anchor' => null, 'tab' => '2006', 'name' => 'Сидоренко Евгений Игоревич', 'pos' => 'Менеджер по продажам', 'punctuality' => 'often_late'],
            ['srv' => (int)$officeSrv['id'], 'dept' => $dOff2, 'dname' => 'Офис — Отдел продаж', 'sched' => $sched0830, 'anchor' => null, 'tab' => '2007', 'name' => 'Захарченко Наталья Борисовна', 'pos' => 'Менеджер по продажам', 'punctuality' => 'early_leaver'],
            ['srv' => (int)$officeSrv['id'], 'dept' => $dOff2, 'dname' => 'Офис — Отдел продаж', 'sched' => $sched0830, 'anchor' => null, 'tab' => '2008', 'name' => 'Петренко Кирилл Андреевич', 'pos' => 'Менеджер ВЭД', 'punctuality' => 'sometimes_late'],
        ];

        $empIns = $pdo->prepare(
            'INSERT INTO employees (server_id, external_id, tab_number, full_name, department_id, department_name, position, card_number, schedule_id, cycle_anchor_date, is_tracked, is_active, is_demo, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1, 1, ?, ?)'
        );

        $createdEmployees = [];
        foreach ($demoPeople as $idx => $p) {
            $extId = 'demo_emp_' . ($idx + 1);
            $card = '000' . (450100 + $idx);
            $empIns->execute([
                $p['srv'],
                $extId,
                $p['tab'],
                $p['name'],
                $p['dept'],
                $p['dname'],
                $p['pos'],
                $card,
                $p['sched'],
                $p['anchor'],
                $now,
                $now,
            ]);
            $p['id'] = (int)$pdo->lastInsertId();
            $p['card'] = $card;
            $createdEmployees[] = $p;
        }

        // Add demo vacation & sick leave overrides covering today
        $ovrIns = $pdo->prepare(
            'INSERT INTO employee_day_overrides (employee_id, work_date, override_type, comment, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($createdEmployees as $p) {
            if ($p['punctuality'] === 'vacation') {
                for ($d = -4; $d <= 3; $d++) {
                    $wd = date('Y-m-d', strtotime(($d >= 0 ? '+' : '') . $d . ' days'));
                    $ovrIns->execute([$p['id'], $wd, 'vacation', 'Ежегодный оплачиваемый отпуск (демо)', $now, $now]);
                }
            } elseif ($p['punctuality'] === 'sick') {
                for ($d = -2; $d <= 1; $d++) {
                    $wd = date('Y-m-d', strtotime(($d >= 0 ? '+' : '') . $d . ' days'));
                    $ovrIns->execute([$p['id'], $wd, 'sick', 'Больничный лист (демо)', $now, $now]);
                }
            }
        }

        $pdo->commit();

        // Now resolve each employee's schedule for each past day & generate realistic events
        $today = date('Y-m-d');
        $startDate = date('Y-m-d', strtotime("-{$daysBack} days"));
        $ctx = AttendanceCalculator::loadContext($startDate, $today);

        $pdo->beginTransaction();
        $evIns = $pdo->prepare(
            'INSERT INTO raw_events (server_id, external_event_id, employee_id, external_employee_id, card_number, event_time, direction, access_point, event_code, is_demo)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
        );

        $evSeq = 1;
        $nowTs = time();
        foreach ($createdEmployees as $p) {
            $empRow = [
                'id' => $p['id'],
                'server_id' => $p['srv'],
                'department_id' => $p['dept'],
                'schedule_id' => $p['sched'],
                'cycle_anchor_date' => $p['anchor'],
            ];

            for ($offset = $daysBack; $offset >= 0; $offset--) {
                $d = date('Y-m-d', strtotime("-{$offset} days"));
                $plan = AttendanceCalculator::resolveDayPlan($empRow, $d, $ctx);
                if (!$plan['is_work']) {
                    continue;
                }

                $seedVal = abs(crc32($p['tab'] . '|' . $d));
                // Occasional absences
                if ($p['punctuality'] === 'absent_once' && ($offset === 0 || $offset === 9 || $offset === 21)) {
                    continue;
                }
                if ($p['punctuality'] === 'often_late' && ($offset === 6 || $offset === 18)) {
                    continue;
                }

                $startTs = strtotime($d . ' ' . $plan['start'] . ':00');
                $nextD = date('Y-m-d', strtotime($d . ' +1 day'));
                $endTs = strtotime(($plan['overnight'] ? $nextD : $d) . ' ' . $plan['end'] . ':00');

                // Determine arrival delta in minutes
                $lateDelta = -8 + ($seedVal % 10); // default -8..+1 min early/on-time
                if ($p['punctuality'] === 'often_late') {
                    if ($offset === 0 || ($seedVal % 10) < 6) {
                        $lateDelta = 8 + ($seedVal % 38);
                    }
                } elseif ($p['punctuality'] === 'sometimes_late') {
                    if ($offset === 0 || ($seedVal % 10) < 3) {
                        $lateDelta = 7 + ($seedVal % 24);
                    }
                } elseif ($p['punctuality'] === 'punctual' && ($seedVal % 19) === 0 && $offset > 0) {
                    $lateDelta = 9 + ($seedVal % 10);
                }

                $inTs = $startTs + $lateDelta * 60;
                $inSec = 10 + ($seedVal % 45);
                $inTs += $inSec;

                if ($inTs > $nowTs) {
                    continue;
                }

                $apIn = $p['srv'] === (int)$prodSrv['id'] ? 'КПП Проходная №1 (Вход)' : 'Офис Турникет (Вход)';
                $apOut = $p['srv'] === (int)$prodSrv['id'] ? 'КПП Проходная №1 (Выход)' : 'Офис Турникет (Выход)';

                $evIns->execute([
                    $p['srv'],
                    'demo_ev_' . $evSeq++,
                    $p['id'],
                    'demo_emp_' . $p['id'],
                    $p['card'],
                    date('Y-m-d H:i:s', $inTs),
                    'in',
                    $apIn,
                    '1',
                ]);

                // Lunch pass out/in on 30% of normal days for realism
                if (!$plan['overnight'] && ($seedVal % 3 === 0) && ($startTs + 4 * 3600) < $nowTs && $offset > 0) {
                    $lunchOut = $startTs + 4 * 3600 + (($seedVal % 5) * 60);
                    $lunchIn = $lunchOut + 26 * 60;
                    if ($lunchIn < $endTs && $lunchIn < $nowTs) {
                        $evIns->execute([$p['srv'], 'demo_ev_' . $evSeq++, $p['id'], 'demo_emp_' . $p['id'], $p['card'], date('Y-m-d H:i:s', $lunchOut), 'out', $apOut, '2']);
                        $evIns->execute([$p['srv'], 'demo_ev_' . $evSeq++, $p['id'], 'demo_emp_' . $p['id'], $p['card'], date('Y-m-d H:i:s', $lunchIn), 'in', $apIn, '1']);
                    }
                }

                // Exit event (skip if today's shift hasn't ended yet)
                $exitDelta = 2 + ($seedVal % 14);
                if ($p['punctuality'] === 'early_leaver' && ($offset === 1 || $offset === 5 || $offset === 12)) {
                    $exitDelta = -(15 + ($seedVal % 35));
                }
                $outTs = $endTs + $exitDelta * 60;
                if ($outTs <= $nowTs) {
                    $evIns->execute([
                        $p['srv'],
                        'demo_ev_' . $evSeq++,
                        $p['id'],
                        'demo_emp_' . $p['id'],
                        $p['card'],
                        date('Y-m-d H:i:s', $outTs),
                        'out',
                        $apOut,
                        '2',
                    ]);
                }
            }
        }

        // Add realistic demo digital notes / field trips / Telegram explanations
        $noteIns = $pdo->prepare(
            'INSERT INTO employee_notes (employee_id, work_date, category, time_from, time_to, destination, comment, author_type, author_name, status, reviewed_at, review_comment, is_demo, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)'
        );
        $yest = date('Y-m-d', strtotime('-1 day'));
        $twoDaysAgo = date('Y-m-d', strtotime('-2 days'));
        $fiveDaysAgo = date('Y-m-d', strtotime('-5 days'));
        if (count($createdEmployees) >= 19) {
            // Pending late explanation via Telegram link for today
            $noteIns->execute([
                $createdEmployees[1]['id'], $today, 'late_reason', '08:00', '08:35', null,
                'Задержка на трассе из-за перекрытия переезда, предупредил мастера участка.',
                'employee_link', $createdEmployees[1]['name'], 'pending', null, null, $now,
            ]);
            // Pending field trip from KPP guard today
            $noteIns->execute([
                $createdEmployees[6]['id'], $today, 'field_trip', '09:30', '14:00', 'Склад Поставщика / Новая Почта №4',
                'Служебный выезд на отгрузку комплектующих (зафиксировано КПП).',
                'guard', 'Охрана КПП №1', 'pending', null, null, $now,
            ]);
            // Approved field trip yesterday
            $noteIns->execute([
                $createdEmployees[13]['id'], $yest, 'field_trip', '10:00', '16:00', 'Серверная площадка / Офис №2',
                'Настройка сетевого оборудования и проверка камер на удалённой точке.',
                'panel', $createdEmployees[13]['name'], 'approved', $now, 'Подтверждено руководителем', $now,
            ]);
            // Approved late reason 2 days ago
            $noteIns->execute([
                $createdEmployees[18]['id'], $twoDaysAgo, 'late_reason', '08:30', '09:05', null,
                'Встреча с клиентом по дороге в офис.',
                'employee_link', $createdEmployees[18]['name'], 'approved', $now, 'Опоздание согласовано', $now,
            ]);
            // Absence reason 5 days ago
            $noteIns->execute([
                $createdEmployees[8]['id'], $fiveDaysAgo, 'absence_reason', null, null, null,
                'Семейные обстоятельства (заявление за свой счёт передано в кадры).',
                'manager_link', 'Начальник склада', 'approved', $now, 'Принято', $now,
            ]);
        }

        $pdo->commit();

        return [
            'ok' => true,
            'employees_created' => count($createdEmployees),
            'events_created' => $evSeq - 1,
            'message' => sprintf('Демо-данные загружены: %d сотрудников и %d проходов за %d дн.', count($createdEmployees), $evSeq - 1, $daysBack),
        ];
    }

    public static function clear(): array
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        $pdo->exec('DELETE FROM employee_notes WHERE is_demo = 1');
        $pdo->exec('DELETE FROM employee_form_links WHERE employee_id IN (SELECT id FROM employees WHERE is_demo = 1)');
        $pdo->exec('DELETE FROM raw_events WHERE is_demo = 1');
        $pdo->exec('DELETE FROM employees WHERE is_demo = 1');
        // Clean up demo departments that have no employees left
        $pdo->exec("DELETE FROM departments WHERE external_id LIKE 'demo_%' AND id NOT IN (SELECT DISTINCT department_id FROM employees WHERE department_id IS NOT NULL)");
        $pdo->commit();
        return ['ok' => true, 'message' => 'Демо-данные успешно удалены.'];
    }
}
