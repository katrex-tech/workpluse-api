<?php

require_once __DIR__ . '/../../config/config.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET, OPTIONS');
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Method not allowed.',
        'data' => [],
    ], 405);
}

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/auth_check.php';

// Allowed for super_admin, hr, admin, sales_head
$caller = requireRole(['super_admin', 'hr', 'admin', 'sales_head']);

try {
    $stmt = $pdo->prepare('
        SELECT id, employee_id, full_name, email, mobile, department, designation, role, employment_type, date_of_joining, work_location, 
               registered_lat, registered_lng, registered_address,
               is_field_sales, daily_meeting_target, base_lat, base_lng, base_address, status, created_at
        FROM users
        ORDER BY id DESC
    ');
    $stmt->execute();
    $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($employees as &$emp) {
        $emp['id'] = (int) $emp['id'];
        $isField = (!empty($emp['is_field_sales']) || strtolower($emp['role'] ?? '') === 'sales_executive');
        $emp['is_field_sales'] = $isField ? 1 : 0;
        if (!$isField) {
            // Normal employee: Location stored in Employee section only
            $emp['registered_lat'] = $emp['registered_lat'] !== null ? (float) $emp['registered_lat'] : null;
            $emp['registered_lng'] = $emp['registered_lng'] !== null ? (float) $emp['registered_lng'] : null;
            $emp['base_lat'] = null;
            $emp['base_lng'] = null;
            $emp['base_address'] = null;
            $emp['daily_meeting_target'] = 0;
        } else {
            // Field Sales employee: Location stored in Field Sales section only
            $emp['registered_lat'] = null;
            $emp['registered_lng'] = null;
            $emp['registered_address'] = null;
            $emp['base_lat'] = $emp['base_lat'] !== null ? (float) $emp['base_lat'] : null;
            $emp['base_lng'] = $emp['base_lng'] !== null ? (float) $emp['base_lng'] : null;
            $emp['daily_meeting_target'] = (int) ($emp['daily_meeting_target'] ?? 5);
        }
    }
    unset($emp);

    sendJsonResponse([
        'status' => 'success',
        'message' => 'Onboarded employees retrieved successfully.',
        'count' => count($employees),
        'data' => $employees,
    ]);
} catch (PDOException $e) {
    error_log('list_employees error: ' . $e->getMessage());
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Failed to load employees: ' . $e->getMessage(),
        'data' => [],
    ], 500);
}
