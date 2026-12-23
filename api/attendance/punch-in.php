<?php

require_once __DIR__ . '/../../config/config.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST, OPTIONS');
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Method not allowed.',
        'data' => null,
    ], 405);
}

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/auth_check.php';
require_once __DIR__ . '/../../config/liveness_verification_service.php';
require_once __DIR__ . '/../../config/compreface_service.php';
require_once __DIR__ . '/../../includes/AttendanceHelper.php';
require_once __DIR__ . '/../../includes/OfficeWorkflow.php';

ensureAttendanceBreakColumns($pdo);

// Parse input from multipart/form-data or JSON body
$isMultipart = !empty($_FILES) || !empty($_POST);
$input = [];

if ($isMultipart) {
    $input = $_POST;
} else {
    $rawBody = file_get_contents('php://input');
    if (!empty($rawBody)) {
        try {
            $input = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            sendJsonResponse([
                'status' => 'error',
                'message' => 'Request body must be valid JSON.',
                'data' => null,
            ], 400);
        }
    }
}

$userId = getAuthenticatedUserId(true);
if (!$userId || $userId < 1) {
    sendJsonResponse([
        'status' => 'error',
        'message' => 'User ID is required.',
        'data' => null,
    ], 422);
}

$latitude = isset($input['latitude']) && $input['latitude'] !== null ? (float) $input['latitude'] : null;
$longitude = isset($input['longitude']) && $input['longitude'] !== null ? (float) $input['longitude'] : null;
$address = isset($input['address']) && is_string($input['address']) ? trim($input['address']) : null;

$today = date('Y-m-d');
$now = date('Y-m-d H:i:s');

try {
    // 1. Verify user exists and check face registration status
    $userQuery = $pdo->prepare('
        SELECT id, full_name, employee_id, role, is_field_sales, face_registered, face_data, compreface_image_id, compreface_subject,
               base_lat, base_lng, base_address,
               registered_lat, registered_lng, registered_address, work_location 
        FROM users 
        WHERE id = :id 
        LIMIT 1
    ');
    $userQuery->execute(['id' => $userId]);
    $user = $userQuery->fetch();
    if (!$user) {
        sendJsonResponse([
            'status' => 'error',
            'message' => 'User not found.',
            'data' => null,
        ], 404);
    }

    require_once __DIR__ . '/../../includes/AttendanceFace.php';
    $match = verifyAttendanceFace($pdo, $config, $user, $input, 'attendance_in');

    // 4. Geofence Verification & Field Sales 5 KM Rule
    if ($latitude === null || $longitude === null) {
        sendJsonResponse([
            'status' => 'error',
            'error_code' => 'LOCATION_REQUIRED',
            'message' => 'GPS Location coordinates are required for attendance verification.',
            'data' => null,
        ], 422);
    }

    $isFieldSales = !empty($user['is_field_sales']) || strtolower($user['role'] ?? '') === 'sales_executive';

    // Find office coordinates
    $officeLat = null;
    $officeLng = null;
    $officeName = 'Company Office';
    $officeRadius = 200;

    if (!empty($user['registered_lat']) && !empty($user['registered_lng'])) {
        $officeLat = (float) $user['registered_lat'];
        $officeLng = (float) $user['registered_lng'];
        $officeName = !empty($user['work_location']) ? $user['work_location'] : (!empty($user['registered_address']) ? $user['registered_address'] : 'Assigned Workplace');
    } else {
        $companyStmt = $pdo->query('
            SELECT id, name, address, latitude, longitude, radius_meters 
            FROM company_locations 
            WHERE is_active = 1 
            ORDER BY id ASC 
            LIMIT 1
        ');
        $companyLoc = $companyStmt->fetch();
        if ($companyLoc && $companyLoc['latitude'] !== null && $companyLoc['longitude'] !== null) {
            $officeLat = (float) $companyLoc['latitude'];
            $officeLng = (float) $companyLoc['longitude'];
            $officeName = $companyLoc['name'];
            $officeRadius = (int) ($companyLoc['radius_meters'] ?? 200);
        }
    }

    if ($isFieldSales) {
        // Field Sales Logic:
        // A) If punching in from office location -> Allowed!
        // B) If outside office:
        //    - Must have registered home address
        //    - Remove 200m office restriction
        //    - Must NOT be within 5 KM of registered home address

        $isAtOffice = false;
        if ($officeLat !== null && $officeLng !== null) {
            $earthRadius = 6371000;
            $dLat = deg2rad($latitude - $officeLat);
            $dLon = deg2rad($longitude - $officeLng);
            $a = sin($dLat / 2) * sin($dLat / 2) +
                 cos(deg2rad($officeLat)) * cos(deg2rad($latitude)) *
                 sin($dLon / 2) * sin($dLon / 2);
            $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
            $distOfficeMeters = round($earthRadius * $c);

            if ($distOfficeMeters <= $officeRadius) {
                $isAtOffice = true;
            }
        }

        if (!$isAtOffice) {
            $homeLat = !empty($user['base_lat']) ? (float)$user['base_lat'] : null;
            $homeLng = !empty($user['base_lng']) ? (float)$user['base_lng'] : null;
            $registeredAddr = !empty($user['base_address']) ? $user['base_address'] : 'Registered Location';

            if ($homeLat === null || $homeLng === null) {
                sendJsonResponse([
                    'status' => 'error',
                    'error_code' => 'HOME_ADDRESS_REQUIRED',
                    'message' => 'Please register your home address first and get it approved by Admin/HR before punching in.',
                    'data' => [
                        'is_field_sales' => true,
                        'needs_home_address' => true,
                    ],
                ], 403);
            }

            // Calculate distance from registered home/base location in KM
            $earthRadiusKm = 6371.0;
            $dLat = deg2rad($latitude - $homeLat);
            $dLon = deg2rad($longitude - $homeLng);
            $a = sin($dLat / 2) * sin($dLat / 2) +
                 cos(deg2rad($homeLat)) * cos(deg2rad($latitude)) *
                 sin($dLon / 2) * sin($dLon / 2);
            $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
            $distFromHomeKm = round($earthRadiusKm * $c, 2);

            if ($distFromHomeKm < 5.0) {
                // Record geofence violation alert
                try {
                    $alertStmt = $pdo->prepare('
                        INSERT INTO sales_location_alerts (user_id, alert_type, latitude, longitude, message, created_at)
                        VALUES (:uid, "geofence_violation", :lat, :lng, :msg, NOW())
                    ');
                    $alertStmt->execute([
                        'uid' => $userId,
                        'lat' => $latitude,
                        'lng' => $longitude,
                        'msg' => 'Punch-in blocked: within 5 KM of registered location (' . $distFromHomeKm . ' KM)',
                    ]);
                } catch (_) {}

                sendJsonResponse([
                    'status' => 'error',
                    'error_code' => 'WITHIN_5KM_GEOFENCE',
                    'message' => 'Field sales person can only punch in at a distance of 5 kilometers from their registered location. Aap apne registered location se 5 KM ki range ke ander hain (' . $distFromHomeKm . ' km).',
                    'data' => [
                        'is_field_sales' => true,
                        'current_distance_km' => $distFromHomeKm,
                        'required_min_distance_km' => 5.0,
                        'home_address' => $registeredAddr,
                    ],
                ], 403);
            }
        }
    } else {
        $officePosition = officeLocation($pdo, $user, ['latitude'=>$latitude,'longitude'=>$longitude]);
        if ($officePosition['outside']) {
            throw new OfficeWorkflowError('OUT_OF_RANGE', OFFICE_OUT_OF_RANGE, 403);
        }
    }

    $pdo->beginTransaction();
    $user = officeEmployee($pdo, $userId, true);
    assertAttendanceEnrollmentUnchanged($user, $match);
    $today = date('Y-m-d');
    $now = date('Y-m-d H:i:s');

    // 5. Check for an existing open punch in today
    $check = $pdo->prepare('
        SELECT id, punch_in, status
        FROM attendance
        WHERE user_id = :user_id AND date >= DATE_SUB(:today, INTERVAL 1 DAY) AND punch_in IS NOT NULL AND punch_out IS NULL
        LIMIT 1
    ');
    $check->execute(['user_id' => $userId, 'today' => $today]);
    $openAttendance = $check->fetch();

    if ($openAttendance) {
        $clockInFormatted = date('h:i A', strtotime($openAttendance['punch_in']));
        sendJsonResponse([
            'status' => 'error',
            'message' => 'You are already punched in for today.',
            'data' => [
                'id' => (int) $openAttendance['id'],
                'user_id' => $userId,
                'date' => $today,
                'punch_in' => $openAttendance['punch_in'],
                'clock_in_time' => $clockInFormatted,
                'is_punched_in' => true,
                'status' => $openAttendance['status'],
            ],
        ], 409);
    }

    // 6. Insert new attendance record
    $insert = $pdo->prepare('
        INSERT INTO attendance (user_id, date, punch_in, status, is_on_break, break_started_at, total_break_seconds, latitude, longitude, address)
        VALUES (:user_id, :date, :punch_in, :status, 0, NULL, 0, :latitude, :longitude, :address)
    ');
    $insert->execute([
        'user_id' => $userId,
        'date' => $today,
        'punch_in' => $now,
        'status' => 'punched_in',
        'latitude' => $latitude,
        'longitude' => $longitude,
        'address' => $address,
    ]);

    $newId = (int) $pdo->lastInsertId();
    $pdo->commit();
    $clockInFormatted = date('h:i A', strtotime($now));

    // Record initial coordinates in sales tracking logs if field sales
    if ($isFieldSales && $latitude !== null && $longitude !== null) {
        try {
            $trackStmt = $pdo->prepare('
                INSERT INTO sales_tracking_logs (user_id, latitude, longitude, accuracy, speed, battery_level, recorded_at, created_at)
                VALUES (:uid, :lat, :lng, 10.0, 0.0, 100, NOW(), NOW())
            ');
            $trackStmt->execute([
                'uid' => $userId,
                'lat' => $latitude,
                'lng' => $longitude,
            ]);
        } catch (_) {}
    }

    sendJsonResponse([
        'status' => 'success',
        'message' => 'Punched in successfully.',
        'data' => [
            'id' => $newId,
            'user_id' => $userId,
            'date' => $today,
            'punch_in' => $now,
            'clock_in_time' => $clockInFormatted,
            'is_punched_in' => true,
            'is_on_break' => false,
            'total_break_seconds' => 0,
            'status' => 'punched_in',
            'face_verification_policy' => ATTENDANCE_FACE_POLICY,
            'face_matched' => true,
            'similarity' => $match['similarity'],
            'threshold' => $match['threshold'],
        ],
    ], 200);
} catch (OfficeWorkflowError $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    sendJsonResponse(['status'=>'error','error_code'=>$error->errorCode,'message'=>$error->getMessage()],$error->getCode());
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Punch-in failed: ' . $e->getMessage());
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Unable to record punch in: ' . $e->getMessage(),
        'data' => null,
    ], 500);
}
