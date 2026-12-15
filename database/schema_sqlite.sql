PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS app_users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    full_name TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'viewer',
    allowed_server_id INTEGER NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    last_login_at TEXT NULL
);

CREATE TABLE IF NOT EXISTS schedules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    type TEXT NOT NULL DEFAULT 'weekly',
    rules_json TEXT NOT NULL,
    grace_late_minutes INTEGER NOT NULL DEFAULT 5,
    grace_early_minutes INTEGER NOT NULL DEFAULT 5,
    break_minutes INTEGER NOT NULL DEFAULT 30,
    color TEXT NOT NULL DEFAULT '#2563eb',
    description TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS stopnet_servers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    code TEXT NOT NULL UNIQUE,
    host TEXT NOT NULL,
    port INTEGER NOT NULL DEFAULT 1433,
    instance_name TEXT NULL,
    database_name TEXT NOT NULL DEFAULT 'StopNet4',
    db_driver TEXT NOT NULL DEFAULT 'auto',
    username TEXT NOT NULL DEFAULT '',
    password_enc TEXT NOT NULL DEFAULT '',
    default_schedule_id INTEGER NULL REFERENCES schedules(id) ON DELETE SET NULL,
    employees_query TEXT NULL,
    events_query TEXT NULL,
    entry_keywords TEXT NOT NULL DEFAULT 'вход,in,enter,приход,1',
    exit_keywords TEXT NOT NULL DEFAULT 'выход,out,exit,уход,2',
    sync_enabled INTEGER NOT NULL DEFAULT 0,
    last_sync_at TEXT NULL,
    last_sync_status TEXT NULL,
    last_sync_message TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS branches (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    server_id INTEGER NOT NULL REFERENCES stopnet_servers(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    color TEXT NOT NULL DEFAULT '#0d9488',
    default_schedule_id INTEGER NULL REFERENCES schedules(id) ON DELETE SET NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_branches_srv ON branches(server_id, sort_order, name);

CREATE TABLE IF NOT EXISTS server_access_points (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    server_id INTEGER NOT NULL REFERENCES stopnet_servers(id) ON DELETE CASCADE,
    point_name TEXT NOT NULL,
    display_label TEXT NULL,
    branch_id INTEGER NULL REFERENCES branches(id) ON DELETE SET NULL,
    is_kpp INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    UNIQUE(server_id, point_name)
);

CREATE INDEX IF NOT EXISTS idx_sap_branch ON server_access_points(branch_id);

CREATE TABLE IF NOT EXISTS departments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    server_id INTEGER NOT NULL REFERENCES stopnet_servers(id) ON DELETE CASCADE,
    external_id TEXT NOT NULL,
    name TEXT NOT NULL,
    default_schedule_id INTEGER NULL REFERENCES schedules(id) ON DELETE SET NULL,
    branch_id INTEGER NULL REFERENCES branches(id) ON DELETE SET NULL,
    UNIQUE(server_id, external_id)
);

CREATE TABLE IF NOT EXISTS employees (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    server_id INTEGER NOT NULL REFERENCES stopnet_servers(id) ON DELETE CASCADE,
    external_id TEXT NOT NULL,
    tab_number TEXT NULL,
    full_name TEXT NOT NULL,
    department_id INTEGER NULL REFERENCES departments(id) ON DELETE SET NULL,
    department_name TEXT NULL,
    branch_id INTEGER NULL REFERENCES branches(id) ON DELETE SET NULL,
    position TEXT NULL,
    card_number TEXT NULL,
    schedule_id INTEGER NULL REFERENCES schedules(id) ON DELETE SET NULL,
    cycle_anchor_date TEXT NULL,
    attendance_mode TEXT NOT NULL DEFAULT 'schedule',
    custom_schedule_json TEXT NULL,
    is_tracked INTEGER NOT NULL DEFAULT 1,
    is_active INTEGER NOT NULL DEFAULT 1,
    is_demo INTEGER NOT NULL DEFAULT 0,
    notes TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE(server_id, external_id)
);

CREATE INDEX IF NOT EXISTS idx_employees_server ON employees(server_id);
CREATE INDEX IF NOT EXISTS idx_employees_dept ON employees(department_id);
CREATE INDEX IF NOT EXISTS idx_employees_branch ON employees(branch_id);
CREATE INDEX IF NOT EXISTS idx_employees_card ON employees(card_number);

CREATE TABLE IF NOT EXISTS employee_schedule_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    employee_id INTEGER NOT NULL REFERENCES employees(id) ON DELETE CASCADE,
    schedule_id INTEGER NOT NULL REFERENCES schedules(id) ON DELETE CASCADE,
    cycle_anchor_date TEXT NULL,
    effective_from TEXT NOT NULL,
    effective_to TEXT NULL,
    created_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_sched_hist_emp ON employee_schedule_history(employee_id, effective_from);

CREATE TABLE IF NOT EXISTS employee_day_overrides (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    employee_id INTEGER NOT NULL REFERENCES employees(id) ON DELETE CASCADE,
    work_date TEXT NOT NULL,
    override_type TEXT NOT NULL,
    custom_start TEXT NULL,
    custom_end TEXT NULL,
    custom_break_min INTEGER NULL,
    overnight INTEGER NOT NULL DEFAULT 0,
    manual_first_in TEXT NULL,
    manual_last_out TEXT NULL,
    comment TEXT NULL,
    created_by INTEGER NULL REFERENCES app_users(id) ON DELETE SET NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE(employee_id, work_date)
);

CREATE INDEX IF NOT EXISTS idx_overrides_date ON employee_day_overrides(work_date);

CREATE TABLE IF NOT EXISTS holidays (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    holiday_date TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    is_working_day INTEGER NOT NULL DEFAULT 0,
    shortened_minutes INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS raw_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    server_id INTEGER NOT NULL REFERENCES stopnet_servers(id) ON DELETE CASCADE,
    external_event_id TEXT NOT NULL,
    employee_id INTEGER NULL REFERENCES employees(id) ON DELETE CASCADE,
    external_employee_id TEXT NULL,
    card_number TEXT NULL,
    event_time TEXT NOT NULL,
    direction TEXT NOT NULL DEFAULT 'unknown',
    access_point TEXT NULL,
    event_code TEXT NULL,
    is_demo INTEGER NOT NULL DEFAULT 0,
    UNIQUE(server_id, external_event_id)
);

CREATE INDEX IF NOT EXISTS idx_raw_events_emp_time ON raw_events(employee_id, event_time);
CREATE INDEX IF NOT EXISTS idx_raw_events_time ON raw_events(event_time);

CREATE TABLE IF NOT EXISTS app_settings (
    setting_key TEXT PRIMARY KEY,
    setting_value TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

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
);

CREATE INDEX IF NOT EXISTS idx_form_links_emp ON employee_form_links(employee_id, created_at);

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
);

CREATE INDEX IF NOT EXISTS idx_notes_emp_date ON employee_notes(employee_id, work_date);
CREATE INDEX IF NOT EXISTS idx_notes_status ON employee_notes(status, created_at);

CREATE TABLE IF NOT EXISTS employee_note_addenda (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    note_id INTEGER NOT NULL REFERENCES employee_notes(id) ON DELETE CASCADE,
    comment TEXT NOT NULL,
    author_type TEXT NOT NULL DEFAULT 'panel',
    author_name TEXT NOT NULL,
    created_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_addenda_note ON employee_note_addenda(note_id, created_at);

CREATE TABLE IF NOT EXISTS audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NULL,
    username TEXT NOT NULL,
    action TEXT NOT NULL,
    details TEXT NOT NULL,
    created_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_logs(created_at);

CREATE TABLE IF NOT EXISTS canteen_overrides (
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
);

CREATE INDEX IF NOT EXISTS idx_canteen_date_emp ON canteen_overrides(work_date, employee_id);
CREATE INDEX IF NOT EXISTS idx_canteen_server_date ON canteen_overrides(server_id, work_date);
