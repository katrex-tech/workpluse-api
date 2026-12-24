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

require_once __DIR__ . '/../../config/auth_check.php';
$creator = requireRole(['hr','admin','super_admin']);
$createdBy = (int)$creator['id'];

try {
    $input = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    sendJsonResponse([
        'status' => false,
        'message' => 'Request body must be valid JSON.',
        'data' => [],
    ], 400);
}

if (!is_array($input)) {
    sendJsonResponse([
        'status' => false,
        'message' => 'Request body must be a JSON object.',
        'data' => [],
    ], 400);
}

$folderName = isset($input['folder_name']) && is_string($input['folder_name'])
    ? trim($input['folder_name'])
    : '';
$coverImage = $input['cover_image'] ?? null;

if ($folderName === '' || mb_strlen($folderName, 'UTF-8') > 100 || preg_match('/[\x00-\x1F\x7F]/u', $folderName)) {
    sendJsonResponse(['status'=>false, 'message'=>'Enter a folder name of 1 to 100 characters.'], 422);
}
if ($coverImage !== null && (!is_string($coverImage) || strlen($coverImage) > 255)) {
    sendJsonResponse(['status'=>false, 'message'=>'Invalid folder cover.'], 422);
}

try {
    $existing = $pdo->prepare('SELECT 1 FROM gallery_folders WHERE folder_name = ? LIMIT 1');
    $existing->execute([$folderName]);
    if ($existing->fetchColumn()) {
        sendJsonResponse(['status'=>false, 'message'=>'This folder name is already in use.'], 409);
    }

    $insert = $pdo->prepare(
        'INSERT INTO gallery_folders (folder_name, cover_image, created_by)
         VALUES (:folder_name, :cover_image, :created_by)'
    );
    $insert->execute([
        'folder_name' => $folderName,
        'cover_image' => $coverImage,
        'created_by' => $createdBy,
    ]);
    $folderId = (int) $pdo->lastInsertId();
} catch (PDOException $exception) {
    error_log('Gallery folder creation failed: ' . $exception->getMessage());
    sendJsonResponse([
        'status' => false,
        'message' => 'Unable to create gallery folder.',
        'data' => [],
    ], 500);
}

sendJsonResponse([
    'status' => true,
    'message' => 'Gallery folder created successfully.',
    'data' => [
        'id' => $folderId,
        'created_by' => $createdBy,
        'total_images' => 0,
        'cover_image' => $coverImage,
        'folder_name' => $folderName,
    ],
], 201);
