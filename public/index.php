<?php
declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\DashboardController;
use App\Controllers\EmployeeController;
use App\Controllers\NoteController;
use App\Controllers\OverrideController;
use App\Controllers\ReportController;
use App\Controllers\ScheduleController;
use App\Controllers\ServerController;
use App\Controllers\SettingsController;

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// Allow PHP built-in server to serve existing static files directly
if (PHP_SAPI === 'cli-server') {
    $filePath = __DIR__ . str_replace('/', DIRECTORY_SEPARATOR, $uriPath);
    if ($uriPath !== '/' && is_file($filePath)) {
        return false;
    }
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// Standalone public form page for Telegram links (no login required)
if ($method === 'GET' && preg_match('#^/form/([a-f0-9]{16,64})$#', $uriPath, $m)) {
    NoteController::renderPublicFormPage($m[1]);
}

if (str_starts_with($uriPath, '/api/')) {
    try {
        // Public form link API (no auth)
        if ($method === 'GET' && preg_match('#^/api/public/form/([a-f0-9]{16,64})$#', $uriPath, $m)) {
            NoteController::publicFormInfo($m[1]);
        }
        if ($method === 'POST' && preg_match('#^/api/public/form/([a-f0-9]{16,64})$#', $uriPath, $m)) {
            NoteController::publicFormSubmit($m[1]);
        }
        if ($method === 'POST' && preg_match('#^/api/public/form/([a-f0-9]{16,64})/addendum$#', $uriPath, $m)) {
            NoteController::publicAddAddendum($m[1]);
        }
        if ($method === 'POST' && preg_match('#^/api/public/form/([a-f0-9]{16,64})/cancel$#', $uriPath, $m)) {
            NoteController::publicCancelNote($m[1]);
        }

        // Public auth endpoints
        if ($method === 'GET' && $uriPath === '/api/me') {
            AuthController::me();
        }
        if ($method === 'POST' && $uriPath === '/api/login') {
            AuthController::login();
        }
        if ($method === 'POST' && $uriPath === '/api/logout') {
            AuthController::logout();
        }
        if ($method === 'POST' && $uriPath === '/api/change-password') {
            AuthController::changePassword();
        }

        // Users
        if ($method === 'GET' && $uriPath === '/api/users') {
            AuthController::listUsers();
        }
        if ($method === 'POST' && $uriPath === '/api/users') {
            AuthController::createUser();
        }
        if ($method === 'PUT' && preg_match('#^/api/users/(\d+)$#', $uriPath, $m)) {
            AuthController::updateUser((int)$m[1]);
        }
        if ($method === 'DELETE' && preg_match('#^/api/users/(\d+)$#', $uriPath, $m)) {
            AuthController::deleteUser((int)$m[1]);
        }

        // Meta & settings
        if ($method === 'GET' && $uriPath === '/api/meta') {
            SettingsController::meta();
        }
        if ($method === 'GET' && $uriPath === '/api/settings') {
            SettingsController::get();
        }
        if ($method === 'POST' && $uriPath === '/api/settings') {
            SettingsController::save();
        }
        if ($method === 'PUT' && preg_match('#^/api/departments/(\d+)/schedule$#', $uriPath, $m)) {
            SettingsController::updateDepartmentSchedule((int)$m[1]);
        }
        if ($method === 'POST' && $uriPath === '/api/demo/seed') {
            SettingsController::seedDemo();
        }
        if ($method === 'POST' && $uriPath === '/api/demo/clear') {
            SettingsController::clearDemo();
        }
        if ($method === 'GET' && $uriPath === '/api/audit-logs') {
            SettingsController::auditLogs();
        }

        // Dashboard & drill-down
        if ($method === 'GET' && $uriPath === '/api/dashboard') {
            DashboardController::index();
        }
        if ($method === 'GET' && $uriPath === '/api/onsite') {
            DashboardController::onsite();
        }
        if ($method === 'GET' && $uriPath === '/api/employee-day-passes') {
            DashboardController::employeeDayPasses();
        }

        // Reports & export
        if ($method === 'GET' && $uriPath === '/api/reports/weekly') {
            ReportController::weekly();
        }
        if ($method === 'GET' && $uriPath === '/api/reports/monthly') {
            ReportController::monthly();
        }
        if ($method === 'GET' && $uriPath === '/api/reports/export') {
            ReportController::export();
        }

        // Employees
        if ($method === 'GET' && $uriPath === '/api/employees') {
            EmployeeController::index();
        }
        if ($method === 'POST' && $uriPath === '/api/employees/bulk-schedule') {
            EmployeeController::bulkSchedule();
        }
        if ($method === 'PUT' && preg_match('#^/api/employees/(\d+)$#', $uriPath, $m)) {
            EmployeeController::update((int)$m[1]);
        }
        if ($method === 'GET' && preg_match('#^/api/employees/(\d+)/history$#', $uriPath, $m)) {
            EmployeeController::history((int)$m[1]);
        }
        if ($method === 'GET' && preg_match('#^/api/employees/(\d+)/profile$#', $uriPath, $m)) {
            EmployeeController::profile((int)$m[1]);
        }

        // Digital notes, field trips & Telegram links
        if ($method === 'GET' && $uriPath === '/api/notes') {
            NoteController::list();
        }
        if ($method === 'POST' && $uriPath === '/api/notes') {
            NoteController::create();
        }
        if ($method === 'POST' && preg_match('#^/api/notes/(\d+)/review$#', $uriPath, $m)) {
            NoteController::review((int)$m[1]);
        }
        if ($method === 'POST' && preg_match('#^/api/notes/(\d+)/addenda$#', $uriPath, $m)) {
            NoteController::addAddendum((int)$m[1]);
        }
        if ($method === 'POST' && preg_match('#^/api/notes/(\d+)/cancel$#', $uriPath, $m)) {
            NoteController::cancel((int)$m[1]);
        }
        if ($method === 'DELETE' && preg_match('#^/api/notes/(\d+)$#', $uriPath, $m)) {
            NoteController::delete((int)$m[1]);
        }
        if ($method === 'GET' && $uriPath === '/api/form-links') {
            NoteController::listLinks();
        }
        if ($method === 'POST' && $uriPath === '/api/form-links') {
            NoteController::createLink();
        }
        if ($method === 'DELETE' && preg_match('#^/api/form-links/(\d+)$#', $uriPath, $m)) {
            NoteController::deleteLink((int)$m[1]);
        }

        // Schedules & holidays
        if ($method === 'GET' && $uriPath === '/api/schedules') {
            ScheduleController::index();
        }
        if ($method === 'POST' && $uriPath === '/api/schedules') {
            ScheduleController::create();
        }
        if ($method === 'POST' && $uriPath === '/api/schedules/apply-presets') {
            ScheduleController::applyEnterprisePresets();
        }
        if ($method === 'PUT' && preg_match('#^/api/schedules/(\d+)$#', $uriPath, $m)) {
            ScheduleController::update((int)$m[1]);
        }
        if ($method === 'DELETE' && preg_match('#^/api/schedules/(\d+)$#', $uriPath, $m)) {
            ScheduleController::delete((int)$m[1]);
        }
        if ($method === 'GET' && $uriPath === '/api/holidays') {
            ScheduleController::listHolidays();
        }
        if ($method === 'POST' && $uriPath === '/api/holidays') {
            ScheduleController::saveHoliday();
        }
        if ($method === 'DELETE' && preg_match('#^/api/holidays/(\d+)$#', $uriPath, $m)) {
            ScheduleController::deleteHoliday((int)$m[1]);
        }

        // Overrides
        if ($method === 'GET' && $uriPath === '/api/overrides') {
            OverrideController::index();
        }
        if ($method === 'POST' && $uriPath === '/api/overrides') {
            OverrideController::save();
        }
        if ($method === 'DELETE' && preg_match('#^/api/overrides/(\d+)$#', $uriPath, $m)) {
            OverrideController::delete((int)$m[1]);
        }

        // STOP-Net servers
        if ($method === 'GET' && $uriPath === '/api/servers') {
            ServerController::index();
        }
        if ($method === 'POST' && $uriPath === '/api/servers') {
            ServerController::create();
        }
        if ($method === 'POST' && $uriPath === '/api/servers/sync-all') {
            ServerController::syncAll();
        }
        if ($method === 'PUT' && preg_match('#^/api/servers/(\d+)$#', $uriPath, $m)) {
            ServerController::update((int)$m[1]);
        }
        if ($method === 'DELETE' && preg_match('#^/api/servers/(\d+)$#', $uriPath, $m)) {
            ServerController::delete((int)$m[1]);
        }
        if ($method === 'POST' && preg_match('#^/api/servers/(\d+)/test$#', $uriPath, $m)) {
            ServerController::test((int)$m[1]);
        }
        if ($method === 'POST' && preg_match('#^/api/servers/(\d+)/preview-query$#', $uriPath, $m)) {
            ServerController::previewQuery((int)$m[1]);
        }
        if ($method === 'POST' && preg_match('#^/api/servers/(\d+)/sync$#', $uriPath, $m)) {
            ServerController::sync((int)$m[1]);
        }
        if ($method === 'GET' && preg_match('#^/api/servers/(\d+)/structure$#', $uriPath, $m)) {
            ServerController::structure((int)$m[1]);
        }
        if ($method === 'POST' && preg_match('#^/api/servers/(\d+)/branches$#', $uriPath, $m)) {
            ServerController::createBranch((int)$m[1]);
        }
        if ($method === 'PUT' && preg_match('#^/api/branches/(\d+)$#', $uriPath, $m)) {
            ServerController::updateBranch((int)$m[1]);
        }
        if ($method === 'DELETE' && preg_match('#^/api/branches/(\d+)$#', $uriPath, $m)) {
            ServerController::deleteBranch((int)$m[1]);
        }
        if ($method === 'PUT' && preg_match('#^/api/servers/(\d+)/access-points$#', $uriPath, $m)) {
            ServerController::saveAccessPoints((int)$m[1]);
        }
        if ($method === 'POST' && $uriPath === '/api/canteen/toggle') {
            DashboardController::toggleCanteen();
        }
        if ($method === 'POST' && $uriPath === '/api/canteen/manual') {
            DashboardController::addManualCanteen();
        }
        if ($method === 'DELETE' && preg_match('#^/api/canteen/manual/(\d+)$#', $uriPath, $m)) {
            DashboardController::deleteManualCanteen((int)$m[1]);
        }

        json_response(['error' => 'Маршрут не найден: ' . $method . ' ' . $uriPath], 404);
    } catch (Throwable $e) {
        json_response(['error' => $e->getMessage()], 500);
    }
}

$appName = htmlspecialchars(App\Config::get('APP_NAME', 'СКУД Контроль — Предприятия'), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $appName ?></title>
    <link rel="stylesheet" href="/assets/css/app.css?v=10">
    <script src="/assets/js/chart.umd.min.js"></script>
</head>
<body>
<div id="app">
    <div id="login-screen" class="login-screen hidden">
        <div class="login-card">
            <div class="login-logo">
                <div class="logo-badge">СКУД</div>
                <div>
                    <h1><?= $appName ?></h1>
                    <p>Контроль посещаемости, опозданий и графиков работы</p>
                </div>
            </div>
            <form id="login-form">
                <div class="form-group">
                    <label for="login-username">Логин</label>
                    <input type="text" id="login-username" autocomplete="username" required placeholder="admin">
                </div>
                <div class="form-group">
                    <label for="login-password">Пароль</label>
                    <input type="password" id="login-password" autocomplete="current-password" required placeholder="••••••••">
                </div>
                <div id="login-error" class="alert alert-danger hidden"></div>
                <button type="submit" class="btn btn-primary btn-block">Войти в панель</button>
            </form>
            <div class="login-hint">
                По умолчанию: <code>admin</code> / <code>admin123</code> (смените пароль в настройках).
            </div>
        </div>
    </div>

    <div id="shell" class="shell hidden">
        <aside class="sidebar">
            <div class="sidebar-brand">
                <div class="logo-badge">СКУД</div>
                <div>
                    <div class="brand-title" id="brand-title"><?= $appName ?></div>
                    <div class="brand-sub">STOP-Net Read-Only</div>
                </div>
            </div>
            <nav class="sidebar-nav">
                <a href="#dashboard" class="nav-item active" data-view="dashboard">
                    <span class="nav-ico">📊</span><span>Дашборд</span>
                </a>
                <a href="#onsite" class="nav-item" data-view="onsite">
                    <span class="nav-ico">🟢</span><span>На предприятии</span>
                    <span id="nav-onsite-badge" class="nav-badge nav-badge-green hidden">0</span>
                </a>
                <a href="#weekly" class="nav-item" data-view="weekly">
                    <span class="nav-ico">📅</span><span>Отчёт за неделю</span>
                </a>
                <a href="#monthly" class="nav-item" data-view="monthly">
                    <span class="nav-ico">🗓️</span><span>Табель за месяц</span>
                </a>
                <a href="#notes" class="nav-item" data-view="notes">
                    <span class="nav-ico">📋</span><span>КПП / Объяснительные</span>
                    <span id="nav-notes-badge" class="nav-badge hidden">0</span>
                </a>
                <div class="nav-sep">Справочники и настройки</div>
                <a href="#employees" class="nav-item" data-view="employees">
                    <span class="nav-ico">👥</span><span>Сотрудники и графики</span>
                </a>
                <a href="#schedules" class="nav-item" data-view="schedules">
                    <span class="nav-ico">⏰</span><span>Графики и смены</span>
                </a>
                <a href="#overrides" class="nav-item" data-view="overrides">
                    <span class="nav-ico">📝</span><span>Отпуска и корректировки</span>
                </a>
                <a href="#servers" class="nav-item" data-view="servers">
                    <span class="nav-ico">🔌</span><span>Серверы STOP-Net</span>
                </a>
                <a href="#settings" class="nav-item" data-view="settings">
                    <span class="nav-ico">⚙️</span><span>Пользователи и система</span>
                </a>
            </nav>
            <div class="sidebar-footer">
                <div class="user-chip">
                    <div class="user-avatar" id="user-avatar">A</div>
                    <div class="user-info">
                        <div class="user-name" id="user-name">Администратор</div>
                        <div class="user-role" id="user-role">admin</div>
                    </div>
                </div>
                <button class="btn btn-sm btn-ghost" id="btn-logout" title="Выйти">Выйти</button>
            </div>
        </aside>

        <main class="main-area">
            <div id="context-bar" class="context-bar no-print">
                <div class="ctx-left">
                    <div class="ctx-field">
                        <span class="ctx-label">🏢 Предприятие (СКУД)</span>
                        <select id="ctx-server" class="ctx-select"></select>
                    </div>
                    <div class="ctx-field">
                        <span class="ctx-label">📍 Филиал / группа</span>
                        <select id="ctx-branch" class="ctx-select"></select>
                    </div>
                </div>
                <div class="ctx-right">
                    <span id="ctx-kpp-pill" class="ctx-pill" title="Активные проходные (КПП)">🚪 КПП: —</span>
                    <span id="ctx-onsite-pill" class="ctx-pill ctx-pill-green" title="Сейчас на территории">🟢 На территории: 0</span>
                    <button type="button" class="btn btn-outline btn-sm" id="ctx-sync-btn" title="Обновить проходы из STOP-Net">🔄 Обновить БД</button>
                </div>
            </div>

            <div id="demo-banner" class="demo-banner hidden">
                <div>
                    <strong>Демо-режим активен:</strong> показаны тестовые сотрудники и проходы за 45 дней. Когда создадите read-only пользователя в STOP-Net, удалите демо-данные в 1 клик.
                </div>
                <div class="demo-actions">
                    <button class="btn btn-sm btn-outline" id="btn-go-servers">Настроить STOP-Net</button>
                    <button class="btn btn-sm btn-danger" id="btn-clear-demo-top">Очистить демо</button>
                </div>
            </div>

            <div id="view-container" class="view-container"></div>
        </main>
    </div>
</div>

<div id="modal-backdrop" class="modal-backdrop hidden">
    <div id="modal-box" class="modal-box">
        <div class="modal-header">
            <h3 id="modal-title">Окно</h3>
            <button class="modal-close" id="modal-close">&times;</button>
        </div>
        <div id="modal-body" class="modal-body"></div>
    </div>
</div>

<div id="toast-container" class="toast-container"></div>

<datalist id="time24-options">
<?php for ($h = 0; $h < 24; $h++): ?>
    <option value="<?= sprintf('%02d:00', $h) ?>">
    <option value="<?= sprintf('%02d:30', $h) ?>">
<?php endfor; ?>
</datalist>

<script src="/assets/js/app.js?v=12"></script>
</body>
</html>
