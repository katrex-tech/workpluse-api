<?php
date_default_timezone_set('Asia/Kolkata');

// 1. Automatically load .env file if present in api root
$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0) continue;
        if (strpos($line, '=') !== false) {
            list($key, $val) = explode('=', $line, 2);
            $key = trim($key);
            $val = trim($val, " \t\n\r\0\x0B\"'");
            putenv("$key=$val");
            $_ENV[$key] = $val;
            $_SERVER[$key] = $val;
        }
    }
}

// 2. Database configuration with environment variable fallbacks
$isHostinger = (isset($_SERVER['HTTP_HOST']) && strpos($_SERVER['HTTP_HOST'], 'lovyamdelights.com') !== false);

$dbHost = getenv('DB_HOST') ?: ($isHostinger ? 'localhost' : '127.0.0.1');
$dbName = getenv('DB_NAME') ?: ($isHostinger ? 'u618843924_workpulse' : 'workpulse');
$dbUser = getenv('DB_USER') ?: ($isHostinger ? 'u618843924_workpulse' : 'root');
$dbPass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';

$config = [
    'environment' => getenv('APP_ENV') ?: ($isHostinger ? 'production' : 'local'),
    'database' => [
        'host' => $dbHost,
        'name' => $dbName,
        'user' => $dbUser,
        'password' => $dbPass,
        'charset' => 'utf8mb4',
    ],
    'jwt_secret' => getenv('JWT_SECRET') ?: 'workpulse_secret_key_12345',
    'jwt_expire' => 7 * 24 * 60 * 60,
    'compreface' => [
        'url' => getenv('COMPREFACE_URL') ?: 'http://127.0.0.1:8000',
        'api_key' => getenv('COMPREFACE_API_KEY') ?: 'wp_master_secret_key_2026',
        'similarity_threshold' => (float)(getenv('COMPREFACE_THRESHOLD') ?: 0.65),
        'timeout' => 15,
    ],
    'liveness' => [
        'challenge_expiry_seconds' => 180, // 3 minutes
        'min_confidence_score' => 0.70,
    ],
];

// 3. Face verification / registration policy
// When set to true, face verification & registration are locked/bypassed
// allowing users to log in and punch in/out using GPS location verification only.
defined('FACE_VERIFICATION_LOCKED') || define('FACE_VERIFICATION_LOCKED', false);

ini_set('display_errors', '0');
error_reporting(E_ALL);

set_exception_handler(function (Throwable $e) {
    error_log($e->getMessage() . "\n" . $e->getTraceAsString());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'status' => 'error',
        'message' => 'Server Error: ' . $e->getMessage(),
        'data' => null,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
});

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Access-Control-Max-Age: 86400');
}

if (!function_exists('sendJsonResponse')) {
    function sendJsonResponse(array $data, int $statusCode = 200)
    {
        http_response_code($statusCode);
        echo json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        exit;
    }
}

if (!function_exists('formatMediaUrl')) {
    function formatMediaUrl(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }
        $trimmed = trim($path);
        // /api/... on the live host, /workpulse-api/api/... on XAMPP.
        $host = $_SERVER['HTTP_HOST'] ?? 'lovyamdelights.com';
        $live = preg_match('/^(?:www\.)?lovyamdelights\.com(?::\d+)?$/iD', $host);
        $https = $live || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        $api = strrpos($script, '/api/');
        $mount = $api === false ? '' : substr($script, 0, $api);
        $root = ($https ? 'https://' : 'http://') . $host . $mount;

        // Repair old first-party photo URLs without rewriting external media.
        if (preg_match('~^(?:https?:)?//~i', $trimmed)) {
            $parts = parse_url($trimmed);
            $source = strtolower($parts['host'] ?? '');
            $sameHost = $source === strtolower((string)parse_url($root, PHP_URL_HOST));
            $legacy = $live && preg_match('/^(?:(?:www\.)?lovyamdelights\.com|localhost|127\.0\.0\.1|192\.168\.\d+\.\d+|10\.\d+\.\d+\.\d+)$/D', $source);
            if ((!$sameHost && !$legacy) ||
                !preg_match('~^/(?:workpulse-api/)?uploads/profile_photos/~', $parts['path'] ?? '')) {
                return $trimmed;
            }
            $trimmed = preg_replace('~^(?:https?:)?//[^/]+/~i', '', $trimmed);
        } elseif (str_starts_with($trimmed, 'data:')) {
            return $trimmed;
        }
        $path = preg_replace('~^workpulse-api/(?=uploads/)~', '', ltrim($trimmed, '/'));
        return $root . '/' . $path;
    }
}

return $config;
