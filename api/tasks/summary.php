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

$userIdInput = $_GET['user_id'] ?? null;
$userId = (is_string($userIdInput) || is_int($userIdInput))
    ? filter_var($userIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;

$whereClause = '';
$parameters = [];

if ($userId !== false) {
    $whereClause = ' WHERE assigned_to = :user_id';
    $parameters['user_id'] = $userId;
}

try {
    $sql = "SELECT
                COUNT(id) AS total_tasks,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0) AS completed,
                COALESCE(SUM(CASE WHEN is_my_day = 1 OR (status IN ('pending', 'in_progress') AND start_date <= CURDATE()) THEN 1 ELSE 0 END), 0) AS my_day,
                COALESCE(SUM(CASE WHEN is_starred = 1 OR priority IN ('high', 'urgent') THEN 1 ELSE 0 END), 0) AS important,
                COALESCE(SUM(CASE WHEN due_date = CURDATE() AND status NOT IN ('completed', 'cancelled') THEN 1 ELSE 0 END), 0) AS due_today,
                COALESCE(SUM(CASE WHEN due_date < CURDATE() AND status NOT IN ('completed', 'cancelled') THEN 1 ELSE 0 END), 0) AS overdue,
                COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) AS pending,
                COALESCE(SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END), 0) AS in_progress
            FROM tasks
            $whereClause";

    $query = $pdo->prepare($sql);
    $query->execute($parameters);
    $summary = $query->fetch(PDO::FETCH_ASSOC);

    foreach ($summary as $key => $count) {
        $summary[$key] = (int) $count;
    }
} catch (PDOException $exception) {
    error_log('Task summary lookup failed: ' . $exception->getMessage());
    sendJsonResponse([
        'status' => false,
        'message' => 'Unable to retrieve task summary.',
        'data' => [],
    ], 500);
}

sendJsonResponse([
    'status' => true,
    'message' => 'Task summary retrieved successfully.',
    'data' => $summary,
]);
