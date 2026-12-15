<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Database;
use App\Services\AttendanceCalculator;

final class NoteController
{
    private const ALLOWED_CATEGORIES = [
        'field_trip',
        'late_reason',
        'absence_reason',
        'early_leave',
        'remote_work',
        'other',
    ];

    public static function categoryLabel(string $cat): string
    {
        return match ($cat) {
            'field_trip' => 'Служебный выезд',
            'late_reason' => 'Причина опоздания',
            'absence_reason' => 'Причина отсутствия',
            'early_leave' => 'Ранний уход',
            'remote_work' => 'Удалённая работа',
            default => 'Другое',
        };
    }

    public static function list(): void
    {
        Auth::requireUser();
        $pdo = Database::pdo();
        $status = trim((string)($_GET['status'] ?? ''));
        $category = trim((string)($_GET['category'] ?? ''));
        $empId = isset($_GET['employee_id']) && $_GET['employee_id'] !== '' ? (int)$_GET['employee_id'] : null;
        $from = trim((string)($_GET['from'] ?? ''));
        $to = trim((string)($_GET['to'] ?? ''));
        $reqSrv = isset($_GET['server_id']) && $_GET['server_id'] !== '' ? (int)$_GET['server_id'] : null;
        $scopedSrv = Auth::scopedServerId($reqSrv);
        $branchId = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;

        $sql = 'SELECT n.*, e.full_name, e.department_name, e.position, e.tab_number,
                       s.name AS server_name, b.name AS branch_name, u.full_name AS reviewer_name
                FROM employee_notes n
                JOIN employees e ON e.id = n.employee_id
                LEFT JOIN departments d ON d.id = e.department_id
                LEFT JOIN branches b ON b.id = COALESCE(e.branch_id, d.branch_id)
                LEFT JOIN stopnet_servers s ON s.id = e.server_id
                LEFT JOIN app_users u ON u.id = n.reviewed_by
                WHERE 1=1';
        $params = [];
        if ($scopedSrv !== null) {
            $sql .= ' AND e.server_id = ?';
            $params[] = $scopedSrv;
        }
        if ($branchId !== null && $branchId > 0) {
            $sql .= ' AND COALESCE(e.branch_id, d.branch_id) = ?';
            $params[] = $branchId;
        }
        if ($status !== '' && $status !== 'all') {
            $sql .= ' AND n.status = ?';
            $params[] = $status;
        }
        if ($category !== '' && $category !== 'all') {
            $sql .= ' AND n.category = ?';
            $params[] = $category;
        }
        if ($empId !== null && $empId > 0) {
            $sql .= ' AND n.employee_id = ?';
            $params[] = $empId;
        }
        if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $sql .= ' AND n.work_date >= ?';
            $params[] = $from;
        }
        if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $sql .= ' AND n.work_date <= ?';
            $params[] = $to;
        }
        $sql .= ' ORDER BY n.created_at DESC, n.id DESC LIMIT 300';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $notes = $stmt->fetchAll();
        $addendaMap = self::fetchAddendaMap(array_map(static fn($x) => (int)$x['id'], $notes));
        foreach ($notes as &$n) {
            $n['category_label'] = self::categoryLabel((string)$n['category']);
            $n['addenda'] = $addendaMap[(int)$n['id']] ?? [];
        }

        $pendingCount = (int)$pdo->query("SELECT COUNT(*) FROM employee_notes WHERE status = 'pending'")->fetchColumn();
        json_response(['notes' => $notes, 'pending_count' => $pendingCount]);
    }

    public static function create(): void
    {
        $user = Auth::requireUser(['admin', 'manager', 'guard']);
        Auth::verifyCsrf();
        $b = read_json_body();

        $empId = (int)($b['employee_id'] ?? 0);
        $workDate = trim((string)($b['work_date'] ?? date('Y-m-d')));
        $category = trim((string)($b['category'] ?? 'field_trip'));
        $timeFrom = trim((string)($b['time_from'] ?? '')) ?: null;
        $timeTo = trim((string)($b['time_to'] ?? '')) ?: null;
        $destination = trim((string)($b['destination'] ?? '')) ?: null;
        $comment = trim((string)($b['comment'] ?? ''));

        if ($empId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDate) || $comment === '') {
            json_response(['error' => 'Укажите сотрудника, дату и текст комментария / причины'], 422);
        }
        Auth::assertEmployeeAccess($empId);
        if (!in_array($category, self::ALLOWED_CATEGORIES, true)) {
            $category = 'other';
        }

        $pdo = Database::pdo();
        $empCheck = $pdo->prepare('SELECT id, is_demo FROM employees WHERE id = ?');
        $empCheck->execute([$empId]);
        $empRow = $empCheck->fetch();
        if (!$empRow) {
            json_response(['error' => 'Сотрудник не найден'], 404);
        }

        $now = Database::now();
        $isSupervisor = in_array($user['role'], ['admin', 'manager'], true);
        $authorType = $user['role'] === 'guard' ? 'guard' : 'panel';
        $status = $isSupervisor ? 'approved' : 'pending';
        $revBy = $isSupervisor ? (int)$user['id'] : null;
        $revAt = $isSupervisor ? $now : null;

        $pdo->beginTransaction();
        $ins = $pdo->prepare(
            'INSERT INTO employee_notes (employee_id, work_date, category, time_from, time_to, destination, comment, author_type, author_name, status, reviewed_by, reviewed_at, is_demo, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $empId,
            $workDate,
            $category,
            $timeFrom,
            $timeTo,
            $destination,
            $comment,
            $authorType,
            $user['full_name'] ?: $user['username'],
            $status,
            $revBy,
            $revAt,
            (int)($empRow['is_demo'] ?? 0),
            $now,
        ]);
        $noteId = (int)$pdo->lastInsertId();

        $applyOverride = trim((string)($b['apply_override'] ?? ''));
        if ($isSupervisor && in_array($applyOverride, ['excused_late', 'business_trip', 'day_off', 'sick'], true)) {
            self::upsertDayOverride($empId, $workDate, $applyOverride, $comment, (int)$user['id'], $now);
        }
        $pdo->commit();

        json_response(['ok' => true, 'id' => $noteId, 'status' => $status]);
    }

    public static function review(int $id): void
    {
        $user = Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        $b = read_json_body();
        $status = trim((string)($b['status'] ?? ''));
        if (!in_array($status, ['approved', 'rejected'], true)) {
            json_response(['error' => 'Недопустимый статус (approved / rejected)'], 422);
        }

        $pdo = Database::pdo();
        if (!$note) {
            json_response(['error' => 'Запись не найдена'], 404);
        }
        Auth::assertEmployeeAccess((int)$note['employee_id']);
        Auth::assertEmployeeAccess((int)$note['employee_id']);

        $now = Database::now();
        $revComment = trim((string)($b['review_comment'] ?? '')) ?: null;

        $pdo->beginTransaction();
        $pdo->prepare('UPDATE employee_notes SET status = ?, reviewed_by = ?, reviewed_at = ?, review_comment = ? WHERE id = ?')
            ->execute([$status, (int)$user['id'], $now, $revComment, $id]);

        $applyOverride = trim((string)($b['apply_override'] ?? ''));
        if ($status === 'approved' && in_array($applyOverride, ['excused_late', 'business_trip', 'day_off', 'sick'], true)) {
            $txt = self::categoryLabel((string)$note['category']) . ': ' . $note['comment'];
            self::upsertDayOverride((int)$note['employee_id'], (string)$note['work_date'], $applyOverride, $txt, (int)$user['id'], $now);
        }
        $pdo->commit();

        json_response(['ok' => true]);
    }

    public static function delete(int $id): void
    {
        Auth::requireUser(['admin', 'manager']);
        Auth::verifyCsrf();
        $st = Database::pdo()->prepare('SELECT employee_id FROM employee_notes WHERE id = ?');
        $st->execute([$id]);
        $empId = $st->fetchColumn();
        if ($empId !== false) {
            Auth::assertEmployeeAccess((int)$empId);
            Database::pdo()->prepare('DELETE FROM employee_notes WHERE id = ?')->execute([$id]);
            \App\Audit::log('note_delete', "Удалён комментарий #$id");
        }
        json_response(['ok' => true]);
    }

    public static function addAddendum(int $id): void
    {
        $user = Auth::requireUser(['admin', 'manager', 'guard']);
        Auth::verifyCsrf();
        $b = read_json_body();
        $comment = trim((string)($b['comment'] ?? ''));
        if ($comment === '' || mb_strlen($comment, 'UTF-8') < 2) {
            json_response(['error' => 'Укажите текст дополнительного комментария'], 422);
        }

        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id, employee_id, status FROM employee_notes WHERE id = ?');
        $st->execute([$id]);
        $note = $st->fetch();
        if (!$note) {
            json_response(['error' => 'Запись не найдена'], 404);
        }
        Auth::assertEmployeeAccess((int)$note['employee_id']);
        Auth::assertEmployeeAccess((int)$note['employee_id']);
        if ($note['status'] === 'cancelled') {
            json_response(['error' => 'Нельзя дописать дополнение к отменённому комментарию'], 422);
        }

        $now = Database::now();
        $authorType = $user['role'] === 'guard' ? 'guard' : 'panel';
        $authorName = (string)($user['full_name'] ?: $user['username']);
        $ins = $pdo->prepare('INSERT INTO employee_note_addenda (note_id, comment, author_type, author_name, created_at) VALUES (?, ?, ?, ?, ?)');
        $ins->execute([$id, $comment, $authorType, $authorName, $now]);

        json_response([
            'ok' => true,
            'addendum' => [
                'id' => (int)$pdo->lastInsertId(),
                'note_id' => $id,
                'comment' => $comment,
                'author_type' => $authorType,
                'author_name' => $authorName,
                'created_at' => $now,
            ],
        ]);
    }

    public static function cancel(int $id): void
    {
        $user = Auth::requireUser(['admin', 'manager', 'guard']);
        Auth::verifyCsrf();
        $b = read_json_body();
        $reason = trim((string)($b['reason'] ?? ''));

        $pdo = Database::pdo();
        if (!$note) {
            json_response(['error' => 'Запись не найдена'], 404);
        }
        Auth::assertEmployeeAccess((int)$note['employee_id']);
        Auth::assertEmployeeAccess((int)$note['employee_id']);

        $now = Database::now();
        $who = (string)($user['full_name'] ?: $user['username']);
        $revComment = 'Отменено: ' . ($reason !== '' ? $reason : $who) . ' (' . $now . ')';

        $pdo->beginTransaction();
        $pdo->prepare("UPDATE employee_notes SET status = 'cancelled', reviewed_by = ?, reviewed_at = ?, review_comment = ? WHERE id = ?")
            ->execute([(int)$user['id'], $now, $revComment, $id]);
        // Remove automatic excused_late override for that date if present
        $pdo->prepare("DELETE FROM employee_day_overrides WHERE employee_id = ? AND work_date = ? AND override_type = 'excused_late'")
            ->execute([(int)$note['employee_id'], (string)$note['work_date']]);
        $pdo->commit();

        json_response(['ok' => true]);
    }

    public static function deleteLink(int $id): void
    {
        Auth::requireUser(['admin', 'manager', 'guard']);
        Auth::verifyCsrf();
        Database::pdo()->prepare('DELETE FROM employee_form_links WHERE id = ?')->execute([$id]);
        json_response(['ok' => true]);
    }

    /** @param int[] $noteIds
     *  @return array<int, array<int, array<string, mixed>>>
     */
    public static function fetchAddendaMap(array $noteIds): array
    {
        if ($noteIds === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($noteIds), '?'));
        $st = Database::pdo()->prepare("SELECT * FROM employee_note_addenda WHERE note_id IN ($ph) ORDER BY created_at ASC, id ASC");
        $st->execute($noteIds);
        $map = [];
        foreach ($st->fetchAll() as $row) {
            $map[(int)$row['note_id']][] = $row;
        }
        return $map;
    }

    public static function listLinks(): void
    {
        Auth::requireUser();
        $empId = isset($_GET['employee_id']) && $_GET['employee_id'] !== '' ? (int)$_GET['employee_id'] : null;
        $scopedSrv = Auth::scopedServerId(null);
        $sql = 'SELECT l.*, e.full_name, e.department_name, u.full_name AS creator_name
                FROM employee_form_links l
                JOIN employees e ON e.id = l.employee_id
                LEFT JOIN app_users u ON u.id = l.created_by
                WHERE 1=1';
        $params = [];
        if ($scopedSrv !== null) {
            $sql .= ' AND e.server_id = ?';
            $params[] = $scopedSrv;
        }
        if ($empId !== null && $empId > 0) {
            $sql .= ' AND l.employee_id = ?';
            $params[] = $empId;
        }
        $sql .= ' ORDER BY l.created_at DESC, l.id DESC LIMIT 60';
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        $links = $stmt->fetchAll();
        foreach ($links as &$l) {
            $l['url'] = self::buildLinkUrl((string)$l['token']);
        }
        json_response(['links' => $links]);
    }

    public static function createLink(): void
    {
        $user = Auth::requireUser(['admin', 'manager', 'guard']);
        Auth::verifyCsrf();
        $b = read_json_body();

        $empId = (int)($b['employee_id'] ?? 0);
        $workDate = trim((string)($b['work_date'] ?? date('Y-m-d')));
        $defaultCategory = trim((string)($b['default_category'] ?? 'late_reason'));
        $kppComment = trim((string)($b['kpp_comment'] ?? '')) ?: null;
        $hoursValid = max(1, min(336, (int)($b['hours_valid'] ?? 72)));

        if ($empId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDate)) {
            json_response(['error' => 'Укажите сотрудника и дату'], 422);
        }
        Auth::assertEmployeeAccess($empId);
        if (!in_array($defaultCategory, self::ALLOWED_CATEGORIES, true)) {
            $defaultCategory = 'late_reason';
        }

        $pdo = Database::pdo();
        $empStmt = $pdo->prepare('SELECT id, full_name, department_name FROM employees WHERE id = ?');
        $empStmt->execute([$empId]);
        $emp = $empStmt->fetch();
        if (!$emp) {
            json_response(['error' => 'Сотрудник не найден'], 404);
        }

        $token = bin2hex(random_bytes(16));
        $now = Database::now();
        $expiresAt = date('Y-m-d H:i:s', time() + $hoursValid * 3600);

        $ins = $pdo->prepare(
            'INSERT INTO employee_form_links (token, employee_id, work_date, default_category, kpp_comment, created_by, expires_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([$token, $empId, $workDate, $defaultCategory, $kppComment, (int)$user['id'], $expiresAt, $now]);

        $url = self::buildLinkUrl($token);
        $catText = self::categoryLabel($defaultCategory);
        $shareText = sprintf(
            "%s (%s)\nПожалуйста, укажите причину (%s) за %s по ссылке:\n%s",
            $emp['full_name'],
            $emp['department_name'] ?: 'Сотрудник',
            $catText,
            $workDate,
            $url
        );
        $tgShareUrl = 'https://t.me/share/url?url=' . rawurlencode($url)
            . '&text=' . rawurlencode(sprintf('%s — укажите %s за %s', $emp['full_name'], mb_strtolower($catText, 'UTF-8'), $workDate));

        json_response([
            'ok' => true,
            'id' => (int)$pdo->lastInsertId(),
            'token' => $token,
            'url' => $url,
            'telegram_share_url' => $tgShareUrl,
            'share_text' => $shareText,
            'expires_at' => $expiresAt,
        ]);
    }

    public static function publicFormInfo(string $token): void
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT l.*, e.full_name, e.department_name, e.position, e.tab_number, s.name AS server_name, u.full_name AS creator_name
             FROM employee_form_links l
             JOIN employees e ON e.id = l.employee_id
             LEFT JOIN stopnet_servers s ON s.id = e.server_id
             LEFT JOIN app_users u ON u.id = l.created_by
             WHERE l.token = ? LIMIT 1'
        );
        $st->execute([$token]);
        $link = $st->fetch();
        if (!$link) {
            json_response(['error' => 'Ссылка не найдена или удалена'], 404);
        }

        $expired = strtotime((string)$link['expires_at']) < time();
        $passesInfo = AttendanceCalculator::getEmployeeDayPasses((int)$link['employee_id'], (string)$link['work_date']);
        $day = $passesInfo['day'] ?? null;

        $submittedNote = null;
        if (!empty($link['used_at'])) {
            $nst = $pdo->prepare('SELECT id, category, time_from, time_to, destination, comment, author_name, status, review_comment, created_at FROM employee_notes WHERE link_id = ? LIMIT 1');
            $nst->execute([(int)$link['id']]);
            $submittedNote = $nst->fetch() ?: null;
            if ($submittedNote) {
                $submittedNote['category_label'] = self::categoryLabel((string)$submittedNote['category']);
                $addMap = self::fetchAddendaMap([(int)$submittedNote['id']]);
                $submittedNote['addenda'] = $addMap[(int)$submittedNote['id']] ?? [];
            }
        }

        json_response([
            'employee_name' => $link['full_name'],
            'department_name' => $link['department_name'],
            'position' => $link['position'],
            'server_name' => $link['server_name'],
            'work_date' => $link['work_date'],
            'default_category' => $link['default_category'],
            'kpp_comment' => $link['kpp_comment'],
            'creator_name' => $link['creator_name'],
            'expires_at' => $link['expires_at'],
            'expired' => $expired,
            'used_at' => $link['used_at'],
            'submitted_note' => $submittedNote,
            'attendance' => $day ? [
                'schedule_name' => $day['schedule_name'],
                'planned_start' => $day['planned_start'],
                'planned_end' => $day['planned_end'],
                'first_in' => $day['first_in'],
                'last_out' => $day['last_out'],
                'late_minutes' => $day['late_minutes'],
                'status_label' => $day['status_label'],
            ] : null,
        ]);
    }

    public static function publicFormSubmit(string $token): void
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT l.*, e.full_name, e.is_demo
             FROM employee_form_links l
             JOIN employees e ON e.id = l.employee_id
             WHERE l.token = ? LIMIT 1'
        );
        $st->execute([$token]);
        $link = $st->fetch();
        if (!$link) {
            json_response(['error' => 'Ссылка не найдена'], 404);
        }
        if (!empty($link['used_at'])) {
            json_response(['error' => 'Объяснительная по этой ссылке уже отправлена (' . $link['used_at'] . ')'], 409);
        }
        if (strtotime((string)$link['expires_at']) < time()) {
            json_response(['error' => 'Срок действия этой ссылки истёк. Запросите новую ссылку на КПП или у руководителя.'], 410);
        }

        $b = read_json_body();
        $category = trim((string)($b['category'] ?? $link['default_category']));
        if (!in_array($category, self::ALLOWED_CATEGORIES, true)) {
            $category = 'other';
        }
        $timeFrom = trim((string)($b['time_from'] ?? '')) ?: null;
        $timeTo = trim((string)($b['time_to'] ?? '')) ?: null;
        $destination = trim((string)($b['destination'] ?? '')) ?: null;
        $comment = trim((string)($b['comment'] ?? ''));
        $filledBy = trim((string)($b['filled_by'] ?? 'employee'));
        $authorName = trim((string)($b['author_name'] ?? ''));

        if ($comment === '' || mb_strlen($comment, 'UTF-8') < 3) {
            json_response(['error' => 'Пожалуйста, укажите причину или комментарий (минимум 3 символа)'], 422);
        }

        $authorType = $filledBy === 'manager' ? 'manager_link' : 'employee_link';
        if ($authorName === '') {
            $authorName = $filledBy === 'manager' ? 'Руководитель (по ссылке)' : (string)$link['full_name'];
        }

        $now = Database::now();
        $pdo->beginTransaction();
        $ins = $pdo->prepare(
            'INSERT INTO employee_notes (employee_id, work_date, category, time_from, time_to, destination, comment, author_type, author_name, status, link_id, is_demo, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            (int)$link['employee_id'],
            (string)$link['work_date'],
            $category,
            $timeFrom,
            $timeTo,
            $destination,
            $comment,
            $authorType,
            $authorName,
            'pending',
            (int)$link['id'],
            (int)($link['is_demo'] ?? 0),
            $now,
        ]);
        $noteId = (int)$pdo->lastInsertId();

        $pdo->prepare('UPDATE employee_form_links SET used_at = ? WHERE id = ?')->execute([$now, (int)$link['id']]);
        $pdo->commit();

        json_response([
            'ok' => true,
            'note_id' => $noteId,
            'message' => 'Спасибо! Ваш комментарий сохранён и передан руководителю.',
        ]);
    }

    public static function publicAddAddendum(string $token): void
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT l.*, e.full_name
             FROM employee_form_links l
             JOIN employees e ON e.id = l.employee_id
             WHERE l.token = ? LIMIT 1'
        );
        $st->execute([$token]);
        $link = $st->fetch();
        if (!$link) {
            json_response(['error' => 'Ссылка не найдена'], 404);
        }
        if (empty($link['used_at'])) {
            json_response(['error' => 'Сначала отправьте основную форму'], 422);
        }
        if (strtotime((string)$link['expires_at']) < time()) {
            json_response(['error' => 'Срок действия ссылки истёк'], 410);
        }

        $nst = $pdo->prepare('SELECT id, status FROM employee_notes WHERE link_id = ? LIMIT 1');
        $nst->execute([(int)$link['id']]);
        $note = $nst->fetch();
        if (!$note) {
            json_response(['error' => 'Связанная запись не найдена'], 404);
        }
        if ($note['status'] === 'cancelled') {
            json_response(['error' => 'Комментарий был отменён — дополнение невозможно'], 422);
        }

        $b = read_json_body();
        $comment = trim((string)($b['comment'] ?? ''));
        if ($comment === '' || mb_strlen($comment, 'UTF-8') < 2) {
            json_response(['error' => 'Введите текст дополнительного комментария'], 422);
        }
        $authorName = trim((string)($b['author_name'] ?? '')) ?: (string)$link['full_name'];
        $now = Database::now();

        $ins = $pdo->prepare('INSERT INTO employee_note_addenda (note_id, comment, author_type, author_name, created_at) VALUES (?, ?, ?, ?, ?)');
        $ins->execute([(int)$note['id'], $comment, 'employee_link', $authorName, $now]);

        json_response([
            'ok' => true,
            'message' => 'Дополнение с датой и временем (' . $now . ') добавлено!',
        ]);
    }

    public static function publicCancelNote(string $token): void
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM employee_form_links WHERE token = ? LIMIT 1');
        $st->execute([$token]);
        $link = $st->fetch();
        if (!$link) {
            json_response(['error' => 'Ссылка не найдена'], 404);
        }
        if (empty($link['used_at'])) {
            json_response(['error' => 'Основная форма ещё не отправлена'], 422);
        }
        if (strtotime((string)$link['expires_at']) < time()) {
            json_response(['error' => 'Срок действия ссылки истёк'], 410);
        }

        $nst = $pdo->prepare('SELECT * FROM employee_notes WHERE link_id = ? LIMIT 1');
        $nst->execute([(int)$link['id']]);
        $note = $nst->fetch();
        if (!$note) {
            json_response(['error' => 'Запись не найдена'], 404);
        }
        Auth::assertEmployeeAccess((int)$note['employee_id']);
        if ($note['status'] !== 'pending') {
            json_response(['error' => 'Нельзя отменить запись, которая уже рассмотрена руководителем или отменена'], 409);
        }

        $now = Database::now();
        $pdo->prepare("UPDATE employee_notes SET status = 'cancelled', reviewed_at = ?, review_comment = ? WHERE id = ?")
            ->execute([$now, 'Отменено автором по ссылке (' . $now . ')', (int)$note['id']]);

        json_response(['ok' => true, 'message' => 'Комментарий отменён. Повторная отправка основной формы по этой ссылке заблокирована.']);
    }

    public static function renderPublicFormPage(string $token): never
    {
        $safeToken = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');
        header('Content-Type: text/html; charset=utf-8');
        echo <<<HTML
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Цифровая отметка СКУД — Причина опоздания / выезда</title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; background: #f1f5f9; color: #0f172a; padding: 16px; }
  .wrap { max-width: 520px; margin: 16px auto; background: #fff; border-radius: 14px; box-shadow: 0 10px 30px rgba(15,23,42,.08); padding: 22px; border: 1px solid #e2e8f0; }
  .head { display: flex; align-items: center; gap: 12px; margin-bottom: 16px; }
  .logo { width: 42px; height: 42px; border-radius: 10px; background: #2563eb; color: #fff; font-weight: 800; display: flex; align-items: center; justify-content: center; font-size: 12px; flex-shrink: 0; }
  h1 { margin: 0; font-size: 17px; }
  .sub { font-size: 13px; color: #64748b; margin-top: 2px; }
  .box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 12px; margin-bottom: 14px; font-size: 13.5px; }
  .box-row { display: flex; justify-content: space-between; gap: 8px; padding: 3px 0; }
  .fg { margin-bottom: 13px; }
  label { display: block; font-size: 12.5px; font-weight: 600; margin-bottom: 5px; color: #334155; }
  input, select, textarea { width: 100%; padding: 10px 11px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; font-family: inherit; }
  .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
  .btn { width: 100%; padding: 12px; border: none; border-radius: 9px; background: #2563eb; color: #fff; font-size: 15px; font-weight: 700; cursor: pointer; }
  .btn:disabled { opacity: .6; cursor: default; }
  .alert { padding: 12px; border-radius: 9px; font-size: 13.5px; margin-bottom: 12px; }
  .ok { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
  .err { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
  .warn { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
</style>
</head>
<body>
<div class="wrap">
  <div class="head">
    <div class="logo">СКУД</div>
    <div>
      <h1>Объяснительная / Служебный выезд</h1>
      <div class="sub">Быстрая цифровая форма без входа в систему</div>
    </div>
  </div>
  <div id="content">Загрузка данных...</div>
</div>
<script>
const token = "{$safeToken}";
const el = document.getElementById('content');
function esc(s){ return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

async function load() {
  try {
    const r = await fetch('/api/public/form/' + encodeURIComponent(token));
    const d = await r.json();
    if (!r.ok) { el.innerHTML = '<div class="alert err">' + esc(d.error || 'Ссылка недействительна') + '</div>'; return; }

    let info = '<div class="box">'
      + '<div class="box-row"><span>Сотрудник:</span><strong>' + esc(d.employee_name) + '</strong></div>'
      + '<div class="box-row"><span>Отдел:</span><span>' + esc(d.department_name || '—') + '</span></div>'
      + '<div class="box-row"><span>Дата:</span><strong>' + esc(d.work_date) + '</strong></div>';
    if (d.attendance) {
      info += '<div class="box-row"><span>По графику:</span><span>' + esc(d.attendance.planned_start || 'Выходной') + (d.attendance.planned_end ? '–' + esc(d.attendance.planned_end) : '') + '</span></div>';
      info += '<div class="box-row"><span>Факт СКУД:</span><span>' + esc(d.attendance.first_in || '—') + ' – ' + esc(d.attendance.last_out || '—') + (d.attendance.late_minutes > 0 ? ' (опозд. +' + d.attendance.late_minutes + ' мин)' : '') + '</span></div>';
    }
    if (d.kpp_comment) {
      info += '<div style="margin-top:8px;padding-top:8px;border-top:1px solid #e2e8f0;color:#475569;"><strong>Комментарий КПП / инициатора:</strong> ' + esc(d.kpp_comment) + '</div>';
    }
    info += '</div>';

    if (d.used_at && d.submitted_note) {
      const sn = d.submitted_note;
      const addHtml = (sn.addenda && sn.addenda.length)
        ? '<div style="margin-top:10px;padding-top:10px;border-top:1px solid #cbd5e1;"><strong>Дополнения (история дописок):</strong>'
          + sn.addenda.map(a => '<div style="margin-top:6px;padding:8px;background:#fff;border-radius:7px;border:1px solid #e2e8f0;"><div style="font-size:11.5px;color:#64748b;">➕ ' + esc(a.created_at) + ' · ' + esc(a.author_name) + '</div><div style="margin-top:3px;">' + esc(a.comment) + '</div></div>').join('')
          + '</div>'
        : '';

      if (sn.status === 'cancelled') {
        el.innerHTML = info + '<div class="alert warn"><strong>Комментарий отменён</strong><br>'
          + 'Первоначальный текст (' + esc(sn.created_at) + '): ' + esc(sn.comment) + '<br>'
          + (sn.review_comment ? '<span style="font-size:12px;">' + esc(sn.review_comment) + '</span>' : '')
          + addHtml + '</div>';
        return;
      }

      let html = info + '<div class="alert ok"><strong>Форма заполнена (1 раз, ' + esc(d.used_at) + ')</strong><br>'
        + 'Тип: <b>' + esc(sn.category_label) + '</b><br>'
        + 'Основной комментарий: ' + esc(sn.comment)
        + addHtml + '</div>';

      if (!d.expired) {
        html += '<div class="box" style="margin-top:12px;">'
          + '<div style="font-weight:700;margin-bottom:6px;">Ошиблись с числом или нужно уточнить?</div>'
          + '<div class="sub" style="margin-bottom:10px;">Повторно заполнить основную форму нельзя, но можно дописать доп. комментарий с датой и временем:</div>'
          + '<form id="add-form">'
          + '<div class="fg"><textarea id="add-comment" rows="2" required placeholder="Например: Уточнение по дате — выезд был перенесён с 07.12 на 08.12, вернулся в 15:20..."></textarea></div>'
          + '<div id="add-err" class="alert err" style="display:none;"></div>'
          + '<button type="submit" class="btn" id="add-btn">➕ Дописать комментарий (с датой и временем)</button>'
          + '</form>'
          + (sn.status === 'pending' ? '<button type="button" id="cancel-btn" class="btn" style="margin-top:10px;background:#dc2626;">🚫 Отменить комментарий</button>' : '')
          + '</div>';
      }
      el.innerHTML = html;

      document.getElementById('add-form')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const b = document.getElementById('add-btn');
        const er = document.getElementById('add-err');
        er.style.display = 'none';
        b.disabled = true;
        try {
          const r2 = await fetch('/api/public/form/' + encodeURIComponent(token) + '/addendum', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ comment: document.getElementById('add-comment').value }),
          });
          const a2 = await r2.json();
          if (!r2.ok) throw new Error(a2.error || 'Ошибка');
          await load();
        } catch (ex) {
          er.textContent = ex.message;
          er.style.display = 'block';
          b.disabled = false;
        }
      });

      document.getElementById('cancel-btn')?.addEventListener('click', async () => {
        if (!confirm('Отменить отправленный комментарий? Повторно заполнить эту ссылку будет нельзя.')) return;
        const r3 = await fetch('/api/public/form/' + encodeURIComponent(token) + '/cancel', { method: 'POST', body: '{}' });
        const a3 = await r3.json();
        if (!r3.ok) { alert(a3.error || 'Ошибка'); return; }
        await load();
      });
      return;
    }
    if (d.expired) {
      el.innerHTML = info + '<div class="alert err">Срок действия ссылки истёк (' + esc(d.expires_at) + ').</div>';
      return;
    }

    el.innerHTML = info + '<div class="alert warn" style="font-size:12.5px;">Основную форму можно заполнить <b>только 1 раз</b>. После отправки можно дописать дополнительное уточнение с датой/временем или отменить запись.</div>' + `
      <form id="pf">
        <div class="fg">
          <label>Кто заполняет</label>
          <select id="filled_by">
            <option value="employee">Сотрудник (о себе)</option>
            <option value="manager">Руководитель / Охрана КПП</option>
          </select>
        </div>
        <div class="fg" id="author_wrap" style="display:none;">
          <label>Ваше имя / должность (опционально)</label>
          <input type="text" id="author_name" placeholder="Например: Начальник цеха / КПП">
        </div>
        <div class="fg">
          <label>Причина / тип события</label>
          <select id="category">
            <option value="field_trip">Служебный выезд / поездка по работе</option>
            <option value="late_reason">Причина опоздания</option>
            <option value="absence_reason">Причина отсутствия</option>
            <option value="early_leave">Ранний уход</option>
            <option value="remote_work">Работа удалённо / на объекте</option>
            <option value="other">Другое</option>
          </select>
        </div>
        <div class="fg" id="dest_wrap">
          <label>Куда выезжаете / объект (если выезд)</label>
          <input type="text" id="destination" placeholder="Например: Новая Почта, клиент, налоговая, объект №2...">
        </div>
        <div class="grid2">
          <div class="fg"><label>Время с (24ч, опц.)</label><input type="text" id="time_from" inputmode="numeric" maxlength="5" placeholder="ЧЧ:ММ" pattern="^([01]\d|2[0-3]):[0-5]\d$"></div>
          <div class="fg"><label>Время по (24ч, опц.)</label><input type="text" id="time_to" inputmode="numeric" maxlength="5" placeholder="ЧЧ:ММ" pattern="^([01]\d|2[0-3]):[0-5]\d$"></div>
        </div>
        <div class="fg">
          <label>Подробный комментарий *</label>
          <textarea id="comment" rows="3" required placeholder="Укажите причину опоздания, цель выезда или отсутствия..."></textarea>
        </div>
        <div id="err" class="alert err" style="display:none;"></div>
        <button type="submit" class="btn" id="sbtn">Отправить отчёт</button>
      </form>
    `;
    document.getElementById('category').value = d.default_category || 'late_reason';
    ['time_from', 'time_to'].forEach((tid) => {
      const inp = document.getElementById(tid);
      inp.addEventListener('input', () => {
        const dig = inp.value.replace(/[^0-9]/g, '').slice(0, 4);
        inp.value = dig.length >= 3 ? dig.slice(0, 2) + ':' + dig.slice(2) : dig;
      });
    });
    document.getElementById('filled_by').addEventListener('change', (e) => {
      document.getElementById('author_wrap').style.display = e.target.value === 'manager' ? 'block' : 'none';
    });
    document.getElementById('pf').addEventListener('submit', async (e) => {
      e.preventDefault();
      const btn = document.getElementById('sbtn');
      const err = document.getElementById('err');
      err.style.display = 'none';
      btn.disabled = true;
      btn.textContent = 'Отправка...';
      try {
        const res = await fetch('/api/public/form/' + encodeURIComponent(token), {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            filled_by: document.getElementById('filled_by').value,
            author_name: document.getElementById('author_name').value,
            category: document.getElementById('category').value,
            destination: document.getElementById('destination').value,
            time_from: document.getElementById('time_from').value,
            time_to: document.getElementById('time_to').value,
            comment: document.getElementById('comment').value,
          }),
        });
        const ans = await res.json();
        if (!res.ok) throw new Error(ans.error || 'Ошибка отправки');
        await load();
      } catch (ex) {
        err.textContent = ex.message;
        err.style.display = 'block';
        btn.disabled = false;
        btn.textContent = 'Отправить отчёт';
      }
    });
  } catch (e) {
    el.innerHTML = '<div class="alert err">Не удалось загрузить форму: ' + esc(e.message) + '</div>';
  }
}
load();
</script>
</body>
</html>
HTML;
        exit;
    }

    private static function buildLinkUrl(string $token): string
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'public_base_url'");
        $st->execute();
        $base = rtrim(trim((string)$st->fetchColumn()), '/');
        if ($base === '') {
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
            $scheme = $https ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1:8080';
            $base = $scheme . '://' . $host;
        }
        return $base . '/form/' . $token;
    }

    private static function upsertDayOverride(int $empId, string $workDate, string $type, string $comment, int $userId, string $now): void
    {
        $pdo = Database::pdo();
        $find = $pdo->prepare('SELECT id FROM employee_day_overrides WHERE employee_id = ? AND work_date = ?');
        $find->execute([$empId, $workDate]);
        if ($row = $find->fetch()) {
            $pdo->prepare('UPDATE employee_day_overrides SET override_type = ?, comment = ?, updated_at = ? WHERE id = ?')
                ->execute([$type, $comment, $now, (int)$row['id']]);
        } else {
            $pdo->prepare('INSERT INTO employee_day_overrides (employee_id, work_date, override_type, comment, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$empId, $workDate, $type, $comment, $userId, $now, $now]);
        }
    }
}
