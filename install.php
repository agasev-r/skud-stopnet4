<?php
declare(strict_types=1);

$rootDir = __DIR__;
$lockFile = $rootDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'installed.lock';
$envFile = $rootDir . DIRECTORY_SEPARATOR . '.env';
$schemaFile = $rootDir . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'schema_mysql.sql';

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

// Re-install lock guard
if (is_file($lockFile)) {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="ru"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Установка уже выполнена</title>'
        . '<style>body{font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;background:#f1f5f9;color:#0f172a;padding:30px;}'
        . '.box{max-width:560px;margin:40px auto;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:24px;box-shadow:0 10px 30px rgba(15,23,42,.08);}'
        . '.btn{display:inline-block;padding:10px 16px;background:#2563eb;color:#fff;border-radius:8px;text-decoration:none;font-weight:600;margin-top:12px;}</style></head><body>'
        . '<div class="box"><h2>Установка уже выполнена</h2>'
        . '<p>Файл блокировки <code>storage/installed.lock</code> уже существует. Удалите <code>install.php</code> и <code>public/install.php</code> с сервера в целях безопасности.</p>'
        . '<a class="btn" href="/">Перейти в панель СКУД →</a></div></body></html>';
    exit;
}

// Environment diagnostics
$phpOk = version_compare(PHP_VERSION, '8.1.0', '>=');
$hasMysql = extension_loaded('pdo_mysql');
$hasMb = extension_loaded('mbstring');
$hasOpenSsl = extension_loaded('openssl');
$hasZip = extension_loaded('zip');
$pdoDrivers = class_exists('PDO') ? PDO::getAvailableDrivers() : [];
$hasMssql = in_array('dblib', $pdoDrivers, true) || in_array('sqlsrv', $pdoDrivers, true) || in_array('odbc', $pdoDrivers, true);
$rootWritable = is_writable($rootDir);
$storageDir = $rootDir . DIRECTORY_SEPARATOR . 'storage';
if (!is_dir($storageDir)) {
    @mkdir($storageDir, 0775, true);
}
$storageWritable = is_writable($storageDir);
$phpMajorMinor = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

$defaults = [
    'db_host' => '127.0.0.1',
    'db_port' => '3306',
    'db_name' => 'apgk_skud',
    'db_user' => 'apgk_skud',
    'db_pass' => '',
    'company_name' => 'СКУД Контроль — Предприятия',
    'public_base_url' => 'https://skud.dniprovska.net',
    'timezone' => 'Europe/Kyiv',
    'admin_user' => 'roman',
    'admin_name' => 'Агаев Роман Романович',
    'admin_pass' => '',
    'srv_name' => 'Агропроминвест 08',
    'srv_host' => '10.61.43.243',
    'srv_port' => '49736',
    'srv_instance' => 'MSSQLSERVER2019',
    'srv_db' => 'StopNet4',
    'srv_user' => 'skud_reader',
    'srv_pass' => '',
    'auto_delete' => '1',
    'seed_demo' => '0',
];

$form = $defaults;
$errors = [];
$installed = false;
$installedSummary = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($defaults as $k => $v) {
        if ($k === 'auto_delete' || $k === 'seed_demo') {
            $form[$k] = !empty($_POST[$k]) ? '1' : '0';
        } elseif (isset($_POST[$k])) {
            $form[$k] = trim((string)$_POST[$k]);
        }
    }

    if (!$phpOk || !$hasMysql) {
        $errors[] = 'Для работы необходимы PHP >= 8.1 и расширение pdo_mysql.';
    }
    if (!$rootWritable || !$storageWritable) {
        $errors[] = 'Нет прав на запись в корень сайта или каталог storage/. Проверьте права (chown/chmod).';
    }
    if ($form['db_name'] === '' || $form['db_user'] === '') {
        $errors[] = 'Укажите имя базы данных и пользователя MySQL.';
    }
    if ($form['admin_user'] === '' || strlen($form['admin_pass']) < 6) {
        $errors[] = 'Логин администратора не может быть пустым, а пароль должен быть минимум 6 символов.';
    }
    if ($form['srv_name'] === '' || $form['srv_host'] === '') {
        $errors[] = 'Укажите название и IP-адрес сервера STOP-Net.';
    }

    if ($errors === []) {
        try {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $form['db_host'],
                (int)$form['db_port'],
                $form['db_name']
            );
            $pdo = new PDO($dsn, $form['db_user'], $form['db_pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);

            // 1. Write .env with newly generated APP_KEY
            $appKey = bin2hex(random_bytes(32));
            $envContent = implode("\n", [
                'APP_NAME="' . str_replace('"', '\"', $form['company_name']) . '"',
                'APP_ENV=production',
                'APP_TIMEZONE=' . $form['timezone'],
                'APP_KEY=' . $appKey,
                '',
                'DB_DRIVER=mysql',
                'DB_HOST=' . $form['db_host'],
                'DB_PORT=' . (int)$form['db_port'],
                'DB_NAME=' . $form['db_name'],
                'DB_USER=' . $form['db_user'],
                'DB_PASS="' . str_replace('"', '\"', $form['db_pass']) . '"',
                'DB_CHARSET=utf8mb4',
                '',
            ]);
            if (file_put_contents($envFile, $envContent) === false) {
                throw new RuntimeException('Не удалось записать файл .env');
            }
            @chmod($envFile, 0640);

            // 2. Execute MySQL schema idempotently
            if (!is_file($schemaFile)) {
                throw new RuntimeException('Не найден файл схемы database/schema_mysql.sql');
            }
            $rawSql = file_get_contents($schemaFile) ?: '';
            $lines = preg_split('/\R/', $rawSql) ?: [];
            $cleanLines = [];
            foreach ($lines as $ln) {
                $t = trim($ln);
                if ($t === '' || str_starts_with($t, '--')) {
                    continue;
                }
                $cleanLines[] = $ln;
            }
            foreach (explode(';', implode("\n", $cleanLines)) as $stmtSql) {
                $stmtSql = trim($stmtSql);
                if ($stmtSql !== '') {
                    $pdo->exec($stmtSql);
                }
            }

            // 3. Bootstrap App classes with new MySQL env
            putenv('APP_KEY=' . $appKey);
            $_ENV['APP_KEY'] = $appKey;
            putenv('APP_TIMEZONE=' . $form['timezone']);
            $_ENV['APP_TIMEZONE'] = $form['timezone'];
            putenv('DB_DRIVER=mysql');
            $_ENV['DB_DRIVER'] = 'mysql';
            putenv('DB_HOST=' . $form['db_host']);
            $_ENV['DB_HOST'] = $form['db_host'];
            putenv('DB_PORT=' . (int)$form['db_port']);
            $_ENV['DB_PORT'] = (string)(int)$form['db_port'];
            putenv('DB_NAME=' . $form['db_name']);
            $_ENV['DB_NAME'] = $form['db_name'];
            putenv('DB_USER=' . $form['db_user']);
            $_ENV['DB_USER'] = $form['db_user'];
            putenv('DB_PASS=' . $form['db_pass']);
            $_ENV['DB_PASS'] = $form['db_pass'];

            require_once $rootDir . '/src/bootstrap.php';

            $now = date('Y-m-d H:i:s');

            // 4. Seed default schedules if empty
            $schedCount = (int)$pdo->query('SELECT COUNT(*) FROM schedules')->fetchColumn();
            if ($schedCount === 0) {
                $schedStmt = $pdo->prepare(
                    'INSERT INTO schedules (name, type, rules_json, grace_late_minutes, grace_early_minutes, break_minutes, color, description, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $five0800 = json_encode([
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
                ], JSON_UNESCAPED_UNICODE);
                $schedStmt->execute(['Пятидневка 08:00–16:30', 'weekly', $five0800, 5, 5, 30, '#2563eb', 'Стандартный 5-дневный график (Пн–Пт 08:00–16:30, обед 12:00–12:30)', $now, $now]);
                $defaultSchedId = (int)$pdo->lastInsertId();

                $five0830 = json_encode([
                    'break_start' => '12:00',
                    'break_end' => '13:00',
                    'days' => [
                        '1' => ['work' => true, 'start' => '08:30', 'end' => '17:30', 'break_start' => '12:00', 'break_end' => '13:00', 'break' => 60],
                        '2' => ['work' => true, 'start' => '08:30', 'end' => '17:30', 'break_start' => '12:00', 'break_end' => '13:00', 'break' => 60],
                        '3' => ['work' => true, 'start' => '08:30', 'end' => '17:30', 'break_start' => '12:00', 'break_end' => '13:00', 'break' => 60],
                        '4' => ['work' => true, 'start' => '08:30', 'end' => '17:30', 'break_start' => '12:00', 'break_end' => '13:00', 'break' => 60],
                        '5' => ['work' => true, 'start' => '08:30', 'end' => '17:30', 'break_start' => '12:00', 'break_end' => '13:00', 'break' => 60],
                        '6' => ['work' => false],
                        '7' => ['work' => false],
                    ],
                ], JSON_UNESCAPED_UNICODE);
                $schedStmt->execute(['Офис 08:30–17:30', 'weekly', $five0830, 5, 5, 60, '#0d9488', 'Офисный 5-дневный график (Пн–Пт 08:30–17:30, обед 12:00–13:00)', $now, $now]);

                $shift22 = json_encode([
                    'break_start' => '12:00',
                    'break_end' => '13:00',
                    'cycle' => [
                        ['label' => 'Смена день', 'work' => true, 'start' => '08:00', 'end' => '20:00', 'break_start' => '12:00', 'break_end' => '13:00', 'break' => 60, 'overnight' => false],
                        ['label' => 'Смена день', 'work' => true, 'start' => '08:00', 'end' => '20:00', 'break_start' => '12:00', 'break_end' => '13:00', 'break' => 60, 'overnight' => false],
                        ['label' => 'Выходной', 'work' => false],
                        ['label' => 'Выходной', 'work' => false],
                    ],
                ], JSON_UNESCAPED_UNICODE);
                $schedStmt->execute(['Смена 2/2 (08:00–20:00)', 'cycle', $shift22, 5, 5, 60, '#7c3aed', 'Сменный график 2/2 (08:00–20:00, обед 12:00–13:00)', $now, $now]);

                $shiftDN = json_encode([
                    'break_start' => '12:00',
                    'break_end' => '13:00',
                    'cycle' => [
                        ['label' => 'Дневная', 'work' => true, 'start' => '08:00', 'end' => '20:00', 'break_start' => '12:00', 'break_end' => '13:00', 'break' => 60, 'overnight' => false],
                        ['label' => 'Ночная', 'work' => true, 'start' => '20:00', 'end' => '08:00', 'break_start' => '01:00', 'break_end' => '02:00', 'break' => 60, 'overnight' => true],
                        ['label' => 'Отсыпной', 'work' => false],
                        ['label' => 'Выходной', 'work' => false],
                    ],
                ], JSON_UNESCAPED_UNICODE);
                $schedStmt->execute(['День / Ночь 2/2', 'cycle', $shiftDN, 5, 5, 60, '#d97706', 'Сменный график: День (обед 12:00–13:00), Ночь (обед 01:00–02:00), 2 выходных', $now, $now]);
            } else {
                $defaultSchedId = (int)$pdo->query('SELECT id FROM schedules ORDER BY id LIMIT 1')->fetchColumn();
            }

            // 5. Create / update global superadmin user (and remove default 'admin' if username != 'admin')
            $passHash = password_hash($form['admin_pass'], PASSWORD_DEFAULT);
            $uFind = $pdo->prepare('SELECT id FROM app_users WHERE username = ?');
            $uFind->execute([$form['admin_user']]);
            if ($uRow = $uFind->fetch()) {
                $pdo->prepare("UPDATE app_users SET password_hash = ?, full_name = ?, role = 'admin', allowed_server_id = NULL, is_active = 1 WHERE id = ?")
                    ->execute([$passHash, $form['admin_name'] ?: $form['admin_user'], (int)$uRow['id']]);
            } else {
                $pdo->prepare("INSERT INTO app_users (username, password_hash, full_name, role, allowed_server_id, is_active, created_at) VALUES (?, ?, ?, 'admin', NULL, 1, ?)")
                    ->execute([$form['admin_user'], $passHash, $form['admin_name'] ?: $form['admin_user'], $now]);
            }
            if ($form['admin_user'] !== 'admin') {
                $pdo->prepare("DELETE FROM app_users WHERE username = 'admin'")->execute();
            }

            // 6. Create / update STOP-Net server
            $defaultEmpSql = <<<SQL
SELECT
    CAST(e.colID AS VARCHAR(64)) AS external_id,
    LTRIM(RTRIM(ISNULL(e.colTabNumber, ''))) AS tab_number,
    LTRIM(RTRIM(
        LTRIM(RTRIM(ISNULL(e.colSurname, '')))
        + CASE WHEN LTRIM(RTRIM(ISNULL(e.colName, ''))) <> '' THEN ' ' + LTRIM(RTRIM(e.colName)) ELSE '' END
        + CASE WHEN LTRIM(RTRIM(ISNULL(e.colMiddlename, ''))) <> '' THEN ' ' + LTRIM(RTRIM(e.colMiddlename)) ELSE '' END
    )) AS full_name,
    CASE
        WHEN LTRIM(RTRIM(ISNULL(d.colName, ''))) <> '' THEN LTRIM(RTRIM(d.colName))
        ELSE N'Основное подразделение'
    END AS department_name,
    LTRIM(RTRIM(ISNULL(e.colPost, ''))) AS position,
    ISNULL(acc.card_number, '') AS card_number
FROM dbo.tblEmployees e
LEFT JOIN dbo.tblEnterpriseTree d ON d.colID = e.colDepartmentID
OUTER APPLY (
    SELECT TOP 1 LTRIM(RTRIM(ISNULL(a.colAccountNumber, ''))) AS card_number
    FROM dbo.tblAccountEmployees a
    WHERE a.colHolderID = e.colID
    ORDER BY ISNULL(a.colBlocked, 0) ASC, a.colID DESC
) acc
WHERE e.colDischargeOrderDate IS NULL
  AND e.colID <> 1
SQL;
            $defaultEvtSql = <<<SQL
SELECT
    CAST(ev.colControlPointID AS VARCHAR(16)) + '_' + CAST(CAST(ev.colEventNumber AS BIGINT) AS VARCHAR(32)) AS external_event_id,
    CAST(ev.colHolderID AS VARCHAR(64)) AS external_employee_id,
    ISNULL(CAST(CAST(ev.colCardNumber AS BIGINT) AS VARCHAR(64)), '') AS card_number,
    CONVERT(VARCHAR(19), ev.colEventTime, 120) AS event_time,
    CASE
        WHEN ev.colTargetZoneID = 2 OR ev.colDirection = 0 THEN 'IN'
        WHEN ev.colTargetZoneID = 1 OR ev.colDirection = 1 THEN 'OUT'
        ELSE 'IN'
    END AS direction_raw,
    ISNULL(dp.colName, N'КПП #' + CAST(ev.colControlPointID AS NVARCHAR(16))) AS access_point,
    CAST(ev.colEventCode AS VARCHAR(16)) AS event_code
FROM dbo.tblEvents_55 ev
LEFT JOIN dbo.tblDoorTwoPass dp ON dp.colID = ev.colControlPointID
WHERE ev.colEventCode = 105
  AND ev.colHolderID IS NOT NULL
  AND ev.colHolderID > 0
  AND ev.colEventTime >= CONVERT(DATETIME, CAST(:from_dt AS VARCHAR(19)), 120)
  AND ev.colEventTime <= CONVERT(DATETIME, CAST(:to_dt AS VARCHAR(19)), 120)
ORDER BY ev.colEventTime ASC
SQL;
            $srvPassEnc = $form['srv_pass'] !== '' ? App\Crypto::encrypt($form['srv_pass']) : '';
            $srvCode = 'agroproinvest_08';
            $sFind = $pdo->prepare('SELECT id FROM stopnet_servers WHERE code = ? OR host = ? LIMIT 1');
            $sFind->execute([$srvCode, $form['srv_host']]);
            if ($sRow = $sFind->fetch()) {
                $pdo->prepare(
                    'UPDATE stopnet_servers SET name = ?, host = ?, port = ?, instance_name = ?, database_name = ?, db_driver = ?, username = ?, password_enc = ?, default_schedule_id = ?, sync_enabled = ?, updated_at = ? WHERE id = ?'
                )->execute([
                    $form['srv_name'],
                    $form['srv_host'],
                    (int)$form['srv_port'],
                    $form['srv_instance'],
                    $form['srv_db'],
                    'auto',
                    $form['srv_user'],
                    $srvPassEnc,
                    $defaultSchedId,
                    $form['srv_pass'] !== '' ? 1 : 0,
                    $now,
                    (int)$sRow['id'],
                ]);
            } else {
                $pdo->prepare(
                    'INSERT INTO stopnet_servers (name, code, host, port, instance_name, database_name, db_driver, username, password_enc, default_schedule_id, employees_query, events_query, entry_keywords, exit_keywords, sync_enabled, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $form['srv_name'],
                    $srvCode,
                    $form['srv_host'],
                    (int)$form['srv_port'],
                    $form['srv_instance'],
                    $form['srv_db'],
                    'auto',
                    $form['srv_user'],
                    $srvPassEnc,
                    $defaultSchedId,
                    $defaultEmpSql,
                    $defaultEvtSql,
                    'вход,in,enter,приход,1',
                    'выход,out,exit,уход,2',
                    $form['srv_pass'] !== '' ? 1 : 0,
                    $now,
                    $now,
                ]);
            }

            // 7. Save app_settings
            $setPairs = [
                'company_name' => $form['company_name'],
                'public_base_url' => rtrim($form['public_base_url'], '/'),
                'default_sync_days' => '7',
                'demo_notice_dismissed' => '0',
            ];
            $setFind = $pdo->prepare('SELECT setting_key FROM app_settings WHERE setting_key = ?');
            $setIns = $pdo->prepare('INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)');
            $setUpd = $pdo->prepare('UPDATE app_settings SET setting_value = ?, updated_at = ? WHERE setting_key = ?');
            foreach ($setPairs as $sk => $sv) {
                $setFind->execute([$sk]);
                if ($setFind->fetch()) {
                    $setUpd->execute([$sv, $now, $sk]);
                } else {
                    $setIns->execute([$sk, $sv, $now]);
                }
            }

            // 8. Optional demo seed
            if ($form['seed_demo'] === '1') {
                App\Services\DemoDataService::seed(30);
            }

            // 9. Lock & optionally remove installer files
            file_put_contents($lockFile, 'Installed at ' . $now . ' by ' . $form['admin_user'] . "\n");
            $deletedSelf = false;
            if ($form['auto_delete'] === '1') {
                $pubInst = $rootDir . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'install.php';
                $rootInst = $rootDir . DIRECTORY_SEPARATOR . 'install.php';
                if (is_file($pubInst)) {
                    @unlink($pubInst);
                }
                if (is_file($rootInst)) {
                    $deletedSelf = @unlink($rootInst);
                }
            }

            $installed = true;
            $installedSummary = [
                'url' => rtrim($form['public_base_url'], '/') ?: '/',
                'admin_user' => $form['admin_user'],
                'srv_name' => $form['srv_name'],
                'srv_host' => $form['srv_host'],
                'srv_port' => $form['srv_port'],
                'deleted_self' => $deletedSelf,
            ];
        } catch (Throwable $e) {
            $errors[] = 'Ошибка установки: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Установка СКУД Табель — HestiaCP (skud.dniprovska.net)</title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; background: #0f172a; color: #0f172a; padding: 24px 14px; }
  .wrap { max-width: 820px; margin: 0 auto; background: #fff; border-radius: 14px; padding: 28px; box-shadow: 0 25px 60px rgba(0,0,0,.35); }
  .head { display: flex; align-items: center; gap: 14px; margin-bottom: 20px; padding-bottom: 16px; border-bottom: 1px solid #e2e8f0; }
  .logo { width: 48px; height: 48px; border-radius: 11px; background: linear-gradient(135deg,#2563eb,#1d4ed8); color: #fff; font-weight: 800; display: flex; align-items: center; justify-content: center; font-size: 13px; flex-shrink: 0; }
  h1 { margin: 0; font-size: 20px; }
  .sub { font-size: 13px; color: #64748b; margin-top: 3px; }
  h2 { font-size: 15px; margin: 20px 0 10px; color: #1e293b; border-bottom: 1px solid #f1f5f9; padding-bottom: 6px; }
  .checks { display: grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); gap: 8px; margin-bottom: 14px; }
  .chk { padding: 8px 10px; border-radius: 8px; font-size: 12.5px; font-weight: 600; border: 1px solid #e2e8f0; background: #f8fafc; }
  .chk.ok { background: #dcfce7; border-color: #bbf7d0; color: #166534; }
  .chk.bad { background: #fee2e2; border-color: #fecaca; color: #991b1b; }
  .chk.warn { background: #fef3c7; border-color: #fde68a; color: #92400e; }
  .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; }
  .fg { margin-bottom: 10px; }
  label { display: block; font-size: 12.5px; font-weight: 600; color: #334155; margin-bottom: 4px; }
  input[type=text], input[type=password], input[type=number] { width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 7px; font-size: 13.5px; }
  .alert { padding: 11px 14px; border-radius: 8px; font-size: 13px; margin-bottom: 12px; }
  .err { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
  .warn-box { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
  .ok-box { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
  pre { background: #0f172a; color: #e2e8f0; padding: 12px; border-radius: 8px; overflow-x: auto; font-size: 12px; line-height: 1.45; }
  .btn { display: inline-block; padding: 11px 20px; border: none; border-radius: 8px; background: #2563eb; color: #fff; font-size: 14.5px; font-weight: 700; cursor: pointer; text-decoration: none; }
  .btn:hover { background: #1d4ed8; }
  .checkline { display: flex; align-items: center; gap: 8px; margin: 8px 0; font-size: 13.5px; cursor: pointer; }
</style>
</head>
<body>
<div class="wrap">
  <div class="head">
    <div class="logo">СКУД</div>
    <div>
      <h1>Мастер установки — СКУД Табель (STOP-Net 4.0)</h1>
      <div class="sub">Преднастроено для HestiaCP · Домен: <strong>skud.dniprovska.net</strong> · База: <strong>apgk_skud</strong></div>
    </div>
  </div>

<?php if ($installed): ?>
  <div class="alert ok-box">
    <strong>Установка успешно завершена!</strong><br>
    Создана конфигурация <code>.env</code>, таблицы MySQL в базе <code><?= h($form['db_name']) ?></code>, главный суперадминистратор <code><?= h($installedSummary['admin_user']) ?></code> и сервер STOP-Net <strong><?= h($installedSummary['srv_name']) ?></strong> (<code><?= h($installedSummary['srv_host']) ?>:<?= h($installedSummary['srv_port']) ?></code>).
  </div>
  <?php if (!$installedSummary['deleted_self']): ?>
    <div class="alert warn-box">Удалите файлы <code>install.php</code> и <code>public/install.php</code> вручную с сервера!</div>
  <?php endif; ?>

  <p><a class="btn" href="<?= h($installedSummary['url']) ?>">Открыть панель СКУД →</a></p>

  <h2>1. Cron в HestiaCP (обновление проходов каждые 5 минут)</h2>
  <pre>*/5 * * * * /usr/bin/php<?= h($phpMajorMinor) ?> <?= h($rootDir) ?>/deploy/sync-cron.php --days=2 >/dev/null 2>&1</pre>

  <h2>2. Read-Only пользователь на сервере STOP-Net (10.61.43.243)</h2>
  <pre>CREATE LOGIN skud_reader WITH PASSWORD = 'ЗадайтеСложныйПароль2026!', CHECK_POLICY = OFF;
GO
USE StopNet4;
GO
CREATE USER skud_reader FOR LOGIN skud_reader;
ALTER ROLE db_datareader ADD MEMBER skud_reader;
GO</pre>

<?php else: ?>
  <div class="checks">
    <div class="chk <?= $phpOk ? 'ok' : 'bad' ?>">PHP <?= h(PHP_VERSION) ?> <?= $phpOk ? '✓' : '✗' ?></div>
    <div class="chk <?= $hasMysql ? 'ok' : 'bad' ?>">PDO MySQL <?= $hasMysql ? '✓' : '✗' ?></div>
    <div class="chk <?= $hasMb ? 'ok' : 'warn' ?>">mbstring <?= $hasMb ? '✓' : '!' ?></div>
    <div class="chk <?= $hasOpenSsl ? 'ok' : 'warn' ?>">openssl <?= $hasOpenSsl ? '✓' : '!' ?></div>
    <div class="chk <?= $hasZip ? 'ok' : 'warn' ?>">zip (Excel .xlsx) <?= $hasZip ? '✓' : '!' ?></div>
    <div class="chk <?= ($rootWritable && $storageWritable) ? 'ok' : 'bad' ?>">Права записи <?= ($rootWritable && $storageWritable) ? '✓' : '✗' ?></div>
    <div class="chk <?= $hasMssql ? 'ok' : 'warn' ?>">MS SQL драйвер <?= $hasMssql ? '✓' : 'нужен php-sybase' ?></div>
  </div>

  <?php if (!$hasMssql): ?>
    <div class="alert warn-box">
      <strong>На сервере ещё не установлен драйвер MS SQL для PHP:</strong> панель и база MySQL установятся сейчас без проблем, а для чтения STOP-Net (10.61.43.243) выполните на сервере HestiaCP по SSH:<br>
      <code>apt update && apt install -y php<?= h($phpMajorMinor) ?>-sybase && systemctl restart php<?= h($phpMajorMinor) ?>-fpm</code>
    </div>
  <?php endif; ?>

  <?php if ($errors !== []): ?>
    <div class="alert err"><?= implode('<br>', array_map('h', $errors)) ?></div>
  <?php endif; ?>

  <form method="post">
    <h2>1. Локальная база данных MySQL (HestiaCP)</h2>
    <div class="grid">
      <div class="fg"><label>Хост MySQL</label><input type="text" name="db_host" value="<?= h($form['db_host']) ?>" required></div>
      <div class="fg"><label>Порт</label><input type="number" name="db_port" value="<?= h($form['db_port']) ?>" required></div>
      <div class="fg"><label>База данных</label><input type="text" name="db_name" value="<?= h($form['db_name']) ?>" required></div>
      <div class="fg"><label>Пользователь БД</label><input type="text" name="db_user" value="<?= h($form['db_user']) ?>" required></div>
      <div class="fg"><label>Пароль БД</label><input type="text" name="db_pass" value="<?= h($form['db_pass']) ?>"></div>
    </div>

    <h2>2. Сайт и главный суперадминистратор (все предприятия)</h2>
    <div class="grid">
      <div class="fg"><label>Название панели</label><input type="text" name="company_name" value="<?= h($form['company_name']) ?>" required></div>
      <div class="fg"><label>Публичный URL (для ссылок в Telegram)</label><input type="text" name="public_base_url" value="<?= h($form['public_base_url']) ?>" required></div>
      <div class="fg"><label>Часовой пояс</label><input type="text" name="timezone" value="<?= h($form['timezone']) ?>" required></div>
      <div class="fg"><label>Логин главного админа</label><input type="text" name="admin_user" value="<?= h($form['admin_user']) ?>" required></div>
      <div class="fg"><label>ФИО главного админа</label><input type="text" name="admin_name" value="<?= h($form['admin_name']) ?>" required></div>
      <div class="fg"><label>Пароль главного админа</label><input type="text" name="admin_pass" value="<?= h($form['admin_pass']) ?>" required></div>
    </div>

    <h2>3. Сервер STOP-Net 4.0 (режим только чтения SELECT)</h2>
    <div class="grid">
      <div class="fg"><label>Название предприятия</label><input type="text" name="srv_name" value="<?= h($form['srv_name']) ?>" required></div>
      <div class="fg"><label>IP / Хост SQL Server</label><input type="text" name="srv_host" value="<?= h($form['srv_host']) ?>" required></div>
      <div class="fg"><label>TCP Порт</label><input type="number" name="srv_port" value="<?= h($form['srv_port']) ?>" required></div>
      <div class="fg"><label>Имя инстанса</label><input type="text" name="srv_instance" value="<?= h($form['srv_instance']) ?>"></div>
      <div class="fg"><label>База данных STOP-Net</label><input type="text" name="srv_db" value="<?= h($form['srv_db']) ?>" required></div>
      <div class="fg"><label>Логин MS SQL (Read-Only)</label><input type="text" name="srv_user" value="<?= h($form['srv_user']) ?>"></div>
      <div class="fg"><label>Пароль MS SQL (можно заполнить позже в панели)</label><input type="password" name="srv_pass" value="<?= h($form['srv_pass']) ?>" placeholder="Оставьте пустым, если укажете позже"></div>
    </div>

    <label class="checkline"><input type="checkbox" name="auto_delete" value="1" <?= $form['auto_delete'] === '1' ? 'checked' : '' ?>> Автоматически удалить <code>install.php</code> после успешной установки (рекомендуется)</label>
    <label class="checkline"><input type="checkbox" name="seed_demo" value="1" <?= $form['seed_demo'] === '1' ? 'checked' : '' ?>> Загрузить тестовые демо-данные (не нужно, если сразу подключаете живой STOP-Net)</label>

    <div style="margin-top:18px;">
      <button type="submit" class="btn">Установить на HestiaCP →</button>
    </div>
  </form>
<?php endif; ?>
</div>
</body>
</html>
