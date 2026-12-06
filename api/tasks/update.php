<?php

require_once __DIR__ . '/../../config/config.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['PUT', 'POST'], true)) {
    header('Allow: PUT, POST, OPTIONS');
    sendJsonResponse([
        'status' => false,
        'message' => 'Method not allowed.',
        'data' => [],
    ], 405);
}

require_once __DIR__ . '/../../config/database.php';

try {
    $input = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    $input = $_POST;
}

if (!is_array($input)) {
    sendJsonResponse([
        'status' => false,
        'message' => 'Request body must be valid data.',
        'data' => [],
    ], 400);
}

$idInput = $input['id'] ?? null;
$taskId = (is_string($idInput) || is_int($idInput))
    ? filter_var($idInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;

if ($taskId === false) {
    sendJsonResponse([
        'status' => false,
        'message' => 'A valid task id is required.',
        'data' => [],
    ], 422);
}

$allowedStatuses = ['pending', 'in_progress', 'completed', 'cancelled', 'on_hold'];
$allowedFields = [
    'title' => static function ($v) {
        return is_string($v) && trim($v) !== '' && strlen(trim($v)) <= 255 ? trim($v) : false;
    },
    'description' => static function ($v) {
        return is_string($v) ? trim($v) : false;
    },
    'priority' => static function ($v) {
        return is_string($v) && in_array(strtolower(trim($v)), ['low', 'medium', 'high', 'urgent'], true) ? strtolower(trim($v)) : false;
    },
    'status' => static function ($v) use ($allowedStatuses) {
        return is_string($v) && in_array(strtolower(trim($v)), $allowedStatuses, true) ? strtolower(trim($v)) : false;
    },
    'category_id' => static function ($v) {
        return (is_string($v) || is_int($v)) ? filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
    },
    'assigned_to' => static function ($v) {
        return (is_string($v) || is_int($v)) ? filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
    },
    'is_my_day' => static function ($v) {
        return ($v === true || $v === 1 || $v === '1' || $v === 'true') ? 1 : 0;
    },
    'is_starred' => static function ($v) {
        return ($v === true || $v === 1 || $v === '1' || $v === 'true') ? 1 : 0;
    },
    'progress_percent' => static function ($v) {
        return is_numeric($v) ? max(0, min(100, (int)$v)) : false;
    },
    'start_date' => static function ($v) {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : false;
    },
    'due_date' => static function ($v) {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : false;
    },
    'due_time' => static function ($v) {
        return is_string($v) ? $v : false;
    },
    'attachment_url' => static function ($v) {
        return is_string($v) ? trim($v) : false;
    },
    'attachment_name' => static function ($v) {
        return is_string($v) ? trim($v) : false;
    },
];

$updates = [];
$parameters = ['id' => $taskId];
foreach ($allowedFields as $field => $validator) {
    if (!array_key_exists($field, $input)) {
        continue;
    }

    $value = $validator($input[$field]);
    if ($value === false) {
        continue;
    }

    $updates[] = $field . ' = :' . $field;
    $parameters[$field] = $value;
}

if ($updates === []) {
    sendJsonResponse([
        'status' => false,
        'message' => 'At least one valid task field must be provided for update.',
        'data' => [],
    ], 422);
}

try {
    $existsQuery = $pdo->prepare('SELECT id FROM tasks WHERE id = :id LIMIT 1');
    $existsQuery->execute(['id' => $taskId]);
    if ($existsQuery->fetch() === false) {
        sendJsonResponse([
            'status' => false,
            'message' => 'Task not found.',
            'data' => [],
        ], 404);
    }

    $sql = 'UPDATE tasks SET ' . implode(', ', $updates) . ', updated_at = CURRENT_TIMESTAMP WHERE id = :id';
    $updateStmt = $pdo->prepare($sql);
    $updateStmt->execute($parameters);

    sendJsonResponse([
        'status' => true,
        'message' => 'Task updated successfully.',
        'data' => ['id' => $taskId],
    ]);

} catch (PDOException $exception) {
    error_log('Task update failed: ' . $exception->getMessage());
    sendJsonResponse([
        'status' => false,
        'message' => 'Unable to update task.',
        'data' => [],
    ], 500);
}
