(() => {
    'use strict';

    const state = {
        user: null,
        csrf: '',
        view: 'dashboard',
        meta: { servers: [], departments: [], schedules: [], settings: {}, has_demo_data: false },
        filters: {
            date: new Date().toISOString().slice(0, 10),
            weekDate: new Date().toISOString().slice(0, 10),
            month: new Date().toISOString().slice(0, 7),
            serverId: localStorage.getItem('skud_ctx_server') || '',
            branchId: localStorage.getItem('skud_ctx_branch') || '',
            departmentId: '',
            search: '',
            statusFilter: 'all',
        },
        charts: {},
        selectedEmployeeIds: new Set(),
        profileEmployeeId: null,
        profileDays: 90,
        notesFilter: { status: 'all', category: 'all' },
        onsiteFilter: { date: new Date().toISOString().slice(0, 10), asOf: '', mode: 'inside', autoRefresh: false },
        onsiteTimer: null,
    };

    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

    function esc(s) {
        if (s === null || s === undefined) return '';
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function fmtHM(mins) {
        mins = Number(mins) || 0;
        if (mins <= 0) return '0ч';
        const h = Math.floor(mins / 60);
        const m = mins % 60;
        return m > 0 ? `${h}ч ${m}м` : `${h}ч`;
    }

    function calcLunchMins(start, end) {
        if (!start || !end || !/^\d{1,2}:\d{2}$/.test(start) || !/^\d{1,2}:\d{2}$/.test(end)) return null;
        const [sh, sm] = start.split(':').map(Number);
        const [eh, em] = end.split(':').map(Number);
        let diff = (eh * 60 + em) - (sh * 60 + sm);
        if (diff < 0) diff += 1440;
        return Math.max(0, Math.min(360, diff));
    }

    function normalizeTime24(v) {
        const s = String(v || '').trim();
        if (s === '') return '';
        const digits = s.replace(/[^0-9]/g, '');
        let h = 0;
        let m = 0;
        if (/^\d{1,2}:\d{1,2}$/.test(s)) {
            [h, m] = s.split(':').map(Number);
        } else if (digits.length === 4) {
            h = Number(digits.slice(0, 2));
            m = Number(digits.slice(2, 4));
        } else if (digits.length === 3) {
            h = Number(digits.slice(0, 1));
            m = Number(digits.slice(1, 3));
        } else if (digits.length >= 1 && digits.length <= 2) {
            h = Number(digits);
            m = 0;
        } else {
            return '';
        }
        if (h > 23) h = 23;
        if (m > 59) m = 59;
        return String(h).padStart(2, '0') + ':' + String(m).padStart(2, '0');
    }

    function time24Input(attrs, val, placeholder = '08:00') {
        return `<input type="text" inputmode="numeric" maxlength="5" list="time24-options" placeholder="${esc(placeholder)}" value="${esc(val || '')}" ${attrs}>`;
    }

    function toast(msg, type = 'ok') {
        const box = $('#toast-container');
        const el = document.createElement('div');
        el.className = `toast ${type}`;
        el.textContent = msg;
        box.appendChild(el);
        setTimeout(() => el.remove(), 4200);
    }

    async function api(url, opts = {}) {
        const headers = Object.assign({ 'Content-Type': 'application/json' }, opts.headers || {});
        if (state.csrf && opts.method && opts.method !== 'GET') {
            headers['X-CSRF-Token'] = state.csrf;
        }
        const res = await fetch(url, Object.assign({}, opts, { headers, credentials: 'same-origin' }));
        const data = await res.json().catch(() => ({}));
        if (res.status === 401 && !url.includes('/api/login')) {
            showLogin();
            throw new Error(data.error || 'Требуется авторизация');
        }
        if (!res.ok) {
            throw new Error(data.error || data.message || `Ошибка ${res.status}`);
        }
        return data;
    }

    function openModal(title, html) {
        $('#modal-title').textContent = title;
        $('#modal-body').innerHTML = html;
        $('#modal-backdrop').classList.remove('hidden');
    }

    function closeModal() {
        $('#modal-backdrop').classList.add('hidden');
        $('#modal-body').innerHTML = '';
    }

    function destroyCharts() {
        Object.values(state.charts).forEach((ch) => {
            try { ch.destroy(); } catch (_) {}
        });
        state.charts = {};
    }

    function canEdit() {
        return state.user && (state.user.role === 'admin' || state.user.role === 'manager');
    }

    function canKpp() {
        return state.user && (state.user.role === 'admin' || state.user.role === 'manager' || state.user.role === 'guard');
    }

    function isAdmin() {
        return state.user && state.user.role === 'admin';
    }

    function isSuperAdmin() {
        return isAdmin() && !state.user.allowed_server_id;
    }

    function isGuard() {
        return state.user && state.user.role === 'guard';
    }

    function isScopedUser() {
        return !!(state.user && state.user.allowed_server_id);
    }

    function syncWarningsHtml() {
        const w = (state.meta && state.meta.sync_warnings) ? state.meta.sync_warnings : [];
        if (!w.length) return '';
        return `<div class="alert alert-warning no-print"><strong>⚠️ Внимание (синхронизация STOP-Net):</strong><br>${w.map((x) => esc(x)).join('<br>')}</div>`;
    }

    async function runDbSyncAndReload(btn, reloadFn) {
        const orig = btn.textContent;
        btn.disabled = true;
        btn.textContent = 'Синхронизация...';
        try {
            const res = await api('/api/servers/sync-all', { method: 'POST', body: JSON.stringify({ days: 3 }) });
            const list = res.results || [];
            if (!list.length) {
                toast('Нет активных серверов STOP-Net с включённой синхронизацией (включите в разделе «Серверы STOP-Net»)', 'err');
            } else {
                const okCount = list.filter((x) => x.ok).length;
                toast(`БД обновлена (серверов: ${okCount}/${list.length})`);
            }
            await loadMeta();
            await reloadFn();
        } catch (err) {
            toast(err.message, 'err');
        } finally {
            btn.disabled = false;
            btn.textContent = orig;
        }
    }

    function showLogin() {
        if (state.onsiteTimer) { clearInterval(state.onsiteTimer); state.onsiteTimer = null; }
        $('#shell').classList.add('hidden');
        $('#login-screen').classList.remove('hidden');
    }

    function showShell() {
        $('#login-screen').classList.add('hidden');
        $('#shell').classList.remove('hidden');
        $('#user-name').textContent = state.user.full_name || state.user.username;
        const roleTxt = isGuard() ? 'КПП / Охрана' : (isSuperAdmin() ? 'Суперадмин' : (isAdmin() ? 'Админ предприятия' : state.user.role));
        const scopeTxt = state.user.allowed_server_name ? ` · ${state.user.allowed_server_name}` : ' · Все предприятия';
        $('#user-role').textContent = roleTxt + scopeTxt;
        $('#user-avatar').textContent = (state.user.full_name || state.user.username || 'A').charAt(0).toUpperCase();

        // Hide tabs that KPP / guard should not use
        const guardAllowed = new Set(['onsite', 'notes', 'dashboard', 'settings']);
        $$('.sidebar-nav .nav-item').forEach((a) => {
            const v = a.dataset.view;
            a.classList.toggle('hidden', isGuard() && !guardAllowed.has(v));
        });
        $$('.sidebar-nav .nav-sep').forEach((s) => s.classList.toggle('hidden', isGuard()));
    }

    async function loadMeta() {
        const qs = new URLSearchParams();
        if (state.filters.serverId) qs.set('server_id', state.filters.serverId);
        if (state.filters.branchId) qs.set('branch_id', state.filters.branchId);
        const meta = await api('/api/meta' + (qs.toString() ? `?${qs.toString()}` : ''));
        state.meta = meta;
        if (isScopedUser() && meta.servers && meta.servers.length) {
            state.filters.serverId = String(meta.servers[0].id);
        } else if (state.filters.serverId && !(meta.servers || []).some((s) => String(s.id) === String(state.filters.serverId))) {
            state.filters.serverId = '';
        }
        if (state.filters.branchId && !(meta.branches || []).some((b) => String(b.id) === String(state.filters.branchId) && (!state.filters.serverId || String(b.server_id) === String(state.filters.serverId)))) {
            state.filters.branchId = '';
        }
        if (meta.settings && meta.settings.company_name) {
            $('#brand-title').textContent = meta.settings.company_name;
            document.title = meta.settings.company_name;
        }
        const banner = $('#demo-banner');
        if (meta.has_demo_data) {
            banner.classList.remove('hidden');
        } else {
            banner.classList.add('hidden');
        }
        const badge = $('#nav-notes-badge');
        if (badge) {
            const cnt = Number(meta.pending_notes_count || 0);
            badge.textContent = String(cnt);
            badge.classList.toggle('hidden', cnt <= 0);
        }
        const onsiteBadge = $('#nav-onsite-badge');
        if (onsiteBadge) {
            const ocnt = Number(meta.onsite_now_count || 0);
            onsiteBadge.textContent = String(ocnt);
            onsiteBadge.classList.toggle('hidden', ocnt <= 0);
        }
        renderContextBar();
    }

    function setGlobalContext(serverId, branchId) {
        const srvChanged = String(state.filters.serverId) !== String(serverId || '');
        state.filters.serverId = isScopedUser() && state.meta.servers.length
            ? String(state.meta.servers[0].id)
            : String(serverId || '');
        if (srvChanged) {
            state.filters.departmentId = '';
            if (branchId === undefined) {
                state.filters.branchId = '';
            }
        }
        if (branchId !== undefined) {
            state.filters.branchId = String(branchId || '');
        }
        if (state.filters.branchId) {
            const br = (state.meta.branches || []).find((b) => String(b.id) === String(state.filters.branchId));
            if (br && (!state.filters.serverId || String(br.server_id) !== String(state.filters.serverId))) {
                state.filters.serverId = String(br.server_id);
            }
        }
        localStorage.setItem('skud_ctx_server', state.filters.serverId);
        localStorage.setItem('skud_ctx_branch', state.filters.branchId);
        renderContextBar();
    }

    function renderContextBar() {
        const srvSel = $('#ctx-server');
        const brSel = $('#ctx-branch');
        const kppPill = $('#ctx-kpp-pill');
        const onPill = $('#ctx-onsite-pill');
        const syncBtn = $('#ctx-sync-btn');
        if (!srvSel || !brSel) return;

        srvSel.innerHTML = serverOptionsHtml(state.filters.serverId);
        srvSel.disabled = isScopedUser();
        brSel.innerHTML = branchOptionsHtml(state.filters.branchId, state.filters.serverId);

        const aps = (state.meta.access_points || []).filter((ap) => {
            if (state.filters.serverId && String(ap.server_id) !== String(state.filters.serverId)) return false;
            if (state.filters.branchId && String(ap.branch_id || '') !== String(state.filters.branchId)) return false;
            return true;
        });
        const kppCnt = aps.filter((ap) => Number(ap.is_kpp)).length;
        if (kppPill) {
            kppPill.textContent = aps.length ? `🚪 КПП: ${kppCnt}/${aps.length}` : '🚪 КПП: не настроены';
        }
        if (onPill) {
            onPill.textContent = `🟢 На территории: ${Number(state.meta.onsite_now_count || 0)}`;
        }
        if (syncBtn) {
            syncBtn.classList.toggle('hidden', !canKpp());
        }
    }

    function serverOptionsHtml(selected) {
        if (isScopedUser()) {
            return state.meta.servers.map((s) => `<option value="${s.id}" selected>${esc(s.name)}</option>`).join('');
        }
        let html = `<option value="">Все предприятия (${state.meta.servers.length})</option>`;
        state.meta.servers.forEach((s) => {
            html += `<option value="${s.id}" ${String(selected) === String(s.id) ? 'selected' : ''}>${esc(s.name)}</option>`;
        });
        return html;
    }

    function branchOptionsHtml(selected, serverId, emptyLabel = 'Все филиалы / группы') {
        let html = `<option value="">${esc(emptyLabel)}</option>`;
        const list = (state.meta.branches || []).filter((b) => !serverId || String(b.server_id) === String(serverId));
        list.forEach((b) => {
            const label = !serverId && b.server_name ? `${b.name} (${b.server_name})` : b.name;
            html += `<option value="${b.id}" ${String(selected) === String(b.id) ? 'selected' : ''}>${esc(label)}</option>`;
        });
        return html;
    }

    function deptOptionsHtml(selected, serverId, branchId = '') {
        let html = `<option value="">Все подразделения</option>`;
        state.meta.departments
            .filter((d) => (!serverId || String(d.server_id) === String(serverId)) && (!branchId || !d.branch_id || String(d.branch_id) === String(branchId)))
            .forEach((d) => {
                html += `<option value="${d.id}" ${String(selected) === String(d.id) ? 'selected' : ''}>${esc(d.name)}</option>`;
            });
        return html;
    }

    function scheduleOptionsHtml(selected, allowEmptyLabel = null) {
        let html = allowEmptyLabel ? `<option value="">${esc(allowEmptyLabel)}</option>` : '';
        state.meta.schedules.forEach((sc) => {
            html += `<option value="${sc.id}" ${String(selected) === String(sc.id) ? 'selected' : ''}>${esc(sc.name)}</option>`;
        });
        return html;
    }

    async function switchView(view) {
        if (state.onsiteTimer) {
            clearInterval(state.onsiteTimer);
            state.onsiteTimer = null;
        }
        state.view = view;
        $$('.nav-item').forEach((a) => a.classList.toggle('active', a.dataset.view === view));
        destroyCharts();
        const container = $('#view-container');
        container.innerHTML = `<div class="card"><div class="card-body muted">Загрузка...</div></div>`;
        try {
            if (view === 'dashboard') await renderDashboard();
            else if (view === 'onsite') await renderOnsite();
            else if (view === 'weekly') await renderWeekly();
            else if (view === 'monthly') await renderMonthly();
            else if (view === 'notes') await renderNotes();
            else if (view === 'employee' && state.profileEmployeeId) await renderEmployeeProfile(state.profileEmployeeId);
            else if (view === 'employees') await renderEmployees();
            else if (view === 'schedules') await renderSchedules();
            else if (view === 'overrides') await renderOverrides();
            else if (view === 'servers') await renderServers();
            else if (view === 'settings') await renderSettings();
        } catch (err) {
            container.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
        }
    }

    function openEmployeeProfile(empId) {
        state.profileEmployeeId = Number(empId);
        location.hash = `employee/${state.profileEmployeeId}`;
        switchView('employee');
    }

    // ==================== 0.5. ON-SITE NOW & CANTEEN EXPORT ====================
    async function renderOnsite() {
        const f = state.filters;
        const of = state.onsiteFilter;
        if (localStorage.getItem('skud_auto30') === '1') {
            of.autoRefresh = true;
        }
        const qs = new URLSearchParams({
            date: of.date,
            as_of: of.asOf,
            mode: of.mode,
            server_id: f.serverId,
            branch_id: f.branchId,
            department_id: f.departmentId,
            search: f.search,
        });
        const data = await api(`/api/onsite?${qs.toString()}`);
        const k = data.kpi;
        const expBase = `/api/reports/export?type=onsite&date=${encodeURIComponent(of.date)}&as_of=${encodeURIComponent(of.asOf)}&mode=${encodeURIComponent(of.mode)}&server_id=${encodeURIComponent(f.serverId)}&branch_id=${encodeURIComponent(f.branchId)}&department_id=${encodeURIComponent(f.departmentId)}&search=${encodeURIComponent(f.search)}`;
        const nowTimeStr = new Date().toLocaleTimeString('ru-RU');

        let sumIn = 0;
        let sumCanteen = 0;
        let sumPass = 0;
        (data.by_department || []).forEach((d) => {
            sumIn += Number(d.inside_count || 0);
            sumCanteen += Number(d.canteen_count ?? d.inside_count ?? 0);
            sumPass += Number(d.passed_today_count || 0);
        });
        const hasBranches = (data.by_branch || []).some((b) => b.branch_id !== null) || (state.meta.branches || []).length > 0;
        const canteenOpen = localStorage.getItem('skud_canteen_open') === '1';

        $('#view-container').innerHTML = `
            <div class="page-head">
                <div>
                    <h2>На предприятии / Проходная (КПП)</h2>
                    <div class="page-sub">Кто прошёл турникет, кто опоздал или ушёл раньше на ${esc(k.date)} · срез: ${esc(k.as_of)} · обновлено в <span class="tnum">${esc(nowTimeStr)}</span></div>
                </div>
                <div class="flex gap-8 flex-wrap no-print">
                    ${canKpp() ? `<button class="btn btn-primary btn-sm" id="on-sync-db">🔄 Обновить БД STOP-Net</button>` : ''}
                    ${canKpp() ? `<button class="btn btn-outline btn-sm" id="on-add-canteen">➕ В столовую вручную</button>` : ''}
                    <a class="btn btn-success btn-sm" href="${expBase}&format=xlsx">⬇️ Excel (.xlsx) — Список и столовая</a>
                    <a class="btn btn-outline btn-sm" href="${expBase}&format=csv">⬇️ CSV</a>
                    <button class="btn btn-outline btn-sm" id="on-print">🖨️ Печать</button>
                </div>
            </div>

            ${syncWarningsHtml()}

            <div class="toolbar no-print">
                <div class="chips" id="on-mode-chips">
                    <button class="chip ${of.mode === 'inside' ? 'active' : ''}" data-mode="inside">🟢 Сейчас на территории (${k.inside_now})</button>
                    <button class="chip ${of.mode === 'canteen' ? 'active' : ''}" data-mode="canteen">🍽️ В столовую (${k.canteen_count ?? k.inside_now})</button>
                    <button class="chip ${of.mode === 'violations' ? 'active' : ''}" data-mode="violations">⚠️ Нарушения: опозд./уход (${k.violations_today || 0})</button>
                    <button class="chip ${of.mode === 'late_today' ? 'active' : ''}" data-mode="late_today">⏰ Опоздали (${k.late_today || 0})</button>
                    <button class="chip ${of.mode === 'early_leave' ? 'active' : ''}" data-mode="early_leave">🏃 Ушли раньше (${k.early_leave_today || 0})</button>
                    <button class="chip ${of.mode === 'passed_today' ? 'active' : ''}" data-mode="passed_today">📋 Все проходы (${k.passed_today_total})</button>
                    <button class="chip ${of.mode === 'exited' ? 'active' : ''}" data-mode="exited">🚪 Вышли (${k.exited_today})</button>
                </div>
            </div>

            <div class="toolbar no-print">
                <label class="small muted">Дата:</label>
                <input type="date" id="on-date" value="${esc(of.date)}">
                <label class="small muted" title="Например 10:00 — кто был на заводе на момент заказа обедов (24ч)">На время:</label>
                ${time24Input('id="on-asof" class="time24" style="width:76px;"', of.asOf, 'ЧЧ:ММ')}
                <select id="on-srv" class="hidden" ${isScopedUser() ? 'disabled' : ''}>${serverOptionsHtml(f.serverId)}</select>
                <select id="on-branch" class="hidden">${branchOptionsHtml(f.branchId, f.serverId)}</select>
                <select id="on-dept">${deptOptionsHtml(f.departmentId, f.serverId, f.branchId)}</select>
                <input type="text" id="on-search" placeholder="Поиск ФИО / таб. №..." value="${esc(f.search)}">
                <button class="btn btn-outline btn-sm" id="on-refresh">Обновить</button>
                <label class="small flex items-center gap-8" style="cursor:pointer;">
                    <input type="checkbox" id="on-auto" ${of.autoRefresh ? 'checked' : ''} style="width:auto;min-width:auto;"> Авто 30с
                </label>
            </div>

            <div class="kpi-grid">
                <div class="kpi-card green">
                    <div class="kpi-label">Сейчас на предприятии</div>
                    <div class="kpi-value">${k.inside_now}</div>
                    <div class="kpi-sub">Последний проход — Вход</div>
                </div>
                <div class="kpi-card amber">
                    <div class="kpi-label">Опоздали / Ушли раньше</div>
                    <div class="kpi-value">${k.violations_today || 0}</div>
                    <div class="kpi-sub">Опозд.: ${k.late_today || 0} · Ранний уход: ${k.early_leave_today || 0}</div>
                </div>
                <div class="kpi-card blue">
                    <div class="kpi-label">🍽️ Заказ в столовую</div>
                    <div class="kpi-value">${k.canteen_count ?? k.inside_now}</div>
                    <div class="kpi-sub">Только на территории + отмеченные вручную</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Вышли за КПП</div>
                    <div class="kpi-value">${k.exited_today}</div>
                    <div class="kpi-sub">На выезде: ${k.on_field_trip}</div>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <h3>Поимённый список (${data.rows.length} чел.)</h3>
                    <span class="small muted">Галочка 🍽️ — включить/исключить из столовой · клик по ФИО — профиль · клик по строке — проходы</span>
                </div>
                <div class="table-wrap">
                    <table class="table-compact">
                        <thead>
                            <tr>
                                <th class="no-print" style="width:42px;text-align:center;" title="Включить в заказ столовой">🍽️</th>
                                <th>№</th>
                                <th>ФИО / Должность</th>
                                <th>Подразделение</th>
                                <th>КПП</th>
                                <th>Вход</th>
                                <th>Посл. проход</th>
                                <th>План</th>
                                <th>На месте</th>
                                <th>Статус / Нарушения</th>
                                <th>Комментарий</th>
                                <th class="no-print"></th>
                            </tr>
                        </thead>
                        <tbody id="on-tbody">
                            ${data.rows.map((r, idx) => `
                                <tr class="${r.employee_id ? 'row-click' : ''}" data-emp="${r.employee_id || ''}" data-date="${esc(k.date)}">
                                    <td class="no-print" style="text-align:center;">
                                        ${r.employee_id
                                            ? `<input type="checkbox" class="on-canteen-chk" data-emp="${r.employee_id}" data-srv="${r.server_id || ''}" data-date="${esc(k.date)}" ${r.canteen_included ? 'checked' : ''} ${canKpp() ? '' : 'disabled'} style="width:auto;min-width:auto;cursor:pointer;" title="${r.canteen_included ? 'Включён в столовую (клик чтобы исключить)' : 'Вышел / не в столовой (клик чтобы включить)'}">`
                                            : `<span title="Гость / вне штата добавлен вручную">🍽️</span>`
                                        }
                                    </td>
                                    <td class="tnum muted">${idx + 1}</td>
                                    <td>
                                        ${r.employee_id
                                            ? `<a href="#employee/${r.employee_id}" class="emp-link" data-profile="${r.employee_id}">${esc(r.full_name)}</a>`
                                            : `<strong>${esc(r.full_name)}</strong>`
                                        }
                                        ${r.canteen_manual ? ` <span class="badge badge-late" title="Отметка столовой задана вручную">вручную</span>` : ''}
                                        <div class="small muted">${esc(r.position || '')}${r.tab_number ? ' · Таб. ' + esc(r.tab_number) : ''}</div>
                                    </td>
                                    <td>
                                        <div>${esc(r.department_name)}</div>
                                        ${r.branch_name ? `<div class="small muted">${esc(r.branch_name)}</div>` : ''}
                                    </td>
                                    <td class="small">${esc(r.access_point)}</td>
                                    <td class="tnum"><strong>${esc(r.first_in)}</strong>${r.from_night_shift ? ' <span class="small muted">(ноч.)</span>' : ''}</td>
                                    <td class="tnum">${esc(r.last_event_time)}${r.last_direction && r.last_direction !== 'none' ? ` <span class="small muted">(${r.last_direction === 'in' ? 'Вх' : (r.last_direction === 'out' ? 'Вых' : 'Пр')})</span>` : ''}</td>
                                    <td class="tnum small">${r.attendance_mode === 'free' ? '<span class="badge badge-free_visit">Свободный</span>' : (r.planned_start ? `${esc(r.planned_start)}–${esc(r.planned_end)}` : '—')}</td>
                                    <td class="tnum">${r.minutes_onsite > 0 ? fmtHM(r.minutes_onsite) : '—'}</td>
                                    <td>
                                        <span class="badge ${r.is_inside ? 'badge-on_time' : (r.on_lunch ? 'badge-late' : (r.is_manual_entry ? 'badge-late' : (r.has_field_trip ? 'badge-vacation' : 'badge-weekend')))}">${esc(r.status_label)}</span>
                                        ${r.late_minutes > 0 ? ` <span class="badge badge-late">+${r.late_minutes}м</span>` : ''}
                                        ${r.early_leave_minutes > 0 ? ` <span class="badge badge-early_leave">-${r.early_leave_minutes}м ух.</span>` : ''}
                                    </td>
                                    <td class="small">${esc(r.note_comment || '—')}</td>
                                    <td class="no-print" style="white-space:nowrap;">
                                        ${canKpp() && r.employee_id ? `<button type="button" class="btn btn-outline btn-sm on-tg-btn" data-emp="${r.employee_id}" data-name="${esc(r.full_name)}" data-date="${esc(k.date)}" data-cat="${r.late_minutes > 0 ? 'late_reason' : 'field_trip'}" title="Ссылка для Telegram">🔗</button>` : ''}
                                        ${canKpp() && r.is_manual_entry && r.canteen_override_id ? ` <button type="button" class="btn btn-outline btn-sm on-del-canteen" data-id="${r.canteen_override_id}" title="Удалить ручную запись из столовой">✕</button>` : ''}
                                    </td>
                                </tr>
                            `).join('') || `<tr><td colspan="12" class="muted">Нет сотрудников по выбранному фильтру</td></tr>`}
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card">
                <div class="card-header collapsible-head" id="on-canteen-toggle">
                    <h3>${canteenOpen ? '▾' : '▸'} 🍽️ Сводка для столовой и по подразделениям (${(data.by_department || []).length})</h3>
                    <span class="small muted">Внутри: <strong>${sumIn}</strong> · В столовую: <strong>${sumCanteen}</strong> · Прошли: <strong>${sumPass}</strong> · В Excel листы «Для столовой — итоги» и «Список в столовую»</span>
                </div>
                <div id="on-canteen-body" class="${canteenOpen ? '' : 'hidden'}">
                    ${hasBranches ? `
                    <div class="table-wrap" style="border-bottom:1px solid var(--border);">
                        <table class="table-compact">
                            <thead>
                                <tr><th>Предприятие</th><th>Филиал / группа</th><th>Сейчас на территории</th><th>В столовую</th><th>Прошли сегодня</th><th>Опоздали</th></tr>
                            </thead>
                            <tbody>
                                ${(data.by_branch || []).map((b) => `
                                    <tr>
                                        <td class="small muted">${esc(b.server_name)}</td>
                                        <td><strong>${esc(b.branch_name)}</strong></td>
                                        <td class="tnum">${b.inside_count} чел.</td>
                                        <td class="tnum"><strong>${b.canteen_count ?? b.inside_count} чел.</strong></td>
                                        <td class="tnum">${b.passed_today_count} чел.</td>
                                        <td class="tnum">${b.late_count > 0 ? `<span class="badge badge-late">${b.late_count}</span>` : '0'}</td>
                                    </tr>
                                `).join('') || `<tr><td colspan="6" class="muted">Нет данных</td></tr>`}
                            </tbody>
                        </table>
                    </div>` : ''}
                    <div class="table-wrap">
                        <table class="table-compact">
                            <thead>
                                <tr>
                                    <th>Подразделение</th>
                                    <th>Филиал / Сервер</th>
                                    <th>Сейчас внутри (чел.)</th>
                                    <th>В столовую (чел.)</th>
                                    <th>Всего прошли сегодня (чел.)</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${(data.by_department || []).map((d) => `
                                    <tr>
                                        <td><strong>${esc(d.department_name)}</strong></td>
                                        <td class="small muted">${d.branch_name ? `<strong>${esc(d.branch_name)}</strong> · ` : ''}${esc(d.server_name)}</td>
                                        <td class="tnum">${d.inside_count}</td>
                                        <td class="tnum"><strong>${d.canteen_count ?? d.inside_count}</strong></td>
                                        <td class="tnum">${d.passed_today_count}</td>
                                    </tr>
                                `).join('') || `<tr><td colspan="5" class="muted">Нет проходов через КПП за выбранный период</td></tr>`}
                                <tr style="background:#f8fafc;font-weight:700;">
                                    <td colspan="2">ВСЕГО ПО ПРЕДПРИЯТИЮ</td>
                                    <td class="tnum">${sumIn} чел.</td>
                                    <td class="tnum">${sumCanteen} чел.</td>
                                    <td class="tnum">${sumPass} чел.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        `;

        $$('#on-mode-chips .chip').forEach((ch) => ch.addEventListener('click', () => {
            state.onsiteFilter.mode = ch.dataset.mode;
            renderOnsite();
        }));
        $('#on-date').addEventListener('change', (e) => { state.onsiteFilter.date = e.target.value; renderOnsite(); });
        $('#on-asof').addEventListener('change', (e) => { state.onsiteFilter.asOf = e.target.value; renderOnsite(); });
        $('#on-srv').addEventListener('change', (e) => { setGlobalContext(e.target.value, ''); renderOnsite(); });
        $('#on-branch').addEventListener('change', (e) => { setGlobalContext(state.filters.serverId, e.target.value); renderOnsite(); });
        $('#on-dept').addEventListener('change', (e) => { state.filters.departmentId = e.target.value; renderOnsite(); });
        $('#on-search').addEventListener('change', (e) => { state.filters.search = e.target.value; renderOnsite(); });
        $('#on-refresh').addEventListener('click', () => { state.filters.search = $('#on-search').value; renderOnsite(); });
        $('#on-sync-db')?.addEventListener('click', (e) => runDbSyncAndReload(e.currentTarget, renderOnsite));
        $('#on-add-canteen')?.addEventListener('click', () => openManualCanteenModal(k.date));
        $('#on-print').addEventListener('click', () => window.print());
        $('#on-canteen-toggle')?.addEventListener('click', () => {
            const body = $('#on-canteen-body');
            const open = body.classList.contains('hidden');
            body.classList.toggle('hidden', !open);
            localStorage.setItem('skud_canteen_open', open ? '1' : '0');
            const h3 = $('#on-canteen-toggle h3');
            if (h3) h3.textContent = h3.textContent.replace(/^[▸▾]/, open ? '▾' : '▸');
        });

        $('#on-auto').addEventListener('change', (e) => {
            state.onsiteFilter.autoRefresh = e.target.checked;
            localStorage.setItem('skud_auto30', e.target.checked ? '1' : '0');
            if (state.onsiteTimer) { clearInterval(state.onsiteTimer); state.onsiteTimer = null; }
            if (state.onsiteFilter.autoRefresh) {
                state.onsiteTimer = setInterval(() => {
                    if (state.view === 'onsite') renderOnsite();
                }, 30000);
            }
        });
        if (of.autoRefresh) {
            state.onsiteTimer = setInterval(() => {
                if (state.view === 'onsite') renderOnsite();
            }, 30000);
        }

        $$('#on-tbody .on-canteen-chk').forEach((chk) => {
            chk.addEventListener('click', (ev) => ev.stopPropagation());
            chk.addEventListener('change', async () => {
                try {
                    await api('/api/canteen/toggle', {
                        method: 'POST',
                        body: JSON.stringify({
                            employee_id: Number(chk.dataset.emp),
                            server_id: chk.dataset.srv ? Number(chk.dataset.srv) : null,
                            work_date: chk.dataset.date,
                            include: chk.checked,
                        }),
                    });
                    renderOnsite();
                } catch (err) {
                    chk.checked = !chk.checked;
                    toast(err.message, 'error');
                }
            });
        });
        $$('#on-tbody .on-del-canteen').forEach((btn) => btn.addEventListener('click', async (ev) => {
            ev.stopPropagation();
            try {
                await api(`/api/canteen/manual/${Number(btn.dataset.id)}`, { method: 'DELETE' });
                toast('Удалено из списка столовой');
                renderOnsite();
            } catch (err) {
                toast(err.message, 'error');
            }
        }));
        $$('#on-tbody .emp-link').forEach((a) => a.addEventListener('click', (ev) => {
            ev.preventDefault();
            ev.stopPropagation();
            openEmployeeProfile(Number(a.dataset.profile));
        }));
        $$('#on-tbody .on-tg-btn').forEach((b) => b.addEventListener('click', (ev) => {
            ev.stopPropagation();
            openTelegramLinkModal(Number(b.dataset.emp), b.dataset.name, b.dataset.date, b.dataset.cat || 'field_trip');
        }));
        $$('#on-tbody tr.row-click').forEach((tr) => tr.addEventListener('click', () => {
            if (Number(tr.dataset.emp) > 0) {
                openEmployeeDayModal(Number(tr.dataset.emp), tr.dataset.date);
            }
        }));
    }

    async function openManualCanteenModal(workDate) {
        const f = state.filters;
        let employees = [];
        try {
            const qs = new URLSearchParams({ server_id: f.serverId || '', branch_id: f.branchId || '' });
            const res = await api(`/api/employees?${qs.toString()}`);
            employees = res.employees || [];
        } catch (_) {}

        const buildEmpOptions = (q = '') => {
            const ql = q.trim().toLowerCase();
            const list = ql
                ? employees.filter((e) => (`${e.full_name} ${e.department_name || ''} ${e.tab_number || ''}`).toLowerCase().includes(ql))
                : employees;
            return `<option value="">— Не выбирать (добавить гостя / вручную ниже) —</option>`
                + list.slice(0, 250).map((e) => `<option value="${e.id}">${esc(e.full_name)} (${esc(e.department_name || 'Без отдела')})</option>`).join('');
        };

        openModal(`🍽️ Добавить в столовую на ${esc(workDate)}`, `
            <div class="form-group">
                <label>Быстрый поиск сотрудника (если без пропуска КПП сегодня)</label>
                <input type="text" id="cm-emp-filter" placeholder="Начните вводить ФИО или отдел...">
            </div>
            <div class="form-group">
                <label>Сотрудник предприятия</label>
                <select id="cm-emp">${buildEmpOptions('')}</select>
            </div>
            <div class="small muted" style="margin:6px 0 10px;">Или укажите гостя / водителя / подрядчика вручную (если сотрудника нет в списке выше):</div>
            <div class="form-row">
                <div class="form-group">
                    <label>ФИО вручную</label>
                    <input type="text" id="cm-name" placeholder="Иванов И.И. (Водитель / Гость)">
                </div>
                <div class="form-group">
                    <label>Подразделение / Организация</label>
                    <input type="text" id="cm-dept" placeholder="Вне штата / Гости">
                </div>
            </div>
            <div class="form-group">
                <label>Комментарий</label>
                <input type="text" id="cm-comment" placeholder="Например: командировочный / ночная остаётся на обед">
            </div>
            <button class="btn btn-primary" id="cm-save">Добавить в столовую</button>
        `);

        $('#cm-emp-filter').addEventListener('input', (e) => {
            $('#cm-emp').innerHTML = buildEmpOptions(e.target.value);
        });
        $('#cm-save').addEventListener('click', async () => {
            const empId = $('#cm-emp').value;
            const manualName = $('#cm-name').value.trim();
            if (!empId && !manualName) {
                toast('Выберите сотрудника или укажите ФИО гостя', 'error');
                return;
            }
            try {
                await api('/api/canteen/manual', {
                    method: 'POST',
                    body: JSON.stringify({
                        work_date: workDate,
                        server_id: f.serverId ? Number(f.serverId) : null,
                        employee_id: empId ? Number(empId) : null,
                        manual_name: empId ? null : manualName,
                        manual_department: empId ? null : ($('#cm-dept').value.trim() || 'Вне штата / Гости'),
                        comment: $('#cm-comment').value.trim(),
                    }),
                });
                closeModal();
                toast('Добавлено в список столовой');
                state.onsiteFilter.mode = 'canteen';
                renderOnsite();
            } catch (err) {
                toast(err.message, 'error');
            }
        });
    }

    // ==================== 1. DASHBOARD ====================
    async function renderDashboard() {
        const f = state.filters;
        const qs = new URLSearchParams({
            date: f.date,
            server_id: f.serverId,
            branch_id: f.branchId,
            department_id: f.departmentId,
        });
        const data = await api(`/api/dashboard?${qs.toString()}`);
        const k = data.kpi;
        const chartsCollapsed = localStorage.getItem('skud_dash_charts_collapsed') === '1';
        const exportDailyUrl = `/api/reports/export?type=daily&date=${encodeURIComponent(f.date)}&server_id=${encodeURIComponent(f.serverId)}&branch_id=${encodeURIComponent(f.branchId)}&department_id=${encodeURIComponent(f.departmentId)}`;

        const vc = $('#view-container');
        vc.innerHTML = `
            <div class="page-head">
                <div>
                    <h2>Дашборд посещаемости</h2>
                    <div class="page-sub">Оперативная картина приходов, опозданий и графиков на ${esc(f.date)}</div>
                </div>
                <div class="flex gap-8 flex-wrap">
                    <button type="button" class="btn btn-outline btn-sm" id="dash-toggle-charts">${chartsCollapsed ? '📊 Показать графики' : '📉 Свернуть графики'}</button>
                    <a class="btn btn-outline btn-sm" href="${exportDailyUrl}&format=xlsx">⬇️ Excel (.xlsx)</a>
                    <a class="btn btn-outline btn-sm" href="${exportDailyUrl}&format=csv">⬇️ CSV</a>
                    ${canKpp() ? `<button class="btn btn-primary btn-sm" id="dash-sync-btn">🔄 Обновить БД STOP-Net</button>` : ''}
                </div>
            </div>

            ${syncWarningsHtml()}

            <div class="toolbar">
                <label class="small muted">Дата:</label>
                <input type="date" id="f-date" value="${esc(f.date)}">
                <select id="f-srv" ${isScopedUser() ? 'disabled' : ''}>${serverOptionsHtml(f.serverId)}</select>
                <select id="f-branch">${branchOptionsHtml(f.branchId, f.serverId)}</select>
                <select id="f-dept">${deptOptionsHtml(f.departmentId, f.serverId, f.branchId)}</select>
                <input type="text" id="f-search" placeholder="Поиск по ФИО / отделу..." value="${esc(f.search)}">
                <button class="btn btn-outline btn-sm" id="dash-refresh">Обновить</button>
                <label class="small flex items-center gap-8" style="cursor:pointer;">
                    <input type="checkbox" id="dash-auto" ${localStorage.getItem('skud_auto30') === '1' ? 'checked' : ''} style="width:auto;min-width:auto;"> Авто 30с
                </label>
            </div>

            <div class="kpi-grid">
                <div class="kpi-card">
                    <div class="kpi-label">По графику сегодня</div>
                    <div class="kpi-value">${k.scheduled_today}</div>
                    <div class="kpi-sub">Всего сотрудников: ${k.total_employees}</div>
                </div>
                <div class="kpi-card green">
                    <div class="kpi-label">Вовремя / На месте</div>
                    <div class="kpi-value">${k.on_time + k.working_now}</div>
                    <div class="kpi-sub">Сейчас на работе: ${k.working_now}</div>
                </div>
                <div class="kpi-card amber">
                    <div class="kpi-label">Опоздали</div>
                    <div class="kpi-value">${k.late}</div>
                    <div class="kpi-sub">Суммарно: ${k.total_late_minutes} мин.</div>
                </div>
                <div class="kpi-card amber">
                    <div class="kpi-label">Ранний уход</div>
                    <div class="kpi-value">${k.early_leave}</div>
                    <div class="kpi-sub">Ушли раньше графика</div>
                </div>
                <div class="kpi-card red">
                    <div class="kpi-label">Отсутствуют</div>
                    <div class="kpi-value">${k.absent}</div>
                    <div class="kpi-sub">Нет прохода по графику</div>
                </div>
                <div class="kpi-card blue">
                    <div class="kpi-label">Отпуск / Больничный</div>
                    <div class="kpi-value">${k.leaves}</div>
                    <div class="kpi-sub">Выходной по графику: ${k.weekend}</div>
                </div>
            </div>

            <div class="charts-grid ${chartsCollapsed ? 'hidden' : ''}" id="dash-charts-grid">
                <div class="card chart-col-8">
                    <div class="card-header"><h3>Динамика посещаемости и опозданий за 14 дней</h3></div>
                    <div class="card-body"><div class="chart-wrap"><canvas id="ch-trend"></canvas></div></div>
                </div>
                <div class="card chart-col-4">
                    <div class="card-header"><h3>Структура за день</h3></div>
                    <div class="card-body"><div class="chart-wrap"><canvas id="ch-donut"></canvas></div></div>
                </div>
                <div class="card chart-col-6">
                    <div class="card-header"><h3>Топ-10 по опозданиям (за 30 дней, мин.)</h3></div>
                    <div class="card-body"><div class="chart-wrap"><canvas id="ch-toplate"></canvas></div></div>
                </div>
                <div class="card chart-col-6">
                    <div class="card-header"><h3>Подразделения за выбранный день</h3></div>
                    <div class="card-body"><div class="chart-wrap"><canvas id="ch-depts"></canvas></div></div>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <h3>Детализация по сотрудникам (${data.rows.length})</h3>
                    <div class="chips" id="dash-chips">
                        <button class="chip ${f.statusFilter === 'all' ? 'active' : ''}" data-st="all">Все</button>
                        <button class="chip ${f.statusFilter === 'violations' ? 'active' : ''}" data-st="violations">⚠️ Нарушения</button>
                        <button class="chip ${f.statusFilter === 'late' ? 'active' : ''}" data-st="late">Опоздали</button>
                        <button class="chip ${f.statusFilter === 'early_leave' ? 'active' : ''}" data-st="early_leave">Ушли раньше</button>
                        <button class="chip ${f.statusFilter === 'absent' ? 'active' : ''}" data-st="absent">Отсутствуют</button>
                        <button class="chip ${f.statusFilter === 'ok' ? 'active' : ''}" data-st="ok">Вовремя / На месте</button>
                        <button class="chip ${f.statusFilter === 'free' ? 'active' : ''}" data-st="free">Индив. / Свободный</button>
                        <button class="chip ${f.statusFilter === 'missing_exit' ? 'active' : ''}" data-st="missing_exit">Забыли выход</button>
                        <button class="chip ${f.statusFilter === 'leave' ? 'active' : ''}" data-st="leave">Отпуск / Больн.</button>
                    </div>
                </div>
                <div class="table-wrap">
                    <table class="table-compact">
                        <thead>
                            <tr>
                                <th>Сотрудник</th>
                                <th>Подразделение / Сервер</th>
                                <th>График</th>
                                <th>План</th>
                                <th>Приход</th>
                                <th>Уход</th>
                                <th>Опоздание</th>
                                <th>Отработано</th>
                                <th>Статус</th>
                            </tr>
                        </thead>
                        <tbody id="dash-tbody"></tbody>
                    </table>
                </div>
            </div>
        `;

        const renderTable = () => {
            const q = state.filters.search.trim().toLowerCase();
            const sf = state.filters.statusFilter;
            const filtered = data.rows.filter((r) => {
                if (q) {
                    const hay = `${r.full_name} ${r.tab_number} ${r.department_name} ${r.position}`.toLowerCase();
                    if (!hay.includes(q)) return false;
                }
                if (sf === 'violations') return r.late_minutes > 0 || r.early_leave_minutes > 0;
                if (sf === 'late') return r.late_minutes > 0 || r.status === 'late_and_early';
                if (sf === 'early_leave') return r.early_leave_minutes > 0 || r.status === 'early_leave' || r.status === 'late_and_early';
                if (sf === 'free') return r.attendance_mode === 'free' || r.attendance_mode === 'custom' || r.status === 'free_visit' || r.status === 'free_off';
                if (sf === 'absent') return r.status === 'absent';
                if (sf === 'ok') return r.status === 'on_time' || r.status === 'working_now' || r.status === 'free_visit';
                if (sf === 'missing_exit') return r.missing_exit === true;
                if (sf === 'leave') return ['vacation', 'sick', 'business_trip', 'day_off'].includes(r.status);
                return true;
            });

            const tbody = $('#dash-tbody');
            if (!filtered.length) {
                tbody.innerHTML = `<tr><td colspan="9" class="muted">Нет записей по выбранным фильтрам</td></tr>`;
                return;
            }
            tbody.innerHTML = filtered.map((r) => {
                const firstNote = (r.notes && r.notes.length) ? r.notes[0] : null;
                const noteHint = firstNote ? `<div class="note-preview" title="${esc(firstNote.comment)}">💬 ${esc(firstNote.comment)}</div>` : '';
                return `
                <tr class="row-click" data-emp="${r.employee_id}" data-date="${esc(r.date)}">
                    <td>
                        <a href="#employee/${r.employee_id}" class="emp-link" data-profile="${r.employee_id}">${esc(r.full_name)}</a>
                        <div class="small muted">${esc(r.position || '')} ${r.tab_number ? '· Таб. ' + esc(r.tab_number) : ''}</div>
                        ${noteHint}
                    </td>
                    <td>
                        <div>${esc(r.department_name)}</div>
                        <div class="small muted">${r.branch_name ? `<strong>${esc(r.branch_name)}</strong> · ` : ''}${esc(r.server_name)}</div>
                    </td>
                    <td><span class="small">${esc(r.schedule_name)}</span></td>
                    <td class="tnum">${r.planned_start ? `${esc(r.planned_start)}–${esc(r.planned_end)}${r.overnight ? ' (+1д)' : ''}${r.break_start && r.break_end ? `<div class="small muted">обед ${esc(r.break_start)}–${esc(r.break_end)}</div>` : ''}` : '—'}</td>
                    <td class="tnum"><strong>${r.first_in ? esc(r.first_in) : '—'}</strong></td>
                    <td class="tnum">${r.last_out ? esc(r.last_out) : (r.missing_exit ? '<span class="muted small">нет выхода</span>' : '—')}</td>
                    <td class="tnum">${r.late_minutes > 0 ? `<span class="badge badge-late">+${r.late_minutes} мин</span>` : '—'}</td>
                    <td class="tnum">${r.worked_minutes > 0 ? fmtHM(r.worked_minutes) : '—'}</td>
                    <td>
                        <div class="flex items-center gap-8">
                            <span class="badge badge-${esc(r.status)}">${esc(r.status_label)}</span>
                            ${canKpp() ? `<button type="button" class="btn btn-outline btn-sm row-tg-btn" data-emp="${r.employee_id}" data-name="${esc(r.full_name)}" data-date="${esc(r.date)}" data-cat="${r.late_minutes > 0 ? 'late_reason' : (r.status === 'absent' ? 'absence_reason' : 'field_trip')}" title="Сформировать ссылку для Telegram">🔗</button>` : ''}
                        </div>
                    </td>
                </tr>
            `;
            }).join('');

            $$('#dash-tbody .emp-link').forEach((a) => {
                a.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    openEmployeeProfile(Number(a.dataset.profile));
                });
            });
            $$('#dash-tbody .row-tg-btn').forEach((btn) => {
                btn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    openTelegramLinkModal(Number(btn.dataset.emp), btn.dataset.name, btn.dataset.date, btn.dataset.cat);
                });
            });
            $$('#dash-tbody tr.row-click').forEach((tr) => {
                tr.addEventListener('click', () => openEmployeeDayModal(Number(tr.dataset.emp), tr.dataset.date));
            });
        };

        renderTable();

        // Bind filters
        $('#f-date').addEventListener('change', (e) => { state.filters.date = e.target.value; renderDashboard(); });
        $('#f-srv').addEventListener('change', (e) => { setGlobalContext(e.target.value, ''); renderDashboard(); });
        $('#f-branch').addEventListener('change', (e) => { setGlobalContext(state.filters.serverId, e.target.value); renderDashboard(); });
        $('#f-dept').addEventListener('change', (e) => { state.filters.departmentId = e.target.value; renderDashboard(); });
        $('#f-search').addEventListener('input', (e) => { state.filters.search = e.target.value; renderTable(); });
        $('#dash-refresh').addEventListener('click', () => renderDashboard());
        $('#dash-toggle-charts')?.addEventListener('click', () => {
            const next = localStorage.getItem('skud_dash_charts_collapsed') !== '1';
            localStorage.setItem('skud_dash_charts_collapsed', next ? '1' : '0');
            $('#dash-charts-grid')?.classList.toggle('hidden', next);
            $('#dash-toggle-charts').textContent = next ? '📊 Показать графики' : '📉 Свернуть графики';
        });
        $$('#dash-chips .chip').forEach((ch) => {
            ch.addEventListener('click', () => {
                state.filters.statusFilter = ch.dataset.st;
                $$('#dash-chips .chip').forEach((x) => x.classList.toggle('active', x === ch));
                renderTable();
            });
        });

        const syncBtn = $('#dash-sync-btn');
        if (syncBtn) {
            syncBtn.addEventListener('click', () => runDbSyncAndReload(syncBtn, renderDashboard));
        }
        $('#dash-auto')?.addEventListener('change', (e) => {
            localStorage.setItem('skud_auto30', e.target.checked ? '1' : '0');
            if (state.onsiteTimer) { clearInterval(state.onsiteTimer); state.onsiteTimer = null; }
            if (e.target.checked) {
                state.onsiteTimer = setInterval(() => { if (state.view === 'dashboard') renderDashboard(); }, 30000);
            }
        });
        if (localStorage.getItem('skud_auto30') === '1') {
            state.onsiteTimer = setInterval(() => { if (state.view === 'dashboard') renderDashboard(); }, 30000);
        }

        // Charts
        if (window.Chart) {
            state.charts.trend = new Chart($('#ch-trend'), {
                type: 'bar',
                data: {
                    labels: data.trend.map((t) => t.label),
                    datasets: [
                        { label: 'Вовремя', data: data.trend.map((t) => t.on_time), backgroundColor: '#22c55e', stack: 'a' },
                        { label: 'Опоздали', data: data.trend.map((t) => t.late), backgroundColor: '#f59e0b', stack: 'a' },
                        { label: 'Отсутствуют', data: data.trend.map((t) => t.absent), backgroundColor: '#ef4444', stack: 'a' },
                    ],
                },
                options: { responsive: true, maintainAspectRatio: false, scales: { x: { stacked: true }, y: { stacked: true, beginAtZero: true } } },
            });

            state.charts.donut = new Chart($('#ch-donut'), {
                type: 'doughnut',
                data: {
                    labels: ['Вовремя / На месте', 'Опоздали', 'Отсутствуют', 'Отпуск / Больн.', 'Выходной'],
                    datasets: [{
                        data: [k.on_time + k.working_now, k.late, k.absent, k.leaves, k.weekend],
                        backgroundColor: ['#22c55e', '#f59e0b', '#ef4444', '#38bdf8', '#cbd5e1'],
                    }],
                },
                options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } },
            });

            state.charts.toplate = new Chart($('#ch-toplate'), {
                type: 'bar',
                data: {
                    labels: data.top_late.map((x) => x.full_name.split(' ').slice(0, 2).join(' ')),
                    datasets: [{
                        label: 'Минут опоздания (30 дн.)',
                        data: data.top_late.map((x) => x.late_minutes),
                        backgroundColor: '#f59e0b',
                    }],
                },
                options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } },
            });

            state.charts.depts = new Chart($('#ch-depts'), {
                type: 'bar',
                data: {
                    labels: data.departments_chart.map((d) => d.department),
                    datasets: [
                        { label: 'Вовремя', data: data.departments_chart.map((d) => d.on_time), backgroundColor: '#22c55e' },
                        { label: 'Опоздали', data: data.departments_chart.map((d) => d.late), backgroundColor: '#f59e0b' },
                        { label: 'Отсутствуют', data: data.departments_chart.map((d) => d.absent), backgroundColor: '#ef4444' },
                    ],
                },
                options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true } } },
            });
        }
    }

    async function openEmployeeDayModal(empId, date) {
        const res = await api(`/api/employee-day-passes?employee_id=${empId}&date=${encodeURIComponent(date)}`);
        const d = res.day;
        const ovr = res.override;

        const passesHtml = res.passes.length
            ? `<table><thead><tr><th>Время</th><th>Направление</th><th>Точка доступа</th><th>Тип</th></tr></thead><tbody>`
              + res.passes.map((p) => `<tr><td class="tnum">${esc(p.event_time)}</td><td>${p.direction === 'in' ? 'Вход' : (p.direction === 'out' ? 'Выход' : 'Проход')}</td><td>${esc(p.display_point || p.access_point || '—')}${p.branch_name ? ` <span class="small muted">(${esc(p.branch_name)})</span>` : ''}</td><td>${p.is_kpp ? '<span class="badge badge-kpp">КПП</span>' : '<span class="badge badge-internal">Внутр. дверь (не в табеле)</span>'}</td></tr>`).join('')
              + `</tbody></table>`
            : `<p class="muted">Проходов по турникету за этот день не зафиксировано.</p>`;

        const editFormHtml = canEdit() ? `
            <hr style="border:none;border-top:1px solid var(--border);margin:16px 0;">
            <h4>Быстрая корректировка / Исключение на ${esc(date)}</h4>
            <form id="quick-ovr-form" class="mt-8">
                <div class="form-grid">
                    <div class="form-group">
                        <label>Тип</label>
                        <select id="q-ovr-type">
                            <option value="manual_attendance" ${ovr?.override_type === 'manual_attendance' ? 'selected' : ''}>Ручная отметка прихода/ухода</option>
                            <option value="excused_late" ${ovr?.override_type === 'excused_late' ? 'selected' : ''}>Уважительное опоздание (не считать)</option>
                            <option value="vacation" ${ovr?.override_type === 'vacation' ? 'selected' : ''}>Отпуск</option>
                            <option value="sick" ${ovr?.override_type === 'sick' ? 'selected' : ''}>Больничный</option>
                            <option value="business_trip" ${ovr?.override_type === 'business_trip' ? 'selected' : ''}>Командировка</option>
                            <option value="day_off" ${ovr?.override_type === 'day_off' ? 'selected' : ''}>Отгул / Выходной</option>
                            <option value="custom_shift" ${ovr?.override_type === 'custom_shift' ? 'selected' : ''}>Разовая смена на этот день</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Ручной приход (HH:MM)</label>
                        <input type="text" id="q-ovr-in" placeholder="08:00" value="${esc(ovr?.manual_first_in || '')}">
                    </div>
                    <div class="form-group">
                        <label>Ручной уход (HH:MM)</label>
                        <input type="text" id="q-ovr-out" placeholder="16:30" value="${esc(ovr?.manual_last_out || '')}">
                    </div>
                    <div class="form-group">
                        <label>Комментарий</label>
                        <input type="text" id="q-ovr-comment" placeholder="Забыл пропуск / Отпуск..." value="${esc(ovr?.comment || '')}">
                    </div>
                </div>
                <div class="flex gap-8">
                    <button type="submit" class="btn btn-primary btn-sm">Сохранить на ${esc(date)}</button>
                    ${ovr ? `<button type="button" class="btn btn-danger btn-sm" id="q-ovr-del">Удалить корректировку</button>` : ''}
                </div>
            </form>
        ` : '';

        const dayNotesHtml = (d.notes && d.notes.length)
            ? `<div class="mt-12"><h4>Комментарии и причины за этот день</h4>`
              + d.notes.map((n) => `<div class="note-card ${esc(n.status)}"><div class="flex justify-between"><strong>${esc(n.author_name)}</strong><span class="badge badge-${esc(n.status)}">${esc(n.status === 'approved' ? 'Подтверждено' : (n.status === 'rejected' ? 'Отклонено' : 'На проверке'))}</span></div><div class="small muted mt-8">${n.destination ? 'Куда: ' + esc(n.destination) + ' · ' : ''}${n.time_from ? esc(n.time_from) + '–' + esc(n.time_to || '?') : ''}</div><div class="mt-8">${esc(n.comment)}</div></div>`).join('')
              + `</div>`
            : '';

        openModal(`${d.full_name} — ${date}`, `
            <div class="flex justify-between flex-wrap gap-8 mb-12">
                <div>
                    <div class="muted small">${esc(d.department_name)} · ${esc(d.schedule_name)}</div>
                    <div class="mt-8">
                        План: <strong>${d.planned_start ? `${esc(d.planned_start)}–${esc(d.planned_end)}` : 'Выходной'}</strong>${d.break_start && d.break_end ? ` (обед ${esc(d.break_start)}–${esc(d.break_end)})` : ''} ·
                        Факт: <strong>${esc(d.first_in || '—')} – ${esc(d.last_out || '—')}</strong> ·
                        Отработано: <strong>${fmtHM(d.worked_minutes)}</strong>
                    </div>
                </div>
                <span class="badge badge-${esc(d.status)}">${esc(d.status_label)}</span>
            </div>
            <div class="flex gap-8 flex-wrap mb-12">
                <button type="button" class="btn btn-outline btn-sm" id="q-open-profile">👤 Вся история сотрудника</button>
                ${canKpp() ? `<button type="button" class="btn btn-tg btn-sm" id="q-tg-link">✈️ Ссылка в Telegram</button>` : ''}
                ${canKpp() ? `<button type="button" class="btn btn-outline btn-sm" id="q-add-note">✍️ Записать выезд / причину</button>` : ''}
            </div>
            <h4>Все проходы STOP-Net</h4>
            ${passesHtml}
            ${dayNotesHtml}
            ${editFormHtml}
        `);

        $('#q-open-profile')?.addEventListener('click', () => { closeModal(); openEmployeeProfile(empId); });
        $('#q-tg-link')?.addEventListener('click', () => openTelegramLinkModal(empId, d.full_name, date, d.late_minutes > 0 ? 'late_reason' : (d.status === 'absent' ? 'absence_reason' : 'field_trip')));
        $('#q-add-note')?.addEventListener('click', () => openAddNoteModal(empId, d.full_name, date));

        if (canEdit()) {
            $('#quick-ovr-form')?.addEventListener('submit', async (e) => {
                e.preventDefault();
                try {
                    await api('/api/overrides', {
                        method: 'POST',
                        body: JSON.stringify({
                            employee_id: empId,
                            date_from: date,
                            date_to: date,
                            override_type: $('#q-ovr-type').value,
                            manual_first_in: $('#q-ovr-in').value,
                            manual_last_out: $('#q-ovr-out').value,
                            comment: $('#q-ovr-comment').value,
                        }),
                    });
                    toast('Корректировка сохранена');
                    closeModal();
                    await switchView(state.view);
                } catch (err) {
                    toast(err.message, 'err');
                }
            });
            $('#q-ovr-del')?.addEventListener('click', async () => {
                try {
                    await api(`/api/overrides/${ovr.id}`, { method: 'DELETE' });
                    toast('Корректировка удалена');
                    closeModal();
                    await switchView(state.view);
                } catch (err) {
                    toast(err.message, 'err');
                }
            });
        }
    }

    // ==================== 2. WEEKLY REPORT ====================
    async function renderWeekly() {
        const f = state.filters;
        const qs = new URLSearchParams({
            week_date: f.weekDate,
            server_id: f.serverId,
            branch_id: f.branchId,
            department_id: f.departmentId,
            search: f.search,
        });
        const rep = await api(`/api/reports/weekly?${qs.toString()}`);
        const expBase = `/api/reports/export?type=weekly&week_date=${encodeURIComponent(f.weekDate)}&server_id=${encodeURIComponent(f.serverId)}&branch_id=${encodeURIComponent(f.branchId)}&department_id=${encodeURIComponent(f.departmentId)}&search=${encodeURIComponent(f.search)}`;
        const t = rep.totals;

        $('#view-container').innerHTML = `
            <div class="page-head">
                <div>
                    <h2>Отчёт за неделю (${esc(rep.start_date)} — ${esc(rep.end_date)})</h2>
                    <div class="page-sub">Фактические приходы/уходы, опоздания и отработанные часы по дням недели</div>
                </div>
                <div class="flex gap-8">
                    <a class="btn btn-success btn-sm" href="${expBase}&format=xlsx">⬇️ Экспорт Excel (.xlsx)</a>
                    <a class="btn btn-outline btn-sm" href="${expBase}&format=csv">⬇️ CSV</a>
                </div>
            </div>

            <div class="toolbar">
                <button class="btn btn-outline btn-sm" id="wk-prev">◀ Пред. неделя</button>
                <input type="date" id="wk-date" value="${esc(f.weekDate)}">
                <button class="btn btn-outline btn-sm" id="wk-next">След. неделя ▶</button>
                <select id="wk-srv" ${isScopedUser() ? 'disabled' : ''}>${serverOptionsHtml(f.serverId)}</select>
                <select id="wk-branch">${branchOptionsHtml(f.branchId, f.serverId)}</select>
                <select id="wk-dept">${deptOptionsHtml(f.departmentId, f.serverId, f.branchId)}</select>
                <input type="text" id="wk-search" placeholder="Поиск сотрудника..." value="${esc(f.search)}">
            </div>

            <div class="kpi-grid">
                <div class="kpi-card"><div class="kpi-label">Сотрудников</div><div class="kpi-value">${t.employees}</div></div>
                <div class="kpi-card green"><div class="kpi-label">Всего явок</div><div class="kpi-value">${t.attended} / ${t.workdays}</div></div>
                <div class="kpi-card amber"><div class="kpi-label">Опозданий за неделю</div><div class="kpi-value">${t.late_count}</div><div class="kpi-sub">${t.late_minutes} мин. суммарно</div></div>
                <div class="kpi-card red"><div class="kpi-label">Прогулов</div><div class="kpi-value">${t.absent_count}</div></div>
                <div class="kpi-card blue"><div class="kpi-label">Отработано / План</div><div class="kpi-value">${Math.round(t.worked_minutes / 60)}ч</div><div class="kpi-sub">План: ${Math.round(t.planned_minutes / 60)}ч</div></div>
            </div>

            <div class="card">
                <div class="table-wrap">
                    <table class="matrix-table">
                        <thead>
                            <tr>
                                <th class="sticky-col">Сотрудник</th>
                                ${rep.dates.map((d) => `<th>${esc(d.dow)}<br>${esc(d.short)}</th>`).join('')}
                                <th>Явок</th>
                                <th>Опозд.</th>
                                <th>Прогул</th>
                                <th>План ч</th>
                                <th>Факт ч</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${rep.rows.map((r) => `
                                <tr>
                                    <td class="sticky-col">
                                        <a href="#employee/${r.employee_id}" class="emp-link" data-profile="${r.employee_id}">${esc(r.full_name)}</a>
                                        <div class="small muted">${esc(r.department_name)}</div>
                                    </td>
                                    ${rep.dates.map((d) => {
                                        const c = r.days[d.date];
                                        const txt = formatMatrixCell(c, false);
                                        return `<td><span class="cell-pill cell-${esc(c.status)}" data-emp="${r.employee_id}" data-date="${d.date}" title="${esc(c.status_label + (c.schedule_name ? ' · ' + c.schedule_name : ''))}">${esc(txt)}</span></td>`;
                                    }).join('')}
                                    <td class="tnum"><strong>${r.summary.attended}</strong>/${r.summary.workdays}</td>
                                    <td class="tnum">${r.summary.late_count > 0 ? `<span class="badge badge-late">${r.summary.late_count} (${r.summary.late_minutes}м)</span>` : '0'}</td>
                                    <td class="tnum">${r.summary.absent_count > 0 ? `<span class="badge badge-absent">${r.summary.absent_count}</span>` : '0'}</td>
                                    <td class="tnum">${(r.summary.planned_minutes / 60).toFixed(1)}</td>
                                    <td class="tnum"><strong>${(r.summary.worked_minutes / 60).toFixed(1)}</strong></td>
                                </tr>
                            `).join('') || `<tr><td colspan="13" class="muted">Нет данных</td></tr>`}
                        </tbody>
                    </table>
                </div>
            </div>
        `;

        const shiftWeek = (delta) => {
            const dt = new Date(state.filters.weekDate + 'T12:00:00');
            dt.setDate(dt.getDate() + delta);
            state.filters.weekDate = dt.toISOString().slice(0, 10);
            renderWeekly();
        };
        $('#wk-prev').addEventListener('click', () => shiftWeek(-7));
        $('#wk-next').addEventListener('click', () => shiftWeek(7));
        $('#wk-date').addEventListener('change', (e) => { state.filters.weekDate = e.target.value; renderWeekly(); });
        $('#wk-srv').addEventListener('change', (e) => { setGlobalContext(e.target.value, ''); renderWeekly(); });
        $('#wk-branch').addEventListener('change', (e) => { setGlobalContext(state.filters.serverId, e.target.value); renderWeekly(); });
        $('#wk-dept').addEventListener('change', (e) => { state.filters.departmentId = e.target.value; renderWeekly(); });
        $('#wk-search').addEventListener('change', (e) => { state.filters.search = e.target.value; renderWeekly(); });
        $$('.cell-pill').forEach((p) => p.addEventListener('click', () => openEmployeeDayModal(Number(p.dataset.emp), p.dataset.date)));
        $$('#view-container .emp-link').forEach((a) => a.addEventListener('click', (e) => { e.preventDefault(); openEmployeeProfile(Number(a.dataset.profile)); }));
    }

    // ==================== 3. MONTHLY REPORT ====================
    async function renderMonthly() {
        const f = state.filters;
        const qs = new URLSearchParams({
            month: f.month,
            server_id: f.serverId,
            branch_id: f.branchId,
            department_id: f.departmentId,
            search: f.search,
        });
        const rep = await api(`/api/reports/monthly?${qs.toString()}`);
        const expBase = `/api/reports/export?type=monthly&month=${encodeURIComponent(f.month)}&server_id=${encodeURIComponent(f.serverId)}&branch_id=${encodeURIComponent(f.branchId)}&department_id=${encodeURIComponent(f.departmentId)}&search=${encodeURIComponent(f.search)}`;
        const t = rep.totals;
        const stdWorkdays = rep.dates.filter((d) => !d.is_weekend).length;
        const stdNormHours = stdWorkdays * 8;

        $('#view-container').innerHTML = `
            <div class="page-head">
                <div>
                    <h2>Месячный табель и отчёт (${esc(f.month)})</h2>
                    <div class="page-sub">В ячейках: отработанные часы за смену (зелёный — вовремя, жёлтый — опоздание/ранний уход), П прогул, О отпуск, Б больничный, К командировка, В выходной, ? нет выхода. Клик по ячейке — проходы и корректировка.</div>
                </div>
                <div class="flex gap-8">
                    <a class="btn btn-success btn-sm" href="${expBase}&format=xlsx">⬇️ Экспорт Excel (.xlsx)</a>
                    <a class="btn btn-outline btn-sm" href="${expBase}&format=csv">⬇️ CSV</a>
                </div>
            </div>

            <div class="toolbar">
                <input type="month" id="mo-month" value="${esc(f.month)}">
                <select id="mo-srv" ${isScopedUser() ? 'disabled' : ''}>${serverOptionsHtml(f.serverId)}</select>
                <select id="mo-branch">${branchOptionsHtml(f.branchId, f.serverId)}</select>
                <select id="mo-dept">${deptOptionsHtml(f.departmentId, f.serverId, f.branchId)}</select>
                <input type="text" id="mo-search" placeholder="Поиск сотрудника..." value="${esc(f.search)}">
                <button class="btn btn-outline btn-sm" id="mo-apply">Показать</button>
            </div>

            <div class="kpi-grid">
                <div class="kpi-card"><div class="kpi-label">Сотрудников</div><div class="kpi-value">${t.employees}</div></div>
                <div class="kpi-card green"><div class="kpi-label">Отработано дней</div><div class="kpi-value">${t.attended} / ${t.workdays}</div></div>
                <div class="kpi-card amber"><div class="kpi-label">Опозданий за месяц</div><div class="kpi-value">${t.late_count}</div><div class="kpi-sub">${t.late_minutes} мин.</div></div>
                <div class="kpi-card red"><div class="kpi-label">Прогулов</div><div class="kpi-value">${t.absent_count}</div></div>
                <div class="kpi-card blue"><div class="kpi-label">Часы (Факт / План)</div><div class="kpi-value">${Math.round(t.worked_minutes / 60)}ч</div><div class="kpi-sub">План: ${Math.round(t.planned_minutes / 60)}ч</div></div>
            </div>

            <div class="card">
                <div class="card-header"><h3>Опоздания и отсутствия по дням месяца</h3></div>
                <div class="card-body"><div class="chart-wrap" style="height:200px;"><canvas id="ch-month"></canvas></div></div>
            </div>

            <div class="card">
                <div class="card-header">
                    <div class="small muted">Норма месяца (5/2): <strong>${stdNormHours} ч</strong> (${stdWorkdays} раб. дн.) · Колонки «План ч» и «Всего ч» закреплены справа · Shift + колесо мыши для прокрутки</div>
                    <div class="flex gap-8">
                        <button type="button" class="btn btn-outline btn-sm" id="mo-scroll-left">◀ Начало (1–15)</button>
                        <button type="button" class="btn btn-outline btn-sm" id="mo-scroll-right">Конец (16–31) и Итоги ▶</button>
                    </div>
                </div>
                <div class="table-wrap matrix-wrap" id="mo-matrix-wrap">
                    <table class="matrix-table matrix-monthly">
                        <thead>
                            <tr>
                                <th class="sticky-col">Сотрудник</th>
                                ${rep.dates.map((d) => `<th style="${d.is_weekend ? 'background:#e2e8f0;' : ''}">${esc(d.day_num)}<br><span class="muted">${esc(d.dow)}</span></th>`).join('')}
                                <th>Явок</th>
                                <th>Опозд.</th>
                                <th>Прогул</th>
                                <th title="Разница между фактом и планом (Факт − План)">Разница ч</th>
                                <th class="sticky-right-prev" title="Плановое количество часов за месяц (по сменам 8 / 12 / 24 ч)">План ч</th>
                                <th class="sticky-right" title="Фактически отработано часов за месяц">Всего ч</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${rep.rows.map((r) => {
                                const planVal = Math.round((r.summary.planned_minutes / 60) * 10) / 10;
                                const planH = Number.isInteger(planVal) ? String(planVal) : planVal.toFixed(1);
                                const workH = (r.summary.worked_minutes / 60).toFixed(1);
                                const diffVal = Math.round(((r.summary.worked_minutes - r.summary.planned_minutes) / 60) * 10) / 10;
                                const diffText = diffVal > 0 ? `+${diffVal.toFixed(1)}` : diffVal.toFixed(1);
                                const diffHtml = diffVal > 0
                                    ? `<span class="badge badge-on_time">${diffText}</span>`
                                    : (diffVal < 0 ? `<span class="badge badge-absent">${diffText}</span>` : '<span class="muted">0.0</span>');
                                const totalTip = `Факт: ${workH} ч · План: ${planH} ч · Разница: ${diffText} ч`;
                                return `
                                <tr>
                                    <td class="sticky-col">
                                        <a href="#employee/${r.employee_id}" class="emp-link" data-profile="${r.employee_id}">${esc(r.full_name)}</a>
                                        <div class="small muted">${esc(r.department_name)}</div>
                                    </td>
                                    ${rep.dates.map((d) => {
                                        const c = r.days[d.date];
                                        const txt = formatMatrixCell(c, true);
                                        const tip = `${d.date} · ${c.status_label}${c.first_in ? ' (' + c.first_in + '–' + (c.last_out || '?') + ')' : ''}${c.worked_minutes > 0 ? ' · ' + fmtHM(c.worked_minutes) : ''}${c.late_minutes ? ' +' + c.late_minutes + 'м' : ''}${c.early_leave_minutes ? ' -' + c.early_leave_minutes + 'м ух.' : ''}`;
                                        return `<td><span class="cell-pill cell-${esc(c.status)}" data-emp="${r.employee_id}" data-date="${d.date}" title="${esc(tip)}">${esc(txt)}</span></td>`;
                                    }).join('')}
                                    <td class="tnum">${r.summary.attended}/${r.summary.workdays}</td>
                                    <td class="tnum">${r.summary.late_count > 0 ? `<span class="badge badge-late">${r.summary.late_count}</span>` : '0'}</td>
                                    <td class="tnum">${r.summary.absent_count > 0 ? `<span class="badge badge-absent">${r.summary.absent_count}</span>` : '0'}</td>
                                    <td class="tnum" title="${esc(totalTip)}">${diffHtml}</td>
                                    <td class="sticky-right-prev tnum muted" title="${esc(totalTip)}">${planH}</td>
                                    <td class="sticky-right tnum" title="${esc(totalTip)}"><strong>${workH}</strong></td>
                                </tr>
                            `;
                            }).join('') || `<tr><td colspan="${rep.dates.length + 7}" class="muted">Нет данных</td></tr>`}
                        </tbody>
                    </table>
                </div>
            </div>
        `;

        $('#mo-month').addEventListener('change', (e) => { state.filters.month = e.target.value; renderMonthly(); });
        $('#mo-srv').addEventListener('change', (e) => { setGlobalContext(e.target.value, ''); renderMonthly(); });
        $('#mo-branch').addEventListener('change', (e) => { setGlobalContext(state.filters.serverId, e.target.value); renderMonthly(); });
        $('#mo-dept').addEventListener('change', (e) => { state.filters.departmentId = e.target.value; renderMonthly(); });
        $('#mo-apply').addEventListener('click', () => { state.filters.search = $('#mo-search').value; renderMonthly(); });
        $('#mo-scroll-left')?.addEventListener('click', () => { $('#mo-matrix-wrap')?.scrollTo({ left: 0, behavior: 'smooth' }); });
        $('#mo-scroll-right')?.addEventListener('click', () => { const w = $('#mo-matrix-wrap'); if (w) w.scrollTo({ left: w.scrollWidth, behavior: 'smooth' }); });
        $$('.cell-pill').forEach((p) => p.addEventListener('click', () => openEmployeeDayModal(Number(p.dataset.emp), p.dataset.date)));
        $$('#view-container .emp-link').forEach((a) => a.addEventListener('click', (e) => { e.preventDefault(); openEmployeeProfile(Number(a.dataset.profile)); }));

        if (window.Chart) {
            state.charts.month = new Chart($('#ch-month'), {
                type: 'bar',
                data: {
                    labels: rep.daily_chart.map((d) => d.label),
                    datasets: [
                        { label: 'Опоздали (чел.)', data: rep.daily_chart.map((d) => d.late), backgroundColor: '#f59e0b' },
                        { label: 'Отсутствуют (чел.)', data: rep.daily_chart.map((d) => d.absent), backgroundColor: '#ef4444' },
                    ],
                },
                options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true } } },
            });
        }
    }

    function formatMatrixCell(c, compact) {
        if (c.status === 'weekend') return 'В';
        if (c.status === 'free_off') return '—';
        if (c.status === 'holiday') return 'ПР';
        if (c.status === 'vacation') return 'О';
        if (c.status === 'sick') return 'Б';
        if (c.status === 'business_trip') return 'К';
        if (c.status === 'day_off') return 'ОГ';
        if (c.status === 'absent') return compact ? 'П' : 'Прогул';
        if (c.status === 'scheduled') return '·';
        if (compact) {
            if (Number(c.worked_minutes) > 0) {
                const hrs = Math.round((Number(c.worked_minutes) / 60) * 10) / 10;
                return Number.isInteger(hrs) ? String(hrs) : hrs.toFixed(1);
            }
            if (c.status === 'working_now') return '●';
            if (c.missing_exit || c.first_in) return '?';
            if (c.status === 'free_visit') return 'И';
            return '✓';
        }
        const pair = `${c.first_in || '?'}–${c.last_out || '?'}`;
        return c.late_minutes > 0 ? `${pair} (+${c.late_minutes}м)` : pair;
    }

    // ==================== 4. EMPLOYEES & SCHEDULE ASSIGNMENT ====================
    async function renderEmployees() {
        const f = state.filters;
        const qs = new URLSearchParams({ server_id: f.serverId, branch_id: f.branchId, department_id: f.departmentId, search: f.search });
        const data = await api(`/api/employees?${qs.toString()}`);
        const employees = data.employees || [];
        state.selectedEmployeeIds.clear();

        $('#view-container').innerHTML = `
            <div class="page-head">
                <div>
                    <h2>Сотрудники и назначение графиков</h2>
                    <div class="page-sub">Локальная настройка графиков, смен и филиалов без записи в STOP-Net</div>
                </div>
            </div>

            <div class="toolbar">
                <select id="emp-srv" ${isScopedUser() ? 'disabled' : ''}>${serverOptionsHtml(f.serverId)}</select>
                <select id="emp-branch">${branchOptionsHtml(f.branchId, f.serverId)}</select>
                <select id="emp-dept">${deptOptionsHtml(f.departmentId, f.serverId, f.branchId)}</select>
                <input type="text" id="emp-search" placeholder="Поиск ФИО, таб. №, карты..." value="${esc(f.search)}">
                <button class="btn btn-outline btn-sm" id="emp-filter-btn">Найти</button>
            </div>

            ${canEdit() ? `
            <div class="toolbar" id="bulk-bar">
                <strong>Массовое назначение графика (<span id="bulk-cnt">0</span> выбрано):</strong>
                <select id="bulk-sched">${scheduleOptionsHtml('')}</select>
                <label class="small muted">Действует с:</label>
                <input type="date" id="bulk-from" value="${new Date().toISOString().slice(0, 10)}">
                <label class="small muted">Опорная дата смены (для 2/2):</label>
                <input type="date" id="bulk-anchor">
                <button class="btn btn-primary btn-sm" id="bulk-apply">Применить выбранным</button>
            </div>` : ''}

            <div class="card">
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                ${canEdit() ? `<th><input type="checkbox" id="emp-check-all"></th>` : ''}
                                <th>ФИО</th>
                                <th>Сервер / Подразделение</th>
                                <th>Карта / Таб.</th>
                                <th>Текущий график</th>
                                <th>Опорная дата</th>
                                <th>В отчётах</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            ${employees.map((e) => `
                                <tr>
                                    ${canEdit() ? `<td><input type="checkbox" class="emp-chk" value="${e.id}"></td>` : ''}
                                    <td>
                                        <a href="#employee/${e.id}" class="emp-link" data-profile="${e.id}">${esc(e.full_name)}</a>
                                        <div class="small muted">${esc(e.position || '')}</div>
                                    </td>
                                    <td>
                                        <div>${esc(e.department_name || '—')}</div>
                                        <div class="small muted">${e.branch_name ? `<strong>${esc(e.branch_name)}</strong> · ` : ''}${esc(e.server_name || '')}</div>
                                    </td>
                                    <td class="tnum small">${esc(e.card_number || '—')} / ${esc(e.tab_number || '—')}</td>
                                    <td>
                                        <span class="badge" style="background:${esc(e.schedule_color || '#2563eb')}18;color:${esc(e.schedule_color || '#2563eb')};">
                                            ${esc(e.schedule_name || 'По умолчанию')}
                                        </span>
                                        ${!e.schedule_id ? '<div class="small muted">(наследуется)</div>' : ''}
                                    </td>
                                    <td class="tnum small">${esc(e.cycle_anchor_date || '—')}</td>
                                    <td>${Number(e.is_tracked) ? '<span class="badge badge-on_time">Да</span>' : '<span class="badge badge-weekend">Скрыт</span>'}</td>
                                    <td><button class="btn btn-outline btn-sm emp-edit-btn" data-id="${e.id}">Настроить</button></td>
                                </tr>
                            `).join('') || `<tr><td colspan="8" class="muted">Сотрудники не найдены. Подключите STOP-Net или загрузите демо-данные в разделе «Серверы STOP-Net».</td></tr>`}
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h3>Графики и филиалы по умолчанию для подразделений</h3></div>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Предприятие</th><th>Подразделение</th><th>Филиал / группа</th><th>График по умолчанию</th><th></th></tr></thead>
                        <tbody>
                            ${state.meta.departments.filter((d) => !f.serverId || String(d.server_id) === String(f.serverId)).map((d) => `
                                <tr>
                                    <td class="small muted">${esc(d.server_name || '')}</td>
                                    <td><strong>${esc(d.name)}</strong></td>
                                    <td>
                                        <select class="dept-branch-sel" data-dept="${d.id}" ${canEdit() ? '' : 'disabled'}>
                                            ${branchOptionsHtml(d.branch_id || '', d.server_id, '— По КПП / не задан —')}
                                        </select>
                                    </td>
                                    <td>
                                        <select class="dept-sched-sel" data-dept="${d.id}" ${canEdit() ? '' : 'disabled'}>
                                            ${scheduleOptionsHtml(d.default_schedule_id, '— По умолчанию филиала/сервера —')}
                                        </select>
                                    </td>
                                    <td>${canEdit() ? `<button class="btn btn-outline btn-sm dept-sched-save" data-dept="${d.id}">Сохранить</button>` : ''}</td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
            </div>
        `;

        $('#emp-srv').addEventListener('change', (e) => { setGlobalContext(e.target.value, ''); renderEmployees(); });
        $('#emp-branch').addEventListener('change', (e) => { setGlobalContext(state.filters.serverId, e.target.value); renderEmployees(); });
        $('#emp-dept').addEventListener('change', (e) => { state.filters.departmentId = e.target.value; renderEmployees(); });
        $('#emp-filter-btn').addEventListener('click', () => { state.filters.search = $('#emp-search').value; renderEmployees(); });
        $$('#view-container .emp-link').forEach((a) => a.addEventListener('click', (e) => { e.preventDefault(); openEmployeeProfile(Number(a.dataset.profile)); }));

        const updateCount = () => { $('#bulk-cnt').textContent = state.selectedEmployeeIds.size; };
        $('#emp-check-all')?.addEventListener('change', (e) => {
            $$('.emp-chk').forEach((c) => {
                c.checked = e.target.checked;
                if (e.target.checked) state.selectedEmployeeIds.add(Number(c.value));
                else state.selectedEmployeeIds.delete(Number(c.value));
            });
            updateCount();
        });
        $$('.emp-chk').forEach((c) => c.addEventListener('change', () => {
            if (c.checked) state.selectedEmployeeIds.add(Number(c.value));
            else state.selectedEmployeeIds.delete(Number(c.value));
            updateCount();
        }));

        $('#bulk-apply')?.addEventListener('click', async () => {
            if (!state.selectedEmployeeIds.size) return toast('Отметьте хотя бы одного сотрудника', 'err');
            try {
                await api('/api/employees/bulk-schedule', {
                    method: 'POST',
                    body: JSON.stringify({
                        employee_ids: Array.from(state.selectedEmployeeIds),
                        schedule_id: Number($('#bulk-sched').value),
                        effective_from: $('#bulk-from').value,
                        cycle_anchor_date: $('#bulk-anchor').value || null,
                    }),
                });
                toast('График обновлён для выбранных сотрудников');
                await renderEmployees();
            } catch (err) {
                toast(err.message, 'err');
            }
        });

        $$('.dept-sched-save').forEach((btn) => btn.addEventListener('click', async () => {
            const did = btn.dataset.dept;
            const sel = $(`.dept-sched-sel[data-dept="${did}"]`);
            const brSel = $(`.dept-branch-sel[data-dept="${did}"]`);
            try {
                await api(`/api/departments/${did}/schedule`, {
                    method: 'PUT',
                    body: JSON.stringify({
                        default_schedule_id: sel.value || null,
                        branch_id: brSel ? (brSel.value || null) : null,
                    }),
                });
                toast('Настройки отдела обновлены');
                await loadMeta();
                await renderEmployees();
            } catch (err) {
                toast(err.message, 'err');
            }
        }));

        $$('.emp-edit-btn').forEach((btn) => btn.addEventListener('click', async () => {
            const emp = employees.find((x) => Number(x.id) === Number(btn.dataset.id));
            if (!emp) return;
            const histRes = await api(`/api/employees/${emp.id}/history`);
            const histRows = (histRes.history || []).map((h) => `
                <tr>
                    <td class="tnum">${esc(h.effective_from)}</td>
                    <td class="tnum">${esc(h.effective_to || 'по наст. время')}</td>
                    <td>${esc(h.schedule_name)}</td>
                </tr>
            `).join('') || `<tr><td colspan="3" class="muted">История пуста</td></tr>`;

            openModal(`Сотрудник: ${emp.full_name}`, `
                <form id="emp-edit-form">
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Режим посещения</label>
                            <select id="ee-mode" ${canEdit() ? '' : 'disabled'}>
                                <option value="schedule" ${(emp.attendance_mode || 'schedule') === 'schedule' ? 'selected' : ''}>По общему графику / смене</option>
                                <option value="custom" ${emp.attendance_mode === 'custom' ? 'selected' : ''}>Индивидуальный график (в профиле)</option>
                                <option value="free" ${emp.attendance_mode === 'free' ? 'selected' : ''}>Свободное посещение (без опозданий)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Персональный график</label>
                            <select id="ee-sched" ${canEdit() ? '' : 'disabled'}>
                                ${scheduleOptionsHtml(emp.schedule_id || '', '— Наследовать от отдела/филиала/сервера —')}
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Филиал / группа (опц.)</label>
                            <select id="ee-branch" ${canEdit() ? '' : 'disabled'}>
                                ${branchOptionsHtml(emp.branch_id || '', emp.server_id, '— Наследовать от отдела / КПП —')}
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Зафиксировать в истории с даты (опционально)</label>
                            <input type="date" id="ee-from" value="${new Date().toISOString().slice(0, 10)}">
                        </div>
                        <div class="form-group">
                            <label>Опорная дата цикла (день 1 смены 2/2)</label>
                            <input type="date" id="ee-anchor" value="${esc(emp.cycle_anchor_date || '')}">
                        </div>
                        <div class="form-group">
                            <label>Учитывать в отчётах и опозданиях</label>
                            <select id="ee-tracked">
                                <option value="1" ${Number(emp.is_tracked) ? 'selected' : ''}>Да, учитывать</option>
                                <option value="0" ${!Number(emp.is_tracked) ? 'selected' : ''}>Нет (руководство / охрана / скрыт)</option>
                            </select>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Заметка</label>
                        <input type="text" id="ee-notes" value="${esc(emp.notes || '')}" placeholder="Комментарий по сотруднику...">
                    </div>
                    ${canEdit() ? `<div class="flex gap-8"><button type="submit" class="btn btn-primary">Сохранить</button><button type="button" class="btn btn-outline" id="ee-open-prof">⚙️ Расширенные настройки в профиле</button></div>` : ''}
                </form>
                <h4 class="mt-16">История смены графиков</h4>
                <table><thead><tr><th>С даты</th><th>По дату</th><th>График</th></tr></thead><tbody>${histRows}</tbody></table>
            `);

            $('#ee-open-prof')?.addEventListener('click', () => {
                closeModal();
                state.profileDefaultTab = 'settings';
                openEmployeeProfile(emp.id);
            });
            $('#emp-edit-form')?.addEventListener('submit', async (e) => {
                e.preventDefault();
                try {
                    await api(`/api/employees/${emp.id}`, {
                        method: 'PUT',
                        body: JSON.stringify({
                            attendance_mode: $('#ee-mode').value,
                            schedule_id: $('#ee-sched').value || null,
                            branch_id: $('#ee-branch').value || null,
                            effective_from: $('#ee-sched').value ? $('#ee-from').value : '',
                            cycle_anchor_date: $('#ee-anchor').value || null,
                            is_tracked: Number($('#ee-tracked').value),
                            notes: $('#ee-notes').value,
                        }),
                    });
                    toast('Настройки сотрудника сохранены');
                    closeModal();
                    await renderEmployees();
                } catch (err) {
                    toast(err.message, 'err');
                }
            });
        }));
    }

    // ==================== 5. SCHEDULES & HOLIDAYS ====================
    async function renderSchedules() {
        const [scRes, holRes] = await Promise.all([api('/api/schedules'), api('/api/holidays')]);
        const schedules = scRes.schedules || [];
        const holidays = holRes.holidays || [];

        $('#view-container').innerHTML = `
            <div class="page-head">
                <div>
                    <h2>Графики работы и смены</h2>
                    <div class="page-sub">Создавайте 5-дневные графики (8:00–16:30, 6:00–14:30), сменные циклы и автоопределение смен по КПП</div>
                </div>
                ${canEdit() ? `
                <div class="flex gap-8 flex-wrap">
                    <button class="btn btn-outline btn-sm" id="sc-apply-presets-btn">⚡ Автонастроить подразделения</button>
                    <button class="btn btn-primary btn-sm" id="sc-new-btn">+ Создать график</button>
                </div>` : ''}
            </div>

            <div class="cards-grid">
                ${schedules.map((sc) => `
                    <div class="card">
                        <div class="card-header">
                            <h3 style="color:${esc(sc.color)}">${esc(sc.name)}</h3>
                            <span class="badge badge-weekend">${sc.type === 'weekly' ? 'Недельный' : (sc.type === 'auto' ? 'Автоопределение' : 'Сменный цикл')}</span>
                        </div>
                        <div class="card-body">
                            <p class="small muted">${esc(sc.description || '')}</p>
                            <div class="small mb-12">
                                Допуск опоздания: <strong>${sc.grace_late_minutes} мин</strong> ·
                                Допуск раннего ухода: <strong>${sc.grace_early_minutes} мин</strong> ·
                                Обед: <strong>${sc.rules?.break_start && sc.rules?.break_end ? `${esc(sc.rules.break_start)}–${esc(sc.rules.break_end)} (${sc.break_minutes} мин)` : `${sc.break_minutes} мин`}</strong>
                            </div>
                            <div class="small" style="background:var(--surface-2);padding:10px;border-radius:7px;">
                                ${describeScheduleRules(sc)}
                            </div>
                            ${canEdit() ? `
                            <div class="flex gap-8 mt-12">
                                <button class="btn btn-outline btn-sm sc-edit" data-id="${sc.id}">Редактировать</button>
                                ${isAdmin() ? `<button class="btn btn-danger btn-sm sc-del" data-id="${sc.id}">Удалить</button>` : ''}
                            </div>` : ''}
                        </div>
                    </div>
                `).join('')}
            </div>

            <div class="card mt-16">
                <div class="card-header">
                    <h3>Праздничные и перенесённые рабочие дни</h3>
                    ${canEdit() ? `<button class="btn btn-outline btn-sm" id="hol-add-btn">+ Добавить день</button>` : ''}
                </div>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Дата</th><th>Название</th><th>Тип</th><th>Сокращение (мин)</th><th></th></tr></thead>
                        <tbody>
                            ${holidays.map((h) => `
                                <tr>
                                    <td class="tnum"><strong>${esc(h.holiday_date)}</strong></td>
                                    <td>${esc(h.name)}</td>
                                    <td>${Number(h.is_working_day) ? '<span class="badge badge-late">Рабочий день</span>' : '<span class="badge badge-vacation">Выходной праздник</span>'}</td>
                                    <td class="tnum">${h.shortened_minutes || 0}</td>
                                    <td>${canEdit() ? `<button class="btn btn-danger btn-sm hol-del" data-id="${h.id}">Удалить</button>` : ''}</td>
                                </tr>
                            `).join('') || `<tr><td colspan="5" class="muted">Праздничные дни ещё не добавлены</td></tr>`}
                        </tbody>
                    </table>
                </div>
            </div>
        `;

        $('#sc-new-btn')?.addEventListener('click', () => openScheduleModal(null));
        $('#sc-apply-presets-btn')?.addEventListener('click', () => {
            openModal('Автонастройка графиков по подразделениям', `
                <form id="sc-presets-form">
                    <p class="small">
                        Система создаст типовые графики предприятия (08:00–16:30, уборщики 06:00–14:30, суточный 24ч, смешанный 8ч/сутки, сменный 12ч, заводской цех, охрана/ПСО) и привяжет их к соответствующим подразделениям и должностям (начальник цеха, уборщик).
                    </p>
                    <label class="flex items-center gap-8 small mb-16" style="cursor:pointer;">
                        <input type="checkbox" id="presets-overwrite" style="width:auto;min-width:auto;">
                        <span>Перезаписать уже назначенные графики подразделений и должностей</span>
                    </label>
                    <div class="flex gap-8">
                        <button type="submit" class="btn btn-primary">Применить правила</button>
                        <button type="button" class="btn btn-outline" id="presets-cancel">Отмена</button>
                    </div>
                </form>
            `);
            $('#presets-cancel').addEventListener('click', closeModal);
            $('#sc-presets-form').addEventListener('submit', async (e) => {
                e.preventDefault();
                try {
                    const res = await api('/api/schedules/apply-presets', {
                        method: 'POST',
                        body: JSON.stringify({
                            overwrite: $('#presets-overwrite').checked,
                            server_id: state.filters.serverId || null,
                        }),
                    });
                    toast(`Применено: графиков +${res.schedules_created}, подразделений ${res.departments_updated}, должностей ${res.employees_updated}`);
                    closeModal();
                    await loadMeta();
                    await renderSchedules();
                } catch (err) { toast(err.message, 'err'); }
            });
        });
        $$('.sc-edit').forEach((b) => b.addEventListener('click', () => {
            const sc = schedules.find((x) => Number(x.id) === Number(b.dataset.id));
            if (sc) openScheduleModal(sc);
        }));
        $$('.sc-del').forEach((b) => b.addEventListener('click', async () => {
            if (!confirm('Удалить этот график?')) return;
            try {
                await api(`/api/schedules/${b.dataset.id}`, { method: 'DELETE' });
                toast('График удалён');
                await loadMeta();
                await renderSchedules();
            } catch (err) { toast(err.message, 'err'); }
        }));

        $('#hol-add-btn')?.addEventListener('click', () => {
            openModal('Добавить праздник / перенос рабочего дня', `
                <form id="hol-form">
                    <div class="form-group"><label>Дата</label><input type="date" id="hol-date" required></div>
                    <div class="form-group"><label>Название</label><input type="text" id="hol-name" placeholder="Например: День независимости / Перенос субботы" required></div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Статус дня</label>
                            <select id="hol-work">
                                <option value="0">Выходной (праздник)</option>
                                <option value="1">Рабочий день (перенос)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Сокращённый день (на сколько минут короче)</label>
                            <input type="number" id="hol-short" value="0" min="0" max="240">
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary">Сохранить</button>
                </form>
            `);
            $('#hol-form').addEventListener('submit', async (e) => {
                e.preventDefault();
                try {
                    await api('/api/holidays', {
                        method: 'POST',
                        body: JSON.stringify({
                            holiday_date: $('#hol-date').value,
                            name: $('#hol-name').value,
                            is_working_day: Number($('#hol-work').value),
                            shortened_minutes: Number($('#hol-short').value),
                        }),
                    });
                    toast('Сохранено');
                    closeModal();
                    await renderSchedules();
                } catch (err) { toast(err.message, 'err'); }
            });
        });

        $$('.hol-del').forEach((b) => b.addEventListener('click', async () => {
            try {
                await api(`/api/holidays/${b.dataset.id}`, { method: 'DELETE' });
                toast('Удалено');
                await renderSchedules();
            } catch (err) { toast(err.message, 'err'); }
        }));
    }

    function describeScheduleRules(sc) {
        const rules = sc.rules || {};
        const fmtBr = (obj) => {
            const bs = obj?.break_start || rules.break_start;
            const be = obj?.break_end || rules.break_end;
            return (bs && be) ? ` <span class="muted">(обед ${esc(bs)}–${esc(be)})</span>` : '';
        };
        if (sc.type === 'weekly') {
            const dn = { '1': 'Пн', '2': 'Вт', '3': 'Ср', '4': 'Чт', '5': 'Пт', '6': 'Сб', '7': 'Вс' };
            return Object.keys(dn).map((k) => {
                const r = rules.days?.[k];
                return r && r.work ? `<b>${dn[k]}</b>: ${esc(r.start)}–${esc(r.end)}${fmtBr(r)}` : `<span class="muted">${dn[k]}: вых</span>`;
            }).join(' · ');
        }
        if (sc.type === 'auto') {
            const shifts = rules.shifts || [];
            const offMap = {
                shift_off: 'Отсутствие = выходной смены',
                infer_from_history: '5/2 или сутки (по истории КПП)',
                weekday_required: 'Пн–Пт обязательны',
            };
            const listHtml = shifts.map((s) => {
                const tag = s.is_24h ? ' (24ч)' : (s.overnight ? ' (ночь)' : '');
                return `${esc(s.label || 'Смена')}: <b>${esc(s.start)}–${esc(s.end)}</b>${tag}${rules.free_passes ? '' : fmtBr(s)}`;
            }).join(' · ');
            const flags = [
                offMap[rules.off_day_behavior || 'shift_off'] || '',
                rules.free_passes ? 'Свободные проходы КПП (ПСО)' : '',
            ].filter(Boolean).join(' · ');
            return `${listHtml}${flags ? `<div class="muted mt-6">${esc(flags)}</div>` : ''}`;
        }
        const cyc = rules.cycle || [];
        return cyc.map((c, idx) => `${esc(c.label || ('День ' + (idx + 1)))}: ${c.work ? `<b>${esc(c.start)}–${esc(c.end)}</b>${c.overnight ? ' (ночь)' : ''}${fmtBr(c)}` : '<span class="muted">выходной</span>'}`).join(' · ');
    }

    function openScheduleModal(sc) {
        const isEdit = !!sc;
        const type = sc ? sc.type : 'weekly';
        const rootBStart = sc?.rules?.break_start || '12:00';
        const rootBEnd = sc?.rules?.break_end || (Number(sc?.break_minutes) === 60 ? '13:00' : '12:30');
        const weeklyDays = (sc && sc.type === 'weekly' && sc.rules?.days) ? sc.rules.days : {
            '1': { work: true, start: '08:00', end: '16:30', break_start: '12:00', break_end: '12:30', break: 30 },
            '2': { work: true, start: '08:00', end: '16:30', break_start: '12:00', break_end: '12:30', break: 30 },
            '3': { work: true, start: '08:00', end: '16:30', break_start: '12:00', break_end: '12:30', break: 30 },
            '4': { work: true, start: '08:00', end: '16:30', break_start: '12:00', break_end: '12:30', break: 30 },
            '5': { work: true, start: '08:00', end: '16:30', break_start: '12:00', break_end: '12:30', break: 30 },
            '6': { work: false },
            '7': { work: false },
        };
        let cycleArr = (sc && sc.type === 'cycle' && sc.rules?.cycle) ? JSON.parse(JSON.stringify(sc.rules.cycle)) : [
            { label: 'Смена день', work: true, start: '08:00', end: '20:00', break_start: '12:00', break_end: '13:00', break: 60, overnight: false },
            { label: 'Смена день', work: true, start: '08:00', end: '20:00', break_start: '12:00', break_end: '13:00', break: 60, overnight: false },
            { label: 'Выходной', work: false },
            { label: 'Выходной', work: false },
        ];
        const autoOffBehavior = (sc && sc.type === 'auto' && sc.rules?.off_day_behavior) ? sc.rules.off_day_behavior : 'shift_off';
        const autoFreePasses = !!(sc && sc.type === 'auto' && sc.rules?.free_passes);
        let autoShifts = (sc && sc.type === 'auto' && Array.isArray(sc.rules?.shifts)) ? JSON.parse(JSON.stringify(sc.rules.shifts)) : [
            { label: 'День 08:00–16:30', start: '08:00', end: '16:30', overnight: false, is_24h: false, break_start: '12:00', break_end: '12:30', break: 30 },
            { label: 'Смена 08:00–20:00', start: '08:00', end: '20:00', overnight: false, is_24h: false, break_start: '12:00', break_end: '13:00', break: 60 },
            { label: 'Ночь 20:00–08:00', start: '20:00', end: '08:00', overnight: true, is_24h: false, break_start: '01:00', break_end: '02:00', break: 60 },
            { label: 'Сутки 08:00–08:00', start: '08:00', end: '08:00', overnight: true, is_24h: true, break_start: '12:00', break_end: '13:00', break: 60 },
        ];

        const dayLabels = { '1': 'Пн', '2': 'Вт', '3': 'Ср', '4': 'Чт', '5': 'Пт', '6': 'Сб', '7': 'Вс' };

        openModal(isEdit ? `Редактировать график: ${sc.name}` : 'Новый график работы', `
            <form id="sc-form">
                <div class="form-grid">
                    <div class="form-group"><label>Название</label><input type="text" id="sc-name" value="${esc(sc?.name || '')}" required placeholder="Например: Склад 08:00–17:00"></div>
                    <div class="form-group">
                        <label>Тип графика</label>
                        <select id="sc-type">
                            <option value="weekly" ${type === 'weekly' ? 'selected' : ''}>Недельный (Пн–Вс)</option>
                            <option value="cycle" ${type === 'cycle' ? 'selected' : ''}>Сменный цикл (2/2, день/ночь, 1/3)</option>
                            <option value="auto" ${type === 'auto' ? 'selected' : ''}>Автоопределение по КПП (сменный / смешанный / сутки)</option>
                        </select>
                    </div>
                    <div class="form-group"><label>Допуск опоздания (мин)</label><input type="number" id="sc-glate" value="${sc?.grace_late_minutes ?? 5}" min="0" max="120"></div>
                    <div class="form-group"><label>Допуск раннего ухода (мин)</label><input type="number" id="sc-gearly" value="${sc?.grace_early_minutes ?? 5}" min="0" max="120"></div>
                    <div class="form-group"><label>Обед по умолч. с (24ч)</label>${time24Input('id="sc-bstart" class="time24"', rootBStart, '12:00')}</div>
                    <div class="form-group"><label>Обед по умолч. по (24ч)</label>${time24Input('id="sc-bend" class="time24"', rootBEnd, '13:00')}</div>
                    <div class="form-group"><label>Длит. обеда (мин)</label><input type="number" id="sc-break" value="${sc?.break_minutes ?? 30}" min="0" max="360"></div>
                    <div class="form-group"><label>Цвет бейджа</label><input type="text" id="sc-color" value="${esc(sc?.color || '#2563eb')}"></div>
                </div>
                <div class="flex justify-between items-center flex-wrap gap-8 mb-12">
                    <div class="form-group" style="flex:1;margin:0;"><label>Описание</label><input type="text" id="sc-desc" value="${esc(sc?.description || '')}"></div>
                    <button type="button" class="btn btn-outline btn-sm" id="sc-apply-lunch" style="margin-top:18px;">⏱ Применить обед ко всем дням/сменам</button>
                </div>

                <div id="sc-weekly-box" class="${type === 'weekly' ? '' : 'hidden'}">
                    <div class="flex justify-between items-center flex-wrap gap-8 mb-12">
                        <strong>Дни недели и фиксированное время обеда (формат 24ч)</strong>
                        <div class="flex gap-8 flex-wrap">
                            <button type="button" class="btn btn-outline btn-sm" id="preset-0800">5/2 08:00–16:30 (12:00–12:30)</button>
                            <button type="button" class="btn btn-outline btn-sm" id="preset-0800-1h">5/2 08:00–17:00 (12:00–13:00)</button>
                            <button type="button" class="btn btn-outline btn-sm" id="preset-0830">5/2 08:30–17:30 (12:00–13:00)</button>
                        </div>
                    </div>
                    <div class="table-wrap">
                        <table class="table-compact">
                            <thead><tr><th>День</th><th>Раб.</th><th>Начало</th><th>Конец</th><th>Обед с</th><th>Обед по</th><th>Мин.</th></tr></thead>
                            <tbody>
                                ${Object.keys(dayLabels).map((k) => {
                                    const r = weeklyDays[k] || {};
                                    const bs = r.break_start || rootBStart;
                                    const be = r.break_end || rootBEnd;
                                    const bmin = calcLunchMins(bs, be) ?? (r.break ?? 30);
                                    return `<tr>
                                        <td><strong>${dayLabels[k]}</strong></td>
                                        <td><input type="checkbox" class="wk-d-work" data-d="${k}" ${r.work ? 'checked' : ''} style="width:auto;min-width:auto;"></td>
                                        <td>${time24Input(`class="wk-d-start time24" data-d="${k}" style="width:74px;"`, r.start || '08:00', '08:00')}</td>
                                        <td>${time24Input(`class="wk-d-end time24" data-d="${k}" style="width:74px;"`, r.end || '16:30', '16:30')}</td>
                                        <td>${time24Input(`class="wk-d-bs time24" data-d="${k}" style="width:74px;"`, bs, '12:00')}</td>
                                        <td>${time24Input(`class="wk-d-be time24" data-d="${k}" style="width:74px;"`, be, '13:00')}</td>
                                        <td><input type="number" class="wk-d-brk" data-d="${k}" value="${bmin}" min="0" max="360" style="width:58px;"></td>
                                    </tr>`;
                                }).join('')}
                            </tbody>
                        </table>
                    </div>
                </div>

                <div id="sc-cycle-box" class="${type === 'cycle' ? '' : 'hidden'}">
                    <div class="flex justify-between items-center flex-wrap gap-8 mb-12">
                        <strong>Сменный цикл и обеденные перерывы (формат 24ч)</strong>
                        <div class="flex gap-8 flex-wrap">
                            <button type="button" class="btn btn-outline btn-sm" id="preset-cy-22">2/2 (08–20, обед 12–13)</button>
                            <button type="button" class="btn btn-outline btn-sm" id="preset-cy-dn">День/Ночь (12–13 / 01–02)</button>
                            <button type="button" class="btn btn-outline btn-sm" id="cyc-add">+ День цикла</button>
                        </div>
                    </div>
                    <div class="table-wrap">
                        <table class="table-compact">
                            <thead><tr><th>№ / Название</th><th>Раб.</th><th>Начало</th><th>Конец</th><th>Ночь</th><th>Обед с</th><th>Обед по</th><th>Мин.</th><th></th></tr></thead>
                            <tbody id="cyc-tbody"></tbody>
                        </table>
                    </div>
                </div>

                <div id="sc-auto-box" class="${type === 'auto' ? '' : 'hidden'}">
                    <div class="form-grid mb-12">
                        <div class="form-group">
                            <label>Дни без прихода на КПП</label>
                            <select id="sc-auto-off">
                                <option value="shift_off" ${autoOffBehavior === 'shift_off' ? 'selected' : ''}>Считать выходным (сменный график)</option>
                                <option value="infer_from_history" ${autoOffBehavior === 'infer_from_history' ? 'selected' : ''}>Авто: 5/2 Пн–Пт или выходной для суточных (смешанный)</option>
                                <option value="weekday_required" ${autoOffBehavior === 'weekday_required' ? 'selected' : ''}>Пн–Пт обязательны (прогул при неявке)</option>
                            </select>
                        </div>
                        <div class="form-group flex items-end">
                            <label class="flex items-center gap-8" style="cursor:pointer;margin-bottom:8px;">
                                <input type="checkbox" id="sc-auto-free" ${autoFreePasses ? 'checked' : ''} style="width:auto;min-width:auto;">
                                <span>Свободные проходы КПП (охрана / ПСО — без опозданий и раннего ухода)</span>
                            </label>
                        </div>
                    </div>
                    <div class="flex justify-between items-center flex-wrap gap-8 mb-12">
                        <strong>Допустимые варианты смен (подбираются автоматически по времени входа и выхода)</strong>
                        <div class="flex gap-8 flex-wrap">
                            <button type="button" class="btn btn-outline btn-sm" id="preset-au-mix">8ч / 12ч / 24ч (смеш.)</button>
                            <button type="button" class="btn btn-outline btn-sm" id="preset-au-12">12ч (08–20 / 20–08)</button>
                            <button type="button" class="btn btn-outline btn-sm" id="preset-au-plant">Цех (8ч / 12ч / Сутки)</button>
                            <button type="button" class="btn btn-outline btn-sm" id="preset-au-guard">Охрана ПСО (24ч)</button>
                            <button type="button" class="btn btn-outline btn-sm" id="au-add">+ Добавить смену</button>
                        </div>
                    </div>
                    <div class="table-wrap">
                        <table class="table-compact">
                            <thead><tr><th>Название смены</th><th>Начало</th><th>Конец</th><th>Ночь</th><th>24ч</th><th>Обед с</th><th>Обед по</th><th>Мин.</th><th></th></tr></thead>
                            <tbody id="au-tbody"></tbody>
                        </table>
                    </div>
                </div>

                <div class="mt-16">
                    <button type="submit" class="btn btn-primary">Сохранить график</button>
                </div>
            </form>
        `);

        const syncRootBreak = () => {
            const m = calcLunchMins($('#sc-bstart').value, $('#sc-bend').value);
            if (m !== null) $('#sc-break').value = m;
        };
        $('#sc-bstart').addEventListener('change', syncRootBreak);
        $('#sc-bend').addEventListener('change', syncRootBreak);

        for (let d = 1; d <= 7; d++) {
            const upd = () => {
                const m = calcLunchMins($(`.wk-d-bs[data-d="${d}"]`).value, $(`.wk-d-be[data-d="${d}"]`).value);
                if (m !== null) $(`.wk-d-brk[data-d="${d}"]`).value = m;
            };
            $(`.wk-d-bs[data-d="${d}"]`).addEventListener('change', upd);
            $(`.wk-d-be[data-d="${d}"]`).addEventListener('change', upd);
        }

        const renderCycleRows = () => {
            $('#cyc-tbody').innerHTML = cycleArr.map((c, i) => {
                const bs = c.break_start || rootBStart;
                const be = c.break_end || rootBEnd;
                const bm = calcLunchMins(bs, be) ?? (c.break ?? 60);
                return `
                <tr>
                    <td><input type="text" class="cy-lbl" data-i="${i}" value="${esc(c.label || `День ${i + 1}`)}" style="width:98px;"></td>
                    <td><input type="checkbox" class="cy-work" data-i="${i}" ${c.work ? 'checked' : ''} style="width:auto;min-width:auto;"></td>
                    <td>${time24Input(`class="cy-start time24" data-i="${i}" style="width:72px;"`, c.start || '08:00', '08:00')}</td>
                    <td>${time24Input(`class="cy-end time24" data-i="${i}" style="width:72px;"`, c.end || '20:00', '20:00')}</td>
                    <td><input type="checkbox" class="cy-night" data-i="${i}" ${c.overnight ? 'checked' : ''} style="width:auto;min-width:auto;"></td>
                    <td>${time24Input(`class="cy-bs time24" data-i="${i}" style="width:72px;"`, bs, '12:00')}</td>
                    <td>${time24Input(`class="cy-be time24" data-i="${i}" style="width:72px;"`, be, '13:00')}</td>
                    <td><input type="number" class="cy-brk" data-i="${i}" value="${bm}" style="width:54px;"></td>
                    <td><button type="button" class="btn btn-danger btn-sm cy-del" data-i="${i}">✕</button></td>
                </tr>`;
            }).join('');
            $$('.cy-lbl').forEach((x) => x.addEventListener('change', () => { cycleArr[x.dataset.i].label = x.value; }));
            $$('.cy-work').forEach((x) => x.addEventListener('change', () => { cycleArr[x.dataset.i].work = x.checked; }));
            const syncCycleOvernight = (i) => {
                const st = normalizeTime24($(`.cy-start[data-i="${i}"]`)?.value);
                const en = normalizeTime24($(`.cy-end[data-i="${i}"]`)?.value);
                if (st && en) {
                    const isNight = en <= st;
                    const nightChk = $(`.cy-night[data-i="${i}"]`);
                    if (nightChk) nightChk.checked = isNight;
                    cycleArr[i].overnight = isNight;
                }
            };
            $$('.cy-start').forEach((x) => {
                x.addEventListener('input', () => { cycleArr[x.dataset.i].start = x.value; });
                x.addEventListener('change', () => {
                    const i = x.dataset.i;
                    cycleArr[i].start = normalizeTime24(x.value) || x.value;
                    syncCycleOvernight(i);
                });
            });
            $$('.cy-end').forEach((x) => {
                x.addEventListener('input', () => { cycleArr[x.dataset.i].end = x.value; });
                x.addEventListener('change', () => {
                    const i = x.dataset.i;
                    cycleArr[i].end = normalizeTime24(x.value) || x.value;
                    syncCycleOvernight(i);
                });
            });
            $$('.cy-night').forEach((x) => x.addEventListener('change', () => { cycleArr[x.dataset.i].overnight = x.checked; }));
            $$('.cy-bs').forEach((x) => x.addEventListener('change', () => {
                const i = x.dataset.i;
                cycleArr[i].break_start = x.value;
                const m = calcLunchMins(x.value, $(`.cy-be[data-i="${i}"]`).value);
                if (m !== null) { cycleArr[i].break = m; $(`.cy-brk[data-i="${i}"]`).value = m; }
            }));
            $$('.cy-be').forEach((x) => x.addEventListener('change', () => {
                const i = x.dataset.i;
                cycleArr[i].break_end = x.value;
                const m = calcLunchMins($(`.cy-bs[data-i="${i}"]`).value, x.value);
                if (m !== null) { cycleArr[i].break = m; $(`.cy-brk[data-i="${i}"]`).value = m; }
            }));
            $$('.cy-brk').forEach((x) => x.addEventListener('change', () => { cycleArr[x.dataset.i].break = Number(x.value); }));
            $$('.cy-del').forEach((x) => x.addEventListener('click', () => {
                if (cycleArr.length > 1) { cycleArr.splice(Number(x.dataset.i), 1); renderCycleRows(); }
            }));
        };
        renderCycleRows();

        const renderAutoRows = () => {
            $('#au-tbody').innerHTML = autoShifts.map((s, i) => {
                const bs = s.break_start || rootBStart;
                const be = s.break_end || rootBEnd;
                const bm = s.break !== undefined ? Number(s.break) : (calcLunchMins(bs, be) ?? 60);
                return `
                <tr>
                    <td><input type="text" class="au-lbl" data-i="${i}" value="${esc(s.label || `Смена ${i + 1}`)}" style="width:128px;"></td>
                    <td>${time24Input(`class="au-start time24" data-i="${i}" style="width:72px;"`, s.start || '08:00', '08:00')}</td>
                    <td>${time24Input(`class="au-end time24" data-i="${i}" style="width:72px;"`, s.end || '16:30', '16:30')}</td>
                    <td><input type="checkbox" class="au-night" data-i="${i}" ${s.overnight ? 'checked' : ''} style="width:auto;min-width:auto;"></td>
                    <td><input type="checkbox" class="au-24h" data-i="${i}" ${s.is_24h ? 'checked' : ''} style="width:auto;min-width:auto;"></td>
                    <td>${time24Input(`class="au-bs time24" data-i="${i}" style="width:72px;"`, bs, '12:00')}</td>
                    <td>${time24Input(`class="au-be time24" data-i="${i}" style="width:72px;"`, be, '13:00')}</td>
                    <td><input type="number" class="au-brk" data-i="${i}" value="${bm}" min="0" max="360" style="width:54px;"></td>
                    <td><button type="button" class="btn btn-danger btn-sm au-del" data-i="${i}">✕</button></td>
                </tr>`;
            }).join('');
            $$('.au-lbl').forEach((x) => x.addEventListener('change', () => { autoShifts[x.dataset.i].label = x.value; }));
            $$('.au-start').forEach((x) => x.addEventListener('change', () => { autoShifts[x.dataset.i].start = x.value; }));
            $$('.au-end').forEach((x) => x.addEventListener('change', () => { autoShifts[x.dataset.i].end = x.value; }));
            $$('.au-night').forEach((x) => x.addEventListener('change', () => { autoShifts[x.dataset.i].overnight = x.checked; }));
            $$('.au-24h').forEach((x) => x.addEventListener('change', () => {
                autoShifts[x.dataset.i].is_24h = x.checked;
                if (x.checked) {
                    autoShifts[x.dataset.i].overnight = true;
                    $(`.au-night[data-i="${x.dataset.i}"]`).checked = true;
                }
            }));
            $$('.au-bs').forEach((x) => x.addEventListener('change', () => {
                const i = x.dataset.i;
                autoShifts[i].break_start = x.value;
                const m = calcLunchMins(x.value, $(`.au-be[data-i="${i}"]`).value);
                if (m !== null) { autoShifts[i].break = m; $(`.au-brk[data-i="${i}"]`).value = m; }
            }));
            $$('.au-be').forEach((x) => x.addEventListener('change', () => {
                const i = x.dataset.i;
                autoShifts[i].break_end = x.value;
                const m = calcLunchMins($(`.au-bs[data-i="${i}"]`).value, x.value);
                if (m !== null) { autoShifts[i].break = m; $(`.au-brk[data-i="${i}"]`).value = m; }
            }));
            $$('.au-brk').forEach((x) => x.addEventListener('change', () => { autoShifts[x.dataset.i].break = Number(x.value); }));
            $$('.au-del').forEach((x) => x.addEventListener('click', () => {
                if (autoShifts.length > 1) { autoShifts.splice(Number(x.dataset.i), 1); renderAutoRows(); }
            }));
        };
        renderAutoRows();

        $('#sc-apply-lunch').addEventListener('click', () => {
            const bs = $('#sc-bstart').value;
            const be = $('#sc-bend').value;
            const bm = calcLunchMins(bs, be) ?? Number($('#sc-break').value || 0);
            $('#sc-break').value = bm;
            for (let d = 1; d <= 7; d++) {
                $(`.wk-d-bs[data-d="${d}"]`).value = bs;
                $(`.wk-d-be[data-d="${d}"]`).value = be;
                $(`.wk-d-brk[data-d="${d}"]`).value = bm;
            }
            cycleArr.forEach((c) => {
                c.break_start = bs;
                c.break_end = be;
                c.break = bm;
            });
            autoShifts.forEach((s) => {
                s.break_start = bs;
                s.break_end = be;
                s.break = bm;
            });
            renderCycleRows();
            renderAutoRows();
            toast(`Обед ${bs}–${be} (${bm} мин) применён ко всем дням/сменам`);
        });

        $('#sc-type').addEventListener('change', (e) => {
            const v = e.target.value;
            $('#sc-weekly-box').classList.toggle('hidden', v !== 'weekly');
            $('#sc-cycle-box').classList.toggle('hidden', v !== 'cycle');
            $('#sc-auto-box').classList.toggle('hidden', v !== 'auto');
        });
        $('#au-add').addEventListener('click', () => {
            autoShifts.push({ label: 'Новая смена', start: '08:00', end: '16:30', overnight: false, is_24h: false, break_start: $('#sc-bstart').value, break_end: $('#sc-bend').value, break: Number($('#sc-break').value || 30) });
            renderAutoRows();
        });
        $('#preset-au-mix').addEventListener('click', () => {
            $('#sc-auto-off').value = 'infer_from_history';
            $('#sc-auto-free').checked = false;
            autoShifts = [
                { label: 'День 08:00–16:30', start: '08:00', end: '16:30', overnight: false, is_24h: false, break_start: '12:00', break_end: '12:30', break: 30 },
                { label: 'Смена 08:00–20:00', start: '08:00', end: '20:00', overnight: false, is_24h: false, break_start: '12:00', break_end: '13:00', break: 60 },
                { label: 'Ночь 20:00–08:00', start: '20:00', end: '08:00', overnight: true, is_24h: false, break_start: '01:00', break_end: '02:00', break: 60 },
                { label: 'Сутки 08:00–08:00', start: '08:00', end: '08:00', overnight: true, is_24h: true, break_start: '12:00', break_end: '13:00', break: 60 },
            ];
            renderAutoRows();
        });
        $('#preset-au-12').addEventListener('click', () => {
            $('#sc-auto-off').value = 'shift_off';
            $('#sc-auto-free').checked = false;
            autoShifts = [
                { label: 'Смена 08:00–20:00', start: '08:00', end: '20:00', overnight: false, is_24h: false, break_start: '12:00', break_end: '13:00', break: 60 },
                { label: 'Ночь 20:00–08:00', start: '20:00', end: '08:00', overnight: true, is_24h: false, break_start: '01:00', break_end: '02:00', break: 60 },
            ];
            renderAutoRows();
        });
        $('#preset-au-plant').addEventListener('click', () => {
            $('#sc-auto-off').value = 'shift_off';
            $('#sc-auto-free').checked = false;
            autoShifts = [
                { label: 'День 08:00–16:30', start: '08:00', end: '16:30', overnight: false, is_24h: false, break_start: '12:00', break_end: '12:30', break: 30 },
                { label: 'Смена 08:00–20:00', start: '08:00', end: '20:00', overnight: false, is_24h: false, break_start: '12:00', break_end: '13:00', break: 60 },
                { label: 'Ночь 20:00–08:00', start: '20:00', end: '08:00', overnight: true, is_24h: false, break_start: '01:00', break_end: '02:00', break: 60 },
                { label: 'Сутки 08:00–08:00', start: '08:00', end: '08:00', overnight: true, is_24h: true, break_start: '12:00', break_end: '13:00', break: 60 },
            ];
            renderAutoRows();
        });
        $('#preset-au-guard').addEventListener('click', () => {
            $('#sc-auto-off').value = 'shift_off';
            $('#sc-auto-free').checked = true;
            autoShifts = [
                { label: 'Сутки 08:00–08:00', start: '08:00', end: '08:00', overnight: true, is_24h: true, break_start: '12:00', break_end: '12:00', break: 0 },
            ];
            renderAutoRows();
        });
        $('#cyc-add').addEventListener('click', () => {
            cycleArr.push({ label: 'Выходной', work: false, start: '08:00', end: '20:00', break_start: $('#sc-bstart').value, break_end: $('#sc-bend').value, break: Number($('#sc-break').value || 60), overnight: false });
            renderCycleRows();
        });
        const applyPreset = (s, e, bs, be) => {
            const brk = calcLunchMins(bs, be) ?? 30;
            $('#sc-bstart').value = bs;
            $('#sc-bend').value = be;
            $('#sc-break').value = brk;
            for (let d = 1; d <= 7; d++) {
                const isWork = d <= 5;
                $(`.wk-d-work[data-d="${d}"]`).checked = isWork;
                $(`.wk-d-start[data-d="${d}"]`).value = s;
                $(`.wk-d-end[data-d="${d}"]`).value = e;
                $(`.wk-d-bs[data-d="${d}"]`).value = bs;
                $(`.wk-d-be[data-d="${d}"]`).value = be;
                $(`.wk-d-brk[data-d="${d}"]`).value = brk;
            }
        };
        $('#preset-0800').addEventListener('click', () => applyPreset('08:00', '16:30', '12:00', '12:30'));
        $('#preset-0800-1h').addEventListener('click', () => applyPreset('08:00', '17:00', '12:00', '13:00'));
        $('#preset-0830').addEventListener('click', () => applyPreset('08:30', '17:30', '12:00', '13:00'));
        $('#preset-cy-22').addEventListener('click', () => {
            $('#sc-bstart').value = '12:00'; $('#sc-bend').value = '13:00'; $('#sc-break').value = 60;
            cycleArr = [
                { label: 'Смена 1', work: true, start: '08:00', end: '20:00', break_start: '12:00', break_end: '13:00', break: 60, overnight: false },
                { label: 'Смена 2', work: true, start: '08:00', end: '20:00', break_start: '12:00', break_end: '13:00', break: 60, overnight: false },
                { label: 'Выходной', work: false },
                { label: 'Выходной', work: false },
            ];
            renderCycleRows();
        });
        $('#preset-cy-dn').addEventListener('click', () => {
            $('#sc-bstart').value = '12:00'; $('#sc-bend').value = '13:00'; $('#sc-break').value = 60;
            cycleArr = [
                { label: 'Дневная', work: true, start: '08:00', end: '20:00', break_start: '12:00', break_end: '13:00', break: 60, overnight: false },
                { label: 'Ночная', work: true, start: '20:00', end: '08:00', break_start: '01:00', break_end: '02:00', break: 60, overnight: true },
                { label: 'Отсыпной', work: false },
                { label: 'Выходной', work: false },
            ];
            renderCycleRows();
        });

        $('#sc-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const chosenType = $('#sc-type').value;
            const bStart = normalizeTime24($('#sc-bstart').value);
            const bEnd = normalizeTime24($('#sc-bend').value);
            let rules = { break_start: bStart, break_end: bEnd };
            const equalStartEndLabels = [];
            if (chosenType === 'weekly') {
                const days = {};
                for (let d = 1; d <= 7; d++) {
                    const w = $(`.wk-d-work[data-d="${d}"]`).checked;
                    if (w) {
                        const st = normalizeTime24($(`.wk-d-start[data-d="${d}"]`).value) || '08:00';
                        const en = normalizeTime24($(`.wk-d-end[data-d="${d}"]`).value) || '16:30';
                        const bs = normalizeTime24($(`.wk-d-bs[data-d="${d}"]`).value);
                        const be = normalizeTime24($(`.wk-d-be[data-d="${d}"]`).value);
                        if (st === en) equalStartEndLabels.push(`${dayLabels[String(d)]} (${st}–${en})`);
                        days[String(d)] = {
                            work: true,
                            start: st,
                            end: en,
                            overnight: en <= st,
                            break_start: (bs && be) ? bs : '',
                            break_end: (bs && be) ? be : '',
                            break: Number($(`.wk-d-brk[data-d="${d}"]`).value || 0),
                        };
                    } else {
                        days[String(d)] = { work: false };
                    }
                }
                rules.days = days;
            } else if (chosenType === 'cycle') {
                const syncedCycle = $$('#cyc-tbody tr').map((tr, i) => {
                    const lbl = ($('.cy-lbl', tr)?.value || `День ${i + 1}`).trim();
                    const work = !!$('.cy-work', tr)?.checked;
                    if (!work) {
                        return { label: lbl, work: false };
                    }
                    const st = normalizeTime24($('.cy-start', tr)?.value) || '08:00';
                    const en = normalizeTime24($('.cy-end', tr)?.value) || '20:00';
                    const nightChk = !!$('.cy-night', tr)?.checked;
                    const bs = normalizeTime24($('.cy-bs', tr)?.value);
                    const be = normalizeTime24($('.cy-be', tr)?.value);
                    const brk = (bs && be) ? (calcLunchMins(bs, be) ?? Number($('.cy-brk', tr)?.value || 0)) : Number($('.cy-brk', tr)?.value || 0);
                    if (st === en) equalStartEndLabels.push(`${lbl} (${st}–${en})`);
                    return {
                        label: lbl,
                        work: true,
                        start: st,
                        end: en,
                        overnight: nightChk || (en <= st),
                        break_start: (bs && be) ? bs : '',
                        break_end: (bs && be) ? be : '',
                        break: Math.max(0, Math.min(360, brk)),
                    };
                });
                cycleArr = syncedCycle;
                rules.cycle = syncedCycle;
            } else {
                const syncedAuto = $$('#au-tbody tr').map((tr, i) => {
                    const lbl = ($('.au-lbl', tr)?.value || `Смена ${i + 1}`).trim();
                    const st = normalizeTime24($('.au-start', tr)?.value) || '08:00';
                    const en = normalizeTime24($('.au-end', tr)?.value) || '16:30';
                    const is24h = !!$('.au-24h', tr)?.checked || (st === en);
                    const nightChk = !!$('.au-night', tr)?.checked || is24h || (en <= st);
                    const bs = normalizeTime24($('.au-bs', tr)?.value);
                    const be = normalizeTime24($('.au-be', tr)?.value);
                    const brk = (bs && be) ? (calcLunchMins(bs, be) ?? Number($('.au-brk', tr)?.value || 0)) : Number($('.au-brk', tr)?.value || 0);
                    return {
                        label: lbl,
                        start: st,
                        end: en,
                        overnight: nightChk,
                        is_24h: is24h,
                        break_start: (bs && be) ? bs : '',
                        break_end: (bs && be) ? be : '',
                        break: Math.max(0, Math.min(360, brk)),
                    };
                });
                autoShifts = syncedAuto;
                rules.off_day_behavior = $('#sc-auto-off').value;
                rules.free_passes = $('#sc-auto-free').checked;
                rules.shifts = syncedAuto;
            }
            if (equalStartEndLabels.length > 0) {
                const ok = confirm(
                    `Внимание! Совпадает время начала и конца: ${equalStartEndLabels.join(', ')}.\n\n` +
                    `Одинаковое начало и конец (например, 08:00–08:00) считается СУТОЧНОЙ сменой (24 часа).\n` +
                    `Если нужна ночная смена с 8 вечера до 8 утра, укажите 20:00–08:00.\n\nСохранить как суточную смену?`
                );
                if (!ok) return;
            }
            const payload = {
                name: $('#sc-name').value,
                type: chosenType,
                rules,
                grace_late_minutes: Number($('#sc-glate').value),
                grace_early_minutes: Number($('#sc-gearly').value),
                break_minutes: Number($('#sc-break').value),
                color: $('#sc-color').value,
                description: $('#sc-desc').value,
            };
            try {
                if (isEdit) {
                    await api(`/api/schedules/${sc.id}`, { method: 'PUT', body: JSON.stringify(payload) });
                } else {
                    await api('/api/schedules', { method: 'POST', body: JSON.stringify(payload) });
                }
                toast('График сохранён');
                closeModal();
                await loadMeta();
                await renderSchedules();
            } catch (err) { toast(err.message, 'err'); }
        });
    }

    // ==================== 6. OVERRIDES / LEAVES ====================
    async function renderOverrides() {
        const from = state.filters.month + '-01';
        const dEnd = new Date(Number(state.filters.month.slice(0, 4)), Number(state.filters.month.slice(5, 7)), 0);
        const to = `${state.filters.month}-${String(dEnd.getDate()).padStart(2, '0')}`;

        const f = state.filters;
        const [ovrRes, empRes] = await Promise.all([
            api(`/api/overrides?from=${from}&to=${to}&server_id=${encodeURIComponent(f.serverId)}&branch_id=${encodeURIComponent(f.branchId)}`),
            api(`/api/employees?server_id=${encodeURIComponent(f.serverId)}&branch_id=${encodeURIComponent(f.branchId)}`),
        ]);
        const overrides = ovrRes.overrides || [];
        const employees = empRes.employees || [];
        const typeLabels = {
            vacation: 'Отпуск',
            sick: 'Больничный',
            business_trip: 'Командировка',
            day_off: 'Отгул / Выходной',
            custom_shift: 'Разовая смена',
            manual_attendance: 'Ручной вход/выход',
            excused_late: 'Уваж. опоздание',
        };

        $('#view-container').innerHTML = `
            <div class="page-head">
                <div>
                    <h2>Отпуска, больничные и корректировки</h2>
                    <div class="page-sub">Локальные исключения перекрывают основной график на конкретные даты или периоды</div>
                </div>
                ${canEdit() ? `<button class="btn btn-primary btn-sm" id="ovr-add-btn">+ Добавить исключение / отпуск</button>` : ''}
            </div>

            <div class="toolbar">
                <label class="small muted">Месяц:</label>
                <input type="month" id="ovr-month" value="${esc(state.filters.month)}">
            </div>

            <div class="card">
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Дата</th><th>Сотрудник</th><th>Подразделение</th><th>Тип</th><th>Детали</th><th>Комментарий</th><th></th></tr></thead>
                        <tbody>
                            ${overrides.map((o) => `
                                <tr>
                                    <td class="tnum"><strong>${esc(o.work_date)}</strong></td>
                                    <td>${esc(o.full_name)}</td>
                                    <td class="small muted">${esc(o.department_name || '')}</td>
                                    <td><span class="badge badge-${esc(o.override_type)}">${esc(typeLabels[o.override_type] || o.override_type)}</span></td>
                                    <td class="small tnum">
                                        ${o.custom_start ? `Смена ${esc(o.custom_start)}–${esc(o.custom_end)}` : ''}
                                        ${o.manual_first_in || o.manual_last_out ? `Факт: ${esc(o.manual_first_in || '—')} / ${esc(o.manual_last_out || '—')}` : ''}
                                    </td>
                                    <td class="small">${esc(o.comment || '—')}</td>
                                    <td>${canEdit() ? `<button class="btn btn-danger btn-sm ovr-del" data-id="${o.id}">Удалить</button>` : ''}</td>
                                </tr>
                            `).join('') || `<tr><td colspan="7" class="muted">За выбранный месяц исключений нет</td></tr>`}
                        </tbody>
                    </table>
                </div>
            </div>
        `;

        $('#ovr-month').addEventListener('change', (e) => { state.filters.month = e.target.value; renderOverrides(); });
        $$('.ovr-del').forEach((b) => b.addEventListener('click', async () => {
            try {
                await api(`/api/overrides/${b.dataset.id}`, { method: 'DELETE' });
                toast('Удалено');
                await renderOverrides();
            } catch (err) { toast(err.message, 'err'); }
        }));

        $('#ovr-add-btn')?.addEventListener('click', () => {
            const today = new Date().toISOString().slice(0, 10);
            openModal('Добавить исключение / отпуск / смену', `
                <form id="ovr-form">
                    <div class="form-group">
                        <label>Сотрудник</label>
                        <select id="of-emp" required>
                            ${employees.map((e) => `<option value="${e.id}">${esc(e.full_name)} (${esc(e.department_name || '')})</option>`).join('')}
                        </select>
                    </div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Тип исключения</label>
                            <select id="of-type">
                                <option value="vacation">Отпуск</option>
                                <option value="sick">Больничный</option>
                                <option value="business_trip">Командировка</option>
                                <option value="day_off">Отгул / Выходной</option>
                                <option value="custom_shift">Разовая смена (другое время)</option>
                                <option value="manual_attendance">Ручная отметка входа/выхода</option>
                                <option value="excused_late">Уважительное опоздание</option>
                            </select>
                        </div>
                        <div class="form-group"><label>С даты</label><input type="date" id="of-from" value="${today}" required></div>
                        <div class="form-group"><label>По дату</label><input type="date" id="of-to" value="${today}" required></div>
                    </div>
                    <div class="form-grid" id="of-shift-fields">
                        <div class="form-group"><label>Начало смены (24ч)</label>${time24Input('id="of-cs" class="time24"', '', '08:00')}</div>
                        <div class="form-group"><label>Конец смены (24ч)</label>${time24Input('id="of-ce" class="time24"', '', '17:00')}</div>
                        <div class="form-group"><label>Ручной приход (24ч)</label>${time24Input('id="of-mi" class="time24"', '', '08:00')}</div>
                        <div class="form-group"><label>Ручной уход (24ч)</label>${time24Input('id="of-mo" class="time24"', '', '16:30')}</div>
                    </div>
                    <div class="form-group"><label>Комментарий</label><input type="text" id="of-comment" placeholder="Причина / № приказа..."></div>
                    <button type="submit" class="btn btn-primary">Сохранить</button>
                </form>
            `);
            $('#ovr-form').addEventListener('submit', async (e) => {
                e.preventDefault();
                const cs = normalizeTime24($('#of-cs').value);
                const ce = normalizeTime24($('#of-ce').value);
                const mi = normalizeTime24($('#of-mi').value);
                const mo = normalizeTime24($('#of-mo').value);
                try {
                    const res = await api('/api/overrides', {
                        method: 'POST',
                        body: JSON.stringify({
                            employee_id: Number($('#of-emp').value),
                            override_type: $('#of-type').value,
                            date_from: $('#of-from').value,
                            date_to: $('#of-to').value,
                            custom_start: cs,
                            custom_end: ce,
                            overnight: (cs && ce && ce <= cs) ? 1 : 0,
                            manual_first_in: mi,
                            manual_last_out: mo,
                            comment: $('#of-comment').value,
                        }),
                    });
                    toast(`Сохранено дней: ${res.days_saved}`);
                    closeModal();
                    await renderOverrides();
                } catch (err) { toast(err.message, 'err'); }
            });
        });
    }

    // ==================== 7. STOP-NET SERVERS & SYNC ====================
    async function renderServers() {
        const res = await api('/api/servers');
        const servers = res.servers || [];

        $('#view-container').innerHTML = `
            <div class="page-head">
                <div>
                    <h2>Серверы STOP-Net и предприятия (только чтение SELECT)</h2>
                    <div class="page-sub">Подключайте разные предприятия, выбирайте только проходные (КПП) без внутренних дверей и делите серверы на филиалы</div>
                </div>
                <div class="flex gap-8 flex-wrap">
                    <button class="btn btn-outline btn-sm" id="srv-guide-btn">📖 Инструкция подключения СКУД</button>
                    ${isSuperAdmin() ? `<button class="btn btn-primary btn-sm" id="srv-add-btn">+ Добавить предприятие</button>` : ''}
                    ${canEdit() ? `<button class="btn btn-outline btn-sm" id="srv-sync-all">🔄 Синхронизировать все активные</button>` : ''}
                </div>
            </div>

            <div class="alert alert-info">
                <strong>Безопасность и точность:</strong> Приложение выполняет только <code>SELECT</code> / <code>WITH</code> запросы. Чтобы внутренние двери (лаборатория, кабинет, склад) не ломали время ухода и счётчик людей на территории, нажмите на карточке <strong>«🚪 КПП и филиалы»</strong> и отметьте галочками только входные проходные (турникеты КПП).
            </div>

            <div class="cards-grid">
                ${servers.map((s) => `
                    <div class="card">
                        <div class="card-header">
                            <h3>${esc(s.name)}</h3>
                            <span class="badge ${Number(s.sync_enabled) ? 'badge-on_time' : 'badge-weekend'}">${Number(s.sync_enabled) ? 'Автосинхр. ВКЛ' : 'Отключён'}</span>
                        </div>
                        <div class="card-body">
                            <div class="small mb-12">
                                <div>Адрес: <strong class="tnum">${esc(s.host)}:${s.port}</strong> ${s.instance_name ? `(${esc(s.instance_name)})` : ''}</div>
                                <div>БД: <strong>${esc(s.database_name)}</strong> · Логин: <code>${esc(s.username || 'не задан')}</code> ${s.has_password ? '(пароль задан)' : '(без пароля)'}</div>
                                <div>График по умолчанию: <strong>${esc(s.default_schedule_name || 'не выбран')}</strong></div>
                                <div class="mt-8">
                                    Проходные (КПП): ${s.kpp_points && s.kpp_points.length ? s.kpp_points.map((x) => `<span class="badge badge-kpp">${esc(x)}</span>`).join(' ') : '<span class="muted">ещё не обнаружены</span>'}
                                </div>
                                ${s.ignored_points && s.ignored_points.length ? `<div class="mt-8">Внутр. двери (исключены): ${s.ignored_points.map((x) => `<span class="badge badge-internal">${esc(x)}</span>`).join(' ')}</div>` : ''}
                                <div class="mt-8">
                                    Филиалы / группы: ${s.branches && s.branches.length ? s.branches.map((b) => `<span class="badge badge-vacation">${esc(b.name)}</span>`).join(' ') : '<span class="muted">не настроены (единое предприятие)</span>'}
                                </div>
                                <div class="mt-8 muted">Последняя синхр.: ${esc(s.last_sync_at || 'никогда')}</div>
                                ${s.last_sync_message ? `<div class="mt-8 small ${s.last_sync_status === 'error' ? 'alert alert-danger' : 'alert alert-success'}">${esc(s.last_sync_message)}</div>` : ''}
                            </div>
                            <div class="flex gap-8 flex-wrap">
                                ${canEdit() ? `<button class="btn btn-outline btn-sm srv-struct" data-id="${s.id}">🚪 КПП и филиалы</button>` : ''}
                                ${canEdit() ? `<button class="btn btn-outline btn-sm srv-test" data-id="${s.id}">🔍 Проверить и осмотреть БД</button>` : ''}
                                ${canEdit() ? `<button class="btn btn-primary btn-sm srv-sync" data-id="${s.id}">🔄 Синхр. (7 дн)</button>` : ''}
                                ${isAdmin() ? `<button class="btn btn-outline btn-sm srv-edit" data-id="${s.id}">Настройки / SQL</button>` : ''}
                                ${isSuperAdmin() ? `<button class="btn btn-danger btn-sm srv-del" data-id="${s.id}">Удалить</button>` : ''}
                            </div>
                        </div>
                    </div>
                `).join('')}
            </div>

            <div class="card mt-16">
                <div class="card-header"><h3>Демо-данные для локального тестирования</h3></div>
                <div class="card-body flex justify-between items-center flex-wrap gap-12">
                    <div class="small muted">Позволяют протестировать графики, опоздания, смены 2/2, отпуска и выгрузку в Excel до подключения реальной базы STOP-Net.</div>
                    <div class="flex gap-8">
                        ${canEdit() ? `<button class="btn btn-outline btn-sm" id="demo-seed-btn">✨ Загрузить демо-данные (45 дн.)</button>` : ''}
                        ${canEdit() ? `<button class="btn btn-danger btn-sm" id="demo-clear-btn">🗑️ Очистить демо-данные</button>` : ''}
                    </div>
                </div>
            </div>
        `;

        $('#srv-guide-btn')?.addEventListener('click', () => openConnectGuideModal());
        $('#srv-add-btn')?.addEventListener('click', () => openServerModal(null));
        $$('.srv-struct').forEach((b) => b.addEventListener('click', () => {
            const srv = servers.find((x) => Number(x.id) === Number(b.dataset.id));
            if (srv) openServerStructureModal(srv);
        }));
        $$('.srv-edit').forEach((b) => b.addEventListener('click', () => {
            const srv = servers.find((x) => Number(x.id) === Number(b.dataset.id));
            if (srv) openServerModal(srv);
        }));
        $$('.srv-del').forEach((b) => b.addEventListener('click', async () => {
            if (!confirm('Удалить сервер и связанные локальные данные?')) return;
            try {
                await api(`/api/servers/${b.dataset.id}`, { method: 'DELETE' });
                toast('Сервер удалён');
                await loadMeta();
                await renderServers();
            } catch (err) { toast(err.message, 'err'); }
        }));
        $$('.srv-test').forEach((b) => b.addEventListener('click', () => {
            const srv = servers.find((x) => Number(x.id) === Number(b.dataset.id));
            if (srv) openInspectModal(srv);
        }));
        $$('.srv-sync').forEach((b) => b.addEventListener('click', async () => {
            b.disabled = true;
            b.textContent = 'Синхронизация...';
            try {
                const r = await api(`/api/servers/${b.dataset.id}/sync`, { method: 'POST', body: JSON.stringify({ days: 7 }) });
                toast(r.message);
                await loadMeta();
                await renderServers();
            } catch (err) {
                toast(err.message, 'err');
                await renderServers();
            }
        }));
        $('#srv-sync-all')?.addEventListener('click', async () => {
            try {
                await api('/api/servers/sync-all', { method: 'POST', body: JSON.stringify({ days: 7 }) });
                toast('Синхронизация всех серверов завершена');
                await loadMeta();
                await renderServers();
            } catch (err) { toast(err.message, 'err'); }
        });
        $('#demo-seed-btn')?.addEventListener('click', async () => {
            try {
                const r = await api('/api/demo/seed', { method: 'POST', body: '{}' });
                toast(r.message);
                await loadMeta();
            } catch (err) { toast(err.message, 'err'); }
        });
        $('#demo-clear-btn')?.addEventListener('click', async () => {
            try {
                const r = await api('/api/demo/clear', { method: 'POST', body: '{}' });
                toast(r.message);
                await loadMeta();
            } catch (err) { toast(err.message, 'err'); }
        });
    }

    function openServerModal(srv) {
        const isEdit = !!srv;
        openModal(isEdit ? `Настройка сервера: ${srv.name}` : 'Новый сервер STOP-Net', `
            <form id="srv-form">
                <div class="form-grid">
                    <div class="form-group"><label>Название</label><input type="text" id="sf-name" value="${esc(srv?.name || '')}" required placeholder="Офис / Цех"></div>
                    <div class="form-group"><label>IP / Хост SQL Server</label><input type="text" id="sf-host" value="${esc(srv?.host || '')}" required placeholder="10.61.43.243"></div>
                    <div class="form-group"><label>TCP Порт (0 = автопоиск инстанса)</label><input type="number" id="sf-port" value="${srv?.port ?? 1433}"></div>
                    <div class="form-group"><label>Имя инстанса (опц.)</label><input type="text" id="sf-inst" value="${esc(srv?.instance_name || '')}" placeholder="MSSQLSERVER2019"></div>
                    <div class="form-group"><label>База данных</label><input type="text" id="sf-db" value="${esc(srv?.database_name || 'StopNet4')}" required></div>
                    <div class="form-group">
                        <label>Драйвер PHP PDO</label>
                        <select id="sf-drv">
                            <option value="auto" ${(srv?.db_driver || 'auto') === 'auto' ? 'selected' : ''}>Авто (ODBC на Windows / FreeTDS на Linux)</option>
                            <option value="odbc" ${srv?.db_driver === 'odbc' ? 'selected' : ''}>odbc</option>
                            <option value="dblib" ${srv?.db_driver === 'dblib' ? 'selected' : ''}>dblib (FreeTDS HestiaCP)</option>
                            <option value="sqlsrv" ${srv?.db_driver === 'sqlsrv' ? 'selected' : ''}>sqlsrv</option>
                        </select>
                    </div>
                    <div class="form-group"><label>Логин MS SQL (Read-Only)</label><input type="text" id="sf-user" value="${esc(srv?.username || 'skud_reader')}"></div>
                    <div class="form-group"><label>Пароль MS SQL ${isEdit ? '(оставьте пустым, чтобы не менять)' : ''}</label><input type="password" id="sf-pass" placeholder="••••••••"></div>
                    <div class="form-group">
                        <label>График по умолчанию для сервера</label>
                        <select id="sf-sched">${scheduleOptionsHtml(srv?.default_schedule_id || '', '— Не задан —')}</select>
                    </div>
                    <div class="form-group">
                        <label>Синхронизация</label>
                        <select id="sf-en">
                            <option value="0" ${!Number(srv?.sync_enabled) ? 'selected' : ''}>Выключена</option>
                            <option value="1" ${Number(srv?.sync_enabled) ? 'selected' : ''}>Включена</option>
                        </select>
                    </div>
                </div>
                <div class="form-grid">
                    <div class="form-group"><label>Ключевые слова «Вход» (через запятую)</label><input type="text" id="sf-in" value="${esc(srv?.entry_keywords || 'вход,in,enter,приход,1')}"></div>
                    <div class="form-group"><label>Ключевые слова «Выход» (через запятую)</label><input type="text" id="sf-out" value="${esc(srv?.exit_keywords || 'выход,out,exit,уход,2')}"></div>
                </div>
                <div class="form-group"><label>SQL-запрос сотрудников (только SELECT)</label><textarea id="sf-eq" rows="5">${esc(srv?.employees_query || '')}</textarea></div>
                <div class="form-group"><label>SQL-запрос проходов (только SELECT, параметры :from_dt и :to_dt)</label><textarea id="sf-evq" rows="5">${esc(srv?.events_query || '')}</textarea></div>
                <button type="submit" class="btn btn-primary">Сохранить настройки</button>
            </form>
        `);
        $('#srv-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const payload = {
                name: $('#sf-name').value,
                host: $('#sf-host').value,
                port: Number($('#sf-port').value),
                instance_name: $('#sf-inst').value,
                database_name: $('#sf-db').value,
                db_driver: $('#sf-drv').value,
                username: $('#sf-user').value,
                password: $('#sf-pass').value,
                default_schedule_id: $('#sf-sched').value || null,
                sync_enabled: Number($('#sf-en').value),
                entry_keywords: $('#sf-in').value,
                exit_keywords: $('#sf-out').value,
                employees_query: $('#sf-eq').value,
                events_query: $('#sf-evq').value,
            };
            try {
                if (isEdit) await api(`/api/servers/${srv.id}`, { method: 'PUT', body: JSON.stringify(payload) });
                else await api('/api/servers', { method: 'POST', body: JSON.stringify(payload) });
                toast('Сервер сохранён');
                closeModal();
                await loadMeta();
                await renderServers();
            } catch (err) { toast(err.message, 'err'); }
        });
    }

    function openInspectModal(srv) {
        openModal(`Диагностика STOP-Net: ${srv.name}`, `
            <p class="small muted">Можно проверить с сохранённым логином или временно ввести другой логин/пароль (например, для первичного осмотра структуры таблиц; без сохранения в БД).</p>
            <div class="form-grid">
                <div class="form-group"><label>Временный логин (опц.)</label><input type="text" id="ins-u" placeholder="${esc(srv.username || 'skud_reader')}"></div>
                <div class="form-group"><label>Временный пароль (опц.)</label><input type="password" id="ins-p" placeholder="Оставьте пустым для сохранённого"></div>
            </div>
            <button class="btn btn-primary btn-sm" id="ins-run">🔍 Выполнить проверку (только SELECT)</button>
            <div id="ins-result" class="mt-16"></div>
        `);

        $('#ins-run').addEventListener('click', async () => {
            const out = $('#ins-result');
            out.innerHTML = `<div class="muted">Подключение к ${esc(srv.host)}:${srv.port}...</div>`;
            try {
                const r = await api(`/api/servers/${srv.id}/test`, {
                    method: 'POST',
                    body: JSON.stringify({ username: $('#ins-u').value, password: $('#ins-p').value }),
                });
                let warnHtml = '';
                if (r.needs_datareader) {
                    warnHtml = `
                        <div class="alert alert-warning">
                            <strong>Недостаточно прав для чтения таблиц сотрудников и событий!</strong><br>
                            Текущий SQL-логин (<code>${esc(r.sql_user)}</code>) видит только ${r.table_count} служебных таблиц (<code>tblUsers</code> и т.п.).<br>
                            Выполните в SSMS на сервере STOP-Net:
                            <pre class="code-box mt-8">CREATE LOGIN skud_reader WITH PASSWORD = 'SkudRead2026!ChangeMe', CHECK_POLICY = OFF;\nUSE ${esc(r.db_name)};\nCREATE USER skud_reader FOR LOGIN skud_reader;\nALTER ROLE db_datareader ADD MEMBER skud_reader;</pre>
                        </div>`;
                }
                const suggestHtml = (r.suggested_employees_query || r.suggested_events_query) ? `
                    <div class="alert alert-success">
                        <strong>Обнаружены таблицы сотрудников/событий!</strong> Можно автоматически подставить найденные SELECT-запросы в настройки этого сервера.
                        <div class="mt-8"><button class="btn btn-success btn-sm" id="ins-apply-sql">Подставить найденные SQL-запросы</button></div>
                    </div>` : '';

                out.innerHTML = `
                    <div class="alert alert-success">
                        <strong>Подключение успешно!</strong> БД: <code>${esc(r.db_name)}</code> · Пользователь: <code>${esc(r.sql_user)}</code> · Видимых таблиц: <strong>${r.table_count}</strong>
                        <div class="small muted mt-8">${esc((r.sql_version || '').split('\n')[0])}</div>
                    </div>
                    ${warnHtml}
                    ${suggestHtml}
                    <h4>Видимые таблицы (${r.tables.length})</h4>
                    <div style="max-height:220px;overflow-y:auto;border:1px solid var(--border);border-radius:8px;padding:8px;">
                        ${r.tables.map((t) => `<div class="small"><code>${esc(t.TABLE_SCHEMA)}.${esc(t.TABLE_NAME)}</code> <span class="muted">(${esc(t.TABLE_TYPE)})</span></div>`).join('')}
                    </div>
                `;

                $('#ins-apply-sql')?.addEventListener('click', async () => {
                    await api(`/api/servers/${srv.id}`, {
                        method: 'PUT',
                        body: JSON.stringify({
                            employees_query: r.suggested_employees_query || srv.employees_query,
                            events_query: r.suggested_events_query || srv.events_query,
                        }),
                    });
                    toast('SQL-запросы обновлены!');
                    closeModal();
                    await renderServers();
                });
            } catch (err) {
                out.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
            }
        });
    }

    async function openServerStructureModal(srv) {
        openModal(`КПП и филиалы: ${srv.name}`, `<div class="muted">Загрузка точек прохода и филиалов...</div>`);
        const loadAndRender = async () => {
            const st = await api(`/api/servers/${srv.id}/structure`);
            const branches = st.branches || [];
            const aps = st.access_points || [];
            const depts = st.departments || [];

            const brOptions = (selId) => {
                let h = `<option value="">— Общий / не привязан —</option>`;
                branches.forEach((b) => {
                    h += `<option value="${b.id}" ${String(selId || '') === String(b.id) ? 'selected' : ''}>${esc(b.name)}</option>`;
                });
                return h;
            };

            $('#modal-body').innerHTML = `
                <div class="alert alert-info small">
                    Отметьте <strong>«Считать как КПП»</strong> только для турникетов / входных проходных. Внутренние двери (лаборатория, офис, склад) при снятой галочке остаются видны в истории проходов, но <strong>не влияют</strong> на время прихода/ухода, опоздания и список «На предприятии».
                </div>

                <h4>1. Филиалы / группы на сервере (${branches.length})</h4>
                <div class="table-wrap mb-12">
                    <table>
                        <thead><tr><th>Филиал / группа</th><th>График по умолчанию</th><th></th></tr></thead>
                        <tbody>
                            ${branches.map((b) => `
                                <tr>
                                    <td><strong>${esc(b.name)}</strong></td>
                                    <td class="small">${esc(b.default_schedule_name || 'По умолчанию сервера')}</td>
                                    <td><button type="button" class="btn btn-danger btn-sm st-br-del" data-id="${b.id}">Удалить</button></td>
                                </tr>
                            `).join('') || `<tr><td colspan="3" class="muted">Филиалы пока не созданы — предприятие работает как единая группа.</td></tr>`}
                        </tbody>
                    </table>
                </div>
                <form id="st-br-form" class="flex gap-8 flex-wrap items-center mb-16">
                    <input type="text" id="st-br-name" placeholder="Новый филиал (напр.: Филиал №2 / Элеватор)" style="flex:1;min-width:220px;" required>
                    <select id="st-br-sched" style="min-width:190px;">${scheduleOptionsHtml('', '— График сервера —')}</select>
                    <button type="submit" class="btn btn-outline btn-sm">+ Добавить филиал</button>
                </form>

                <h4>2. Точки доступа (турникеты КПП и внутренние двери)</h4>
                <div class="table-wrap mb-12">
                    <table>
                        <thead>
                            <tr>
                                <th>Считать КПП</th>
                                <th>Точка в STOP-Net</th>
                                <th>Понятное название (опц.)</th>
                                <th>Филиал</th>
                                <th>Проходов</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${aps.map((ap) => `
                                <tr class="st-ap-row" data-id="${ap.id}">
                                    <td>
                                        <input type="checkbox" class="st-ap-kpp" ${Number(ap.is_kpp) ? 'checked' : ''} style="width:auto;min-width:auto;">
                                    </td>
                                    <td>
                                        <code>${esc(ap.point_name)}</code>
                                        <div class="small muted">${ap.last_pass_at ? 'посл.: ' + esc(ap.last_pass_at) : 'нет проходов'}</div>
                                    </td>
                                    <td><input type="text" class="st-ap-lbl" value="${esc(ap.display_label || '')}" placeholder="${esc(ap.point_name)}"></td>
                                    <td><select class="st-ap-br">${brOptions(ap.branch_id)}</select></td>
                                    <td class="tnum small">${Number(ap.pass_count || 0)}</td>
                                </tr>
                            `).join('') || `<tr><td colspan="5" class="muted">Точки ещё не обнаружены. Выполните синхронизацию или добавьте вручную ниже.</td></tr>`}
                        </tbody>
                    </table>
                </div>

                <div class="form-grid mb-12">
                    <div class="form-group">
                        <label>Добавить точку вручную (точное имя из STOP-Net, опц.)</label>
                        <input type="text" id="st-new-pt" placeholder="Например: Турникет_КПП_2">
                    </div>
                    <div class="form-group">
                        <label>Филиал для новой точки</label>
                        <select id="st-new-br">${brOptions('')}</select>
                    </div>
                </div>
                <div class="flex gap-8 mb-16">
                    <button type="button" class="btn btn-primary" id="st-save-aps">💾 Сохранить настройки КПП</button>
                </div>

                ${depts.length && branches.length ? `
                <h4>3. Быстрая привязка подразделений к филиалам</h4>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Подразделение</th><th>Филиал</th><th></th></tr></thead>
                        <tbody>
                            ${depts.map((d) => `
                                <tr>
                                    <td>${esc(d.name)}</td>
                                    <td><select class="st-dep-br" data-id="${d.id}">${brOptions(d.branch_id)}</select></td>
                                    <td><button type="button" class="btn btn-outline btn-sm st-dep-save" data-id="${d.id}">Применить</button></td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>` : ''}
            `;

            $('#st-br-form')?.addEventListener('submit', async (e) => {
                e.preventDefault();
                try {
                    await api(`/api/servers/${srv.id}/branches`, {
                        method: 'POST',
                        body: JSON.stringify({
                            name: $('#st-br-name').value,
                            default_schedule_id: $('#st-br-sched').value || null,
                        }),
                    });
                    toast('Филиал добавлен');
                    await loadMeta();
                    await loadAndRender();
                } catch (err) { toast(err.message, 'err'); }
            });

            $$('.st-br-del').forEach((b) => b.addEventListener('click', async () => {
                if (!confirm('Удалить этот филиал? Сотрудники и КПП останутся без привязки.')) return;
                try {
                    await api(`/api/branches/${b.dataset.id}`, { method: 'DELETE' });
                    toast('Филиал удалён');
                    await loadMeta();
                    await loadAndRender();
                } catch (err) { toast(err.message, 'err'); }
            }));

            $('#st-save-aps')?.addEventListener('click', async () => {
                const points = $$('.st-ap-row').map((tr) => ({
                    id: Number(tr.dataset.id),
                    is_kpp: tr.querySelector('.st-ap-kpp').checked ? 1 : 0,
                    display_label: tr.querySelector('.st-ap-lbl').value.trim(),
                    branch_id: tr.querySelector('.st-ap-br').value || null,
                }));
                try {
                    await api(`/api/servers/${srv.id}/access-points`, {
                        method: 'PUT',
                        body: JSON.stringify({
                            points,
                            new_point_name: $('#st-new-pt').value.trim(),
                            new_branch_id: $('#st-new-br').value || null,
                            new_is_kpp: 1,
                        }),
                    });
                    toast('Проходные (КПП) и филиалы сохранены!');
                    await loadMeta();
                    await renderServers();
                    await loadAndRender();
                } catch (err) { toast(err.message, 'err'); }
            });

            $$('.st-dep-save').forEach((b) => b.addEventListener('click', async () => {
                const did = b.dataset.id;
                const sel = $(`.st-dep-br[data-id="${did}"]`);
                try {
                    await api(`/api/departments/${did}/schedule`, {
                        method: 'PUT',
                        body: JSON.stringify({ branch_id: sel.value || null }),
                    });
                    toast('Подразделение привязано к филиалу');
                    await loadMeta();
                } catch (err) { toast(err.message, 'err'); }
            }));
        };
        try {
            await loadAndRender();
        } catch (err) {
            $('#modal-body').innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
        }
    }

    function openConnectGuideModal() {
        openModal('Инструкция: подключение нового сервера STOP-Net 4.0', `
            <div class="guide-block">
                <h4>Параметры для автоподстановки в скрипты</h4>
                <p class="small muted">Введите логин, пароль и параметры сервера — все команды ниже обновятся автоматически (данные никуда не отправляются):</p>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Логин Read-Only</label>
                        <input type="text" id="cg-login" value="skud_reader" placeholder="skud_reader">
                    </div>
                    <div class="form-group">
                        <label>Пароль</label>
                        <div class="cg-pass-row">
                            <input type="text" id="cg-pass" value="" placeholder="Введите пароль или нажмите «Сгенерировать»">
                            <button type="button" class="btn btn-outline btn-sm" id="cg-gen-pass" title="Сгенерировать безопасный пароль">🎲 Сгенерировать</button>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Инстанс MS SQL <span class="small muted">(пусто = MSSQLSERVER)</span></label>
                        <input type="text" id="cg-inst" value="MSSQLSERVER2019" placeholder="MSSQLSERVER2019">
                    </div>
                    <div class="form-group">
                        <label>Имя БД</label>
                        <input type="text" id="cg-db" value="StopNet4" placeholder="StopNet4">
                    </div>
                    <div class="form-group">
                        <label>IP сервера STOP-Net</label>
                        <input type="text" id="cg-ip" value="" placeholder="10.61.43.243">
                    </div>
                    <div class="form-group">
                        <label>Порт MS SQL</label>
                        <input type="text" id="cg-port" value="" placeholder="49736">
                    </div>
                    <div class="form-group">
                        <label>IP веб-сервера HestiaCP</label>
                        <input type="text" id="cg-webip" value="192.168.67.2" placeholder="192.168.67.2">
                    </div>
                </div>
            </div>

            <div class="guide-block">
                <h4>Шаг 1. Создайте Read-Only пользователя на сервере STOP-Net (MS SQL)</h4>
                <p class="small muted">Откройте на сервере предприятия <strong>PowerShell от имени Администратора</strong>:</p>
                <div class="code-head">
                    <span class="small muted">Обычный запуск (если у вас есть права sysadmin в SQL Server)</span>
                    <button type="button" class="btn btn-outline btn-sm cg-copy-btn" data-copy="cg-code-1a">📋 Копировать</button>
                </div>
                <pre class="code-box small" id="cg-code-1a"></pre>
                <div class="code-head mt-8">
                    <span class="small muted">Если Windows-авторизация <code>-E</code> не пускает и пароль <code>sa</code> неизвестен (через Single-User <code>/mSQLCMD</code>)</span>
                    <button type="button" class="btn btn-outline btn-sm cg-copy-btn" data-copy="cg-code-1b">📋 Копировать</button>
                </div>
                <pre class="code-box small" id="cg-code-1b"></pre>
            </div>

            <div class="guide-block">
                <h4>Шаг 2. Проверьте порт и брандмауэр Windows на сервере STOP-Net</h4>
                <div class="code-head">
                    <span class="small muted">Узнать динамический TCP-порт инстанса и открыть правило в Firewall для IP веб-сервера</span>
                    <button type="button" class="btn btn-outline btn-sm cg-copy-btn" data-copy="cg-code-2">📋 Копировать</button>
                </div>
                <pre class="code-box small" id="cg-code-2"></pre>
            </div>

            <div class="guide-block">
                <h4>Шаг 3. Проверка с веб-сервера HestiaCP (по SSH)</h4>
                <div class="code-head">
                    <span class="small muted">Проверка порта и тестовое подключение к MS SQL из PHP</span>
                    <button type="button" class="btn btn-outline btn-sm cg-copy-btn" data-copy="cg-code-3">📋 Копировать</button>
                </div>
                <pre class="code-box small" id="cg-code-3"></pre>
            </div>

            <div class="guide-block">
                <h4>Шаг 4. Добавление в панель СКУД и настройка КПП / филиалов</h4>
                <ol class="small" style="margin:6px 0 0 18px;padding:0;">
                    <li>Нажмите <strong>«+ Добавить предприятие»</strong>, укажите IP, порт (или <code>0</code> + имя инстанса), БД <code id="cg-step4-db">StopNet4</code>, логин <code id="cg-step4-login">skud_reader</code> и заданный пароль.</li>
                    <li>Нажмите <strong>«🔍 Проверить и осмотреть БД»</strong> → <strong>«Подставить найденные SQL-запросы»</strong> (автоматически найдёт <code>tblEmployees</code> и <code>tblEvents_*</code>).</li>
                    <li>Включите синхронизацию и нажмите <strong>«🔄 Синхр. (7 дн)»</strong>.</li>
                    <li>Нажмите <strong>«🚪 КПП и филиалы»</strong>: снимите галочки со всех внутренних дверей (оставьте только проходные/турникеты КПП) и при желании разбейте точки по филиалам.</li>
                </ol>
            </div>
        `);

        const escSqlId = (s) => s.replace(/]/g, ']]');
        const escSqlStr = (s) => s.replace(/'/g, "''");
        const escPsDq = (s) => s.replace(/`/g, '``').replace(/"/g, '\\"').replace(/\$/g, '`$');
        const toPsSqlId = (s) => escPsDq(escSqlId(s));
        const toPsSqlStr = (s) => escPsDq(escSqlStr(s));
        const toBashPhpSingle = (s) => s.replace(/\\/g, '\\\\').replace(/'/g, "\\'").replace(/"/g, '\\"').replace(/\$/g, '\\$').replace(/`/g, '\\`');

        function updateGuideScripts() {
            const login = ($('#cg-login')?.value || '').trim() || 'skud_reader';
            const pass = ($('#cg-pass')?.value || '') || 'ЗадайтеСложныйПароль';
            const inst = ($('#cg-inst')?.value || '').trim();
            const db = ($('#cg-db')?.value || '').trim() || 'StopNet4';
            const ip = ($('#cg-ip')?.value || '').trim() || 'IP_СЕРВЕРА';
            const portRaw = ($('#cg-port')?.value || '').trim();
            const port = portRaw || 'ПОРТ';
            const webIp = ($('#cg-webip')?.value || '').trim() || '192.168.67.2';

            const sqlTarget = inst ? `.\\${inst}` : '.';
            const svcName = inst ? `MSSQL$${inst}` : 'MSSQLSERVER';
            const svcQuoted = `'${svcName.replace(/'/g, "''")}'`;

            const loginId = toPsSqlId(login);
            const loginStr = toPsSqlStr(login);
            const passStr = toPsSqlStr(pass);
            const dbId = toPsSqlId(db);
            const sqlLine1 = `sqlcmd -S '${sqlTarget.replace(/'/g, "''")}' -E -Q "IF NOT EXISTS (SELECT 1 FROM sys.server_principals WHERE name='${loginStr}') CREATE LOGIN [${loginId}] WITH PASSWORD=N'${passStr}', CHECK_POLICY=OFF, DEFAULT_DATABASE=[${dbId}]; ELSE ALTER LOGIN [${loginId}] WITH PASSWORD=N'${passStr}', CHECK_POLICY=OFF;"`;
            const sqlLine2 = `sqlcmd -S '${sqlTarget.replace(/'/g, "''")}' -E -d "${escPsDq(db)}" -Q "IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name='${loginStr}') CREATE USER [${loginId}] FOR LOGIN [${loginId}]; ALTER ROLE [db_datareader] ADD MEMBER [${loginId}]; PRINT 'DONE_OK';"`;

            $('#cg-code-1a').textContent = `${sqlLine1}\n${sqlLine2}`;
            $('#cg-code-1b').textContent = `net stop ${svcQuoted} /y\nnet start ${svcQuoted} /mSQLCMD\n${sqlLine1}\n${sqlLine2}\nnet stop ${svcQuoted} /y\nnet start ${svcQuoted}`;

            let fwPorts = '1433,49736';
            if (/^\d+$/.test(portRaw)) {
                fwPorts = portRaw === '1433' ? '1433' : `1433,${portRaw}`;
            }
            $('#cg-code-2').textContent = `Get-NetTCPConnection -State Listen | Where-Object { (Get-Process -Id $_.OwningProcess -ErrorAction SilentlyContinue).Name -eq 'sqlservr' } | Select LocalPort\nNew-NetFirewallRule -DisplayName "SKUD ReadOnly SQL" -Direction Inbound -Protocol TCP -LocalPort ${fwPorts} -RemoteAddress ${webIp} -Action Allow`;

            $('#cg-code-3').textContent = `timeout 3 bash -c 'cat < /dev/null > /dev/tcp/${ip}/${port}' && echo "PORT_OPEN" || echo "PORT_CLOSED"\nTDSVER=7.4 php -r "new PDO('dblib:version=7.4;host=${toBashPhpSingle(ip)}:${toBashPhpSingle(port)};dbname=${toBashPhpSingle(db)};charset=UTF-8', '${toBashPhpSingle(login)}', '${toBashPhpSingle(pass)}'); echo 'CONNECTED_OK' . PHP_EOL;"`;

            $('#cg-step4-db').textContent = db;
            $('#cg-step4-login').textContent = login;
        }

        ['#cg-login', '#cg-pass', '#cg-inst', '#cg-db', '#cg-ip', '#cg-port', '#cg-webip'].forEach((sel) => {
            $(sel)?.addEventListener('input', updateGuideScripts);
        });

        $('#cg-gen-pass')?.addEventListener('click', () => {
            const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789_#';
            const buf = new Uint32Array(8);
            if (window.crypto?.getRandomValues) {
                window.crypto.getRandomValues(buf);
            } else {
                for (let i = 0; i < buf.length; i++) buf[i] = Math.floor(Math.random() * chars.length);
            }
            let suffix = '';
            for (let i = 0; i < buf.length; i++) suffix += chars[buf[i] % chars.length];
            $('#cg-pass').value = `Skud2026#${suffix}`;
            updateGuideScripts();
        });

        $$('.cg-copy-btn').forEach((btn) => btn.addEventListener('click', async () => {
            const target = $(`#${btn.dataset.copy}`);
            const text = target ? target.textContent : '';
            if (!text) return;
            try {
                if (navigator.clipboard?.writeText) {
                    await navigator.clipboard.writeText(text);
                } else {
                    const ta = document.createElement('textarea');
                    ta.value = text;
                    ta.style.position = 'fixed';
                    ta.style.opacity = '0';
                    document.body.appendChild(ta);
                    ta.select();
                    document.execCommand('copy');
                    ta.remove();
                }
                toast('Скрипт скопирован в буфер');
            } catch (_) {
                const ta = document.createElement('textarea');
                ta.value = text;
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                ta.remove();
                toast('Скрипт скопирован в буфер');
            }
        }));

        updateGuideScripts();
    }

    // ==================== TELEGRAM LINK & DIGITAL NOTE MODALS ====================
    function openTelegramLinkModal(empId, empName, defaultDate, defaultCategory = 'late_reason') {
        const dt = defaultDate || new Date().toISOString().slice(0, 10);
        openModal(`Ссылка в Telegram: ${empName}`, `
            <form id="tg-link-form">
                <div class="form-grid">
                    <div class="form-group">
                        <label>Дата события</label>
                        <input type="date" id="tgl-date" value="${esc(dt)}" required>
                    </div>
                    <div class="form-group">
                        <label>Причина / тип по умолчанию</label>
                        <select id="tgl-cat">
                            <option value="late_reason" ${defaultCategory === 'late_reason' ? 'selected' : ''}>Причина опоздания</option>
                            <option value="field_trip" ${defaultCategory === 'field_trip' ? 'selected' : ''}>Служебный выезд / поездка</option>
                            <option value="absence_reason" ${defaultCategory === 'absence_reason' ? 'selected' : ''}>Причина отсутствия</option>
                            <option value="early_leave" ${defaultCategory === 'early_leave' ? 'selected' : ''}>Ранний уход</option>
                            <option value="remote_work" ${defaultCategory === 'remote_work' ? 'selected' : ''}>Удалённая работа</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Срок действия ссылки (часов)</label>
                        <input type="number" id="tgl-hours" value="72" min="1" max="336">
                    </div>
                </div>
                <div class="form-group">
                    <label>Комментарий от КПП / инициатора (увидит сотрудник)</label>
                    <input type="text" id="tgl-kpp" placeholder="Например: Зафиксирован поздний приход в 08:42 на КПП №1">
                </div>
                <button type="submit" class="btn btn-tg">🔗 Сформировать ссылку</button>
            </form>
            <div id="tgl-result" class="mt-16"></div>
        `);

        $('#tg-link-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                const res = await api('/api/form-links', {
                    method: 'POST',
                    body: JSON.stringify({
                        employee_id: empId,
                        work_date: $('#tgl-date').value,
                        default_category: $('#tgl-cat').value,
                        hours_valid: Number($('#tgl-hours').value),
                        kpp_comment: $('#tgl-kpp').value,
                    }),
                });
                $('#tgl-result').innerHTML = `
                    <div class="alert alert-success">
                        <strong>Ссылка готова!</strong> Действует до ${esc(res.expires_at)}.
                        <div class="mt-8"><input type="text" id="tgl-url-box" value="${esc(res.url)}" readonly></div>
                        <div class="flex gap-8 flex-wrap mt-12">
                            <button type="button" class="btn btn-outline btn-sm" id="tgl-copy-url">📋 Копировать ссылку</button>
                            <button type="button" class="btn btn-outline btn-sm" id="tgl-copy-text">📋 Копировать текст сообщения</button>
                            <a href="${esc(res.telegram_share_url)}" target="_blank" rel="noopener" class="btn btn-tg btn-sm">✈️ Отправить в Telegram</a>
                        </div>
                    </div>
                `;
                $('#tgl-copy-url').addEventListener('click', async () => {
                    await navigator.clipboard?.writeText(res.url).catch(() => {});
                    toast('Ссылка скопирована');
                });
                $('#tgl-copy-text').addEventListener('click', async () => {
                    await navigator.clipboard?.writeText(res.share_text).catch(() => {});
                    toast('Текст для Telegram скопирован');
                });
            } catch (err) { toast(err.message, 'err'); }
        });
    }

    function openAddNoteModal(empId, empName, defaultDate) {
        const dt = defaultDate || new Date().toISOString().slice(0, 10);
        openModal(`Записать выезд / комментарий: ${empName}`, `
            <form id="note-add-form">
                <div class="form-grid">
                    <div class="form-group"><label>Дата</label><input type="date" id="na-date" value="${esc(dt)}" required></div>
                    <div class="form-group">
                        <label>Категория</label>
                        <select id="na-cat">
                            <option value="field_trip">Служебный выезд / поездка</option>
                            <option value="late_reason">Причина опоздания</option>
                            <option value="absence_reason">Причина отсутствия</option>
                            <option value="early_leave">Ранний уход</option>
                            <option value="remote_work">Работа на объекте / удалённо</option>
                            <option value="other">Другое</option>
                        </select>
                    </div>
                    <div class="form-group"><label>Время с (24ч, опц.)</label>${time24Input('id="na-from" class="time24"', '', 'ЧЧ:ММ')}</div>
                    <div class="form-group"><label>Время по (24ч, опц.)</label>${time24Input('id="na-to" class="time24"', '', 'ЧЧ:ММ')}</div>
                </div>
                <div class="form-group"><label>Куда выезд / объект (если выезд)</label><input type="text" id="na-dest" placeholder="Например: Новая Почта, клиент, цех №2..."></div>
                <div class="form-group"><label>Комментарий *</label><textarea id="na-comment" rows="3" required placeholder="Подробное описание причины..."></textarea></div>
                ${canEdit() ? `
                <div class="form-group">
                    <label>Сразу применить к табелю (опционально)</label>
                    <select id="na-ovr">
                        <option value="">Только сохранить комментарий</option>
                        <option value="excused_late">Уважительное опоздание (не учитывать в опозданиях)</option>
                        <option value="business_trip">Отметить день как Командировка</option>
                        <option value="day_off">Отметить день как Отгул</option>
                    </select>
                </div>` : ''}
                <button type="submit" class="btn btn-primary">Сохранить запись</button>
            </form>
        `);
        $('#note-add-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                await api('/api/notes', {
                    method: 'POST',
                    body: JSON.stringify({
                        employee_id: empId,
                        work_date: $('#na-date').value,
                        category: $('#na-cat').value,
                        time_from: $('#na-from').value,
                        time_to: $('#na-to').value,
                        destination: $('#na-dest').value,
                        comment: $('#na-comment').value,
                        apply_override: $('#na-ovr') ? $('#na-ovr').value : '',
                    }),
                });
                toast('Комментарий сохранён');
                closeModal();
                await loadMeta();
                await switchView(state.view);
            } catch (err) { toast(err.message, 'err'); }
        });
    }

    function renderAddendaHtml(addenda) {
        if (!addenda || !addenda.length) return '';
        return `<div class="addenda-list">${addenda.map((a) => `
            <div class="addendum-item">
                <div class="small muted tnum">➕ Дописано <strong>${esc(a.created_at)}</strong> · ${esc(a.author_name)}</div>
                <div class="mt-8" style="margin-top:3px;">${esc(a.comment)}</div>
            </div>
        `).join('')}</div>`;
    }

    function openAddendumModal(noteId, empName) {
        openModal(`Дописать комментарий: ${empName}`, `
            <p class="small muted">Основной комментарий остаётся неизменным в истории. Ваше уточнение будет добавлено ниже с точной датой и временем.</p>
            <form id="addendum-form">
                <div class="form-group">
                    <label>Дополнительный комментарий / уточнение по дате или времени *</label>
                    <textarea id="addm-text" rows="3" required placeholder="Например: Ошиблись с числом — выезд перенесён на 08.12, уточнённое время 10:00–14:30..."></textarea>
                </div>
                <button type="submit" class="btn btn-primary">➕ Добавить уточнение</button>
            </form>
        `);
        $('#addendum-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                await api(`/api/notes/${noteId}/addenda`, {
                    method: 'POST',
                    body: JSON.stringify({ comment: $('#addm-text').value }),
                });
                toast('Дополнительный комментарий добавлен');
                closeModal();
                await switchView(state.view);
            } catch (err) { toast(err.message, 'err'); }
        });
    }

    // ==================== 7.5. KPP / EXPLANATIONS & FIELD TRIPS ====================
    async function renderNotes() {
        const f = state.filters;
        const nf = state.notesFilter;
        const qs = new URLSearchParams({ status: nf.status, category: nf.category, server_id: f.serverId, branch_id: f.branchId });
        const [notesRes, empRes, linksRes] = await Promise.all([
            api(`/api/notes?${qs.toString()}`),
            api(`/api/employees?server_id=${encodeURIComponent(f.serverId)}&branch_id=${encodeURIComponent(f.branchId)}`),
            api('/api/form-links'),
        ]);
        const notes = notesRes.notes || [];
        const employees = empRes.employees || [];
        const links = linksRes.links || [];

        const authorLabels = {
            panel: 'Панель',
            guard: 'Охрана КПП',
            employee_link: 'Сотрудник (Telegram-ссылка)',
            manager_link: 'Руководитель (ссылка)',
        };
        const statusLabels = {
            pending: 'На проверке',
            approved: 'Подтверждено',
            rejected: 'Отклонено',
            cancelled: 'Отменено',
        };

        $('#view-container').innerHTML = `
            <div class="page-head">
                <div>
                    <h2>КПП, выезды и объяснительные</h2>
                    <div class="page-sub">Цифровые причины опозданий, отсутствий и служебных выездов · Ссылки для отправки в Telegram</div>
                </div>
            </div>

            ${canKpp() ? `
            <div class="card">
                <div class="card-header"><h3>Быстрое действие для КПП / руководителя</h3></div>
                <div class="card-body">
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Выберите сотрудника</label>
                            <select id="kpp-emp">
                                ${employees.map((e) => `<option value="${e.id}">${esc(e.full_name)} (${esc(e.department_name || '')})</option>`).join('')}
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Дата</label>
                            <input type="date" id="kpp-date" value="${new Date().toISOString().slice(0, 10)}">
                        </div>
                        <div class="form-group">
                            <label>Тип события</label>
                            <select id="kpp-cat">
                                <option value="field_trip">Служебный выезд / поездка</option>
                                <option value="late_reason">Причина опоздания</option>
                                <option value="absence_reason">Причина отсутствия</option>
                                <option value="early_leave">Ранний уход</option>
                            </select>
                        </div>
                    </div>
                    <div class="flex gap-8 flex-wrap">
                        <button class="btn btn-tg btn-sm" id="kpp-gen-link">✈️ Сформировать ссылку для Telegram</button>
                        <button class="btn btn-primary btn-sm" id="kpp-add-note">✍️ Записать выезд / комментарий сразу</button>
                        <button class="btn btn-outline btn-sm" id="kpp-open-prof">👤 Открыть историю сотрудника</button>
                    </div>
                </div>
            </div>` : ''}

            <div class="toolbar">
                <label class="small muted">Статус:</label>
                <select id="nf-status">
                    <option value="all" ${nf.status === 'all' ? 'selected' : ''}>Все</option>
                    <option value="pending" ${nf.status === 'pending' ? 'selected' : ''}>На проверке</option>
                    <option value="approved" ${nf.status === 'approved' ? 'selected' : ''}>Подтверждено</option>
                    <option value="rejected" ${nf.status === 'rejected' ? 'selected' : ''}>Отклонено</option>
                    <option value="cancelled" ${nf.status === 'cancelled' ? 'selected' : ''}>Отменено</option>
                </select>
                <label class="small muted">Категория:</label>
                <select id="nf-cat">
                    <option value="all" ${nf.category === 'all' ? 'selected' : ''}>Все</option>
                    <option value="field_trip" ${nf.category === 'field_trip' ? 'selected' : ''}>Служебный выезд</option>
                    <option value="late_reason" ${nf.category === 'late_reason' ? 'selected' : ''}>Причина опоздания</option>
                    <option value="absence_reason" ${nf.category === 'absence_reason' ? 'selected' : ''}>Причина отсутствия</option>
                    <option value="early_leave" ${nf.category === 'early_leave' ? 'selected' : ''}>Ранний уход</option>
                    <option value="remote_work" ${nf.category === 'remote_work' ? 'selected' : ''}>Удалённо / на объекте</option>
                </select>
            </div>

            <div>
                ${notes.map((n) => `
                    <div class="note-card ${esc(n.status)}">
                        <div class="flex justify-between flex-wrap gap-8">
                            <div>
                                <a href="#employee/${n.employee_id}" class="emp-link" data-profile="${n.employee_id}">${esc(n.full_name)}</a>
                                <span class="small muted"> · ${esc(n.department_name || '')} · Дата: <strong class="tnum">${esc(n.work_date)}</strong></span>
                            </div>
                            <div class="flex gap-8 items-center">
                                <span class="badge badge-vacation">${esc(n.category_label)}</span>
                                <span class="badge badge-${esc(n.status)}">${esc(statusLabels[n.status] || n.status)}</span>
                            </div>
                        </div>
                        <div class="mt-8">
                            ${n.destination ? `<div class="small"><strong>Куда / объект:</strong> ${esc(n.destination)}</div>` : ''}
                            ${n.time_from || n.time_to ? `<div class="small"><strong>Время:</strong> ${esc(n.time_from || '?')} – ${esc(n.time_to || '?')}</div>` : ''}
                            <div class="mt-8">${esc(n.comment)}</div>
                            ${n.review_comment ? `<div class="small muted mt-8"><em>${esc(n.review_comment)}</em></div>` : ''}
                            ${renderAddendaHtml(n.addenda)}
                        </div>
                        <div class="flex justify-between items-center flex-wrap gap-8 mt-12 small muted">
                            <div>
                                Автор: <strong>${esc(n.author_name)}</strong> (${esc(authorLabels[n.author_type] || n.author_type)}) · ${esc(n.created_at)}
                                ${n.reviewer_name ? ` · Проверил: ${esc(n.reviewer_name)}` : ''}
                            </div>
                            <div class="flex gap-8 flex-wrap">
                                ${canKpp() && n.status !== 'cancelled' ? `<button class="btn btn-outline btn-sm n-addendum" data-id="${n.id}" data-name="${esc(n.full_name)}">➕ Дописать</button>` : ''}
                                ${canKpp() && n.status !== 'cancelled' ? `<button class="btn btn-outline btn-sm n-cancel" data-id="${n.id}">🚫 Отменить</button>` : ''}
                                ${canEdit() && n.status !== 'approved' && n.status !== 'cancelled' ? `<button class="btn btn-success btn-sm n-approve" data-id="${n.id}" data-ovr="">✓ Подтвердить</button>` : ''}
                                ${canEdit() && n.status !== 'approved' && n.status !== 'cancelled' ? `<button class="btn btn-outline btn-sm n-approve" data-id="${n.id}" data-ovr="excused_late">✓ Подтв. и снять опоздание</button>` : ''}
                                ${canEdit() && n.status !== 'rejected' && n.status !== 'cancelled' ? `<button class="btn btn-outline btn-sm n-reject" data-id="${n.id}">✕ Отклонить</button>` : ''}
                                ${canEdit() ? `<button class="btn btn-danger btn-sm n-del" data-id="${n.id}">Удалить</button>` : ''}
                            </div>
                        </div>
                    </div>
                `).join('') || `<div class="card"><div class="card-body muted">Записей пока нет.</div></div>`}
            </div>

            <div class="card mt-16">
                <div class="card-header"><h3>Последние сформированные ссылки для Telegram (${links.length})</h3></div>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Создана</th><th>Сотрудник</th><th>Дата</th><th>Создал</th><th>Статус</th><th>Действия</th></tr></thead>
                        <tbody>
                            ${links.map((l) => `
                                <tr>
                                    <td class="small tnum">${esc(l.created_at)}</td>
                                    <td><a href="#employee/${l.employee_id}" class="emp-link" data-profile="${l.employee_id}">${esc(l.full_name)}</a></td>
                                    <td class="tnum">${esc(l.work_date)}</td>
                                    <td class="small">${esc(l.creator_name || '—')}</td>
                                    <td>${l.used_at ? `<span class="badge badge-on_time">Заполнена</span>` : `<span class="badge badge-pending">Ожидает ответа</span>`}</td>
                                    <td>
                                        <div class="flex gap-8">
                                            <button class="btn btn-outline btn-sm copy-lnk" data-url="${esc(l.url)}">📋 Копировать</button>
                                            ${canKpp() ? `<button class="btn btn-danger btn-sm del-lnk" data-id="${l.id}">✕ Удалить</button>` : ''}
                                        </div>
                                    </td>
                                </tr>
                            `).join('') || `<tr><td colspan="6" class="muted">Ссылки ещё не создавались</td></tr>`}
                        </tbody>
                    </table>
                </div>
            </div>
        `;

        $('#nf-status').addEventListener('change', (e) => { state.notesFilter.status = e.target.value; renderNotes(); });
        $('#nf-cat').addEventListener('change', (e) => { state.notesFilter.category = e.target.value; renderNotes(); });
        $$('#view-container .emp-link').forEach((a) => a.addEventListener('click', (e) => { e.preventDefault(); openEmployeeProfile(Number(a.dataset.profile)); }));
        $$('.copy-lnk').forEach((b) => b.addEventListener('click', async () => {
            await navigator.clipboard?.writeText(b.dataset.url).catch(() => {});
            toast('Ссылка скопирована');
        }));

        if (canKpp() && employees.length) {
            const selEmp = () => {
                const opt = $('#kpp-emp').selectedOptions[0];
                return { id: Number($('#kpp-emp').value), name: opt ? opt.textContent : '' };
            };
            $('#kpp-gen-link').addEventListener('click', () => {
                const e = selEmp();
                openTelegramLinkModal(e.id, e.name, $('#kpp-date').value, $('#kpp-cat').value);
            });
            $('#kpp-add-note').addEventListener('click', () => {
                const e = selEmp();
                openAddNoteModal(e.id, e.name, $('#kpp-date').value);
            });
            $('#kpp-open-prof').addEventListener('click', () => openEmployeeProfile(selEmp().id));
        }

        $$('.n-approve').forEach((b) => b.addEventListener('click', async () => {
            try {
                await api(`/api/notes/${b.dataset.id}/review`, {
                    method: 'POST',
                    body: JSON.stringify({ status: 'approved', apply_override: b.dataset.ovr || '' }),
                });
                toast('Подтверждено');
                await loadMeta();
                await renderNotes();
            } catch (err) { toast(err.message, 'err'); }
        }));
        $$('.n-reject').forEach((b) => b.addEventListener('click', async () => {
            try {
                await api(`/api/notes/${b.dataset.id}/review`, {
                    method: 'POST',
                    body: JSON.stringify({ status: 'rejected' }),
                });
                toast('Отклонено');
                await loadMeta();
                await renderNotes();
            } catch (err) { toast(err.message, 'err'); }
        }));
        $$('.n-del').forEach((b) => b.addEventListener('click', async () => {
            if (!confirm('Удалить запись полностью?')) return;
            try {
                await api(`/api/notes/${b.dataset.id}`, { method: 'DELETE' });
                toast('Удалено');
                await loadMeta();
                await renderNotes();
            } catch (err) { toast(err.message, 'err'); }
        }));
        $$('.n-addendum').forEach((b) => b.addEventListener('click', () => openAddendumModal(Number(b.dataset.id), b.dataset.name)));
        $$('.n-cancel').forEach((b) => b.addEventListener('click', async () => {
            if (!confirm('Отменить этот комментарий (останется в истории со статусом «Отменено»)?')) return;
            try {
                await api(`/api/notes/${b.dataset.id}/cancel`, { method: 'POST', body: '{}' });
                toast('Комментарий отменён');
                await loadMeta();
                await renderNotes();
            } catch (err) { toast(err.message, 'err'); }
        }));
        $$('.del-lnk').forEach((b) => b.addEventListener('click', async () => {
            if (!confirm('Удалить эту ссылку?')) return;
            try {
                await api(`/api/form-links/${b.dataset.id}`, { method: 'DELETE' });
                toast('Ссылка удалена');
                await renderNotes();
            } catch (err) { toast(err.message, 'err'); }
        }));
    }

    // ==================== 7.6. EMPLOYEE FULL PROFILE & HISTORY ====================
    async function renderEmployeeProfile(empId) {
        const to = new Date().toISOString().slice(0, 10);
        const fromDt = new Date();
        fromDt.setDate(fromDt.getDate() - (state.profileDays - 1));
        const from = fromDt.toISOString().slice(0, 10);

        const data = await api(`/api/employees/${empId}/profile?from=${from}&to=${to}`);
        const e = data.employee;
        const s = data.summary;
        const onlyViolationsState = { active: false };
        let activeTab = state.profileDefaultTab || 'attendance';
        state.profileDefaultTab = null;

        $('#view-container').innerHTML = `
            <div class="page-head">
                <div>
                    <div class="small muted mb-12"><a href="#dashboard" id="prof-back" class="emp-link">← Назад к дашборду</a></div>
                    <h2>${esc(e.full_name)}</h2>
                    <div class="page-sub">
                        ${esc(e.position || 'Должность не указана')} · ${esc(e.department_name || 'Без отдела')} · ${esc(e.server_name || '')}
                        ${e.tab_number ? ` · Таб. № ${esc(e.tab_number)}` : ''}
                        ${e.card_number ? ` · Карта: ${esc(e.card_number)}` : ''}
                    </div>
                </div>
                <div class="flex gap-8 flex-wrap">
                    ${canEdit() ? `<button class="btn btn-outline btn-sm" id="prof-cfg-btn">⚙️ Настроить график / режим</button>` : ''}
                    ${canKpp() ? `<button class="btn btn-tg btn-sm" id="prof-tg-btn">✈️ Ссылка в Telegram</button>` : ''}
                    ${canKpp() ? `<button class="btn btn-primary btn-sm" id="prof-note-btn">✍️ Записать выезд / комментарий</button>` : ''}
                </div>
            </div>

            <div class="toolbar">
                <span class="small muted">Период истории:</span>
                <button class="chip ${state.profileDays === 30 ? 'active' : ''}" data-days="30">30 дней</button>
                <button class="chip ${state.profileDays === 90 ? 'active' : ''}" data-days="90">90 дней</button>
                <button class="chip ${state.profileDays === 180 ? 'active' : ''}" data-days="180">180 дней</button>
                <button class="chip ${state.profileDays === 365 ? 'active' : ''}" data-days="365">1 год</button>
                <span class="small muted" style="margin-left:auto;">График: <strong>${esc(e.schedule_name || 'По умолчанию')}</strong></span>
            </div>

            <div class="kpi-grid">
                <div class="kpi-card green"><div class="kpi-label">Пунктуальность</div><div class="kpi-value">${s.punctuality_pct}%</div><div class="kpi-sub">Явок: ${s.attended} из ${s.workdays} дн.</div></div>
                <div class="kpi-card amber"><div class="kpi-label">Опозданий</div><div class="kpi-value">${s.late_count}</div><div class="kpi-sub">Суммарно ${s.late_minutes} мин.</div></div>
                <div class="kpi-card red"><div class="kpi-label">Прогулов</div><div class="kpi-value">${s.absent_count}</div><div class="kpi-sub">Ранних уходов: ${s.early_leave_count}</div></div>
                <div class="kpi-card blue"><div class="kpi-label">Выездов / Заметок</div><div class="kpi-value">${s.notes_count}</div><div class="kpi-sub">Выездов: ${s.field_trips_count} · На проверке: ${s.pending_notes_count}</div></div>
                <div class="kpi-card"><div class="kpi-label">Отработано часов</div><div class="kpi-value">${Math.round(s.worked_minutes / 60)}ч</div><div class="kpi-sub">План: ${Math.round(s.planned_minutes / 60)}ч</div></div>
            </div>

            <div class="tabs">
                <button class="tab-btn ${activeTab === 'attendance' ? 'active' : ''}" data-tab="attendance">📅 История явок и опозданий (${data.days.length})</button>
                <button class="tab-btn ${activeTab === 'notes' ? 'active' : ''}" data-tab="notes">💬 Комментарии и выезды (${data.notes.length})</button>
                <button class="tab-btn ${activeTab === 'schedules' ? 'active' : ''}" data-tab="schedules">⏰ История графиков и отпуска</button>
                <button class="tab-btn ${activeTab === 'settings' ? 'active' : ''}" data-tab="settings">⚙️ Настройки режима и графика</button>
            </div>

            <div id="prof-tab-body"></div>
        `;

        const renderProfTab = () => {
            const box = $('#prof-tab-body');
            if (activeTab === 'attendance') {
                const rows = onlyViolationsState.active
                    ? data.days.filter((d) => d.late_minutes > 0 || d.early_leave_minutes > 0 || d.status === 'absent' || (d.notes && d.notes.length))
                    : data.days;
                box.innerHTML = `
                    <div class="card">
                        <div class="card-header">
                            <h3>Посещаемость по дням (${esc(data.from)} — ${esc(data.to)})</h3>
                            <label class="small flex items-center gap-8" style="cursor:pointer;">
                                <input type="checkbox" id="prof-only-viol" ${onlyViolationsState.active ? 'checked' : ''} style="width:auto;">
                                Показать только опоздания, прогулы и комментарии
                            </label>
                        </div>
                        <div class="table-wrap">
                            <table class="table-compact">
                                <thead><tr><th>Дата</th><th>График / План</th><th>Приход</th><th>Уход</th><th>Отработано</th><th>Опоздание</th><th>Статус</th><th>Комментарии / Причины</th></tr></thead>
                                <tbody>
                                    ${rows.map((d) => {
                                        const notesStr = (d.notes || []).map((n) => `<div class="small">💬 <strong>${esc(n.author_name)}:</strong> ${esc(n.comment)}</div>`).join('');
                                        return `
                                        <tr class="row-click" data-date="${esc(d.date)}">
                                            <td class="tnum"><strong>${esc(d.date)}</strong></td>
                                            <td class="small tnum">${d.planned_start ? `${esc(d.planned_start)}–${esc(d.planned_end)}${d.overnight ? ' (+1д)' : ''}${d.schedule_name ? `<div class="small muted">${esc(d.schedule_name)}</div>` : ''}` : (d.attendance_mode === 'free' ? 'Свободный' : 'Выходной')}</td>
                                            <td class="tnum"><strong>${esc(d.first_in || '—')}</strong></td>
                                            <td class="tnum">${esc(d.last_out || '—')}</td>
                                            <td class="tnum">${d.worked_minutes > 0 ? fmtHM(d.worked_minutes) : '—'}</td>
                                            <td class="tnum">${d.late_minutes > 0 ? `<span class="badge badge-late">+${d.late_minutes} мин</span>` : '—'}</td>
                                            <td><span class="badge badge-${esc(d.status)}">${esc(d.status_label)}</span></td>
                                            <td>${notesStr || (d.override_comment ? `<span class="small muted">${esc(d.override_comment)}</span>` : '—')}</td>
                                        </tr>`;
                                    }).join('') || `<tr><td colspan="8" class="muted">Нет записей</td></tr>`}
                                </tbody>
                            </table>
                        </div>
                    </div>
                `;
                $('#prof-only-viol').addEventListener('change', (ev) => {
                    onlyViolationsState.active = ev.target.checked;
                    renderProfTab();
                });
                $$('#prof-tab-body tr.row-click').forEach((tr) => tr.addEventListener('click', () => openEmployeeDayModal(empId, tr.dataset.date)));
            } else if (activeTab === 'notes') {
                const stLbl = { approved: 'Подтверждено', rejected: 'Отклонено', cancelled: 'Отменено', pending: 'На проверке' };
                box.innerHTML = data.notes.length ? data.notes.map((n) => `
                    <div class="note-card ${esc(n.status)}">
                        <div class="flex justify-between flex-wrap gap-8">
                            <div><strong class="tnum">${esc(n.work_date)}</strong> · <span class="badge badge-vacation">${esc(n.category_label)}</span></div>
                            <span class="badge badge-${esc(n.status)}">${esc(stLbl[n.status] || n.status)}</span>
                        </div>
                        <div class="mt-8">
                            ${n.destination ? `<div class="small"><strong>Куда:</strong> ${esc(n.destination)}</div>` : ''}
                            ${n.time_from || n.time_to ? `<div class="small"><strong>Время:</strong> ${esc(n.time_from || '?')} – ${esc(n.time_to || '?')}</div>` : ''}
                            <div class="mt-8">${esc(n.comment)}</div>
                            ${n.review_comment ? `<div class="small muted mt-8"><em>${esc(n.review_comment)}</em></div>` : ''}
                            ${renderAddendaHtml(n.addenda)}
                        </div>
                        <div class="flex justify-between items-center flex-wrap gap-8 small muted mt-8">
                            <div>Автор: ${esc(n.author_name)} · ${esc(n.created_at)}</div>
                            <div class="flex gap-8 flex-wrap">
                                ${canKpp() && n.status !== 'cancelled' ? `<button class="btn btn-outline btn-sm pn-add" data-id="${n.id}" data-name="${esc(e.full_name)}">➕ Дописать</button>` : ''}
                                ${canKpp() && n.status !== 'cancelled' ? `<button class="btn btn-outline btn-sm pn-cancel" data-id="${n.id}">🚫 Отменить</button>` : ''}
                                ${canEdit() ? `<button class="btn btn-danger btn-sm pn-del" data-id="${n.id}">Удалить</button>` : ''}
                            </div>
                        </div>
                    </div>
                `).join('') : `<div class="card"><div class="card-body muted">По этому сотруднику ещё нет комментариев и объяснительных.</div></div>`;
                $$('.pn-add').forEach((b) => b.addEventListener('click', () => openAddendumModal(Number(b.dataset.id), b.dataset.name)));
                $$('.pn-cancel').forEach((b) => b.addEventListener('click', async () => {
                    if (!confirm('Отменить комментарий?')) return;
                    try {
                        await api(`/api/notes/${b.dataset.id}/cancel`, { method: 'POST', body: '{}' });
                        toast('Комментарий отменён');
                        await loadMeta();
                        await renderEmployeeProfile(empId);
                    } catch (err) { toast(err.message, 'err'); }
                }));
                $$('.pn-del').forEach((b) => b.addEventListener('click', async () => {
                    if (!confirm('Удалить запись?')) return;
                    try {
                        await api(`/api/notes/${b.dataset.id}`, { method: 'DELETE' });
                        toast('Удалено');
                        await loadMeta();
                        await renderEmployeeProfile(empId);
                    } catch (err) { toast(err.message, 'err'); }
                }));
            } else if (activeTab === 'settings') {
                const mode = e.attendance_mode || 'schedule';
                const cs = e.custom_schedule || {
                    start: '08:30',
                    end: '17:30',
                    break_start: '12:00',
                    break_end: '13:00',
                    break_minutes: 60,
                    grace_late_minutes: 5,
                    grace_early_minutes: 5,
                    overnight: false,
                    days: [1, 2, 3, 4, 5],
                };
                const selDays = new Set((cs.days || [1, 2, 3, 4, 5]).map(Number));
                const dn = { 1: 'Пн', 2: 'Вт', 3: 'Ср', 4: 'Чт', 5: 'Пт', 6: 'Сб', 7: 'Вс' };

                box.innerHTML = `
                    <div class="card">
                        <div class="card-header">
                            <h3>Индивидуальный режим посещения и график сотрудника</h3>
                            <span class="small muted">Настройка работает без изменения STOP-Net</span>
                        </div>
                        <div class="card-body">
                            <form id="prof-settings-form">
                                <div class="form-grid">
                                    <div class="form-group">
                                        <label>Режим учёта посещаемости</label>
                                        <select id="ps-mode" ${canEdit() ? '' : 'disabled'}>
                                            <option value="schedule" ${mode === 'schedule' ? 'selected' : ''}>Общий график / смена предприятия</option>
                                            <option value="custom" ${mode === 'custom' ? 'selected' : ''}>Индивидуальный личный график (время 24ч)</option>
                                            <option value="free" ${mode === 'free' ? 'selected' : ''}>Свободное посещение (без графика и опозданий)</option>
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label>Филиал / группа (опц.)</label>
                                        <select id="ps-branch" ${canEdit() ? '' : 'disabled'}>
                                            ${branchOptionsHtml(e.branch_id || '', e.server_id, '— Наследовать от отдела / КПП —')}
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label>Учитывать в отчётах и табеле</label>
                                        <select id="ps-tracked" ${canEdit() ? '' : 'disabled'}>
                                            <option value="1" ${Number(e.is_tracked) ? 'selected' : ''}>Да, учитывать</option>
                                            <option value="0" ${!Number(e.is_tracked) ? 'selected' : ''}>Нет (скрыт из отчётов)</option>
                                        </select>
                                    </div>
                                </div>

                                <div id="ps-schedule-box" class="guide-block ${mode === 'schedule' ? '' : 'hidden'}">
                                    <h4>Параметры общего графика / смены</h4>
                                    <div class="form-grid">
                                        <div class="form-group">
                                            <label>Назначенный график</label>
                                            <select id="ps-sched" ${canEdit() ? '' : 'disabled'}>
                                                ${scheduleOptionsHtml(e.schedule_id || '', '— Наследовать от отдела / филиала / сервера —')}
                                            </select>
                                        </div>
                                        <div class="form-group">
                                            <label>Зафиксировать в истории с даты</label>
                                            <input type="date" id="ps-eff" value="${to}" ${canEdit() ? '' : 'disabled'}>
                                        </div>
                                        <div class="form-group">
                                            <label>Опорная дата цикла (для смен 2/2)</label>
                                            <input type="date" id="ps-anchor" value="${esc(e.cycle_anchor_date || '')}" ${canEdit() ? '' : 'disabled'}>
                                        </div>
                                    </div>
                                </div>

                                <div id="ps-custom-box" class="guide-block ${mode === 'custom' ? '' : 'hidden'}">
                                    <h4>Персональное расписание сотрудника (24ч)</h4>
                                    <div class="form-grid">
                                        <div class="form-group"><label>Приход с (24ч)</label>${time24Input(`id="ps-cstart" class="time24" ${canEdit() ? '' : 'disabled'}`, cs.start || '08:30', '08:30')}</div>
                                        <div class="form-group"><label>Уход по (24ч)</label>${time24Input(`id="ps-cend" class="time24" ${canEdit() ? '' : 'disabled'}`, cs.end || '17:30', '17:30')}</div>
                                        <div class="form-group"><label>Обед с (24ч)</label>${time24Input(`id="ps-cbs" class="time24" ${canEdit() ? '' : 'disabled'}`, cs.break_start || '12:00', '12:00')}</div>
                                        <div class="form-group"><label>Обед по (24ч)</label>${time24Input(`id="ps-cbe" class="time24" ${canEdit() ? '' : 'disabled'}`, cs.break_end || '13:00', '13:00')}</div>
                                        <div class="form-group"><label>Допуск опоздания (мин)</label><input type="number" id="ps-cgl" value="${cs.grace_late_minutes ?? 5}" min="0" max="180" ${canEdit() ? '' : 'disabled'}></div>
                                        <div class="form-group"><label>Допуск ран. ухода (мин)</label><input type="number" id="ps-cge" value="${cs.grace_early_minutes ?? 5}" min="0" max="180" ${canEdit() ? '' : 'disabled'}></div>
                                        <div class="form-group">
                                            <label>Ночная смена (+1 день)</label>
                                            <select id="ps-cnight" ${canEdit() ? '' : 'disabled'}>
                                                <option value="0" ${!cs.overnight ? 'selected' : ''}>Нет (дневная)</option>
                                                <option value="1" ${cs.overnight ? 'selected' : ''}>Да (переход через 00:00)</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>Рабочие дни недели</label>
                                        <div class="day-checks">
                                            ${Object.keys(dn).map((d) => `<label class="day-pill"><input type="checkbox" class="ps-day" value="${d}" ${selDays.has(Number(d)) ? 'checked' : ''} ${canEdit() ? '' : 'disabled'}> ${dn[d]}</label>`).join('')}
                                        </div>
                                    </div>
                                </div>

                                <div id="ps-free-box" class="guide-block ${mode === 'free' ? '' : 'hidden'}">
                                    <h4>Свободное посещение (без привязки к времени прихода)</h4>
                                    <p class="small muted">Все проходы через КПП фиксируются в истории и табеле как <strong>«Индив. визит»</strong> — сотрудник не отмечается как опоздавший или прогулявший в дни без визита.</p>
                                    <div class="form-group" style="max-width:260px;">
                                        <label>Вычитать обед если визит &gt; 4ч (мин, 0 = не вычитать)</label>
                                        <input type="number" id="ps-fbrk" value="${cs.break_minutes ?? 0}" min="0" max="180" ${canEdit() ? '' : 'disabled'}>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>Заметка по сотруднику</label>
                                    <input type="text" id="ps-notes" value="${esc(e.notes || '')}" placeholder="Например: Водитель / Руководитель / Свободный график" ${canEdit() ? '' : 'disabled'}>
                                </div>
                                ${canEdit() ? `<button type="submit" class="btn btn-primary">💾 Сохранить настройки сотрудника</button>` : ''}
                            </form>
                        </div>
                    </div>
                `;

                $('#ps-mode')?.addEventListener('change', (ev) => {
                    const m = ev.target.value;
                    $('#ps-schedule-box').classList.toggle('hidden', m !== 'schedule');
                    $('#ps-custom-box').classList.toggle('hidden', m !== 'custom');
                    $('#ps-free-box').classList.toggle('hidden', m !== 'free');
                });

                $('#prof-settings-form')?.addEventListener('submit', async (ev) => {
                    ev.preventDefault();
                    const chosenMode = $('#ps-mode').value;
                    const customPayload = {
                        start: normalizeTime24($('#ps-cstart').value) || '08:30',
                        end: normalizeTime24($('#ps-cend').value) || '17:30',
                        break_start: normalizeTime24($('#ps-cbs').value),
                        break_end: normalizeTime24($('#ps-cbe').value),
                        break_minutes: chosenMode === 'free'
                            ? Number($('#ps-fbrk').value || 0)
                            : (calcLunchMins(normalizeTime24($('#ps-cbs').value), normalizeTime24($('#ps-cbe').value)) ?? 0),
                        grace_late_minutes: Number($('#ps-cgl').value || 5),
                        grace_early_minutes: Number($('#ps-cge').value || 5),
                        overnight: $('#ps-cnight').value === '1',
                        days: $$('.ps-day:checked').map((x) => Number(x.value)),
                    };
                    try {
                        await api(`/api/employees/${empId}`, {
                            method: 'PUT',
                            body: JSON.stringify({
                                attendance_mode: chosenMode,
                                custom_schedule: customPayload,
                                schedule_id: chosenMode === 'schedule' ? ($('#ps-sched').value || null) : null,
                                branch_id: $('#ps-branch').value || null,
                                effective_from: (chosenMode === 'schedule' && $('#ps-sched').value) ? $('#ps-eff').value : '',
                                cycle_anchor_date: chosenMode === 'schedule' ? ($('#ps-anchor').value || null) : null,
                                is_tracked: Number($('#ps-tracked').value),
                                notes: $('#ps-notes').value,
                            }),
                        });
                        toast('Настройки сотрудника сохранены!');
                        state.profileDefaultTab = 'settings';
                        await loadMeta();
                        await renderEmployeeProfile(empId);
                    } catch (err) { toast(err.message, 'err'); }
                });
            } else {
                box.innerHTML = `
                    <div class="charts-grid">
                        <div class="card chart-col-6">
                            <div class="card-header"><h3>История смены графиков</h3></div>
                            <div class="table-wrap">
                                <table>
                                    <thead><tr><th>С даты</th><th>По дату</th><th>График</th></tr></thead>
                                    <tbody>${data.schedule_history.map((h) => `<tr><td class="tnum">${esc(h.effective_from)}</td><td class="tnum">${esc(h.effective_to || 'по наст. время')}</td><td>${esc(h.schedule_name)}</td></tr>`).join('') || `<tr><td colspan="3" class="muted">Используется график по умолчанию</td></tr>`}</tbody>
                                </table>
                            </div>
                        </div>
                        <div class="card chart-col-6">
                            <div class="card-header"><h3>Отпуска и ручные корректировки</h3></div>
                            <div class="table-wrap">
                                <table>
                                    <thead><tr><th>Дата</th><th>Тип</th><th>Комментарий</th></tr></thead>
                                    <tbody>${data.overrides.map((o) => `<tr><td class="tnum">${esc(o.work_date)}</td><td>${esc(o.override_type)}</td><td class="small">${esc(o.comment || '—')}</td></tr>`).join('') || `<tr><td colspan="3" class="muted">Нет записей</td></tr>`}</tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    <div class="card">
                        <div class="card-header"><h3>Ссылки для заполнения (Telegram)</h3></div>
                        <div class="table-wrap">
                            <table>
                                <thead><tr><th>Создана</th><th>Дата события</th><th>Статус</th><th>Действия</th></tr></thead>
                                <tbody>${data.form_links.map((l) => `<tr><td class="tnum small">${esc(l.created_at)}</td><td class="tnum">${esc(l.work_date)}</td><td>${l.used_at ? '<span class="badge badge-on_time">Заполнена</span>' : '<span class="badge badge-pending">Ожидает</span>'}</td><td><div class="flex gap-8"><button class="btn btn-outline btn-sm p-copy" data-url="${esc(l.url)}">📋 Копировать</button>${canKpp() ? `<button class="btn btn-danger btn-sm p-del-lnk" data-id="${l.id}">✕ Удалить</button>` : ''}</div></td></tr>`).join('') || `<tr><td colspan="4" class="muted">Ссылки не создавались</td></tr>`}</tbody>
                            </table>
                        </div>
                    </div>
                `;
                $$('.p-copy').forEach((b) => b.addEventListener('click', async () => {
                    await navigator.clipboard?.writeText(b.dataset.url).catch(() => {});
                    toast('Ссылка скопирована');
                }));
                $$('.p-del-lnk').forEach((b) => b.addEventListener('click', async () => {
                    if (!confirm('Удалить эту ссылку?')) return;
                    try {
                        await api(`/api/form-links/${b.dataset.id}`, { method: 'DELETE' });
                        toast('Ссылка удалена');
                        await renderEmployeeProfile(empId);
                    } catch (err) { toast(err.message, 'err'); }
                }));
            }
        };

        renderProfTab();
        $('#prof-back').addEventListener('click', (ev) => { ev.preventDefault(); switchView('dashboard'); });
        $('#prof-cfg-btn')?.addEventListener('click', () => {
            activeTab = 'settings';
            $$('#view-container .tab-btn').forEach((x) => x.classList.toggle('active', x.dataset.tab === 'settings'));
            renderProfTab();
        });
        $('#prof-tg-btn')?.addEventListener('click', () => openTelegramLinkModal(empId, e.full_name, to, 'field_trip'));
        $('#prof-note-btn')?.addEventListener('click', () => openAddNoteModal(empId, e.full_name, to));
        $$('#view-container .toolbar .chip').forEach((ch) => ch.addEventListener('click', () => {
            state.profileDays = Number(ch.dataset.days);
            renderEmployeeProfile(empId);
        }));
        $$('#view-container .tab-btn').forEach((tb) => tb.addEventListener('click', () => {
            activeTab = tb.dataset.tab;
            $$('#view-container .tab-btn').forEach((x) => x.classList.toggle('active', x === tb));
            renderProfTab();
        }));
    }

    // ==================== 8. SETTINGS & USERS ====================
    async function renderSettings() {
        const usersPromise = isAdmin() ? api('/api/users') : Promise.resolve({ users: [] });
        const auditPromise = isAdmin() ? api('/api/audit-logs').catch(() => ({ logs: [] })) : Promise.resolve({ logs: [] });
        const [setRes, usersRes, auditRes] = await Promise.all([api('/api/settings'), usersPromise, auditPromise]);
        const s = setRes.settings || {};
        const users = usersRes.users || [];
        const logs = auditRes.logs || [];

        const roleLabel = (u) => {
            if (u.role === 'admin' && !u.allowed_server_id) return '<span class="badge badge-vacation">Суперадмин (все)</span>';
            if (u.role === 'admin') return '<span class="badge badge-vacation">Админ предприятия</span>';
            if (u.role === 'manager') return '<span class="badge badge-on_time">Руководитель</span>';
            if (u.role === 'guard') return '<span class="badge badge-late">КПП / Проходная</span>';
            return '<span class="badge badge-weekend">Просмотр</span>';
        };

        $('#view-container').innerHTML = `
            <div class="page-head">
                <div><h2>Пользователи и настройки</h2><div class="page-sub">Права доступа (все предприятия или конкретный сервер), пароли администраторов и журнал действий</div></div>
            </div>

            <div class="charts-grid">
                <div class="card chart-col-6">
                    <div class="card-header"><h3>Смена моего пароля</h3></div>
                    <div class="card-body">
                        <form id="pw-form">
                            <div class="form-group"><label>Текущий пароль</label><input type="password" id="pw-cur" required></div>
                            <div class="form-group"><label>Новый пароль (от 6 символов)</label><input type="password" id="pw-new" required></div>
                            <button type="submit" class="btn btn-primary btn-sm">Обновить мой пароль</button>
                        </form>
                    </div>
                </div>

                <div class="card chart-col-6">
                    <div class="card-header"><h3>Общие параметры</h3></div>
                    <div class="card-body">
                        <form id="sys-form">
                            <div class="form-group"><label>Название панели</label><input type="text" id="set-cname" value="${esc(s.company_name || '')}" ${isSuperAdmin() ? '' : 'disabled'}></div>
                            <div class="form-group"><label>Дней синхронизации по умолчанию (Cron)</label><input type="number" id="set-days" value="${esc(s.default_sync_days || '7')}" ${isSuperAdmin() ? '' : 'disabled'}></div>
                            <div class="form-group"><label>Публичный URL сайта (для ссылок в Telegram, опц.)</label><input type="text" id="set-baseurl" value="${esc(s.public_base_url || '')}" placeholder="Например: https://skud.company.ua" ${isSuperAdmin() ? '' : 'disabled'}></div>
                            <div class="small muted mb-12">Локальная БД: <code>${esc(state.meta.db_driver)}</code></div>
                            ${isSuperAdmin() ? `<button type="submit" class="btn btn-primary btn-sm">Сохранить настройки</button>` : ''}
                        </form>
                    </div>
                </div>
            </div>

            ${isAdmin() ? `
            <div class="card">
                <div class="card-header">
                    <h3>Пользователи, администраторы и КПП</h3>
                    <button class="btn btn-primary btn-sm" id="usr-add-btn">+ Добавить пользователя</button>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Логин</th><th>ФИО</th><th>Роль</th><th>Предприятие (доступ)</th><th>Статус</th><th>Последний вход</th><th>Действия</th></tr></thead>
                        <tbody>
                            ${users.map((u) => `
                                <tr>
                                    <td><code>${esc(u.username)}</code></td>
                                    <td><strong>${esc(u.full_name)}</strong> ${Number(u.id) === Number(state.user.id) ? '<span class="badge badge-vacation">Вы</span>' : ''}</td>
                                    <td>${roleLabel(u)}</td>
                                    <td class="small">${u.allowed_server_name ? `<strong>${esc(u.allowed_server_name)}</strong>` : '<span class="muted">Все предприятия</span>'}</td>
                                    <td>${Number(u.is_active) ? '<span class="badge badge-on_time">Активен</span>' : '<span class="badge badge-absent">Отключён</span>'}</td>
                                    <td class="small tnum">${esc(u.last_login_at || '—')}</td>
                                    <td>
                                        <div class="flex gap-8">
                                            <button class="btn btn-outline btn-sm usr-edit" data-id="${u.id}">✏️ Изменить / Пароль</button>
                                            ${Number(u.id) !== Number(state.user.id) ? `<button class="btn btn-danger btn-sm usr-del" data-id="${u.id}">Удалить</button>` : ''}
                                        </div>
                                    </td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card mt-16">
                <div class="card-header"><h3>Журнал действий администраторов и КПП (последние ${logs.length})</h3></div>
                <div class="table-wrap" style="max-height:260px;overflow-y:auto;">
                    <table>
                        <thead><tr><th>Время</th><th>Пользователь</th><th>Действие</th><th>Подробности</th></tr></thead>
                        <tbody>
                            ${logs.map((l) => `
                                <tr>
                                    <td class="small tnum">${esc(l.created_at)}</td>
                                    <td class="small"><code>${esc(l.username)}</code></td>
                                    <td class="small"><strong>${esc(l.action)}</strong></td>
                                    <td class="small">${esc(l.details)}</td>
                                </tr>
                            `).join('') || `<tr><td colspan="4" class="muted">Записей пока нет</td></tr>`}
                        </tbody>
                    </table>
                </div>
            </div>` : ''}
        `;

        $('#pw-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                const r = await api('/api/change-password', {
                    method: 'POST',
                    body: JSON.stringify({ current_password: $('#pw-cur').value, new_password: $('#pw-new').value }),
                });
                toast(r.message);
                $('#pw-cur').value = '';
                $('#pw-new').value = '';
            } catch (err) { toast(err.message, 'err'); }
        });

        $('#sys-form')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                await api('/api/settings', {
                    method: 'POST',
                    body: JSON.stringify({
                        company_name: $('#set-cname').value,
                        default_sync_days: $('#set-days').value,
                        public_base_url: $('#set-baseurl').value,
                    }),
                });
                toast('Настройки сохранены');
                await loadMeta();
            } catch (err) { toast(err.message, 'err'); }
        });

        const openUserModal = (u) => {
            const isEdit = !!u;
            const curSrvVal = u && u.allowed_server_id ? String(u.allowed_server_id) : '';
            const scopeOpts = (isSuperAdmin() ? `<option value="" ${curSrvVal === '' ? 'selected' : ''}>🌐 Все предприятия (полный доступ)</option>` : '')
                + state.meta.servers.map((srv) => `<option value="${srv.id}" ${curSrvVal === String(srv.id) ? 'selected' : ''}>🏭 Только: ${esc(srv.name)}</option>`).join('');

            openModal(isEdit ? `Редактировать пользователя: ${u.username}` : 'Новый пользователь', `
                <form id="usr-form">
                    <div class="form-grid">
                        <div class="form-group"><label>Логин</label><input type="text" id="uf-user" value="${esc(u?.username || '')}" required></div>
                        <div class="form-group"><label>ФИО</label><input type="text" id="uf-name" value="${esc(u?.full_name || '')}" required></div>
                        <div class="form-group">
                            <label>${isEdit ? 'Новый пароль (оставьте пустым, чтобы не менять)' : 'Пароль (от 6 символов)'}</label>
                            <input type="password" id="uf-pass" ${isEdit ? '' : 'required'} placeholder="••••••••">
                        </div>
                        <div class="form-group">
                            <label>Роль</label>
                            <select id="uf-role">
                                <option value="viewer" ${u?.role === 'viewer' ? 'selected' : ''}>viewer (только просмотр)</option>
                                <option value="guard" ${u?.role === 'guard' ? 'selected' : ''}>guard (КПП / Проходная: опоздания и Telegram)</option>
                                <option value="manager" ${u?.role === 'manager' ? 'selected' : ''}>manager (графики, отпуска, подтверждение)</option>
                                <option value="admin" ${u?.role === 'admin' ? 'selected' : ''}>admin (администратор)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Доступ к предприятию (серверу)</label>
                            <select id="uf-scope" ${isSuperAdmin() ? '' : 'disabled'}>
                                ${scopeOpts}
                            </select>
                        </div>
                        ${isEdit ? `
                        <div class="form-group">
                            <label>Статус учётной записи</label>
                            <select id="uf-active" ${Number(u.id) === Number(state.user.id) ? 'disabled' : ''}>
                                <option value="1" ${Number(u.is_active) ? 'selected' : ''}>Активен</option>
                                <option value="0" ${!Number(u.is_active) ? 'selected' : ''}>Заблокирован</option>
                            </select>
                        </div>` : ''}
                    </div>
                    <button type="submit" class="btn btn-primary">${isEdit ? 'Сохранить изменения' : 'Создать'}</button>
                </form>
            `);
            $('#usr-form').addEventListener('submit', async (e) => {
                e.preventDefault();
                const payload = {
                    username: $('#uf-user').value,
                    full_name: $('#uf-name').value,
                    role: $('#uf-role').value,
                    allowed_server_id: $('#uf-scope').value ? Number($('#uf-scope').value) : null,
                };
                if ($('#uf-pass').value) payload.password = $('#uf-pass').value;
                if (isEdit && $('#uf-active')) payload.is_active = Number($('#uf-active').value);
                try {
                    if (isEdit) {
                        await api(`/api/users/${u.id}`, { method: 'PUT', body: JSON.stringify(payload) });
                        toast('Пользователь обновлён');
                    } else {
                        await api('/api/users', { method: 'POST', body: JSON.stringify(payload) });
                        toast('Пользователь создан');
                    }
                    closeModal();
                    const me = await api('/api/me');
                    if (me.authenticated) { state.user = me.user; showShell(); }
                    await renderSettings();
                } catch (err) { toast(err.message, 'err'); }
            });
        };

        $('#usr-add-btn')?.addEventListener('click', () => openUserModal(null));
        $$('.usr-edit').forEach((b) => b.addEventListener('click', () => {
            const u = users.find((x) => Number(x.id) === Number(b.dataset.id));
            if (u) openUserModal(u);
        }));

        $$('.usr-del').forEach((b) => b.addEventListener('click', async () => {
            if (!confirm('Удалить пользователя?')) return;
            try {
                await api(`/api/users/${b.dataset.id}`, { method: 'DELETE' });
                toast('Пользователь удалён');
                await renderSettings();
            } catch (err) { toast(err.message, 'err'); }
        }));
    }

    // ==================== INIT & AUTH EVENTS ====================
    async function init() {
        document.addEventListener('input', (e) => {
            const el = e.target;
            if (!el || !el.classList || !el.classList.contains('time24')) return;
            const clean = el.value.replace(/[^0-9:]/g, '');
            const digits = clean.replace(/:/g, '').slice(0, 4);
            if (!clean.includes(':') && digits.length >= 3) {
                el.value = digits.slice(0, 2) + ':' + digits.slice(2);
            }
        });
        document.addEventListener('blur', (e) => {
            const el = e.target;
            if (!el || !el.classList || !el.classList.contains('time24')) return;
            if (el.value.trim() !== '') {
                const norm = normalizeTime24(el.value);
                if (norm !== el.value) {
                    el.value = norm;
                    el.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }
        }, true);

        $('#modal-close').addEventListener('click', closeModal);
        $('#modal-backdrop').addEventListener('click', (e) => { if (e.target.id === 'modal-backdrop') closeModal(); });

        $$('.nav-item').forEach((a) => a.addEventListener('click', (e) => {
            e.preventDefault();
            location.hash = a.dataset.view;
            switchView(a.dataset.view);
        }));

        $('#btn-logout').addEventListener('click', async () => {
            await api('/api/logout', { method: 'POST', body: '{}' });
            state.user = null;
            showLogin();
        });

        $('#btn-go-servers').addEventListener('click', () => switchView('servers'));
        $('#ctx-server')?.addEventListener('change', (e) => {
            setGlobalContext(e.target.value, '');
            loadMeta().then(() => switchView(state.view));
        });
        $('#ctx-branch')?.addEventListener('change', (e) => {
            setGlobalContext(state.filters.serverId, e.target.value);
            loadMeta().then(() => switchView(state.view));
        });
        $('#ctx-kpp-pill')?.addEventListener('click', () => {
            if (canEdit()) {
                location.hash = 'servers';
                switchView('servers');
            }
        });
        $('#ctx-onsite-pill')?.addEventListener('click', () => {
            location.hash = 'onsite';
            switchView('onsite');
        });
        $('#ctx-sync-btn')?.addEventListener('click', (e) => runDbSyncAndReload(e.currentTarget, () => switchView(state.view)));
        $('#btn-clear-demo-top').addEventListener('click', async () => {
            if (!confirm('Удалить все демо-данные?')) return;
            const r = await api('/api/demo/clear', { method: 'POST', body: '{}' });
            toast(r.message);
            await loadMeta();
            await switchView(state.view);
        });

        $('#login-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            $('#login-error').classList.add('hidden');
            try {
                const res = await api('/api/login', {
                    method: 'POST',
                    body: JSON.stringify({
                        username: $('#login-username').value,
                        password: $('#login-password').value,
                    }),
                });
                state.user = res.user;
                state.csrf = res.csrf_token;
                showShell();
                await loadMeta();
                await switchView(isGuard() ? 'onsite' : 'dashboard');
            } catch (err) {
                $('#login-error').textContent = err.message;
                $('#login-error').classList.remove('hidden');
            }
        });

        try {
            const me = await api('/api/me');
            if (me.authenticated) {
                state.user = me.user;
                state.csrf = me.csrf_token;
                showShell();
                await loadMeta();
                const hashRaw = (location.hash || '').replace('#', '');
                const empMatch = hashRaw.match(/^employee\/(\d+)$/);
                if (empMatch) {
                    state.profileEmployeeId = Number(empMatch[1]);
                    await switchView('employee');
                } else {
                    const validViews = ['dashboard', 'onsite', 'weekly', 'monthly', 'notes', 'employees', 'schedules', 'overrides', 'servers', 'settings'];
                    const defView = isGuard() ? 'onsite' : 'dashboard';
                    await switchView(validViews.includes(hashRaw) ? hashRaw : defView);
                }
            } else {
                showLogin();
            }
        } catch (_) {
            showLogin();
        }
    }

    document.addEventListener('DOMContentLoaded', init);
})();
