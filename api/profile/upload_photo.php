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

$userId = getAuthenticatedUserId(true);
if (isset($_POST['user_id']) && (int) $_POST['user_id'] !== $userId) {
    sendJsonResponse(['status'=>'error', 'message'=>'You can only change your own photo.', 'data'=>null], 403);
}

// Ensure user exists
$userStmt = $pdo->prepare('SELECT id, profile_photo FROM users WHERE id = :id LIMIT 1');
$userStmt->execute(['id' => $userId]);
$user = $userStmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    sendJsonResponse([
        'status' => 'error',
        'message' => 'User not found.',
        'data' => null,
    ], 404);
}

$uploadDir = __DIR__ . '/../../uploads/profile_photos';
if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
    sendJsonResponse(['status'=>'error', 'message'=>'Photo storage is unavailable.', 'data'=>null], 500);
}

$file = $_FILES['photo'] ?? $_FILES['image'] ?? $_FILES['profile_photo'] ?? null;
$limit = 10 * 1024 * 1024;
$allowed = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp', 'image/gif'=>'gif'];
if ($file !== null) {
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || ($file['size'] ?? 0) > $limit) {
        sendJsonResponse(['status'=>'error', 'message'=>'Photo exceeds the server upload limit (maximum 10 MB).', 'data'=>null], 413);
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        sendJsonResponse(['status'=>'error', 'message'=>'Could not receive the uploaded photo.', 'data'=>null], 400);
    }
    $info = @getimagesize($file['tmp_name']);
} else {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $data = $input['image'] ?? $input['photo'] ?? $input['profile_photo'] ?? $_POST['image'] ?? null;
    if (!is_string($data) || $data === '') {
        sendJsonResponse(['status'=>'error', 'message'=>'No photo supplied.', 'data'=>null], 422);
    }
    $data = preg_replace('~^data:image/[\w.+-]+;base64,~i', '', $data);
    if (strlen($data) > 4 * ceil($limit / 3)) {
        sendJsonResponse(['status'=>'error', 'message'=>'Profile image cannot exceed 10 MB.', 'data'=>null], 413);
    }
    $decoded = base64_decode($data, true);
    $info = $decoded !== false && strlen($decoded) <= $limit ? @getimagesizefromstring($decoded) : false;
}

// Use the actual image type for both multipart and base64 uploads.
$ext = $allowed[$info['mime'] ?? ''] ?? null;
if (!$ext) {
    sendJsonResponse(['status'=>'error', 'message'=>'Please use a JPEG, PNG, WebP or GIF photo.', 'data'=>null], 415);
}
$savedFilename = 'profile_' . $userId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
$destination = $uploadDir . DIRECTORY_SEPARATOR . $savedFilename;
$saved = $file !== null
    ? move_uploaded_file($file['tmp_name'], $destination)
    : file_put_contents($destination, $decoded) === strlen($decoded);
if (!$saved) {
    @unlink($destination);
    sendJsonResponse(['status'=>'error', 'message'=>'Failed to save uploaded image to disk.', 'data'=>null], 500);
}

$relativePath = 'uploads/profile_photos/' . $savedFilename;
try {
    $updateStmt = $pdo->prepare("UPDATE users SET profile_photo = :photo WHERE id = :id AND status = 'active'");
    $updateStmt->execute(['photo' => $relativePath, 'id' => $userId]);
    if ($updateStmt->rowCount() !== 1) {
        throw new RuntimeException('User could not be updated.');
    }
} catch (Throwable $e) {
    @unlink($destination);
    error_log('Profile photo update failed: ' . $e->getMessage());
    sendJsonResponse(['status'=>'error', 'message'=>'Could not update profile photo.', 'data'=>null], 500);
}

// Keep the previous photo until the new path has been saved.
$oldPhoto = $user['profile_photo'] ?? '';
if (preg_match('~^uploads/profile_photos/profile_' . $userId . '_\d+_[a-f0-9]{8}\.(?:jpg|png|webp|gif)$~D', $oldPhoto)) {
    @unlink($uploadDir . DIRECTORY_SEPARATOR . basename($oldPhoto));
}

sendJsonResponse([
    'status' => 'success',
    'message' => 'Profile photo updated successfully.',
    'data' => [
        'user_id' => $userId,
        'profile_photo' => formatMediaUrl($relativePath),
        'relative_path' => $relativePath,
    ],
], 200);
