SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE IF NOT EXISTS app_users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(64) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(150) NOT NULL,
    role VARCHAR(32) NOT NULL DEFAULT 'viewer',
    allowed_server_id INT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    last_login_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS schedules (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    type VARCHAR(20) NOT NULL DEFAULT 'weekly',
    rules_json LONGTEXT NOT NULL,
    grace_late_minutes INT NOT NULL DEFAULT 5,
    grace_early_minutes INT NOT NULL DEFAULT 5,
    break_minutes INT NOT NULL DEFAULT 30,
    color VARCHAR(20) NOT NULL DEFAULT '#2563eb',
    description TEXT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stopnet_servers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    code VARCHAR(64) NOT NULL UNIQUE,
    host VARCHAR(150) NOT NULL,
    port INT NOT NULL DEFAULT 1433,
    instance_name VARCHAR(100) NULL,
    database_name VARCHAR(100) NOT NULL DEFAULT 'StopNet4',
    db_driver VARCHAR(32) NOT NULL DEFAULT 'auto',
    username VARCHAR(100) NOT NULL DEFAULT '',
    password_enc TEXT NOT NULL,
    default_schedule_id INT NULL,
    employees_query LONGTEXT NULL,
    events_query LONGTEXT NULL,
    entry_keywords TEXT NOT NULL,
    exit_keywords TEXT NOT NULL,
    sync_enabled TINYINT(1) NOT NULL DEFAULT 0,
    last_sync_at DATETIME NULL,
    last_sync_status VARCHAR(32) NULL,
    last_sync_message TEXT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    CONSTRAINT fk_srv_sched FOREIGN KEY (default_schedule_id) REFERENCES schedules(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS departments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    server_id INT NOT NULL,
    external_id VARCHAR(100) NOT NULL,
    name VARCHAR(200) NOT NULL,
    default_schedule_id INT NULL,
    branch_id INT NULL,
    UNIQUE KEY uq_dept_srv_ext (server_id, external_id),
    KEY idx_dept_branch (branch_id),
    CONSTRAINT fk_dept_srv FOREIGN KEY (server_id) REFERENCES stopnet_servers(id) ON DELETE CASCADE,
    CONSTRAINT fk_dept_sched FOREIGN KEY (default_schedule_id) REFERENCES schedules(id) ON DELETE SET NULL,
    CONSTRAINT fk_dept_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employees (
    id INT AUTO_INCREMENT PRIMARY KEY,
    server_id INT NOT NULL,
    external_id VARCHAR(100) NOT NULL,
    tab_number VARCHAR(64) NULL,
    full_name VARCHAR(200) NOT NULL,
    department_id INT NULL,
    department_name VARCHAR(200) NULL,
    branch_id INT NULL,
    position VARCHAR(200) NULL,
    card_number VARCHAR(64) NULL,
    schedule_id INT NULL,
    cycle_anchor_date DATE NULL,
    attendance_mode VARCHAR(20) NOT NULL DEFAULT 'schedule',
    custom_schedule_json TEXT NULL,
    is_tracked TINYINT(1) NOT NULL DEFAULT 1,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    is_demo TINYINT(1) NOT NULL DEFAULT 0,
    notes TEXT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_emp_srv_ext (server_id, external_id),
    KEY idx_employees_server (server_id),
    KEY idx_employees_dept (department_id),
    KEY idx_employees_branch (branch_id),
    KEY idx_employees_card (card_number),
    CONSTRAINT fk_emp_srv FOREIGN KEY (server_id) REFERENCES stopnet_servers(id) ON DELETE CASCADE,
    CONSTRAINT fk_emp_dept FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
    CONSTRAINT fk_emp_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL,
    CONSTRAINT fk_emp_sched FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_schedule_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id INT NOT NULL,
    schedule_id INT NOT NULL,
    cycle_anchor_date DATE NULL,
    effective_from DATE NOT NULL,
    effective_to DATE NULL,
    created_at DATETIME NOT NULL,
    KEY idx_sched_hist_emp (employee_id, effective_from),
    CONSTRAINT fk_hist_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    CONSTRAINT fk_hist_sched FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_day_overrides (
    id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id INT NOT NULL,
    work_date DATE NOT NULL,
    override_type VARCHAR(32) NOT NULL,
    custom_start VARCHAR(10) NULL,
    custom_end VARCHAR(10) NULL,
    custom_break_min INT NULL,
    overnight TINYINT(1) NOT NULL DEFAULT 0,
    manual_first_in VARCHAR(25) NULL,
    manual_last_out VARCHAR(25) NULL,
    comment TEXT NULL,
    created_by INT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_ovr_emp_date (employee_id, work_date),
    KEY idx_overrides_date (work_date),
    CONSTRAINT fk_ovr_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    CONSTRAINT fk_ovr_user FOREIGN KEY (created_by) REFERENCES app_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS holidays (
    id INT AUTO_INCREMENT PRIMARY KEY,
    holiday_date DATE NOT NULL UNIQUE,
    name VARCHAR(200) NOT NULL,
    is_working_day TINYINT(1) NOT NULL DEFAULT 0,
    shortened_minutes INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS raw_events (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    server_id INT NOT NULL,
    external_event_id VARCHAR(120) NOT NULL,
    employee_id INT NULL,
    external_employee_id VARCHAR(100) NULL,
    card_number VARCHAR(64) NULL,
    event_time DATETIME NOT NULL,
    direction VARCHAR(16) NOT NULL DEFAULT 'unknown',
    access_point VARCHAR(200) NULL,
    event_code VARCHAR(100) NULL,
    is_demo TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY uq_ev_srv_ext (server_id, external_event_id),
    KEY idx_raw_events_emp_time (employee_id, event_time),
    KEY idx_raw_events_time (event_time),
    CONSTRAINT fk_ev_srv FOREIGN KEY (server_id) REFERENCES stopnet_servers(id) ON DELETE CASCADE,
    CONSTRAINT fk_ev_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_settings (
    setting_key VARCHAR(100) PRIMARY KEY,
    setting_value LONGTEXT NOT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_note_addenda (
    id INT AUTO_INCREMENT PRIMARY KEY,
    note_id INT NOT NULL,
    comment TEXT NOT NULL,
    author_type VARCHAR(32) NOT NULL DEFAULT 'panel',
    author_name VARCHAR(150) NOT NULL,
    created_at DATETIME NOT NULL,
    KEY idx_addenda_note (note_id, created_at),
    CONSTRAINT fk_add_note FOREIGN KEY (note_id) REFERENCES employee_notes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    username VARCHAR(64) NOT NULL,
    action VARCHAR(64) NOT NULL,
    details TEXT NOT NULL,
    created_at DATETIME NOT NULL,
    KEY idx_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS canteen_overrides (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
