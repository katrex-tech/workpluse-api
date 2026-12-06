<?php

require_once __DIR__ . '/../../config/config.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST, OPTIONS');
    sendJsonResponse([
        'status' => false,
        'message' => 'Method not allowed.',
        'data' => [],
    ], 405);
}

require_once __DIR__ . '/../../config/database.php';

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
$input = [];

if (stripos($contentType, 'application/json') !== false) {
    try {
        $raw = file_get_contents('php://input');
        $input = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (Exception $e) {
        $input = [];
    }
} else {
    // multipart/form-data or application/x-www-form-urlencoded
    $input = $_POST;
}

$title = isset($input['title']) && is_string($input['title']) ? trim($input['title']) : '';
$description = isset($input['description']) && is_string($input['description']) ? trim($input['description']) : '';

// Category
$categoryInput = $input['category_id'] ?? null;
$categoryId = (is_string($categoryInput) || is_int($categoryInput))
    ? filter_var($categoryInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;

if ($categoryId === false) {
    // Default to first existing category
    $firstCat = $pdo->query('SELECT id FROM task_categories ORDER BY id ASC LIMIT 1')->fetch();
    $categoryId = $firstCat ? (int)$firstCat['id'] : 1;
}

// Assignee
$assigneeInput = $input['assigned_to'] ?? ($input['user_id'] ?? null);
$assignedTo = (is_string($assigneeInput) || is_int($assigneeInput))
    ? filter_var($assigneeInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;

if ($assignedTo === false) {
    $firstUser = $pdo->query('SELECT id FROM users ORDER BY id ASC LIMIT 1')->fetch();
    $assignedTo = $firstUser ? (int)$firstUser['id'] : 1;
}

// Assigner
$assignerInput = $input['assigned_by'] ?? $assignedTo;
$assignedBy = (is_string($assignerInput) || is_int($assignerInput))
    ? filter_var($assignerInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : $assignedTo;

// Priority
$priority = isset($input['priority']) && is_string($input['priority']) ? strtolower(trim($input['priority'])) : 'medium';
if (!in_array($priority, ['low', 'medium', 'high', 'urgent'], true)) {
    $priority = 'medium';
}

// Dates
$startDate = $input['start_date'] ?? date('Y-m-d');
$dueDate = $input['due_date'] ?? date('Y-m-d', strtotime('+3 days'));
$dueTime = $input['due_time'] ?? null;
if ($dueTime !== null && strlen($dueTime) === 5) {
    $dueTime .= ':00'; // convert HH:MM to HH:MM:SS
}

$isMyDay = !empty($input['is_my_day']) ? 1 : 0;
$progressPercent = isset($input['progress_percent']) ? (int)$input['progress_percent'] : 0;
$attachmentUrl = isset($input['attachment_url']) ? trim($input['attachment_url']) : null;
$attachmentName = isset($input['attachment_name']) ? trim($input['attachment_name']) : null;

// Handle File / Image Upload if present in $_FILES
$uploadedFile = $_FILES['file'] ?? ($_FILES['attachment'] ?? null);
if ($uploadedFile && isset($uploadedFile['tmp_name']) && is_uploaded_file($uploadedFile['tmp_name'])) {
    $uploadDir = __DIR__ . '/../../uploads/tasks/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }

    $origName = basename($uploadedFile['name']);
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $allowedExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'txt', 'csv', 'xlsx', 'zip'];

    if (in_array($ext, $allowedExts, true)) {
        $safeName = 'task_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $targetPath = $uploadDir . $safeName;
        if (move_uploaded_file($uploadedFile['tmp_name'], $targetPath)) {
            $attachmentUrl = 'uploads/tasks/' . $safeName;
            $attachmentName = $origName;
        }
    }
}

if ($title === '' || strlen($title) > 255) {
    sendJsonResponse([
        'status' => false,
        'message' => 'Task title is required and cannot exceed 255 characters.',
        'data' => [],
    ], 422);
}

try {
    $insert = $pdo->prepare(
        'INSERT INTO tasks
            (title, description, category_id, assigned_to, assigned_by, priority, status, start_date, due_date, due_time, is_my_day, progress_percent, attachment_url, attachment_name)
         VALUES
            (:title, :description, :category_id, :assigned_to, :assigned_by, :priority, :status, :start_date, :due_date, :due_time, :is_my_day, :progress_percent, :attachment_url, :attachment_name)'
    );
    $insert->execute([
        'title' => $title,
        'description' => $description,
        'category_id' => $categoryId,
        'assigned_to' => $assignedTo,
        'assigned_by' => $assignedBy,
        'priority' => $priority,
        'status' => 'pending',
        'start_date' => $startDate,
        'due_date' => $dueDate,
        'due_time' => $dueTime,
        'is_my_day' => $isMyDay,
        'progress_percent' => $progressPercent,
        'attachment_url' => $attachmentUrl,
        'attachment_name' => $attachmentName,
    ]);
    $taskId = (int) $pdo->lastInsertId();

    // Fetch the created task with joins
    $fetchStmt = $pdo->prepare(
        'SELECT
            t.id,
            t.title,
            t.description,
            t.category_id,
            c.name AS category_name,
            c.color AS category_color,
            t.assigned_to,
            assignee.full_name AS assigned_to_name,
            assignee.role AS assigned_to_role,
            assignee.profile_photo AS assigned_to_avatar,
            t.assigned_by,
            t.priority,
            t.status,
            t.start_date,
            t.due_date,
            t.due_time,
            t.is_my_day,
            t.progress_percent,
            t.attachment_url,
            t.attachment_name,
            t.created_at
         FROM tasks AS t
         LEFT JOIN task_categories AS c ON c.id = t.category_id
         LEFT JOIN users AS assignee ON assignee.id = t.assigned_to
         WHERE t.id = :id'
    );
    $fetchStmt->execute(['id' => $taskId]);
    $createdTask = $fetchStmt->fetch(PDO::FETCH_ASSOC);

    sendJsonResponse([
        'status' => true,
        'message' => 'Task created successfully.',
        'data' => $createdTask,
    ], 201);

} catch (PDOException $exception) {
    error_log('Task creation failed: ' . $exception->getMessage());
    sendJsonResponse([
        'status' => false,
        'message' => 'Unable to create task: ' . $exception->getMessage(),
        'data' => [],
    ], 500);
}
