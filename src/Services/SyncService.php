<?php
declare(strict_types=1);

namespace App\Services;

use App\Audit;
use App\Database;
use PDO;
use Throwable;

final class SyncService
{
    public static function syncServer(int $serverId, int $daysBack = 7): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM stopnet_servers WHERE id = ?');
        $stmt->execute([$serverId]);
        $server = $stmt->fetch();
        if (!$server) {
            return ['ok' => false, 'message' => 'Сервер не найден'];
        }

        $now = Database::now();
        try {
            $employees = StopNetClient::fetchEmployees($server);
            $fromDt = date('Y-m-d 00:00:00', strtotime('-' . max(1, $daysBack) . ' days'));
            $toDt = date('Y-m-d 23:59:59');
            $events = StopNetClient::fetchEvents($server, $fromDt, $toDt);

            $pdo->beginTransaction();

            // Upsert departments & employees without overwriting local schedules/notes
            $deptCache = [];
            $deptFind = $pdo->prepare('SELECT id FROM departments WHERE server_id = ? AND external_id = ?');
            $deptIns = $pdo->prepare('INSERT INTO departments (server_id, external_id, name) VALUES (?, ?, ?)');
            $deptUpd = $pdo->prepare('UPDATE departments SET name = ? WHERE id = ?');

            $empFind = $pdo->prepare('SELECT id FROM employees WHERE server_id = ? AND external_id = ?');
            $empIns = $pdo->prepare(
                'INSERT INTO employees (server_id, external_id, tab_number, full_name, department_id, department_name, position, card_number, is_tracked, is_active, is_demo, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 1, 0, ?, ?)'
            );
            $empUpd = $pdo->prepare(
                'UPDATE employees SET tab_number = ?, full_name = ?, department_id = ?, department_name = ?, position = ?, card_number = ?, is_active = 1, is_demo = 0, updated_at = ?
                 WHERE id = ?'
            );

            $empMapByExt = [];
            $empMapByCard = [];

            foreach ($employees as $emp) {
                $deptName = trim($emp['department_name']) !== '' ? trim($emp['department_name']) : 'Основное подразделение';
                $deptExt = substr(sha1($deptName), 0, 24);
                if (!isset($deptCache[$deptExt])) {
                    $deptFind->execute([$serverId, $deptExt]);
                    $dRow = $deptFind->fetch();
                    if ($dRow) {
                        $deptUpd->execute([$deptName, (int)$dRow['id']]);
                        $deptCache[$deptExt] = (int)$dRow['id'];
                    } else {
                        $deptIns->execute([$serverId, $deptExt, $deptName]);
                        $deptCache[$deptExt] = (int)$pdo->lastInsertId();
                    }
                }
                $deptId = $deptCache[$deptExt];

                $empFind->execute([$serverId, $emp['external_id']]);
                $eRow = $empFind->fetch();
                if ($eRow) {
                    $empId = (int)$eRow['id'];
                    $empUpd->execute([
                        $emp['tab_number'],
                        $emp['full_name'],
                        $deptId,
                        $deptName,
                        $emp['position'],
                        $emp['card_number'],
                        $now,
                        $empId,
                    ]);
                } else {
                    $empIns->execute([
                        $serverId,
                        $emp['external_id'],
                        $emp['tab_number'],
                        $emp['full_name'],
                        $deptId,
                        $deptName,
                        $emp['position'],
                        $emp['card_number'],
                        $now,
                        $now,
                    ]);
                    $empId = (int)$pdo->lastInsertId();
                }

                $empMapByExt[$emp['external_id']] = $empId;
                if ($emp['card_number'] !== '') {
                    $empMapByCard[$emp['card_number']] = $empId;
                }
            }

            // Load any remaining existing employees for event matching
            $allEmpStmt = $pdo->prepare('SELECT id, external_id, card_number FROM employees WHERE server_id = ?');
            $allEmpStmt->execute([$serverId]);
            foreach ($allEmpStmt->fetchAll() as $er) {
                $empMapByExt[(string)$er['external_id']] = (int)$er['id'];
                if (!empty($er['card_number'])) {
                    $empMapByCard[(string)$er['card_number']] = (int)$er['id'];
                }
            }

            $entryKw = self::parseKeywords((string)($server['entry_keywords'] ?? 'вход,in,enter,приход,1'));
            $exitKw = self::parseKeywords((string)($server['exit_keywords'] ?? 'выход,out,exit,уход,2'));

            $ignoreSql = Database::isMysql()
                ? 'INSERT IGNORE INTO raw_events (server_id, external_event_id, employee_id, external_employee_id, card_number, event_time, direction, access_point, event_code, is_demo) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
                : 'INSERT OR IGNORE INTO raw_events (server_id, external_event_id, employee_id, external_employee_id, card_number, event_time, direction, access_point, event_code, is_demo) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)';
            $evStmt = $pdo->prepare($ignoreSql);

            $insertedEvents = 0;
            foreach ($events as $ev) {
                $empId = null;
                if ($ev['external_employee_id'] !== '' && isset($empMapByExt[$ev['external_employee_id']])) {
                    $empId = $empMapByExt[$ev['external_employee_id']];
                } elseif ($ev['card_number'] !== '' && isset($empMapByCard[$ev['card_number']])) {
                    $empId = $empMapByCard[$ev['card_number']];
                }
                $dir = self::classifyDirection($ev['direction_raw'], $ev['access_point'], $ev['event_code'], $entryKw, $exitKw);

                $evStmt->execute([
                    $serverId,
                    $ev['external_event_id'],
                    $empId,
                    $ev['external_employee_id'],
                    $ev['card_number'],
                    $ev['event_time'],
                    $dir,
                    $ev['access_point'],
                    $ev['event_code'],
                ]);
                $insertedEvents += $evStmt->rowCount();
            }

            $deactivatedCount = 0;
            if (count($employees) > 0) {
                $activeExtSet = [];
                foreach ($employees as $emp) {
                    $activeExtSet[(string)$emp['external_id']] = true;
                }
                $currStmt = $pdo->prepare('SELECT id, external_id FROM employees WHERE server_id = ? AND is_active = 1 AND is_demo = 0');
                $currStmt->execute([$serverId]);
                $deactStmt = $pdo->prepare('UPDATE employees SET is_active = 0, updated_at = ? WHERE id = ?');
                foreach ($currStmt->fetchAll() as $curRow) {
                    if (!isset($activeExtSet[(string)$curRow['external_id']])) {
                        $deactStmt->execute([$now, (int)$curRow['id']]);
                        $deactivatedCount++;
                    }
                }
            }

            self::discoverAccessPoints($serverId, $pdo);

            $msg = sprintf(
                'Синхронизировано: %d сотрудников%s, %d новых проходов (прочитано %d за %d дн.)',
                count($employees),
                $deactivatedCount > 0 ? ", уволено/скрыто: $deactivatedCount" : '',
                $insertedEvents,
                count($events),
                $daysBack
            );
            $updSrv = $pdo->prepare('UPDATE stopnet_servers SET last_sync_at = ?, last_sync_status = ?, last_sync_message = ?, updated_at = ? WHERE id = ?');
            $updSrv->execute([$now, 'ok', $msg, $now, $serverId]);
            $pdo->commit();
            Audit::log('sync_server', '[' . $server['name'] . '] ' . $msg);

            return [
                'ok' => true,
                'server_id' => $serverId,
                'employees_count' => count($employees),
                'deactivated_count' => $deactivatedCount,
                'events_read' => count($events),
                'events_inserted' => $insertedEvents,
                'message' => $msg,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errMsg = $e->getMessage();
            $updSrv = $pdo->prepare('UPDATE stopnet_servers SET last_sync_at = ?, last_sync_status = ?, last_sync_message = ?, updated_at = ? WHERE id = ?');
            $updSrv->execute([$now, 'error', $errMsg, $now, $serverId]);
            Audit::log('sync_error', '[' . $server['name'] . '] ' . $errMsg);
            return ['ok' => false, 'server_id' => $serverId, 'message' => $errMsg];
        }
    }

    public static function syncAll(int $daysBack = 7, ?int $onlyServerId = null): array
    {
        $pdo = Database::pdo();
        if ($onlyServerId !== null && $onlyServerId > 0) {
            $st = $pdo->prepare('SELECT id, name FROM stopnet_servers WHERE id = ? AND sync_enabled = 1 ORDER BY id');
            $st->execute([$onlyServerId]);
            $servers = $st->fetchAll();
        } else {
            $servers = $pdo->query('SELECT id, name FROM stopnet_servers WHERE sync_enabled = 1 ORDER BY id')->fetchAll();
        }
        $results = [];
        foreach ($servers as $srv) {
            $results[] = self::syncServer((int)$srv['id'], $daysBack);
        }
        return $results;
    }

    public static function guessIsKpp(string $pointName): int
    {
        $low = str_lower(trim($pointName));
        if ($low === '') {
            return 1;
        }
        if (preg_match('/(кпп|турникет|проходн|ворота|turnstile|gate|\bkpp\b)/iu', $low)) {
            return 1;
        }
        if (preg_match('/(двер|лаборатор|кабин|серверн|бухгалт|офис|склад|цех|door|lab|room|office)/iu', $low)) {
            return 0;
        }
        return 1;
    }

    public static function discoverAccessPoints(?int $serverId = null, ?PDO $pdoOverride = null): int
    {
        $pdo = $pdoOverride ?? Database::pdo();
        $isMysql = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql';
        $sql = "SELECT DISTINCT server_id, access_point FROM raw_events WHERE access_point IS NOT NULL AND access_point <> ''";
        $params = [];
        if ($serverId !== null && $serverId > 0) {
            $sql .= ' AND server_id = ?';
            $params[] = $serverId;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll();
        if ($rows === []) {
            return 0;
        }

        $insSql = $isMysql
            ? 'INSERT IGNORE INTO server_access_points (server_id, point_name, is_kpp, created_at) VALUES (?, ?, ?, ?)'
            : 'INSERT OR IGNORE INTO server_access_points (server_id, point_name, is_kpp, created_at) VALUES (?, ?, ?, ?)';
        $ins = $pdo->prepare($insSql);
        $now = Database::now();
        $added = 0;
        foreach ($rows as $r) {
            $pt = trim((string)$r['access_point']);
            if ($pt === '') {
                continue;
            }
            $ins->execute([(int)$r['server_id'], $pt, self::guessIsKpp($pt), $now]);
            $added += $ins->rowCount();
        }
        return $added;
    }

    /** @return string[] */
    private static function parseKeywords(string $csv): array
    {
        $parts = array_map(static fn($s) => str_lower(trim($s)), explode(',', $csv));
        return array_values(array_filter($parts, static fn($s) => $s !== ''));
    }

    private static function classifyDirection(string $rawDir, string $point, string $code, array $entryKw, array $exitKw): string
    {
        $rawLow = str_lower(trim($rawDir));
        if ($rawLow !== '') {
            foreach ($exitKw as $kw) {
                if ($kw !== '' && $rawLow === $kw) {
                    return 'out';
                }
            }
            foreach ($entryKw as $kw) {
                if ($kw !== '' && $rawLow === $kw) {
                    return 'in';
                }
            }
        }

        $haystack = str_lower(trim($rawDir . ' ' . $point . ' ' . $code));
        if ($haystack === '') {
            return 'unknown';
        }
        foreach ($exitKw as $kw) {
            if ($kw !== '' && str_contains($haystack, $kw)) {
                return 'out';
            }
        }
        foreach ($entryKw as $kw) {
            if ($kw !== '' && str_contains($haystack, $kw)) {
                return 'in';
            }
        }
        return 'unknown';
    }
}
