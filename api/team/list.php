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
    $department = $_GET['department'] ?? null;
    $search = $_GET['search'] ?? null;
    $today = date('Y-m-d');

    // 1. Fetch department counts and summary metadata
    $deptStmt = $pdo->query("SELECT COALESCE(NULLIF(TRIM(department), ''), 'General') AS dept, COUNT(*) AS cnt 
                             FROM users 
                             WHERE status = 'active' 
                             GROUP BY dept 
                             ORDER BY dept ASC");
    $deptRows = $deptStmt->fetchAll(PDO::FETCH_ASSOC);

    $totalMembers = 0;
    $deptList = [];
    foreach ($deptRows as $row) {
        $totalMembers += (int)$row['cnt'];
        $deptList[] = [
            'key' => $row['dept'],
            'label' => $row['dept'] . ' (' . $row['cnt'] . ')',
            'count' => (int)$row['cnt'],
        ];
    }
    array_unshift($deptList, [
        'key' => 'All',
        'label' => 'All (' . $totalMembers . ')',
        'count' => $totalMembers,
    ]);

    // 2. Fetch presence counts
    $statsStmt = $pdo->prepare("SELECT 
        COUNT(CASE WHEN (u.is_field_sales = 1 OR LOWER(u.role) = 'sales_executive') THEN 1 END) AS remote_cnt,
        COUNT(CASE WHEN (u.is_field_sales = 0 AND LOWER(u.role) != 'sales_executive') THEN 1 END) AS in_office_cnt,
        COUNT(CASE WHEN att.id IS NOT NULL AND att.punch_out IS NULL THEN 1 END) AS online_cnt
        FROM users u
        LEFT JOIN attendance att ON att.user_id = u.id AND att.date = :today
        WHERE u.status = 'active'");
    $statsStmt->execute(['today' => $today]);
    $stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: ['remote_cnt' => 0, 'in_office_cnt' => 0, 'online_cnt' => 0];

    // 3. Query team members with today's punch status
    $sql = "SELECT
                u.id,
                u.employee_id,
                u.full_name,
                u.email,
                u.mobile,
                u.designation,
                u.department,
                u.profile_photo,
                u.role,
                u.is_field_sales,
                u.employment_type,
                u.date_of_joining,
                u.work_location,
                u.status,
                CASE 
                    WHEN att.id IS NOT NULL AND att.punch_out IS NULL THEN 1 
                    ELSE 0 
                END AS is_online,
                CASE
                    WHEN (u.is_field_sales = 1 OR LOWER(u.role) = 'sales_executive') THEN 1
                    ELSE 0
                END AS is_remote
             FROM users u
             LEFT JOIN attendance att ON att.user_id = u.id AND att.date = :today AND att.punch_out IS NULL
             WHERE u.status = :status";
    $params = ['status' => 'active', 'today' => $today];

    if ($department !== null && trim($department) !== '' && strtolower(trim($department)) !== 'all') {
        $sql .= " AND LOWER(COALESCE(NULLIF(TRIM(u.department), ''), 'General')) = LOWER(:department)";
        $params['department'] = trim($department);
    }

    if ($search !== null && trim($search) !== '') {
        $searchTerm = '%' . trim($search) . '%';
        $sql .= " AND (u.full_name LIKE :s1 OR u.email LIKE :s2 OR u.designation LIKE :s3 OR u.department LIKE :s4 OR u.employee_id LIKE :s5)";
        $params['s1'] = $searchTerm;
        $params['s2'] = $searchTerm;
        $params['s3'] = $searchTerm;
        $params['s4'] = $searchTerm;
        $params['s5'] = $searchTerm;
    }

    $sql .= " ORDER BY u.full_name ASC";

    $query = $pdo->prepare($sql);
    $query->execute($params);
    $teamMembers = $query->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $exception) {
    error_log('Team member list failed: ' . $exception->getMessage());
    sendJsonResponse([
        'status' => false,
        'message' => 'Unable to retrieve team members: ' . $exception->getMessage(),
        'data' => [],
    ], 500);
}

// Compute initials, fallback designation, department, and display location
foreach ($teamMembers as &$member) {
    $nameParts = explode(' ', trim($member['full_name']));
    $initials = '';
    if (isset($nameParts[0][0])) $initials .= strtoupper($nameParts[0][0]);
    if (isset($nameParts[1][0])) $initials .= strtoupper($nameParts[1][0]);
    $member['initials'] = $initials ?: 'WP';
    if (empty($member['designation'])) {
        $member['designation'] = 'Team Member';
    }
    if (empty($member['department'])) {
        $member['department'] = 'General';
    }
    $member['is_online'] = (bool)$member['is_online'];
    $member['is_remote'] = (bool)$member['is_remote'];
    
    // Assign desk / location label
    if ($member['is_remote']) {
        $member['location'] = 'Remote • ' . ($member['work_location'] ? substr($member['work_location'], 0, 16) : 'Field');
    } else {
        $member['location'] = $member['work_location'] ?: 'Desk • Tech Tower';
    }

    $member['profile_photo'] = formatMediaUrl($member['profile_photo'] ?? null);
}
unset($member);

sendJsonResponse([
    'status' => true,
    'message' => 'Team members retrieved successfully.',
    'data' => $teamMembers,
    'meta' => [
        'total_count' => (int)$totalMembers,
        'in_office_count' => (int)($stats['in_office_cnt'] ?? 0),
        'remote_count' => (int)($stats['remote_cnt'] ?? 0),
        'online_count' => (int)($stats['online_cnt'] ?? 0),
        'departments' => $deptList,
    ],
]);
