<?php

$config = require __DIR__ . '/config.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$database = $config['database'];
$dsn = sprintf(
    'mysql:host=%s;dbname=%s;charset=%s',
    $database['host'],
    $database['name'],
    $database['charset']
);

try {
    $pdo = new PDO($dsn, $database['user'], $database['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    // Keep MySQL session timezone aligned with PHP's Asia/Kolkata (+05:30)
    // so NOW(), CURRENT_TIMESTAMP, and TIMESTAMP reads match PHP date()/time().
    try {
        $pdo->exec("SET time_zone = '+05:30'");
    } catch (PDOException $tzException) {
        error_log('Unable to set MySQL session time_zone: ' . $tzException->getMessage());
    }
} catch (PDOException $exception) {
    error_log('Database connection failed: ' . $exception->getMessage());
    sendJsonResponse([
        'status' => false,
        'message' => 'Database connection failed: ' . $exception->getMessage() . '. Please verify database name, user, and password in config/config.php or .env on the server.',
        'data' => [],
    ], 500);
}
