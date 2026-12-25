<?php

require_once __DIR__ . '/../../config/config.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/auth_check.php';
require_once __DIR__ . '/../../includes/AttendanceFace.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $userId = getAuthenticatedUserId(true);
    if (!$userId || $userId < 1) {
        sendJsonResponse([
            'status' => 'error',
            'message' => 'User ID is required.',
            'data' => null,
        ], 422);
    }

    try {
        $stmt = $pdo->prepare('
            SELECT id, employee_id, full_name, profile_photo, face_registered, face_data, face_registered_at, 
                   registered_lat, registered_lng, registered_address, compreface_image_id, compreface_subject,
                   face_consent_given, face_consent_at, role, is_field_sales, base_lat, base_lng, base_address,
                   CASE WHEN face_data IS NOT NULL AND LENGTH(face_data) > 0 THEN 1 ELSE 0 END AS has_face_data
            FROM users
            WHERE id = :id
            LIMIT 1
        ');
        $stmt->execute(['id' => $userId]);
        $user = $stmt->fetch();

        if (!$user) {
            sendJsonResponse([
                'status' => 'error',
                'message' => 'User not found.',
                'data' => null,
            ], 404);
        }

        header('Cache-Control: private, no-store');
        $faceService = new CompreFaceService($config);
        $faceReady = defined('FACE_VERIFICATION_LOCKED') && !FACE_VERIFICATION_LOCKED && $faceService->isConfigured();
        $faceImageUrl = null;
        $biometricProfile = null;
        if (!empty($user['face_data'])) {
            $rawFaceData = trim($user['face_data']);
            if (str_starts_with($rawFaceData, '{')) {
                $decoded = json_decode($rawFaceData, true);
                if (is_array($decoded)) {
                    if (!empty($decoded['image_path'])) {
                        $faceImageUrl = formatMediaUrl($decoded['image_path']);
                    }
                    if (!empty($decoded['biometric_profile'])) {
                        $biometricProfile = $decoded['biometric_profile'];
                    }
                }
            } elseif (str_starts_with($rawFaceData, 'uploads/') || str_starts_with($rawFaceData, 'http')) {
                $faceImageUrl = formatMediaUrl($rawFaceData);
            } elseif (str_starts_with($rawFaceData, 'data:image')) {
                $faceImageUrl = $rawFaceData;
            }
        }

        // Check for pending face change request
        $pendingReqStmt = $pdo->prepare("SELECT id, reason, created_at FROM face_change_requests WHERE user_id = :id AND status = 'pending' ORDER BY id DESC LIMIT 1");
        $pendingReqStmt->execute(['id' => $userId]);
        $pendingReq = $pendingReqStmt->fetch(PDO::FETCH_ASSOC);

        sendJsonResponse([
            'status' => 'success',
            'message' => 'Face registration details retrieved successfully.',
            'data' => [
                'user_id' => (int) $user['id'],
                'employee_id' => $user['employee_id'],
                'full_name' => $user['full_name'],
                'face_registered' => (bool) $user['face_registered'],
                'face_registered_at' => $user['face_registered_at'],
                'registered_lat' => (!empty($user['is_field_sales']) || strtolower($user['role'] ?? '') === 'sales_executive') ? null : ($user['registered_lat'] !== null ? (float) $user['registered_lat'] : null),
                'registered_lng' => (!empty($user['is_field_sales']) || strtolower($user['role'] ?? '') === 'sales_executive') ? null : ($user['registered_lng'] !== null ? (float) $user['registered_lng'] : null),
                'registered_address' => (!empty($user['is_field_sales']) || strtolower($user['role'] ?? '') === 'sales_executive') ? null : $user['registered_address'],
                'has_face_data' => (bool) $user['has_face_data'],
                'biometric_profile' => $biometricProfile,
                'compreface_image_id' => $user['compreface_image_id'] ?? null,
                'compreface_enrolled' => attendanceSubject($user) !== null
                    && $faceService->acceptsReference($decoded['node_template'] ?? null),
                'face_verification_policy' => $faceReady ? ATTENDANCE_FACE_POLICY : null,
                'face_consent_given' => (bool) ($user['face_consent_given'] ?? false),
                'face_consent_at' => $user['face_consent_at'] ?? null,
                'is_field_sales' => !empty($user['is_field_sales']) || strtolower($user['role'] ?? '') === 'sales_executive',
                'base_lat' => (!empty($user['is_field_sales']) || strtolower($user['role'] ?? '') === 'sales_executive') && !empty($user['base_lat']) ? (float) $user['base_lat'] : null,
                'base_lng' => (!empty($user['is_field_sales']) || strtolower($user['role'] ?? '') === 'sales_executive') && !empty($user['base_lng']) ? (float) $user['base_lng'] : null,
                'base_address' => (!empty($user['is_field_sales']) || strtolower($user['role'] ?? '') === 'sales_executive') ? ($user['base_address'] ?? null) : null,
                'face_image_url' => $faceImageUrl,
                'face_verification_locked' => (bool) (defined('FACE_VERIFICATION_LOCKED') && FACE_VERIFICATION_LOCKED),
                'pending_face_change_request' => $pendingReq ? true : false,
                'pending_request_details' => $pendingReq ?: null,
            ],
        ]);
    } catch (PDOException $e) {
        error_log('Failed to fetch face details: ' . $e->getMessage());
        sendJsonResponse([
            'status' => 'error',
            'message' => 'Failed to fetch face registration status.',
            'data' => null,
        ], 500);
    }
} elseif ($method === 'POST') {
    $rawBody = file_get_contents('php://input');
    $input = [];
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

    $action = $input['action'] ?? $_GET['action'] ?? 'register';
    $userId = getAuthenticatedUserId(true);

    if (!$userId || $userId < 1) {
        sendJsonResponse([
            'status' => 'error',
            'message' => 'User ID is required.',
            'data' => null,
        ], 422);
    }

    if ($action !== 'delete') {
        // Legacy JSON clients must meet the same consent and enrollment rules.
        $_POST = $input;
        require __DIR__ . '/face-enroll.php';
        exit;
    }
}

if ($method === 'DELETE' || ($method === 'POST' && $action === 'delete')) {
    requireRole(['hr', 'admin', 'super_admin']);
    $userId = getAuthenticatedUserId(true);

    if (!$userId || $userId < 1) {
        sendJsonResponse([
            'status' => 'error',
            'message' => 'User ID is required.',
            'data' => null,
        ], 422);
    }

    try {
        $cfStmt = $pdo->prepare('SELECT compreface_image_id FROM users WHERE id = :id LIMIT 1');
        $cfStmt->execute(['id' => $userId]);
        $oldImgId = $cfStmt->fetchColumn();
        if ($oldImgId) {
            try {
                $cfService = new CompreFaceService($config);
                $cfService->deleteFace($oldImgId);
            } catch (Exception $e) {
                error_log('Failed to delete CompreFace face: ' . $e->getMessage());
            }
        }

        $update = $pdo->prepare('
            UPDATE users
            SET face_registered = 0,
                face_data = NULL,
                compreface_image_id = NULL,
                compreface_subject = NULL,
                face_consent_given = 0,
                face_consent_at = NULL,
                face_registered_at = NULL
            WHERE id = :id
        ');
        $update->execute(['id' => $userId]);

        sendJsonResponse([
            'status' => 'success',
            'message' => 'Registered face removed successfully.',
            'data' => [
                'user_id' => $userId,
                'face_registered' => false,
            ],
        ]);
    } catch (PDOException $e) {
        error_log('Failed to delete face: ' . $e->getMessage());
        sendJsonResponse([
            'status' => 'error',
            'message' => 'Failed to remove face registration.',
            'data' => null,
        ], 500);
    }
} else {
    header('Allow: GET, POST, DELETE, OPTIONS');
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Method not allowed.',
        'data' => null,
    ], 405);
}
