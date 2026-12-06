<?php

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/jwt.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function chatResponse(int $code, string $message, $data = null): void
{
    sendJsonResponse([
        'status' => $code < 400 ? 'success' : 'error',
        'message' => $message,
        'data' => $data,
    ], $code);
    exit;
}

$headers = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
$authorization = $headers['authorization'] ?? $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$claims = preg_match('/^Bearer\s+(\S+)$/i', trim($authorization), $match)
    ? verifyJWT($match[1], $config['jwt_secret'])
    : false;
$actorId = (int) ($claims['sub'] ?? 0);
if (!$claims || $actorId <= 0) {
    chatResponse(401, 'Sign in to use messages.');
}

require_once __DIR__ . '/../../config/database.php';

try {
    $activeUser = $pdo->prepare("SELECT id FROM users WHERE id = ? AND status = 'active'");
    $activeUser->execute([$actorId]);
    if (!$activeUser->fetchColumn()) {
        chatResponse(403, 'This account cannot use messages.');
    }
    $activeUser->closeCursor();

    if ($method === 'GET' && !isset($_GET['peer_id'])) {
        $query = $pdo->prepare(
            "SELECT users.id AS peer_id, users.full_name, messages.body, messages.created_at
               FROM (
                   SELECT CASE WHEN sender_id = ? THEN recipient_id ELSE sender_id END AS peer_id,
                          MAX(id) AS message_id
                     FROM chat_messages
                    WHERE sender_id = ? OR recipient_id = ?
                    GROUP BY peer_id
               ) AS latest
               JOIN users ON users.id = latest.peer_id
               JOIN chat_messages AS messages ON messages.id = latest.message_id
              ORDER BY messages.id DESC"
        );
        $query->execute([$actorId, $actorId, $actorId]);
        chatResponse(200, 'Conversations loaded.', $query->fetchAll(PDO::FETCH_ASSOC));
    }

    if ($method !== 'GET' && $method !== 'POST') {
        header('Allow: GET, POST, OPTIONS');
        chatResponse(405, 'Method not allowed.');
    }

    $input = $method === 'POST' ? json_decode(file_get_contents('php://input'), true) : $_GET;
    $peerId = filter_var($input['peer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$peerId || $peerId === $actorId) {
        chatResponse(422, 'Select another employee.');
    }

    if ($method === 'GET') {
        $beforeId = filter_var($_GET['before_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $params = [$actorId, $peerId, $peerId, $actorId];
        $cursor = '';
        if ($beforeId) {
            $cursor = ' AND id < ?';
            $params[] = $beforeId;
        }
        $query = $pdo->prepare(
            'SELECT id, sender_id, body, created_at FROM chat_messages
              WHERE ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))'
              . $cursor . ' ORDER BY id DESC LIMIT 50'
        );
        $query->execute($params);
        chatResponse(200, 'Messages loaded.', $query->fetchAll(PDO::FETCH_ASSOC));
    }

    $body = is_string($input['body'] ?? null) ? trim($input['body']) : '';
    if ($body === '' || mb_strlen($body, 'UTF-8') > 2000) {
        chatResponse(422, 'Enter a message between 1 and 2,000 characters.');
    }
    $activeUser->execute([$peerId]);
    if (!$activeUser->fetchColumn()) {
        chatResponse(404, 'This employee is unavailable.');
    }
    $insert = $pdo->prepare('INSERT INTO chat_messages (sender_id, recipient_id, body) VALUES (?, ?, ?)');
    $insert->execute([$actorId, $peerId, $body]);
    chatResponse(201, 'Message sent.', ['id' => (int) $pdo->lastInsertId()]);
} catch (PDOException $exception) {
    error_log('WorkPulse chat database failure: ' . $exception->getMessage());
    chatResponse(500, 'Messages are temporarily unavailable.');
}
