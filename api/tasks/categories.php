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

try {
    $query = $pdo->query(
        "SELECT
            c.id,
            c.name,
            c.color,
            COALESCE(c.category_type, 'GENERAL') AS category_type,
            COALESCE(c.milestone_or_sprint, 'Sprint 1') AS milestone_or_sprint,
            COALESCE(u.full_name, 'Admin') AS lead_name,
            COALESCE(u.designation, u.role, 'Team Lead') AS lead_role,
            u.profile_photo AS lead_avatar,
            COUNT(t.id) AS total_tasks,
            COALESCE(SUM(CASE WHEN t.status = 'pending' THEN 1 ELSE 0 END), 0) AS pending,
            COALESCE(SUM(CASE WHEN t.status = 'in_progress' THEN 1 ELSE 0 END), 0) AS in_progress,
            COALESCE(SUM(CASE WHEN t.status = 'completed' THEN 1 ELSE 0 END), 0) AS completed,
            COALESCE(SUM(CASE WHEN t.status = 'cancelled' THEN 1 ELSE 0 END), 0) AS cancelled,
            COALESCE(SUM(CASE WHEN t.status = 'on_hold' THEN 1 ELSE 0 END), 0) AS on_hold,
            COALESCE(SUM(CASE WHEN t.due_date < CURDATE() AND t.status NOT IN ('completed', 'cancelled') THEN 1 ELSE 0 END), 0) AS overdue_count,
            ROUND(COALESCE(AVG(t.progress_percent), 0)) AS progress_percent
         FROM task_categories AS c
         LEFT JOIN tasks AS t ON t.category_id = c.id
         LEFT JOIN users AS u ON u.id = c.created_by
         GROUP BY c.id, c.name, c.color, c.category_type, c.milestone_or_sprint, u.full_name, u.designation, u.role, u.profile_photo
         ORDER BY c.id ASC"
    );
    $categories = $query->fetchAll(PDO::FETCH_ASSOC);

    // Fetch member avatars for each category
    $avatarStmt = $pdo->prepare(
        "SELECT DISTINCT assignee.profile_photo, assignee.full_name
         FROM tasks t
         JOIN users assignee ON assignee.id = t.assigned_to
         WHERE t.category_id = :cat_id
         LIMIT 6"
    );

    foreach ($categories as &$category) {
        $category['id'] = (int) $category['id'];
        foreach (['total_tasks', 'pending', 'in_progress', 'completed', 'cancelled', 'on_hold', 'overdue_count', 'progress_percent'] as $countField) {
            $category[$countField] = (int) ($category[$countField] ?? 0);
        }

        $avatarStmt->execute(['cat_id' => $category['id']]);
        $members = $avatarStmt->fetchAll(PDO::FETCH_ASSOC);
        $memberAvatars = [];
        foreach ($members as $m) {
            $memberAvatars[] = [
                'name' => $m['full_name'],
                'avatar' => $m['profile_photo'],
            ];
        }
        $category['members'] = $memberAvatars;
    }
    unset($category);

} catch (PDOException $exception) {
    error_log('Task category listing failed: ' . $exception->getMessage());
    sendJsonResponse([
        'status' => false,
        'message' => 'Unable to retrieve task categories.',
        'data' => [],
    ], 500);
}

sendJsonResponse([
    'status' => true,
    'message' => 'Task categories retrieved successfully.',
    'data' => $categories,
]);
