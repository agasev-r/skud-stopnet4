<?php
declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

final class Database
{
    private static ?PDO $pdo = null;
    private static string $driver = 'sqlite';

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        self::$driver = strtolower(Config::get('DB_DRIVER', 'sqlite'));
        if (self::$driver === 'mysql') {
            $host = Config::get('DB_HOST', '127.0.0.1');
            $port = Config::int('DB_PORT', 3306);
            $name = Config::get('DB_NAME', 'skud_db');
            $user = Config::get('DB_USER', 'skud_user');
            $pass = Config::get('DB_PASS', '');
            $charset = Config::get('DB_CHARSET', 'utf8mb4');
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $name, $charset);
            self::$pdo = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } else {
            self::$driver = 'sqlite';
            $relPath = Config::get('DB_SQLITE_PATH', 'storage/skud.sqlite');
            $path = preg_match('/^([a-zA-Z]:\\\\|\/)/', $relPath)
                ? $relPath
                : BASE_PATH . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relPath);
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            self::$pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            self::$pdo->exec('PRAGMA foreign_keys = ON;');
            self::$pdo->exec('PRAGMA journal_mode = WAL;');
            self::$pdo->exec('PRAGMA busy_timeout = 5000;');
        }

        self::ensureInitialized(self::$pdo);
        return self::$pdo;
    }

    public static function driver(): string
    {
        self::pdo();
        return self::$driver;
    }

    public static function isMysql(): bool
    {
        return self::driver() === 'mysql';
    }

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private static function ensureInitialized(PDO $pdo): void
    {
        $hasUsers = false;
        if (self::$driver === 'mysql') {
            $stmt = $pdo->query("SHOW TABLES LIKE 'app_users'");
            $hasUsers = $stmt !== false && $stmt->fetchColumn() !== false;
        } else {
            $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='app_users'");
            $hasUsers = $stmt !== false && $stmt->fetchColumn() !== false;
        }

        if (!$hasUsers) {
            $schemaFile = BASE_PATH . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR
                . (self::$driver === 'mysql' ? 'schema_mysql.sql' : 'schema_sqlite.sql');
            if (!is_file($schemaFile)) {
                throw new RuntimeException('Schema file not found: ' . $schemaFile);
            }
            $sql = file_get_contents($schemaFile);
            if ($sql === false) {
                throw new RuntimeException('Failed to read schema file: ' . $schemaFile);
            }
            foreach (self::splitSqlStatements($sql) as $statement) {
                $pdo->exec($statement);
            }
            self::seedDefaults($pdo);
        }

        self::ensureUpgrades($pdo);
    }

    private static function ensureUpgrades(PDO $pdo): void
    {
        if (self::$driver === 'mysql') {
            $hasNotes = $pdo->query("SHOW TABLES LIKE 'employee_notes'")?->fetchColumn() !== false;
            if (!$hasNotes) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS employee_form_links (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        token VARCHAR(64) NOT NULL UNIQUE,
                        employee_id INT NOT NULL,
                        work_date DATE NOT NULL,
                        default_category VARCHAR(32) NOT NULL DEFAULT 'late_reason',
                        kpp_comment TEXT NULL,
                        created_by INT NULL,
                        expires_at DATETIME NOT NULL,
                        used_at DATETIME NULL,
                        created_at DATETIME NOT NULL,
                        KEY idx_form_links_emp (employee_id, created_at),
                        CONSTRAINT fk_fl_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
                        CONSTRAINT fk_fl_user FOREIGN KEY (created_by) REFERENCES app_users(id) ON DELETE SET NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS employee_notes (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        employee_id INT NOT NULL,
                        work_date DATE NOT NULL,
                        category VARCHAR(32) NOT NULL,
                        time_from VARCHAR(10) NULL,
                        time_to VARCHAR(10) NULL,
                        destination VARCHAR(255) NULL,
                        comment TEXT NOT NULL,
                        author_type VARCHAR(32) NOT NULL DEFAULT 'panel',
                        author_name VARCHAR(150) NOT NULL,
                        status VARCHAR(20) NOT NULL DEFAULT 'pending',
                        reviewed_by INT NULL,
                        reviewed_at DATETIME NULL,
                        review_comment TEXT NULL,
                        link_id INT NULL,
                        is_demo TINYINT(1) NOT NULL DEFAULT 0,
                        created_at DATETIME NOT NULL,
                        KEY idx_notes_emp_date (employee_id, work_date),
                        KEY idx_notes_status (status, created_at),
                        CONSTRAINT fk_note_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
                        CONSTRAINT fk_note_rev FOREIGN KEY (reviewed_by) REFERENCES app_users(id) ON DELETE SET NULL,
                        CONSTRAINT fk_note_link FOREIGN KEY (link_id) REFERENCES employee_form_links(id) ON DELETE SET NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
            }
            $hasAddenda = $pdo->query("SHOW TABLES LIKE 'employee_note_addenda'")?->fetchColumn() !== false;
            if (!$hasAddenda) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS employee_note_addenda (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        note_id INT NOT NULL,
                        comment TEXT NOT NULL,
                        author_type VARCHAR(32) NOT NULL DEFAULT 'panel',
                        author_name VARCHAR(150) NOT NULL,
                        created_at DATETIME NOT NULL,
                        KEY idx_addenda_note (note_id, created_at),
                        CONSTRAINT fk_add_note FOREIGN KEY (note_id) REFERENCES employee_notes(id) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
            }
            $hasCol = $pdo->query("SHOW COLUMNS FROM app_users LIKE 'allowed_server_id'")?->fetchColumn() !== false;
            if (!$hasCol) {
                $pdo->exec("ALTER TABLE app_users ADD COLUMN allowed_server_id INT NULL AFTER role");
            }
            $hasAudit = $pdo->query("SHOW TABLES LIKE 'audit_logs'")?->fetchColumn() !== false;
            if (!$hasAudit) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS audit_logs (
                        id BIGINT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NULL,
                        username VARCHAR(64) NOT NULL,
                        action VARCHAR(64) NOT NULL,
                        details TEXT NOT NULL,
                        created_at DATETIME NOT NULL,
                        KEY idx_audit_created (created_at)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
            }
            $hasBranches = $pdo->query("SHOW TABLES LIKE 'branches'")?->fetchColumn() !== false;
            if (!$hasBranches) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS branches (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        server_id INT NOT NULL,
                        name VARCHAR(150) NOT NULL,
                        color VARCHAR(20) NOT NULL DEFAULT '#0d9488',
                        default_schedule_id INT NULL,
                        sort_order INT NOT NULL DEFAULT 0,
                        created_at DATETIME NOT NULL,
                        KEY idx_branches_srv (server_id, sort_order, name),
                        CONSTRAINT fk_br_srv FOREIGN KEY (server_id) REFERENCES stopnet_servers(id) ON DELETE CASCADE,
                        CONSTRAINT fk_br_sched FOREIGN KEY (default_schedule_id) REFERENCES schedules(id) ON DELETE SET NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
            }
            $hasSap = $pdo->query("SHOW TABLES LIKE 'server_access_points'")?->fetchColumn() !== false;
            if (!$hasSap) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS server_access_points (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        server_id INT NOT NULL,
                        point_name VARCHAR(200) NOT NULL,
                        display_label VARCHAR(200) NULL,
                        branch_id INT NULL,
                        is_kpp TINYINT(1) NOT NULL DEFAULT 1,
                        created_at DATETIME NOT NULL,
                        UNIQUE KEY uq_sap_srv_point (server_id, point_name),
                        KEY idx_sap_branch (branch_id),
                        CONSTRAINT fk_sap_srv FOREIGN KEY (server_id) REFERENCES stopnet_servers(id) ON DELETE CASCADE,
                        CONSTRAINT fk_sap_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
                Services\SyncService::discoverAccessPoints(null, $pdo);
            }
            $hasDeptBranch = $pdo->query("SHOW COLUMNS FROM departments LIKE 'branch_id'")?->fetchColumn() !== false;
            if (!$hasDeptBranch) {
                $pdo->exec("ALTER TABLE departments ADD COLUMN branch_id INT NULL AFTER default_schedule_id");
            }
            $hasEmpBranch = $pdo->query("SHOW COLUMNS FROM employees LIKE 'branch_id'")?->fetchColumn() !== false;
            if (!$hasEmpBranch) {
                $pdo->exec("ALTER TABLE employees ADD COLUMN branch_id INT NULL AFTER department_name");
            }
            $hasAttMode = $pdo->query("SHOW COLUMNS FROM employees LIKE 'attendance_mode'")?->fetchColumn() !== false;
            if (!$hasAttMode) {
                $pdo->exec("ALTER TABLE employees ADD COLUMN attendance_mode VARCHAR(20) NOT NULL DEFAULT 'schedule' AFTER cycle_anchor_date");
            }
            $hasCustomSched = $pdo->query("SHOW COLUMNS FROM employees LIKE 'custom_schedule_json'")?->fetchColumn() !== false;
            if (!$hasCustomSched) {
                $pdo->exec("ALTER TABLE employees ADD COLUMN custom_schedule_json TEXT NULL AFTER attendance_mode");
            }
            $hasCanteenTable = $pdo->query("SHOW TABLES LIKE 'canteen_overrides'")?->fetchColumn() !== false;
            if (!$hasCanteenTable) {
                $pdo->exec(
                    "CREATE TABLE IF NOT EXISTS canteen_overrides (
                        id BIGINT AUTO_INCREMENT PRIMARY KEY,
                        server_id INT NULL,
                        work_date DATE NOT NULL,
                        employee_id INT NULL,
                        include_in_canteen TINYINT(1) NOT NULL DEFAULT 1,
                        manual_name VARCHAR(255) NULL,
                        manual_department VARCHAR(255) NULL,
                        comment VARCHAR(500) NULL,
                        created_by INT NULL,
                        updated_at DATETIME NOT NULL,
                        KEY idx_canteen_date_emp (work_date, employee_id),
                        KEY idx_canteen_server_date (server_id, work_date)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
            }
        } else {
            $hasNotes = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='employee_notes'")?->fetchColumn() !== false;
            if (!$hasNotes) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS employee_form_links (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        token TEXT NOT NULL UNIQUE,
                        employee_id INTEGER NOT NULL REFERENCES employees(id) ON DELETE CASCADE,
                        work_date TEXT NOT NULL,
                        default_category TEXT NOT NULL DEFAULT 'late_reason',
                        kpp_comment TEXT NULL,
                        created_by INTEGER NULL REFERENCES app_users(id) ON DELETE SET NULL,
                        expires_at TEXT NOT NULL,
                        used_at TEXT NULL,
                        created_at TEXT NOT NULL
                    )
                ");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_form_links_emp ON employee_form_links(employee_id, created_at)");
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS employee_notes (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        employee_id INTEGER NOT NULL REFERENCES employees(id) ON DELETE CASCADE,
                        work_date TEXT NOT NULL,
                        category TEXT NOT NULL,
                        time_from TEXT NULL,
                        time_to TEXT NULL,
                        destination TEXT NULL,
                        comment TEXT NOT NULL,
                        author_type TEXT NOT NULL DEFAULT 'panel',
                        author_name TEXT NOT NULL,
                        status TEXT NOT NULL DEFAULT 'pending',
                        reviewed_by INTEGER NULL REFERENCES app_users(id) ON DELETE SET NULL,
                        reviewed_at TEXT NULL,
                        review_comment TEXT NULL,
                        link_id INTEGER NULL REFERENCES employee_form_links(id) ON DELETE SET NULL,
                        is_demo INTEGER NOT NULL DEFAULT 0,
                        created_at TEXT NOT NULL
                    )
                ");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notes_emp_date ON employee_notes(employee_id, work_date)");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notes_status ON employee_notes(status, created_at)");
            }
            $hasAddenda = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='employee_note_addenda'")?->fetchColumn() !== false;
            if (!$hasAddenda) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS employee_note_addenda (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        note_id INTEGER NOT NULL REFERENCES employee_notes(id) ON DELETE CASCADE,
                        comment TEXT NOT NULL,
                        author_type TEXT NOT NULL DEFAULT 'panel',
                        author_name TEXT NOT NULL,
                        created_at TEXT NOT NULL
                    )
                ");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_addenda_note ON employee_note_addenda(note_id, created_at)");
            }
            $cols = $pdo->query("PRAGMA table_info(app_users)")->fetchAll();
            $hasAllowedCol = false;
            foreach ($cols as $c) {
                if (($c['name'] ?? '') === 'allowed_server_id') {
                    $hasAllowedCol = true;
                    break;
                }
            }
            if (!$hasAllowedCol) {
                $pdo->exec("ALTER TABLE app_users ADD COLUMN allowed_server_id INTEGER NULL");
            }
            $hasAudit = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='audit_logs'")?->fetchColumn() !== false;
            if (!$hasAudit) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS audit_logs (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        user_id INTEGER NULL,
                        username TEXT NOT NULL,
                        action TEXT NOT NULL,
                        details TEXT NOT NULL,
                        created_at TEXT NOT NULL
                    )
                ");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_logs(created_at)");
            }
            $hasBranches = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='branches'")?->fetchColumn() !== false;
            if (!$hasBranches) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS branches (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        server_id INTEGER NOT NULL REFERENCES stopnet_servers(id) ON DELETE CASCADE,
                        name TEXT NOT NULL,
                        color TEXT NOT NULL DEFAULT '#0d9488',
                        default_schedule_id INTEGER NULL REFERENCES schedules(id) ON DELETE SET NULL,
                        sort_order INTEGER NOT NULL DEFAULT 0,
                        created_at TEXT NOT NULL
                    )
                ");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_branches_srv ON branches(server_id, sort_order, name)");
            }
            $hasSap = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='server_access_points'")?->fetchColumn() !== false;
            if (!$hasSap) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS server_access_points (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        server_id INTEGER NOT NULL REFERENCES stopnet_servers(id) ON DELETE CASCADE,
                        point_name TEXT NOT NULL,
                        display_label TEXT NULL,
                        branch_id INTEGER NULL REFERENCES branches(id) ON DELETE SET NULL,
                        is_kpp INTEGER NOT NULL DEFAULT 1,
                        created_at TEXT NOT NULL,
                        UNIQUE(server_id, point_name)
                    )
                ");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sap_branch ON server_access_points(branch_id)");
                Services\SyncService::discoverAccessPoints(null, $pdo);
            }
            $deptCols = $pdo->query("PRAGMA table_info(departments)")->fetchAll();
            $hasDeptBranch = false;
            foreach ($deptCols as $c) {
                if (($c['name'] ?? '') === 'branch_id') {
                    $hasDeptBranch = true;
                    break;
                }
            }
            if (!$hasDeptBranch) {
                $pdo->exec("ALTER TABLE departments ADD COLUMN branch_id INTEGER NULL");
            }
            $empCols = $pdo->query("PRAGMA table_info(employees)")->fetchAll();
            $empColNames = array_column($empCols, 'name');
            if (!in_array('branch_id', $empColNames, true)) {
                $pdo->exec("ALTER TABLE employees ADD COLUMN branch_id INTEGER NULL");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_employees_branch ON employees(branch_id)");
            }
            if (!in_array('attendance_mode', $empColNames, true)) {
                $pdo->exec("ALTER TABLE employees ADD COLUMN attendance_mode TEXT NOT NULL DEFAULT 'schedule'");
            }
            if (!in_array('custom_schedule_json', $empColNames, true)) {
                $pdo->exec("ALTER TABLE employees ADD COLUMN custom_schedule_json TEXT NULL");
            }
            $hasCanteenTable = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='canteen_overrides'")?->fetchColumn() !== false;
            if (!$hasCanteenTable) {
                $pdo->exec(
                    "CREATE TABLE IF NOT EXISTS canteen_overrides (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        server_id INTEGER NULL,
                        work_date TEXT NOT NULL,
                        employee_id INTEGER NULL,
                        include_in_canteen INTEGER NOT NULL DEFAULT 1,
                        manual_name TEXT NULL,
                        manual_department TEXT NULL,
                        comment TEXT NULL,
                        created_by INTEGER NULL,
                        updated_at TEXT NOT NULL
                    )"
                );
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_canteen_date_emp ON canteen_overrides(work_date, employee_id)");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_canteen_server_date ON canteen_overrides(server_id, work_date)");
            }
        }
        self::ensureAutoScheduleSeeded($pdo);
    }

    private static function ensureAutoScheduleSeeded(PDO $pdo): void
    {
        $st = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'auto_schedule_seeded' LIMIT 1");
        $st->execute();
        if ($st->fetchColumn() !== false) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        $cnt = (int)$pdo->query("SELECT COUNT(*) FROM schedules WHERE type = 'auto'")->fetchColumn();
        if ($cnt === 0) {
            $rules = json_encode(['shifts' => Services\AttendanceCalculator::defaultAutoConfig()], JSON_UNESCAPED_UNICODE);
            $pdo->prepare(
                'INSERT INTO schedules (name, type, rules_json, grace_late_minutes, grace_early_minutes, break_minutes, color, description, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                'Автоопределение (8ч / 12ч / 24ч)',
                'auto',
                $rules,
                5,
                5,
                30,
                '#0891b2',
                'Автоматическое определение смены по факту проходов КПП: 8ч (08:00–16:30), 12ч день (08:00–20:00), 12ч ночь (20:00–08:00), 24ч сутки (08:00–08:00)',
                $now,
                $now,
            ]);
        }

        $pdo->prepare('INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)')
            ->execute(['auto_schedule_seeded', '1', $now]);
    }

    /** @return string[] */
    private static function splitSqlStatements(string $sql): array
    {
        $lines = preg_split('/\R/', $sql) ?: [];
        $clean = [];
        foreach ($lines as $line) {
            $t = trim($line);
            if ($t === '' || str_starts_with($t, '--')) {
                continue;
            }
            $clean[] = $line;
        }
        $parts = explode(';', implode("\n", $clean));
        $out = [];
        foreach ($parts as $part) {
            $s = trim($part);
            if ($s !== '') {
                $out[] = $s;
            }
        }
        return $out;
    }

    private static function seedDefaults(PDO $pdo): void
    {
        $now = date('Y-m-d H:i:s');

        // Default admin account (admin / admin123)
        $stmt = $pdo->prepare('INSERT INTO app_users (username, password_hash, full_name, role, is_active, created_at) VALUES (?, ?, ?, ?, 1, ?)');
        $stmt->execute([
            'admin',
            password_hash('admin123', PASSWORD_DEFAULT),
            'Администратор СКУД',
            'admin',
            $now,
        ]);

        // Default schedules
        $schedStmt = $pdo->prepare(
            'INSERT INTO schedules (name, type, rules_json, grace_late_minutes, grace_early_minutes, break_minutes, color, description, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $fiveDay0800 = json_encode([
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
        $schedStmt->execute(['Пятидневка 08:00–16:30', 'weekly', $fiveDay0800, 5, 5, 30, '#2563eb', 'Стандартный 5-дневный график (Пн–Пт 08:00–16:30, обед 12:00–12:30)', $now, $now]);
        $schedProdId = (int)$pdo->lastInsertId();

        $fiveDay0830 = json_encode([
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
        $schedStmt->execute(['Офис 08:30–17:30', 'weekly', $fiveDay0830, 5, 5, 60, '#0d9488', 'Офисный 5-дневный график (Пн–Пт 08:30–17:30, обед 12:00–13:00)', $now, $now]);
        $schedOfficeId = (int)$pdo->lastInsertId();

        $shift22Day = json_encode([
            'break_start' => '12:00',
            'break_end' => '13:00',
            'cycle' => [
                ['label' => 'Смена день', 'work' => true, 'start' => '08:00', 'end' => '20:00', 'break_start' => '12:00', 'break_end' => '13:00', 'break' => 60, 'overnight' => false],
                ['label' => 'Смена день', 'work' => true, 'start' => '08:00', 'end' => '20:00', 'break_start' => '12:00', 'break_end' => '13:00', 'break' => 60, 'overnight' => false],
                ['label' => 'Выходной', 'work' => false],
                ['label' => 'Выходной', 'work' => false],
            ],
        ], JSON_UNESCAPED_UNICODE);
        $schedStmt->execute(['Смена 2/2 (08:00–20:00)', 'cycle', $shift22Day, 5, 5, 60, '#7c3aed', 'Сменный график 2/2 (08:00–20:00, обед 12:00–13:00)', $now, $now]);

        $shiftDayNight = json_encode([
            'break_start' => '12:00',
            'break_end' => '13:00',
            'cycle' => [
                ['label' => 'Дневная', 'work' => true, 'start' => '08:00', 'end' => '20:00', 'break_start' => '12:00', 'break_end' => '13:00', 'break' => 60, 'overnight' => false],
                ['label' => 'Ночная', 'work' => true, 'start' => '20:00', 'end' => '08:00', 'break_start' => '01:00', 'break_end' => '02:00', 'break' => 60, 'overnight' => true],
                ['label' => 'Отсыпной', 'work' => false],
                ['label' => 'Выходной', 'work' => false],
            ],
        ], JSON_UNESCAPED_UNICODE);
        $schedStmt->execute(['День / Ночь 2/2', 'cycle', $shiftDayNight, 5, 5, 60, '#d97706', 'Сменный график: День (обед 12:00–13:00), Ночь (обед 01:00–02:00), 2 выходных', $now, $now]);

        // Pre-configured STOP-Net servers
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

        $srvStmt = $pdo->prepare(
            'INSERT INTO stopnet_servers (name, code, host, port, instance_name, database_name, db_driver, username, password_enc, default_schedule_id, employees_query, events_query, entry_keywords, exit_keywords, sync_enabled, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $srvStmt->execute([
            'Производство (10.61.43.243)',
            'prod_main',
            '10.61.43.243',
            49736,
            'MSSQLSERVER2019',
            'StopNet4',
            'auto',
            'skud_reader',
            '',
            $schedProdId,
            $defaultEmpSql,
            $defaultEvtSql,
            'вход,in,enter,приход,1',
            'выход,out,exit,уход,2',
            0,
            $now,
            $now,
        ]);

        $srvStmt->execute([
            'Офис (второй сервер)',
            'office_main',
            '10.61.43.244',
            1433,
            '',
            'StopNet4',
            'auto',
            'skud_reader',
            '',
            $schedOfficeId,
            $defaultEmpSql,
            $defaultEvtSql,
            'вход,in,enter,приход,1',
            'выход,out,exit,уход,2',
            0,
            $now,
            $now,
        ]);

        $setStmt = $pdo->prepare('INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)');
        $setStmt->execute(['company_name', 'СКУД Контроль — Предприятия', $now]);
        $setStmt->execute(['default_sync_days', '7', $now]);
        $setStmt->execute(['demo_notice_dismissed', '0', $now]);
        $setStmt->execute(['public_base_url', '', $now]);
    }
}
