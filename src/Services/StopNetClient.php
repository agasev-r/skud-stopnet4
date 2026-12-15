<?php
declare(strict_types=1);

namespace App\Services;

use App\Crypto;
use PDO;
use RuntimeException;
use Throwable;

final class StopNetClient
{
    public static function assertReadOnlyQuery(string $sql): void
    {
        $stripped = preg_replace('/--[^\r\n]*/', ' ', $sql) ?? $sql;
        $stripped = preg_replace('/\/\*[\s\S]*?\*\//', ' ', $stripped) ?? $stripped;
        // Replace string literals so words inside quotes don't trigger false positives
        $stripped = preg_replace("/'(?:''|[^'])*'/", "''", $stripped) ?? $stripped;
        $trimmed = ltrim($stripped);

        if ($trimmed === '') {
            throw new RuntimeException('SQL-запрос пустой.');
        }

        if (!preg_match('/^(SELECT|WITH)\b/i', $trimmed)) {
            throw new RuntimeException('Разрешены только SELECT-запросы (режим только чтения STOP-Net).');
        }

        $forbidden = '/\b(INSERT|UPDATE|DELETE|MERGE|DROP|ALTER|CREATE|TRUNCATE|EXEC|EXECUTE|GRANT|REVOKE|DENY|BACKUP|RESTORE|SHUTDOWN|DBCC|BULK|OPENROWSET|OPENDATASOURCE|INTO|WAITFOR)\b/i';
        if (preg_match($forbidden, $stripped, $m)) {
            throw new RuntimeException('Запрещённое ключевое слово "' . strtoupper($m[1]) . '" — разрешён только режим чтения.');
        }
        if (preg_match('/\b(sp_|xp_)[a-z0-9_]+/i', $stripped, $m)) {
            throw new RuntimeException('Вызов системных процедур (' . $m[0] . ') запрещён.');
        }
    }

    public static function resolveInstancePort(string $host, string $instanceName, int $timeoutSec = 2): ?int
    {
        if ($instanceName === '' || !function_exists('socket_create')) {
            return null;
        }
        try {
            $sock = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
            if ($sock === false) {
                return null;
            }
            socket_set_option($sock, SOL_SOCKET, SO_RCVTIMEO, ['sec' => $timeoutSec, 'usec' => 0]);
            $msg = "\x02";
            @socket_sendto($sock, $msg, 1, 0, $host, 1434);
            $buf = '';
            $from = '';
            $port = 0;
            $bytes = @socket_recvfrom($sock, $buf, 4096, 0, $from, $port);
            socket_close($sock);
            if ($bytes === false || strlen($buf) <= 3) {
                return null;
            }
            $payload = substr($buf, 3);
            $parts = explode(';', $payload);
            $currentInstance = null;
            for ($i = 0; $i < count($parts) - 1; $i += 2) {
                $k = $parts[$i];
                $v = $parts[$i + 1];
                if ($k === 'InstanceName') {
                    $currentInstance = $v;
                } elseif ($k === 'tcp' && $currentInstance !== null && strcasecmp($currentInstance, $instanceName) === 0) {
                    return (int)$v;
                }
            }
        } catch (Throwable) {
            return null;
        }
        return null;
    }

    public static function connect(array $server, ?string $overrideUser = null, ?string $overridePass = null): PDO
    {
        $host = trim((string)($server['host'] ?? ''));
        $port = (int)($server['port'] ?? 1433);
        $instance = trim((string)($server['instance_name'] ?? ''));
        $dbName = trim((string)($server['database_name'] ?? 'StopNet4'));
        $driverPref = strtolower(trim((string)($server['db_driver'] ?? 'auto')));

        $user = $overrideUser !== null ? $overrideUser : trim((string)($server['username'] ?? ''));
        if ($overridePass !== null) {
            $pass = $overridePass;
        } else {
            $pass = Crypto::decrypt((string)($server['password_enc'] ?? ''));
        }

        if ($host === '' || $dbName === '') {
            throw new RuntimeException('Не указаны адрес сервера или имя базы данных STOP-Net.');
        }

        if ($instance !== '' && $port <= 0) {
            $resolved = self::resolveInstancePort($host, $instance);
            if ($resolved !== null && $resolved > 0) {
                $port = $resolved;
            } else {
                $port = 1433;
            }
        } elseif ($port <= 0) {
            $port = 1433;
        }

        $drivers = PDO::getAvailableDrivers();
        $candidates = [];
        if ($driverPref !== 'auto' && $driverPref !== '') {
            $candidates[] = $driverPref;
        } else {
            if (PHP_OS_FAMILY === 'Windows') {
                if (in_array('sqlsrv', $drivers, true)) {
                    $candidates[] = 'sqlsrv';
                }
                if (in_array('odbc', $drivers, true)) {
                    $candidates[] = 'odbc';
                }
                if (in_array('dblib', $drivers, true)) {
                    $candidates[] = 'dblib';
                }
            } else {
                if (in_array('dblib', $drivers, true)) {
                    $candidates[] = 'dblib';
                }
                if (in_array('sqlsrv', $drivers, true)) {
                    $candidates[] = 'sqlsrv';
                }
                if (in_array('odbc', $drivers, true)) {
                    $candidates[] = 'odbc';
                }
            }
        }

        if ($candidates === []) {
            throw new RuntimeException('В PHP не найден ни один драйвер MS SQL (pdo_dblib, pdo_sqlsrv или pdo_odbc).');
        }

        $lastErr = null;
        foreach ($candidates as $drv) {
            try {
                $options = [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_TIMEOUT => 6,
                ];
                if ($drv === 'sqlsrv') {
                    $dsn = sprintf('sqlsrv:Server=%s,%d;Database=%s;TrustServerCertificate=1;Encrypt=0;ApplicationIntent=ReadOnly', $host, $port, $dbName);
                    return new PDO($dsn, $user, $pass, $options);
                }
                if ($drv === 'dblib') {
                    $firstDblibErr = null;
                    $authErr = null;
                    foreach (['7.4', '7.3', ''] as $tdsVer) {
                        try {
                            if ($tdsVer !== '') {
                                @putenv('TDSVER=' . $tdsVer);
                                $dsn = sprintf('dblib:version=%s;host=%s:%d;dbname=%s;charset=UTF-8', $tdsVer, $host, $port, $dbName);
                            } else {
                                $dsn = sprintf('dblib:host=%s:%d;dbname=%s;charset=UTF-8', $host, $port, $dbName);
                            }
                            return new PDO($dsn, $user, $pass, $options);
                        } catch (Throwable $e) {
                            if ($firstDblibErr === null) {
                                $firstDblibErr = $e;
                            }
                            $errMsg = self::toUtf8($e->getMessage());
                            if (preg_match('/Login failed|Cannot open database|18456|4060/i', $errMsg)) {
                                $authErr = $e;
                                break;
                            }
                        }
                    }
                    if ($authErr !== null) {
                        $lastErr = $authErr;
                        break;
                    }
                    $lastErr = $firstDblibErr;
                    continue;
                }
                if ($drv === 'odbc') {
                    $odbcDrivers = ['ODBC Driver 18 for SQL Server', 'ODBC Driver 17 for SQL Server', 'SQL Server Native Client 11.0', 'SQL Server'];
                    foreach ($odbcDrivers as $odbcDrv) {
                        try {
                            $extra = str_contains($odbcDrv, 'ODBC Driver 18') ? 'Encrypt=No;TrustServerCertificate=Yes;' : '';
                            $dsn = sprintf('odbc:Driver={%s};Server=%s,%d;Database=%s;%s', $odbcDrv, $host, $port, $dbName, $extra);
                            return new PDO($dsn, $user, $pass, $options);
                        } catch (Throwable $e) {
                            $lastErr = $e;
                        }
                    }
                    continue;
                }
            } catch (Throwable $e) {
                $lastErr = $e;
            }
        }

        $msg = $lastErr ? self::toUtf8($lastErr->getMessage()) : 'Неизвестная ошибка подключения.';
        throw new RuntimeException('Ошибка подключения к STOP-Net SQL (' . $host . ',' . $port . '): ' . $msg);
    }

    public static function toUtf8(string $s): string
    {
        if ($s === '') {
            return '';
        }
        if (function_exists('mb_check_encoding') && mb_check_encoding($s, 'UTF-8')) {
            return $s;
        }
        if (function_exists('iconv')) {
            $conv = @iconv('CP1251', 'UTF-8//IGNORE', $s);
            if ($conv !== false) {
                return $conv;
            }
        }
        if (function_exists('mb_convert_encoding')) {
            return mb_convert_encoding($s, 'UTF-8', 'Windows-1251');
        }
        return $s;
    }

    public static function normalizeRow(array $row): array
    {
        $out = [];
        foreach ($row as $k => $v) {
            $key = self::toUtf8((string)$k);
            if (is_string($v)) {
                $out[$key] = trim(self::toUtf8($v));
            } else {
                $out[$key] = $v;
            }
        }
        return $out;
    }

    public static function testAndInspect(array $server, ?string $overrideUser = null, ?string $overridePass = null): array
    {
        $pdo = self::connect($server, $overrideUser, $overridePass);
        $meta = $pdo->query('SELECT DB_NAME() AS db_name, USER_NAME() AS sql_user, @@VERSION AS sql_version')->fetch() ?: [];
        $meta = self::normalizeRow($meta);

        $tablesStmt = $pdo->query("
            SELECT TABLE_SCHEMA, TABLE_NAME, TABLE_TYPE
            FROM INFORMATION_SCHEMA.TABLES
            ORDER BY TABLE_TYPE, TABLE_SCHEMA, TABLE_NAME
        ");
        $tables = [];
        foreach ($tablesStmt->fetchAll() as $r) {
            $tables[] = self::normalizeRow($r);
        }

        $colsStmt = $pdo->query("
            SELECT TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME, DATA_TYPE
            FROM INFORMATION_SCHEMA.COLUMNS
            ORDER BY TABLE_SCHEMA, TABLE_NAME, ORDINAL_POSITION
        ");
        $columnsByTable = [];
        foreach ($colsStmt->fetchAll() as $r) {
            $r = self::normalizeRow($r);
            $full = $r['TABLE_SCHEMA'] . '.' . $r['TABLE_NAME'];
            $columnsByTable[$full][] = $r['COLUMN_NAME'] . ' (' . $r['DATA_TYPE'] . ')';
        }

        $tableNamesLower = array_map(static fn($t) => strtolower((string)$t['TABLE_NAME']), $tables);
        $onlySystemUsers = count($tables) <= 8
            && (in_array('tblusers', $tableNamesLower, true) || in_array('tblapplications', $tableNamesLower, true))
            && !self::hasMatchingTable($tableNamesLower, ['employ', 'person', 'staff', 'event', 'log', 'pass', 'card']);

        $suggestions = $onlySystemUsers ? null : self::suggestQueries($tables, $columnsByTable);

        return [
            'ok' => true,
            'db_name' => $meta['db_name'] ?? $server['database_name'],
            'sql_user' => $meta['sql_user'] ?? '',
            'sql_version' => $meta['sql_version'] ?? '',
            'table_count' => count($tables),
            'tables' => array_slice($tables, 0, 80),
            'columns_preview' => array_slice($columnsByTable, 0, 25, true),
            'needs_datareader' => $onlySystemUsers,
            'suggested_employees_query' => $suggestions['employees'] ?? null,
            'suggested_events_query' => $suggestions['events'] ?? null,
        ];
    }

    public static function previewQuery(array $server, string $sql, int $limit = 10, ?string $overrideUser = null, ?string $overridePass = null): array
    {
        self::assertReadOnlyQuery($sql);
        $pdo = self::connect($server, $overrideUser, $overridePass);
        // Replace :from_dt / :to_dt placeholders if present for preview
        $boundSql = $sql;
        $hasFrom = str_contains($boundSql, ':from_dt');
        $hasTo = str_contains($boundSql, ':to_dt');
        $stmt = $pdo->prepare($boundSql);
        if ($hasFrom) {
            $stmt->bindValue(':from_dt', date('Y-m-d 00:00:00', strtotime('-3 days')));
        }
        if ($hasTo) {
            $stmt->bindValue(':to_dt', date('Y-m-d 23:59:59'));
        }
        $stmt->execute();

        $rows = [];
        $count = 0;
        while ($count < $limit && ($row = $stmt->fetch())) {
            $rows[] = self::normalizeRow($row);
            $count++;
        }
        return [
            'ok' => true,
            'row_count' => count($rows),
            'columns' => count($rows) > 0 ? array_keys($rows[0]) : [],
            'rows' => $rows,
        ];
    }

    public static function fetchEmployees(array $server): array
    {
        $sql = trim((string)($server['employees_query'] ?? ''));
        if ($sql === '') {
            throw new RuntimeException('Не настроен SQL-запрос сотрудников для сервера "' . $server['name'] . '".');
        }
        self::assertReadOnlyQuery($sql);
        $pdo = self::connect($server);
        $stmt = $pdo->query($sql);
        $rows = [];
        foreach ($stmt->fetchAll() as $raw) {
            $r = self::normalizeRow($raw);
            $extId = (string)($r['external_id'] ?? $r['EmployeeID'] ?? $r['id'] ?? '');
            $fullName = (string)($r['full_name'] ?? $r['FIO'] ?? $r['Name'] ?? '');
            if ($extId === '' || $fullName === '') {
                continue;
            }
            $rows[] = [
                'external_id' => $extId,
                'tab_number' => (string)($r['tab_number'] ?? $r['TabNumber'] ?? ''),
                'full_name' => $fullName,
                'department_name' => (string)($r['department_name'] ?? $r['Department'] ?? 'Без отдела'),
                'position' => (string)($r['position'] ?? $r['Position'] ?? ''),
                'card_number' => (string)($r['card_number'] ?? $r['CardNumber'] ?? ''),
            ];
        }
        return $rows;
    }

    public static function fetchEvents(array $server, string $fromDt, string $toDt): array
    {
        $sql = trim((string)($server['events_query'] ?? ''));
        if ($sql === '') {
            throw new RuntimeException('Не настроен SQL-запрос событий прохода для сервера "' . $server['name'] . '".');
        }
        self::assertReadOnlyQuery($sql);
        $pdo = self::connect($server);

        $stmt = $pdo->prepare($sql);
        if (str_contains($sql, ':from_dt')) {
            $stmt->bindValue(':from_dt', $fromDt);
        }
        if (str_contains($sql, ':to_dt')) {
            $stmt->bindValue(':to_dt', $toDt);
        }
        $stmt->execute();

        $rows = [];
        foreach ($stmt->fetchAll() as $raw) {
            $r = self::normalizeRow($raw);
            $extEventId = (string)($r['external_event_id'] ?? $r['EventID'] ?? $r['id'] ?? '');
            $eventTime = (string)($r['event_time'] ?? $r['EventTime'] ?? $r['DateTime'] ?? '');
            if ($eventTime === '') {
                continue;
            }
            $ts = strtotime($eventTime);
            if ($ts === false) {
                continue;
            }
            $isoTime = date('Y-m-d H:i:s', $ts);
            $extEmpId = (string)($r['external_employee_id'] ?? $r['EmployeeID'] ?? '');
            $card = (string)($r['card_number'] ?? $r['CardNumber'] ?? '');
            if ($extEventId === '') {
                $extEventId = sha1($isoTime . '|' . $extEmpId . '|' . $card . '|' . ($r['access_point'] ?? ''));
            }
            $rows[] = [
                'external_event_id' => $extEventId,
                'external_employee_id' => $extEmpId,
                'card_number' => $card,
                'event_time' => $isoTime,
                'direction_raw' => (string)($r['direction_raw'] ?? $r['direction'] ?? ''),
                'access_point' => (string)($r['access_point'] ?? ''),
                'event_code' => (string)($r['event_code'] ?? ''),
            ];
        }
        return $rows;
    }

    private static function hasMatchingTable(array $names, array $needles): bool
    {
        foreach ($names as $name) {
            foreach ($needles as $needle) {
                if (str_contains($name, $needle)) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function suggestQueries(array $tables, array $columnsByTable): array
    {
        $byLower = [];
        foreach ($tables as $t) {
            $low = strtolower((string)$t['TABLE_NAME']);
            $byLower[$low] = $t['TABLE_SCHEMA'] . '.' . $t['TABLE_NAME'];
        }

        // Exact STOP-Net 4.0 schema detection (tblEmployees with colID/colSurname + tblEvents_XX)
        $snEmpTable = $byLower['tblemployees'] ?? null;
        $snEvtTable = $byLower['tblevents_55'] ?? null;
        if ($snEvtTable === null) {
            foreach ($byLower as $low => $full) {
                if (preg_match('/^tblevents_\d+$/i', $low)) {
                    $snEvtTable = $full;
                    break;
                }
            }
        }
        if ($snEmpTable !== null && isset($columnsByTable[$snEmpTable])) {
            $snCols = array_map(static fn($c) => preg_replace('/\s*\(.*$/', '', $c), $columnsByTable[$snEmpTable]);
            if (self::pickCol($snCols, ['colID']) && self::pickCol($snCols, ['colSurname'])) {
                $hasTree = isset($byLower['tblenterprisetree']);
                $hasAcc = isset($byLower['tblaccountemployees']);
                $hasDoor = isset($byLower['tbldoortwopass']);
                $deptJoin = $hasTree ? "LEFT JOIN " . $byLower['tblenterprisetree'] . " d ON d.colID = e.colDepartmentID\n" : '';
                $deptExpr = $hasTree
                    ? "    CASE\n        WHEN LTRIM(RTRIM(ISNULL(d.colName, ''))) <> '' THEN LTRIM(RTRIM(d.colName))\n        ELSE N'Основное подразделение'\n    END AS department_name,\n"
                    : "    N'Основное подразделение' AS department_name,\n";
                $accJoin = $hasAcc
                    ? "OUTER APPLY (\n    SELECT TOP 1 LTRIM(RTRIM(ISNULL(a.colAccountNumber, ''))) AS card_number\n    FROM " . $byLower['tblaccountemployees'] . " a\n    WHERE a.colHolderID = e.colID\n    ORDER BY ISNULL(a.colBlocked, 0) ASC, a.colID DESC\n) acc\n"
                    : '';
                $cardExpr = $hasAcc ? "    ISNULL(acc.card_number, '') AS card_number\n" : "    '' AS card_number\n";

                $empSql = "SELECT\n"
                    . "    CAST(e.colID AS VARCHAR(64)) AS external_id,\n"
                    . "    LTRIM(RTRIM(ISNULL(e.colTabNumber, ''))) AS tab_number,\n"
                    . "    LTRIM(RTRIM(\n"
                    . "        LTRIM(RTRIM(ISNULL(e.colSurname, '')))\n"
                    . "        + CASE WHEN LTRIM(RTRIM(ISNULL(e.colName, ''))) <> '' THEN ' ' + LTRIM(RTRIM(e.colName)) ELSE '' END\n"
                    . "        + CASE WHEN LTRIM(RTRIM(ISNULL(e.colMiddlename, ''))) <> '' THEN ' ' + LTRIM(RTRIM(e.colMiddlename)) ELSE '' END\n"
                    . "    )) AS full_name,\n"
                    . $deptExpr
                    . "    LTRIM(RTRIM(ISNULL(e.colPost, ''))) AS position,\n"
                    . $cardExpr
                    . "FROM $snEmpTable e\n"
                    . $deptJoin
                    . $accJoin
                    . "WHERE e.colDischargeOrderDate IS NULL\n"
                    . "  AND e.colID <> 1";

                $evtSql = null;
                if ($snEvtTable !== null) {
                    $doorJoin = $hasDoor ? "LEFT JOIN " . $byLower['tbldoortwopass'] . " dp ON dp.colID = ev.colControlPointID\n" : '';
                    $doorExpr = $hasDoor
                        ? "    ISNULL(dp.colName, N'КПП #' + CAST(ev.colControlPointID AS NVARCHAR(16))) AS access_point,\n"
                        : "    N'КПП #' + CAST(ev.colControlPointID AS NVARCHAR(16)) AS access_point,\n";
                    $evtSql = "SELECT\n"
                        . "    CAST(ev.colControlPointID AS VARCHAR(16)) + '_' + CAST(CAST(ev.colEventNumber AS BIGINT) AS VARCHAR(32)) AS external_event_id,\n"
                        . "    CAST(ev.colHolderID AS VARCHAR(64)) AS external_employee_id,\n"
                        . "    ISNULL(CAST(CAST(ev.colCardNumber AS BIGINT) AS VARCHAR(64)), '') AS card_number,\n"
                        . "    CONVERT(VARCHAR(19), ev.colEventTime, 120) AS event_time,\n"
                        . "    CASE\n"
                        . "        WHEN ev.colTargetZoneID = 2 OR ev.colDirection = 0 THEN 'IN'\n"
                        . "        WHEN ev.colTargetZoneID = 1 OR ev.colDirection = 1 THEN 'OUT'\n"
                        . "        ELSE 'IN'\n"
                        . "    END AS direction_raw,\n"
                        . $doorExpr
                        . "    CAST(ev.colEventCode AS VARCHAR(16)) AS event_code\n"
                        . "FROM $snEvtTable ev\n"
                        . $doorJoin
                        . "WHERE ev.colEventCode = 105\n"
                        . "  AND ev.colHolderID IS NOT NULL\n"
                        . "  AND ev.colHolderID > 0\n"
                        . "  AND ev.colEventTime >= CONVERT(DATETIME, CAST(:from_dt AS VARCHAR(19)), 120)\n"
                        . "  AND ev.colEventTime <= CONVERT(DATETIME, CAST(:to_dt AS VARCHAR(19)), 120)\n"
                        . "ORDER BY ev.colEventTime ASC";
                }
                return ['employees' => $empSql, 'events' => $evtSql];
            }
        }

        $empTable = null;
        $evtTable = null;
        foreach ($tables as $t) {
            $full = $t['TABLE_SCHEMA'] . '.' . $t['TABLE_NAME'];
            $low = strtolower((string)$t['TABLE_NAME']);
            if ($empTable === null && preg_match('/(employ|person|staff|сотруд)/i', $low)) {
                $empTable = $full;
            }
            if ($evtTable === null && preg_match('/(event|log|pass|journal|событ)/i', $low) && !str_contains($low, 'type')) {
                $evtTable = $full;
            }
        }

        $empSql = null;
        if ($empTable !== null && isset($columnsByTable[$empTable])) {
            $cols = array_map(static fn($c) => preg_replace('/\s*\(.*$/', '', $c), $columnsByTable[$empTable]);
            $idCol = self::pickCol($cols, ['EmployeeID', 'PersonID', 'ID', 'Id']) ?? $cols[0];
            $ln = self::pickCol($cols, ['LastName', 'Surname', 'Fam']);
            $fn = self::pickCol($cols, ['FirstName', 'Name']);
            $mn = self::pickCol($cols, ['MiddleName', 'Patronymic']);
            $fio = self::pickCol($cols, ['FullName', 'FIO']);
            $nameExpr = $fio
                ? "LTRIM(RTRIM(ISNULL(e.[$fio], '')))"
                : ($ln && $fn
                    ? "LTRIM(RTRIM(ISNULL(e.[$ln], '') + ' ' + ISNULL(e.[$fn], '') + ' ' + ISNULL(e.[" . ($mn ?? $fn) . "], '')))"
                    : "CAST(e.[$idCol] AS NVARCHAR(200))");
            $tabCol = self::pickCol($cols, ['TabNumber', 'TabNo', 'PersonnelNumber', 'Code']);
            $cardCol = self::pickCol($cols, ['CardNumber', 'Card', 'KeyCode']);

            $empSql = "SELECT\n"
                . "    CAST(e.[$idCol] AS VARCHAR(64)) AS external_id,\n"
                . ($tabCol ? "    ISNULL(CAST(e.[$tabCol] AS VARCHAR(64)), '') AS tab_number,\n" : "    '' AS tab_number,\n")
                . "    $nameExpr AS full_name,\n"
                . "    'Основное подразделение' AS department_name,\n"
                . "    '' AS position,\n"
                . ($cardCol ? "    ISNULL(CAST(e.[$cardCol] AS VARCHAR(64)), '') AS card_number\n" : "    '' AS card_number\n")
                . "FROM $empTable e";
        }

        $evtSql = null;
        if ($evtTable !== null && isset($columnsByTable[$evtTable])) {
            $cols = array_map(static fn($c) => preg_replace('/\s*\(.*$/', '', $c), $columnsByTable[$evtTable]);
            $idCol = self::pickCol($cols, ['EventID', 'ID', 'Id', 'LogID']) ?? $cols[0];
            $empCol = self::pickCol($cols, ['EmployeeID', 'PersonID', 'UserID', 'OwnerID']);
            $cardCol = self::pickCol($cols, ['CardNumber', 'Card', 'KeyCode']);
            $dtCol = self::pickCol($cols, ['EventTime', 'DateTime', 'EventDate', 'Time', 'DT']);
            $dirCol = self::pickCol($cols, ['Direction', 'Dir', 'InOut']);
            $codeCol = self::pickCol($cols, ['EventCode', 'EventType', 'TypeID', 'Code']);
            if ($dtCol) {
                $evtSql = "SELECT\n"
                    . "    CAST(ev.[$idCol] AS VARCHAR(64)) AS external_event_id,\n"
                    . ($empCol ? "    CAST(ev.[$empCol] AS VARCHAR(64)) AS external_employee_id,\n" : "    '' AS external_employee_id,\n")
                    . ($cardCol ? "    ISNULL(CAST(ev.[$cardCol] AS VARCHAR(64)), '') AS card_number,\n" : "    '' AS card_number,\n")
                    . "    CONVERT(VARCHAR(19), ev.[$dtCol], 120) AS event_time,\n"
                    . ($dirCol ? "    ISNULL(CAST(ev.[$dirCol] AS VARCHAR(64)), '') AS direction_raw,\n" : "    '' AS direction_raw,\n")
                    . "    '' AS access_point,\n"
                    . ($codeCol ? "    ISNULL(CAST(ev.[$codeCol] AS VARCHAR(64)), '') AS event_code\n" : "    '' AS event_code\n")
                    . "FROM $evtTable ev\n"
                    . "WHERE ev.[$dtCol] >= :from_dt AND ev.[$dtCol] <= :to_dt\n"
                    . "ORDER BY ev.[$dtCol] ASC";
            }
        }

        return ['employees' => $empSql, 'events' => $evtSql];
    }

    private static function pickCol(array $cols, array $candidates): ?string
    {
        foreach ($candidates as $cand) {
            foreach ($cols as $col) {
                if (strcasecmp($col, $cand) === 0) {
                    return $col;
                }
            }
        }
        foreach ($candidates as $cand) {
            foreach ($cols as $col) {
                if (stripos($col, $cand) !== false) {
                    return $col;
                }
            }
        }
        return null;
    }
}
