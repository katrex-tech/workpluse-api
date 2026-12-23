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
require_once __DIR__ . '/../../includes/OfficeWorkflow.php';

$rawBody = file_get_contents('php://input');
$input = [];
if (!empty($_POST)) {
    $input = $_POST;
} elseif (!empty($rawBody)) {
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

$userId = getAuthenticatedUserId(true);
if (!$userId || $userId < 1) {
    sendJsonResponse([
        'status' => 'error',
        'message' => 'User ID is required.',
        'data' => null,
    ], 422);
}

$action = strtolower(trim((string) ($input['action'] ?? 'toggle')));
if (!in_array($action, ['start', 'end', 'toggle'], true)) {
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Invalid break action. Use start, end, or toggle.',
        'data' => null,
    ], 422);
}

$today = date('Y-m-d');
$nowStr = date('Y-m-d H:i:s');
$nowTs = strtotime($nowStr);

try {
    ensureAttendanceBreakColumns($pdo);
    $pdo->beginTransaction();
    officeEmployee($pdo, $userId, true);

    $stmt = $pdo->prepare('
        SELECT id, user_id, date, punch_in, punch_out, working_hours, status,
               is_on_break, break_started_at, total_break_seconds
        FROM attendance
        WHERE user_id = :user_id AND date >= DATE_SUB(:today, INTERVAL 1 DAY) AND punch_in IS NOT NULL AND punch_out IS NULL
        ORDER BY id DESC
        LIMIT 1
    ');
    $stmt->execute(['user_id' => $userId, 'today' => $today]);
    $attendance = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$attendance) {
        sendJsonResponse([
            'status' => 'error',
            'message' => 'No active punch-in was found for today.',
            'data' => null,
        ], 404);
    }

    if (officeQuery($pdo, 'SELECT 1 FROM attendance_breaks WHERE attendance_id=? AND ended_at IS NULL', [$attendance['id']])->fetchColumn()) {
        throw new OfficeWorkflowError('TYPED_BREAK_ACTIVE', 'End this break on the Attendance Breaks screen.');
    }

    $currentlyOnBreak = !empty($attendance['is_on_break']);
    $targetStartBreak = ($action === 'start') || ($action === 'toggle' && !$currentlyOnBreak);

    if ($targetStartBreak && !$currentlyOnBreak) {
        $upd = $pdo->prepare('
            UPDATE attendance
            SET is_on_break = 1,
                break_started_at = :break_started_at
            WHERE id = :id
        ');
        $upd->execute([
            'break_started_at' => $nowStr,
            'id' => $attendance['id'],
        ]);
    } elseif (!$targetStartBreak && $currentlyOnBreak) {
        $storedBreak = max(0, (int) ($attendance['total_break_seconds'] ?? 0));
        $breakDelta = 0;
        if (!empty($attendance['break_started_at'])) {
            $startTs = strtotime($attendance['break_started_at']);
            if ($startTs !== false) {
                $breakDelta = max(0, $nowTs - $startTs);
            }
        }
        $newTotalBreak = $storedBreak + $breakDelta;

        $upd = $pdo->prepare('
            UPDATE attendance
            SET is_on_break = 0,
                break_started_at = NULL,
                total_break_seconds = :total_break_seconds
            WHERE id = :id
        ');
        $upd->execute([
            'total_break_seconds' => $newTotalBreak,
            'id' => $attendance['id'],
        ]);
    }

    $stmt->execute(['user_id' => $userId, 'today' => $today]);
    $updated = $stmt->fetch(PDO::FETCH_ASSOC);
    $metrics = calculateAttendanceMetrics($updated, $nowTs);
    $pdo->commit();

    sendJsonResponse([
        'status' => 'success',
        'message' => $metrics['is_on_break']
            ? 'Break started. Attendance timer paused.'
            : 'Break ended. Attendance timer resumed.',
        'data' => array_merge([
            'id' => (int) $updated['id'],
            'user_id' => $userId,
            'date' => $today,
            'punch_in' => $updated['punch_in'],
        ], $metrics),
    ]);
} catch (OfficeWorkflowError $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    sendJsonResponse(['status'=>'error','error_code'=>$error->errorCode,'message'=>$error->getMessage()],$error->getCode());
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Break toggle failed: ' . $e->getMessage());
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Unable to update break state.',
        'data' => null,
    ], 500);
}
