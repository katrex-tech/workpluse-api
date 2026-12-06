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
        'message' => 'Method not allowed. GET required.',
        'data' => null,
    ], 405);
}

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/auth_check.php';
require_once __DIR__ . '/../../includes/SalesService.php';

$currentUser = getAuthenticatedUser();
$currentUserId = (int)$currentUser['id'];
$role = strtolower(trim($currentUser['role'] ?? ''));
$isAdmin = in_array($role, ['admin', 'super_admin', 'sales_head', 'hr'], true);

$targetUserId = isset($_GET['user_id']) && is_numeric($_GET['user_id']) ? (int)$_GET['user_id'] : $currentUserId;
if ($targetUserId !== $currentUserId && !$isAdmin) {
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Forbidden: You can only view your own tracking timeline.',
        'data' => null,
    ], 403);
}

$date = isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date']) ? $_GET['date'] : date('Y-m-d');
$ratePerKm = isset($_GET['rate_per_km']) && is_numeric($_GET['rate_per_km']) ? (float)$_GET['rate_per_km'] : 6.0;

try {
    // Fetch executive details
    $uStmt = $pdo->prepare('
        SELECT id, full_name, employee_id, designation, department, base_lat, base_lng, base_address,
               registered_lat, registered_lng, registered_address
        FROM users 
        WHERE id = :uid 
        LIMIT 1
    ');
    $uStmt->execute(['uid' => $targetUserId]);
    $executive = $uStmt->fetch(PDO::FETCH_ASSOC);

    if (!$executive) {
        sendJsonResponse([
            'status' => 'error',
            'message' => 'Executive user not found.',
            'data' => null,
        ], 404);
    }

    $timeline = SalesService::calculateTimelineAnalytics($pdo, $targetUserId, $date, $ratePerKm);

    // Format meeting photo URLs
    foreach ($timeline['meetings'] as &$m) {
        $m['id'] = (int)$m['id'];
        $m['latitude'] = (float)$m['latitude'];
        $m['longitude'] = (float)$m['longitude'];
        $m['formatted_time'] = date('h:i A', strtotime($m['check_in_time']));
    }
    unset($m);

    // Base origin point for field sales executive
    $baseLat = !empty($executive['base_lat']) ? (float)$executive['base_lat'] : null;
    $baseLng = !empty($executive['base_lng']) ? (float)$executive['base_lng'] : null;
    $baseAddress = !empty($executive['base_address']) ? $executive['base_address'] : '';

    // Smart fallback if base coordinates not explicitly configured:
    if ($baseLat === null || $baseLng === null) {
        if (!empty($timeline['punch_in_location']['latitude']) && !empty($timeline['punch_in_location']['longitude'])) {
            $baseLat = (float)$timeline['punch_in_location']['latitude'];
            $baseLng = (float)$timeline['punch_in_location']['longitude'];
            if (!$baseAddress) $baseAddress = $timeline['punch_in_location']['address'] ?: 'Punch-In Location';
        } elseif (!empty($timeline['polyline'])) {
            $baseLat = (float)$timeline['polyline'][0]['latitude'];
            $baseLng = (float)$timeline['polyline'][0]['longitude'];
            if (!$baseAddress) $baseAddress = 'First Active Location';
        } elseif (!empty($timeline['meetings'])) {
            $baseLat = (float)$timeline['meetings'][0]['latitude'];
            $baseLng = (float)$timeline['meetings'][0]['longitude'];
            if (!$baseAddress) $baseAddress = $timeline['meetings'][0]['location_address'] ?? 'Meeting Location';
        } else {
            try {
                $compStmt = $pdo->query('SELECT latitude, longitude, address FROM company_locations WHERE is_active = 1 LIMIT 1');
                $compLoc = $compStmt ? $compStmt->fetch(PDO::FETCH_ASSOC) : null;
                $baseLat = $compLoc ? (float)$compLoc['latitude'] : 23.01092580;
                $baseLng = $compLoc ? (float)$compLoc['longitude'] : 72.53069160;
                if (!$baseAddress) $baseAddress = $compLoc['address'] ?? 'Office Base HQ';
            } catch (Exception $e) {
                $baseLat = 23.01092580;
                $baseLng = 72.53069160;
                if (!$baseAddress) $baseAddress = 'Office Base HQ';
            }
        }
    }

    sendJsonResponse([
        'status' => 'success',
        'message' => 'Timeline analytics generated successfully.',
        'data' => array_merge($timeline, [
            'executive' => [
                'id' => (int)$executive['id'],
                'name' => $executive['full_name'],
                'employee_id' => $executive['employee_id'],
                'designation' => $executive['designation'],
                'department' => $executive['department'],
                'base_origin' => [
                    'latitude' => $baseLat,
                    'longitude' => $baseLng,
                    'lat' => $baseLat,
                    'lng' => $baseLng,
                    'address' => $baseAddress ?: 'Office Base HQ',
                ],
            ],
        ]),
    ], 200);

} catch (PDOException $e) {
    error_log('tracking_timeline error: ' . $e->getMessage());
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Failed to generate timeline: ' . $e->getMessage(),
        'data' => null,
    ], 500);
}
