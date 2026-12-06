<?php

require_once __DIR__ . '/../../config/config.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET, OPTIONS');
    sendJsonResponse([
        'status' => false,
        'message' => 'Method not allowed.',
        'data' => [],
    ], 405);
}

require_once __DIR__ . '/../../config/database.php';

$filters = [];
$parameters = [];
$integerFilters = [
    'category_id' => 't.category_id',
    'assigned_to' => 't.assigned_to',
    'user_id' => 't.assigned_to',
];

foreach ($integerFilters as $key => $column) {
    if (!array_key_exists($key, $_GET)) {
        continue;
    }

    $value = $_GET[$key];
    $validated = is_string($value) || is_int($value)
        ? filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ])
        : false;

    if ($validated === false) {
        sendJsonResponse([
            'status' => false,
            'message' => $key . ' must be a positive integer.',
            'data' => [],
        ], 422);
    }

    $placeholder = ':' . $key;
    $filters[] = $column . ' = ' . $placeholder;
    $parameters[$key] = $validated;
}

$allowedStatuses = ['pending', 'in_progress', 'completed', 'cancelled', 'on_hold'];
if (array_key_exists('status', $_GET)) {
    $status = $_GET['status'];
    if (is_string($status) && in_array(strtolower($status), $allowedStatuses, true)) {
        $filters[] = 't.status = :status';
        $parameters['status'] = strtolower($status);
    }
}

if (array_key_exists('priority', $_GET)) {
    $priority = $_GET['priority'];
    if (is_string($priority) && trim($priority) !== '' && strlen($priority) <= 50) {
        $filters[] = 't.priority = :priority';
        $parameters['priority'] = strtolower(trim($priority));
    }
}

if (array_key_exists('search', $_GET)) {
    $search = trim((string)$_GET['search']);
    if ($search !== '') {
        $filters[] = '(t.title LIKE :search OR t.description LIKE :search OR assignee.full_name LIKE :search)';
        $parameters['search'] = '%' . $search . '%';
    }
}

$sql = 'SELECT
            t.id,
            t.title,
            t.description,
            t.category_id,
            c.name AS category_name,
            c.color AS category_color,
            c.category_type,
            c.milestone_or_sprint,
            t.assigned_to,
            assignee.full_name AS assigned_to_name,
            assignee.role AS assigned_to_role,
            assignee.designation AS assigned_to_designation,
            assignee.department AS assigned_to_department,
            assignee.profile_photo AS assigned_to_avatar,
            assignee.employee_id AS assigned_to_code,
            t.assigned_by,
            assigner.full_name AS assigned_by_name,
            assigner.role AS assigned_by_role,
            t.priority,
            t.status,
            t.start_date,
            t.due_date,
            t.due_time,
            t.is_my_day,
            t.is_starred,
            t.progress_percent,
            t.attachment_url,
            t.attachment_name,
            t.created_at,
            t.updated_at
        FROM tasks AS t
        LEFT JOIN task_categories AS c ON c.id = t.category_id
        LEFT JOIN users AS assignee ON assignee.id = t.assigned_to
        LEFT JOIN users AS assigner ON assigner.id = t.assigned_by';

if ($filters !== []) {
    $sql .= ' WHERE ' . implode(' AND ', $filters);
}
$sql .= ' ORDER BY t.created_at DESC, t.id DESC';

try {
    $query = $pdo->prepare($sql);
    $query->execute($parameters);
    $tasks = $query->fetchAll(PDO::FETCH_ASSOC);

    foreach ($tasks as &$task) {
        $task['id'] = (int)$task['id'];
        $task['category_id'] = $task['category_id'] !== null ? (int)$task['category_id'] : null;
        $task['assigned_to'] = $task['assigned_to'] !== null ? (int)$task['assigned_to'] : null;
        $task['assigned_by'] = $task['assigned_by'] !== null ? (int)$task['assigned_by'] : null;
        $task['is_my_day'] = (int)($task['is_my_day'] ?? 0) === 1;
        $task['is_starred'] = (int)($task['is_starred'] ?? 0) === 1;
        $task['progress_percent'] = (int)($task['progress_percent'] ?? 0);
        
        // Check overdue
        $dueDate = $task['due_date'];
        $isCompleted = in_array(strtolower($task['status'] ?? ''), ['completed', 'cancelled'], true);
        $task['is_overdue'] = (!$isCompleted && !empty($dueDate) && strtotime($dueDate) < strtotime(date('Y-m-d')));
    }
    unset($task);
} catch (PDOException $exception) {
    error_log('Task listing failed: ' . $exception->getMessage());
    sendJsonResponse([
        'status' => false,
        'message' => 'Unable to retrieve tasks.',
        'data' => [],
    ], 500);
}

sendJsonResponse([
    'status' => true,
    'message' => 'Tasks retrieved successfully.',
    'data' => $tasks,
]);
