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
        'message' => 'Method not allowed. POST required.',
        'data' => null,
    ], 405);
}

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/auth_check.php';
require_once __DIR__ . '/../../config/compreface_service.php';

// Check if face registration is locked by policy
if (defined('FACE_VERIFICATION_LOCKED') && FACE_VERIFICATION_LOCKED) {
    sendJsonResponse([
        'status' => 'error',
        'error_code' => 'FACE_VERIFICATION_LOCKED',
        'message' => 'Face verification is disabled. Please contact HR.',
        'data' => null,
    ], 423);
}

// 1. Authenticated User Check
$currentUser = getAuthenticatedUser(true);
$authUserId = $currentUser ? (int) $currentUser['id'] : getAuthenticatedUserId(false);

if (!$authUserId || $authUserId < 1) {
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Unauthorized. Authentication required for face enrollment.',
        'data' => null,
    ], 401);
}

// Target user ID check (Prevent registering for other employees unless admin/hr)
$targetUserId = isset($_POST['user_id']) ? (int) $_POST['user_id'] : $authUserId;
if ($targetUserId !== $authUserId) {
    $userRole = strtolower($currentUser['role'] ?? '');
    if ($userRole !== 'admin' && $userRole !== 'super_admin' && $userRole !== 'hr') {
        sendJsonResponse([
            'status' => 'error',
            'message' => 'Unauthorized. Employees cannot enroll or replace face records for other users.',
            'data' => null,
        ], 403);
    }
}

// 2. Fetch User & Existing Enrollment Status
$stmt = $pdo->prepare('SELECT id, full_name, employee_id, face_registered, compreface_image_id, compreface_subject FROM users WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $targetUserId]);
$targetUser = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$targetUser) {
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Target user account not found.',
        'data' => null,
    ], 404);
}

// Check for force replacement
$forceReplace = in_array(strtolower($currentUser['role']), ['hr','admin','super_admin'], true) && isset($_POST['force_replace']) && ($_POST['force_replace'] === '1' || $_POST['force_replace'] === 'true');
if (!empty($targetUser['face_registered']) && !$forceReplace) {
    sendJsonResponse([
        'status' => 'error',
        'error_code' => 'FACE_ALREADY_REGISTERED',
        'message' => 'Face biometrics are already registered for this employee. Overwriting is blocked.',
        'data' => [
            'user_id' => $targetUserId,
            'face_registered' => true,
        ],
    ], 409);
}

// 3. Consent Verification
$consent = $_POST['consent'] ?? false;
if ($consent !== '1' && $consent !== 'true' && $consent !== true && $consent !== 1) {
    sendJsonResponse([
        'status' => 'error',
        'error_code' => 'CONSENT_REQUIRED',
        'message' => 'Employee consent for facial biometric processing is required before enrollment.',
        'data' => null,
    ], 422);
}

// 4. Extract Face Image (Multipart file or Base64)
$compreFaceService = new CompreFaceService($config);
$node = $compreFaceService->usesNode();
$faceUploadDir = $node ? sys_get_temp_dir() : __DIR__ . '/../../uploads/face_photos';
if (!is_dir($faceUploadDir)) {
    @mkdir($faceUploadDir, 0777, true);
}

$tempFilePath = null;
$savedRelativePath = null;
$uploadedFile = $_FILES['file'] ?? $_FILES['image'] ?? $_FILES['face_image'] ?? null;

if ($uploadedFile && !empty($uploadedFile['tmp_name']) && is_uploaded_file($uploadedFile['tmp_name'])) {
    $mime = @getimagesize($uploadedFile['tmp_name'])['mime'] ?? '';
    $ext = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'][$mime] ?? null;
    if (!$ext || $uploadedFile['size'] > 10485760) {
        sendJsonResponse(['status'=>'error','message'=>'Use a valid face photo up to 10 MB.'],422);
    }
    $fileName = 'face_' . $targetUserId . '_' . time() . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $ext;
    $destPath = $faceUploadDir . DIRECTORY_SEPARATOR . $fileName;
    if ($node) {
        $tempFilePath = $uploadedFile['tmp_name'];
    } elseif (move_uploaded_file($uploadedFile['tmp_name'], $destPath)) {
        $tempFilePath = $destPath;
        $savedRelativePath = 'uploads/face_photos/' . $fileName;
    }
} elseif (!empty($_POST['face_image']) || !empty($_POST['face_data'])) {
    $rawBase64 = $_POST['face_image'] ?? $_POST['face_data'];
    if (preg_match('/^data:image\/(\w+);base64,/', $rawBase64, $matches)) {
        $rawBase64 = substr($rawBase64, strpos($rawBase64, ',') + 1);
    }
    $decoded = base64_decode($rawBase64, true);
    if ($decoded && strlen($decoded) <= 10485760 && @getimagesizefromstring($decoded)) {
        $fileName = 'face_' . $targetUserId . '_' . time() . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '.jpg';
        $destPath = $node ? tempnam($faceUploadDir, 'wp_face_') : $faceUploadDir . DIRECTORY_SEPARATOR . $fileName;
        if ($node && $destPath) register_shutdown_function(static function () use ($destPath) { @unlink($destPath); });
        if ($destPath && file_put_contents($destPath, $decoded) === strlen($decoded)) {
            $tempFilePath = $destPath;
            if (!$node) $savedRelativePath = 'uploads/face_photos/' . $fileName;
        }
    }
}

if (!$tempFilePath || !file_exists($tempFilePath)) {
    sendJsonResponse([
        'status' => 'error',
        'error_code' => 'IMAGE_REQUIRED',
        'message' => 'A clear face photograph is required for biometric enrollment.',
        'data' => null,
    ], 422);
}

// 5. Mandatory enrollment in the same service used for both direct punches.
// Stage replacements separately so a poor image or an outage keeps the existing face valid.
$previousSubject = $targetUser['compreface_subject'] ?: $targetUser['compreface_image_id'];
$subjectId = 'wp_' . $targetUserId . '_' . bin2hex(random_bytes(10));

try {
    $cfResult = $compreFaceService->addFace($tempFilePath, $subjectId);
} catch (Throwable $e) {
    error_log('Face enrollment client exception: ' . get_class($e));
    $cfResult = ['success'=>false, 'code'=>'SERVICE_UNAVAILABLE'];
}
if (empty($cfResult['success'])) {
    @unlink($tempFilePath);
    $code = $cfResult['code'] ?? 'ENROLLMENT_FAILED';
    $offline = in_array($code, ['SERVICE_UNAVAILABLE', 'SERVICE_NOT_CONFIGURED'], true);
    if ($offline) error_log('Face enrollment: ' . ($compreFaceService->configurationError() ?? $code));
    sendJsonResponse(['status'=>'error','error_code'=>$code,
        'message'=>$offline ? ($code === 'SERVICE_NOT_CONFIGURED'
            ? 'Face enrollment is not configured. Please contact your HR administrator.'
            : 'Face enrollment service is temporarily unavailable. Please try again later or contact HR.') : ($cfResult['error'] ?? 'Face enrollment failed.'),
        'actionable_remedy'=>$cfResult['actionable_remedy'] ?? null, 'data'=>null], $offline ? 503 : 422);
}

// 6. Update MySQL User Record with Enrolled Face
$now = date('Y-m-d H:i:s');
$biometricProfile = null;
if (!empty($_POST['biometric_profile'])) {
    $rawBp = $_POST['biometric_profile'];
    $biometricProfile = is_array($rawBp) ? $rawBp : json_decode($rawBp, true);
}

$faceDataJson = json_encode([
    'image_path' => $savedRelativePath,
    'enrolled_at' => $now,
    'model_checksum' => $cfResult['model_checksum'] ?? null,
    'thumbnail_url' => $cfResult['thumbnail_url'] ?? null,
    'biometric_profile' => $biometricProfile,
    'node_template' => $cfResult['node_template'] ?? null,
    'mode' => $node ? 'node-v1' : 'ai_vector',
], JSON_UNESCAPED_SLASHES);

try {
    if ($faceDataJson === false) throw new RuntimeException('Invalid enrollment metadata');
    $updateStmt = $pdo->prepare('
        UPDATE users
        SET face_registered = 1,
            face_data = :face_data,
            compreface_image_id = :cf_img_id,
            compreface_subject = :cf_sub,
            face_consent_given = 1,
            face_consent_at = :consent_at,
            face_registered_at = :reg_at
        WHERE id = :id AND compreface_subject <=> :previous_subject
    ');
    $updateStmt->execute([
        'face_data' => $faceDataJson,
        'cf_img_id' => $subjectId,
        'cf_sub' => $subjectId,
        'consent_at' => $now,
        'reg_at' => $now,
        'previous_subject' => $targetUser['compreface_subject'],
        'id' => $targetUserId,
    ]);

    if ($updateStmt->rowCount() !== 1) {
        throw new RuntimeException('Face enrollment changed during capture.');
    }
    if ($previousSubject) {
        try {
            $compreFaceService->deleteFace($previousSubject);
        } catch (Throwable $error) {
            error_log('Could not retire the previous face reference.');
        }
    }
    sendJsonResponse([
        'status' => 'success',
        'message' => 'Face registered successfully in biometric system.',
        'data' => [
            'user_id' => $targetUserId,
            'face_registered' => true,
            'face_registered_at' => $now,
            'face_image_url' => $savedRelativePath ? formatMediaUrl($savedRelativePath) : null,
            'thumbnail_url' => $cfResult['thumbnail_url'] ?? null,
        ],
    ], 200);
} catch (Throwable $e) {
    @unlink($tempFilePath);
    $compreFaceService->deleteFace($subjectId);
    error_log('Database error updating face record: ' . $e->getMessage());
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Failed to save face enrollment to database.',
        'data' => null,
    ], 500);
}
