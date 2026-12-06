<?php

require_once __DIR__ . '/../../config/config.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST, OPTIONS');
    sendJsonResponse([
        'status' => false,
        'message' => 'Method not allowed.',
        'data' => [],
    ], 405);
}

$uploadedFile = $_FILES['file'] ?? ($_FILES['attachment'] ?? null);
if (!$uploadedFile || !isset($uploadedFile['tmp_name']) || !is_uploaded_file($uploadedFile['tmp_name'])) {
    sendJsonResponse([
        'status' => false,
        'message' => 'No file was uploaded.',
        'data' => [],
    ], 400);
}

$uploadDir = __DIR__ . '/../../uploads/tasks/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0777, true);
}

$origName = basename($uploadedFile['name']);
$ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
$allowedExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'txt', 'csv', 'xlsx', 'zip'];

if (!in_array($ext, $allowedExts, true)) {
    sendJsonResponse([
        'status' => false,
        'message' => 'Unsupported file format.',
        'data' => [],
    ], 422);
}

$safeName = 'task_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
$targetPath = $uploadDir . $safeName;

if (!move_uploaded_file($uploadedFile['tmp_name'], $targetPath)) {
    sendJsonResponse([
        'status' => false,
        'message' => 'Failed to save uploaded file.',
        'data' => [],
    ], 500);
}

$relPath = 'uploads/tasks/' . $safeName;
$fileSize = filesize($targetPath);
$sizeStr = $fileSize > 1048576 
    ? round($fileSize / 1048576, 1) . ' MB' 
    : round($fileSize / 1024, 0) . ' KB';

sendJsonResponse([
    'status' => true,
    'message' => 'File uploaded successfully.',
    'data' => [
        'attachment_url' => $relPath,
        'attachment_name' => $origName,
        'size' => $sizeStr,
    ],
]);
