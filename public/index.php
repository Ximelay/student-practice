<?php

require_once __DIR__ . '/../src/Support.php';

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    exit;
}

header('Access-Control-Allow-Origin: *');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; script-src 'self' https://cdn.jsdelivr.net; style-src 'self' https://cdn.jsdelivr.net 'unsafe-inline'; connect-src 'self'; img-src 'self' data:");

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

if ($uri === '/openapi.yaml') {
    header('Content-Type: text/yaml; charset=utf-8');
    header('Content-Disposition: inline; filename="openapi.yaml"');
    readfile(__DIR__ . '/docs/openapi.yaml');
    exit;
}

if ($uri === '/docs') {
    readfile(__DIR__ . '/docs.html');
    exit;
}

if (!str_starts_with($uri, '/api')) {
    readfile(__DIR__ . '/app.html');
    exit;
}

$db = db();

function task_deadline($value): string
{
    $deadline = trim((string)($value ?? ''));

    if ($deadline === '') {
        json_response(['message' => 'Укажите дедлайн'], 422);
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline)) {
        json_response(['message' => 'Укажите корректный дедлайн'], 422);
    }

    [$year, $month, $day] = array_map('intval', explode('-', $deadline));

    if (!checkdate($month, $day, $year)) {
        json_response(['message' => 'Укажите корректный дедлайн'], 422);
    }

    return $deadline;
}

try {
    if ($method === 'POST' && $uri === '/api/auth/register') {
        $data = request_body();
        $name = trim($data['name'] ?? '');
        $email = strtolower(trim($data['email'] ?? ''));
        $password = $data['password'] ?? '';
        $role = 'intern';

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            json_response(['message' => 'Заполните имя, email и пароль от 8 символов'], 422);
        }

        $stmt = $db->prepare('
            INSERT INTO users (name, email, password_hash, role, group_name)
            VALUES (?, ?, ?, ?, ?)
            RETURNING *
        ');
        $stmt->execute([
            $name,
            $email,
            password_hash($password, PASSWORD_BCRYPT),
            $role,
            $role === 'intern' ? 'И-323' : null,
        ]);
        $user = $stmt->fetch();

        json_response(['user' => public_user($user), 'tokens' => issue_tokens($user)], 201);
    }

    if ($method === 'POST' && $uri === '/api/auth/login') {
        $data = request_body();
        $email = strtolower(trim($data['email'] ?? ''));
        $password = $data['password'] ?? '';

        $stmt = $db->prepare('SELECT * FROM users WHERE email = ? AND deleted_at IS NULL');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || (int)$user['is_blocked'] === 1 || !password_verify($password, $user['password_hash'])) {
            json_response(['message' => 'Неверный email или пароль'], 401);
        }

        json_response(['user' => public_user($user), 'tokens' => issue_tokens($user)]);
    }

    if ($method === 'POST' && $uri === '/api/auth/refresh') {
        $data = request_body();
        $refresh = $data['refresh_token'] ?? '';
        $hash = hash('sha256', $refresh);

        $stmt = $db->prepare('
            SELECT u.*
            FROM refresh_tokens rt
            JOIN users u ON u.id = rt.user_id
            WHERE rt.token_hash = ? AND rt.revoked_at IS NULL AND rt.expires_at > NOW() AND u.deleted_at IS NULL
        ');
        $stmt->execute([$hash]);
        $row = $stmt->fetch();

        if (!$row) {
            json_response(['message' => 'Refresh token недействителен'], 401);
        }

        $db->prepare('UPDATE refresh_tokens SET revoked_at = NOW() WHERE token_hash = ?')->execute([$hash]);
        json_response(['user' => public_user($row), 'tokens' => issue_tokens($row)]);
    }

    if ($method === 'POST' && $uri === '/api/auth/logout') {
        require_auth();
        $data = request_body();

        if (!empty($data['refresh_token'])) {
            $db->prepare('UPDATE refresh_tokens SET revoked_at = NOW() WHERE token_hash = ?')->execute([hash('sha256', $data['refresh_token'])]);
        }

        json_response(['message' => 'Вы вышли из системы']);
    }

    if ($method === 'GET' && $uri === '/api/me') {
        json_response(['user' => public_user(require_auth())]);
    }

    if ($method === 'GET' && $uri === '/api/dashboard') {
        $user = require_auth();
        $stats = [];
        $cards = [];
        $chartWhere = '';
        $chartParams = [];

        if ($user['role'] === 'admin') {
            $stats['tasks'] = (int)$db->query('SELECT COUNT(*) FROM tasks WHERE deleted_at IS NULL')->fetchColumn();
            $stats['completed'] = (int)$db->query("SELECT COUNT(*) FROM tasks WHERE status = 'done' AND deleted_at IS NULL")->fetchColumn();
            $stats['overdue'] = (int)$db->query("SELECT COUNT(*) FROM tasks WHERE deadline < CURRENT_DATE AND status != 'done' AND deleted_at IS NULL")->fetchColumn();
            $stats['approved'] = (int)$db->query("SELECT COUNT(*) FROM submissions WHERE status = 'approved'")->fetchColumn();
            $stats['rejected'] = (int)$db->query("SELECT COUNT(*) FROM submissions WHERE status = 'rejected'")->fetchColumn();
            $stats['interns'] = (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'intern' AND deleted_at IS NULL")->fetchColumn();
            $cards = [
                ['label' => 'Всего задач', 'value' => $stats['tasks']],
                ['label' => 'Завершено', 'value' => $stats['completed']],
                ['label' => 'Просрочено', 'value' => $stats['overdue']],
                ['label' => 'Принято сдач', 'value' => $stats['approved']],
                ['label' => 'Отклонено', 'value' => $stats['rejected']],
                ['label' => 'Практикантов', 'value' => $stats['interns']],
            ];
        } elseif ($user['role'] === 'mentor') {
            $stmt = $db->prepare("SELECT COUNT(*) FROM tasks WHERE mentor_id = ? AND deleted_at IS NULL");
            $stmt->execute([$user['id']]);
            $stats['tasks'] = (int)$stmt->fetchColumn();

            $stmt = $db->prepare("SELECT COUNT(*) FROM tasks WHERE mentor_id = ? AND status = 'done' AND deleted_at IS NULL");
            $stmt->execute([$user['id']]);
            $stats['completed'] = (int)$stmt->fetchColumn();

            $stmt = $db->prepare("SELECT COUNT(*) FROM tasks WHERE mentor_id = ? AND deadline < CURRENT_DATE AND status != 'done' AND deleted_at IS NULL");
            $stmt->execute([$user['id']]);
            $stats['overdue'] = (int)$stmt->fetchColumn();

            $stmt = $db->prepare("SELECT COUNT(DISTINCT assigned_to) FROM tasks WHERE mentor_id = ? AND assigned_to IS NOT NULL AND deleted_at IS NULL");
            $stmt->execute([$user['id']]);
            $stats['interns'] = (int)$stmt->fetchColumn();

            $stmt = $db->prepare("SELECT COUNT(*) FROM submissions s JOIN tasks t ON t.id = s.task_id WHERE t.mentor_id = ? AND s.status = 'pending'");
            $stmt->execute([$user['id']]);
            $stats['pending'] = (int)$stmt->fetchColumn();

            $stmt = $db->prepare("SELECT COUNT(*) FROM submissions s JOIN tasks t ON t.id = s.task_id WHERE t.mentor_id = ? AND s.status = 'approved'");
            $stmt->execute([$user['id']]);
            $stats['approved'] = (int)$stmt->fetchColumn();

            $cards = [
                ['label' => 'Мои задачи', 'value' => $stats['tasks']],
                ['label' => 'Завершено', 'value' => $stats['completed']],
                ['label' => 'Просрочено', 'value' => $stats['overdue']],
                ['label' => 'На проверке', 'value' => $stats['pending']],
                ['label' => 'Принято сдач', 'value' => $stats['approved']],
                ['label' => 'Подопечных', 'value' => $stats['interns']],
            ];
            $chartWhere = 'AND t.mentor_id = ?';
            $chartParams[] = $user['id'];
        } else {
            $stmt = $db->prepare("SELECT COUNT(*) FROM tasks WHERE assigned_to = ? AND deleted_at IS NULL");
            $stmt->execute([$user['id']]);
            $stats['tasks'] = (int)$stmt->fetchColumn();

            $stmt = $db->prepare("SELECT COUNT(*) FROM tasks WHERE assigned_to = ? AND status = 'done' AND deleted_at IS NULL");
            $stmt->execute([$user['id']]);
            $stats['completed'] = (int)$stmt->fetchColumn();

            $stmt = $db->prepare("SELECT COUNT(*) FROM tasks WHERE assigned_to = ? AND deadline < CURRENT_DATE AND status != 'done' AND deleted_at IS NULL");
            $stmt->execute([$user['id']]);
            $stats['overdue'] = (int)$stmt->fetchColumn();

            $stmt = $db->prepare("SELECT COUNT(*) FROM submissions WHERE intern_id = ? AND status = 'pending'");
            $stmt->execute([$user['id']]);
            $stats['pending'] = (int)$stmt->fetchColumn();

            $stmt = $db->prepare("SELECT COUNT(*) FROM submissions WHERE intern_id = ? AND status = 'approved'");
            $stmt->execute([$user['id']]);
            $stats['approved'] = (int)$stmt->fetchColumn();

            $stats['progress'] = $stats['tasks'] > 0 ? round($stats['completed'] / $stats['tasks'] * 100) : 0;
            $cards = [
                ['label' => 'Мои задачи', 'value' => $stats['tasks']],
                ['label' => 'Выполнено', 'value' => $stats['completed']],
                ['label' => 'Прогресс', 'value' => $stats['progress'] . '%'],
                ['label' => 'Просрочено', 'value' => $stats['overdue']],
                ['label' => 'На проверке', 'value' => $stats['pending']],
                ['label' => 'Принято', 'value' => $stats['approved']],
            ];
            $chartWhere = 'AND s.intern_id = ?';
            $chartParams[] = $user['id'];
        }

        $stmt = $db->prepare("
            SELECT to_char(day, 'DD.MM') AS label, COUNT(s.id)::int AS count
            FROM generate_series(CURRENT_DATE - INTERVAL '6 days', CURRENT_DATE, INTERVAL '1 day') day
            LEFT JOIN submissions s ON DATE(s.created_at) = DATE(day) AND s.status = 'approved'
            LEFT JOIN tasks t ON t.id = s.task_id
            WHERE 1 = 1 $chartWhere
            GROUP BY day
            ORDER BY day
        ");
        $stmt->execute($chartParams);
        $chart = $stmt->fetchAll();

        json_response(['stats' => $stats, 'cards' => $cards, 'chart' => $chart]);
    }

    if ($method === 'GET' && $uri === '/api/tasks') {
        $user = require_auth();
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(50, max(1, (int)($_GET['per_page'] ?? 20)));
        $offset = ($page - 1) * $perPage;
        $where = ['t.deleted_at IS NULL'];
        $params = [];

        if ($user['role'] === 'mentor') {
            $where[] = '(t.mentor_id = ? OR t.assigned_to IS NULL)';
            $params[] = $user['id'];
        }

        if ($user['role'] === 'intern') {
            $where[] = 't.assigned_to = ?';
            $params[] = $user['id'];
        }

        if (!empty($_GET['status'])) {
            $where[] = 't.status = ?';
            $params[] = $_GET['status'];
        }

        if (!empty($_GET['priority'])) {
            $where[] = 't.priority = ?';
            $params[] = $_GET['priority'];
        }

        if (!empty($_GET['q'])) {
            $where[] = '(LOWER(t.title) LIKE ? OR LOWER(t.description) LIKE ?)';
            $params[] = '%' . strtolower($_GET['q']) . '%';
            $params[] = '%' . strtolower($_GET['q']) . '%';
        }

        $sorts = [
            'created_at' => 't.created_at DESC',
            'deadline' => 't.deadline ASC NULLS LAST',
            'priority' => "CASE t.priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END",
        ];
        $order = $sorts[$_GET['sort'] ?? 'created_at'] ?? $sorts['created_at'];
        $whereSql = implode(' AND ', $where);

        $stmt = $db->prepare("SELECT COUNT(*) FROM tasks t WHERE $whereSql");
        $stmt->execute($params);
        $total = (int)$stmt->fetchColumn();

        $stmt = $db->prepare("
            SELECT t.*, m.name AS mentor_name, i.name AS intern_name, g.name AS group_name
            FROM tasks t
            JOIN users m ON m.id = t.mentor_id
            LEFT JOIN users i ON i.id = t.assigned_to
            LEFT JOIN practice_groups g ON g.id = t.group_id
            WHERE $whereSql
            ORDER BY $order
            LIMIT $perPage OFFSET $offset
        ");
        $stmt->execute($params);

        json_response([
            'data' => $stmt->fetchAll(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total],
        ]);
    }

    if ($method === 'POST' && $uri === '/api/tasks') {
        $user = require_role(['admin', 'mentor']);
        $data = request_body();
        $title = trim($data['title'] ?? '');
        $description = trim($data['description'] ?? '');
        $status = $data['status'] ?? 'new';
        $priority = $data['priority'] ?? 'medium';
        $complexity = $data['complexity'] ?? 'junior';
        $deadline = task_deadline($data['deadline'] ?? null);

        if ($title === '' || strlen($title) > 255 || $description === '') {
            json_response(['message' => 'Название и описание обязательны'], 422);
        }

        if (!in_array($status, ['new', 'assigned', 'in_progress', 'done'], true)) {
            json_response(['message' => 'Некорректный статус'], 422);
        }

        if (!in_array($priority, ['low', 'medium', 'high'], true) || !in_array($complexity, ['junior', 'middle', 'senior'], true)) {
            json_response(['message' => 'Некорректный приоритет или сложность'], 422);
        }

        $mentorId = $user['role'] === 'admin' && !empty($data['mentor_id']) ? (int)$data['mentor_id'] : (int)$user['id'];
        $stmt = $db->prepare('
            INSERT INTO tasks (title, description, mentor_id, assigned_to, group_id, status, priority, complexity, tags, deadline)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            RETURNING *
        ');
        $stmt->execute([
            $title,
            $description,
            $mentorId,
            $data['assigned_to'] ?? null,
            $data['group_id'] ?? null,
            $status,
            $priority,
            $complexity,
            trim($data['tags'] ?? ''),
            $deadline,
        ]);
        $task = $stmt->fetch();

        $db->prepare('INSERT INTO task_history (task_id, user_id, action, new_status) VALUES (?, ?, ?, ?)')->execute([$task['id'], $user['id'], 'create', $status]);
        json_response(['data' => $task], 201);
    }

    if (preg_match('#^/api/tasks/(\d+)$#', $uri, $matches)) {
        $id = (int)$matches[1];

        if ($method === 'GET') {
            $user = require_auth();
            $stmt = $db->prepare('
                SELECT t.*, m.name AS mentor_name, i.name AS intern_name, g.name AS group_name
                FROM tasks t
                JOIN users m ON m.id = t.mentor_id
                LEFT JOIN users i ON i.id = t.assigned_to
                LEFT JOIN practice_groups g ON g.id = t.group_id
                WHERE t.id = ? AND t.deleted_at IS NULL
            ');
            $stmt->execute([$id]);
            $task = $stmt->fetch();

            if (!$task || !can_see_task($user, $task)) {
                json_response(['message' => 'Задача не найдена'], 404);
            }

            $stmt = $db->prepare('SELECT s.*, u.name AS intern_name FROM submissions s JOIN users u ON u.id = s.intern_id WHERE s.task_id = ? ORDER BY s.created_at DESC');
            $stmt->execute([$id]);
            $submissions = $stmt->fetchAll();

            $stmt = $db->prepare('SELECT c.*, u.name AS author_name, u.role AS author_role FROM comments c JOIN users u ON u.id = c.author_id WHERE c.task_id = ? AND c.deleted_at IS NULL ORDER BY c.created_at DESC');
            $stmt->execute([$id]);
            $comments = $stmt->fetchAll();

            $stmt = $db->prepare('SELECT * FROM task_history WHERE task_id = ? ORDER BY created_at DESC LIMIT 30');
            $stmt->execute([$id]);

            json_response(['data' => $task, 'submissions' => $submissions, 'comments' => $comments, 'history' => $stmt->fetchAll()]);
        }

        if ($method === 'PATCH' || $method === 'PUT') {
            $user = require_role(['admin', 'mentor']);
            $stmt = $db->prepare('SELECT * FROM tasks WHERE id = ? AND deleted_at IS NULL');
            $stmt->execute([$id]);
            $task = $stmt->fetch();

            if (!$task || !can_edit_task($user, $task)) {
                json_response(['message' => 'Нет доступа'], 403);
            }

            $data = request_body();
            $title = trim($data['title'] ?? $task['title']);
            $description = trim($data['description'] ?? $task['description']);
            $status = $data['status'] ?? $task['status'];
            $priority = $data['priority'] ?? $task['priority'];
            $complexity = $data['complexity'] ?? $task['complexity'];
            $deadline = task_deadline(array_key_exists('deadline', $data) ? $data['deadline'] : $task['deadline']);

            if ($title === '' || $description === '') {
                json_response(['message' => 'Название и описание обязательны'], 422);
            }

            if (!in_array($status, ['new', 'assigned', 'in_progress', 'done'], true)
                || !in_array($priority, ['low', 'medium', 'high'], true)
                || !in_array($complexity, ['junior', 'middle', 'senior'], true)) {
                json_response(['message' => 'Некорректные значения задачи'], 422);
            }

            $stmt = $db->prepare('
                UPDATE tasks
                SET title = ?, description = ?, assigned_to = ?, group_id = ?, status = ?, priority = ?, complexity = ?, tags = ?, deadline = ?, updated_at = NOW()
                WHERE id = ?
                RETURNING *
            ');
            $stmt->execute([
                $title,
                $description,
                array_key_exists('assigned_to', $data) ? $data['assigned_to'] : $task['assigned_to'],
                array_key_exists('group_id', $data) ? $data['group_id'] : $task['group_id'],
                $status,
                $priority,
                $complexity,
                $data['tags'] ?? $task['tags'],
                $deadline,
                $id,
            ]);
            $updated = $stmt->fetch();
            $db->prepare('INSERT INTO task_history (task_id, user_id, action, old_status, new_status) VALUES (?, ?, ?, ?, ?)')->execute([$id, $user['id'], 'edit', $task['status'], $status]);

            json_response(['data' => $updated]);
        }

        if ($method === 'DELETE') {
            $user = require_role('admin');
            $db->prepare('UPDATE tasks SET deleted_at = NOW() WHERE id = ?')->execute([$id]);
            $db->prepare('INSERT INTO task_history (task_id, user_id, action) VALUES (?, ?, ?)')->execute([$id, $user['id'], 'delete']);
            json_response(['message' => 'Задача удалена']);
        }
    }

    if (preg_match('#^/api/tasks/(\d+)/status$#', $uri, $matches) && $method === 'PATCH') {
        $user = require_auth();
        $id = (int)$matches[1];
        $data = request_body();
        $status = $data['status'] ?? '';

        if (!in_array($status, ['new', 'assigned', 'in_progress', 'done'], true)) {
            json_response(['message' => 'Некорректный статус'], 422);
        }

        $stmt = $db->prepare('SELECT * FROM tasks WHERE id = ? AND deleted_at IS NULL');
        $stmt->execute([$id]);
        $task = $stmt->fetch();
        $allowed = $task && (can_edit_task($user, $task) || ($user['role'] === 'intern' && (int)$task['assigned_to'] === (int)$user['id'] && in_array($status, ['in_progress', 'done'], true)));

        if (!$allowed) {
            json_response(['message' => 'Нет доступа'], 403);
        }

        $db->prepare('UPDATE tasks SET status = ?, updated_at = NOW() WHERE id = ?')->execute([$status, $id]);
        $db->prepare('INSERT INTO task_history (task_id, user_id, action, old_status, new_status) VALUES (?, ?, ?, ?, ?)')->execute([$id, $user['id'], 'status', $task['status'], $status]);
        json_response(['message' => 'Статус обновлен']);
    }

    if (preg_match('#^/api/tasks/(\d+)/submissions$#', $uri, $matches) && $method === 'POST') {
        $user = require_role('intern');
        $taskId = (int)$matches[1];
        $data = request_body();
        $link = trim($data['github_link'] ?? '');

        $stmt = $db->prepare('SELECT * FROM tasks WHERE id = ? AND assigned_to = ? AND deleted_at IS NULL');
        $stmt->execute([$taskId, $user['id']]);
        $task = $stmt->fetch();

        if (!$task || !preg_match('~^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/?$~', $link)) {
            json_response(['message' => 'Нужна корректная ссылка на GitHub'], 422);
        }

        $stmt = $db->prepare("SELECT COUNT(*) FROM submissions WHERE task_id = ? AND intern_id = ? AND status = 'pending'");
        $stmt->execute([$taskId, $user['id']]);

        if ((int)$stmt->fetchColumn() > 0) {
            json_response(['message' => 'Уже есть сдача на проверке'], 422);
        }

        $stmt = $db->prepare('INSERT INTO submissions (task_id, intern_id, github_link, comment) VALUES (?, ?, ?, ?) RETURNING *');
        $stmt->execute([$taskId, $user['id'], $link, trim($data['comment'] ?? '')]);
        json_response(['data' => $stmt->fetch()], 201);
    }

    if (preg_match('#^/api/submissions/(\d+)/review$#', $uri, $matches) && $method === 'PATCH') {
        $user = require_role(['admin', 'mentor']);
        $id = (int)$matches[1];
        $data = request_body();
        $status = $data['status'] ?? '';
        $score = array_key_exists('score', $data) && $data['score'] !== '' ? (int)$data['score'] : null;

        if (!in_array($status, ['approved', 'rejected', 'on_revision'], true) || ($score !== null && ($score < 0 || $score > 100))) {
            json_response(['message' => 'Проверьте статус и оценку'], 422);
        }

        $stmt = $db->prepare('SELECT s.*, t.mentor_id FROM submissions s JOIN tasks t ON t.id = s.task_id WHERE s.id = ?');
        $stmt->execute([$id]);
        $submission = $stmt->fetch();

        if (!$submission || ($user['role'] !== 'admin' && (int)$submission['mentor_id'] !== (int)$user['id'])) {
            json_response(['message' => 'Нет доступа'], 403);
        }

        $stmt = $db->prepare('UPDATE submissions SET status = ?, score = ?, reviewed_at = NOW() WHERE id = ? RETURNING *');
        $stmt->execute([$status, $score, $id]);
        $updated = $stmt->fetch();

        if ($status === 'approved') {
            $db->prepare("UPDATE tasks SET status = 'done', updated_at = NOW() WHERE id = ?")->execute([$submission['task_id']]);
        }

        json_response(['data' => $updated]);
    }

    if (preg_match('#^/api/tasks/(\d+)/comments$#', $uri, $matches) && $method === 'POST') {
        $user = require_auth();
        $taskId = (int)$matches[1];
        $data = request_body();
        $text = trim($data['text'] ?? '');

        if ($text === '') {
            json_response(['message' => 'Комментарий не может быть пустым'], 422);
        }

        $stmt = $db->prepare('SELECT * FROM tasks WHERE id = ? AND deleted_at IS NULL');
        $stmt->execute([$taskId]);
        $task = $stmt->fetch();

        if (!$task || !can_see_task($user, $task)) {
            json_response(['message' => 'Нет доступа'], 403);
        }

        $stmt = $db->prepare('
            INSERT INTO comments (task_id, submission_id, author_id, parent_id, text, rating)
            VALUES (?, ?, ?, ?, ?, ?)
            RETURNING *
        ');
        $stmt->execute([
            $taskId,
            $data['submission_id'] ?? null,
            $user['id'],
            $data['parent_id'] ?? null,
            $text,
            $data['rating'] ?? null,
        ]);
        json_response(['data' => $stmt->fetch()], 201);
    }

    if ($method === 'GET' && $uri === '/api/users') {
        $user = require_role(['admin', 'mentor']);
        $role = $_GET['role'] ?? '';
        $params = [];
        $where = ['u.deleted_at IS NULL'];

        if ($user['role'] === 'mentor') {
            $role = 'intern';
        }

        if ($role !== '') {
            $where[] = 'u.role = ?';
            $params[] = $role;
        }

        $stmt = $db->prepare('
            SELECT u.id, u.name, u.email, u.role, u.group_name, u.is_blocked, g.name AS group_title
            FROM users u
            LEFT JOIN practice_groups g ON g.id = u.group_id
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY u.role, u.name
        ');
        $stmt->execute($params);
        json_response(['data' => $stmt->fetchAll()]);
    }

    if (preg_match('#^/api/users/(\d+)$#', $uri, $matches) && $method === 'PATCH') {
        require_role('admin');
        $id = (int)$matches[1];
        $data = request_body();
        $role = $data['role'] ?? 'intern';

        if (!in_array($role, ['admin', 'mentor', 'intern'], true)) {
            json_response(['message' => 'Некорректная роль'], 422);
        }

        $stmt = $db->prepare('
            UPDATE users
            SET role = ?,
                is_blocked = ?,
                group_id = COALESCE(?, group_id),
                group_name = COALESCE(?, group_name)
            WHERE id = ?
            RETURNING id, name, email, role, group_name, is_blocked
        ');
        $stmt->execute([
            $role,
            !empty($data['is_blocked']) ? 1 : 0,
            $data['group_id'] ?? null,
            $data['group_name'] ?? null,
            $id,
        ]);
        json_response(['data' => $stmt->fetch()]);
    }

    if ($method === 'GET' && $uri === '/api/groups') {
        require_auth();
        $rows = $db->query('SELECT g.*, u.name AS mentor_name FROM practice_groups g LEFT JOIN users u ON u.id = g.mentor_id ORDER BY g.name')->fetchAll();
        json_response(['data' => $rows]);
    }

    if ($method === 'POST' && $uri === '/api/groups') {
        require_role('admin');
        $data = request_body();
        $name = trim($data['name'] ?? '');

        if ($name === '') {
            json_response(['message' => 'Название группы обязательно'], 422);
        }

        $stmt = $db->prepare('INSERT INTO practice_groups (name, mentor_id) VALUES (?, ?) RETURNING *');
        $stmt->execute([$name, $data['mentor_id'] ?? null]);
        json_response(['data' => $stmt->fetch()], 201);
    }

    if ($method === 'GET' && $uri === '/api/export/tasks.csv') {
        require_auth();
        $rows = $db->query("SELECT id, title, status, priority, complexity, deadline FROM tasks WHERE deleted_at IS NULL ORDER BY id DESC")->fetchAll();
        csv_response('tasks.csv', ['id', 'title', 'status', 'priority', 'complexity', 'deadline'], $rows);
    }

    if ($method === 'GET' && $uri === '/api/export/tasks.pdf') {
        require_auth();
        $rows = $db->query("SELECT id, title, status, priority, complexity, deadline FROM tasks WHERE deleted_at IS NULL ORDER BY id DESC LIMIT 40")->fetchAll();
        $lines = array_map(fn($row) => "#{$row['id']} {$row['title']} | {$row['status']} | {$row['priority']} | {$row['deadline']}", $rows);
        pdf_response('tasks.pdf', 'PracticePortal tasks report', $lines);
    }

    if ($method === 'GET' && $uri === '/api/export/users.csv') {
        require_role('admin');
        $rows = $db->query("SELECT id, name, email, role, group_name, is_blocked FROM users WHERE deleted_at IS NULL ORDER BY id DESC")->fetchAll();
        csv_response('users.csv', ['id', 'name', 'email', 'role', 'group_name', 'is_blocked'], $rows);
    }

    json_response(['message' => 'Маршрут не найден'], 404);
} catch (PDOException $e) {
    json_response(['message' => 'Ошибка базы данных', 'details' => $e->getMessage()], 500);
} catch (Throwable $e) {
    json_response(['message' => 'Ошибка сервера', 'details' => $e->getMessage()], 500);
}
