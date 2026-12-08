<?php

require_once __DIR__ . '/../../config/config.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET, OPTIONS');
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Method not allowed.',
        'data' => null,
    ], 405);
}

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/auth_check.php';
require_once __DIR__ . '/../../includes/AttendanceHelper.php';

$userId = isset($_GET['user_id']) ? (int) $_GET['user_id'] : getAuthenticatedUserId(false);
if (!$userId || $userId < 1) {
    sendJsonResponse([
        'status' => 'error',
        'message' => 'User ID is required.',
        'data' => null,
    ], 422);
}

$today = date('Y-m-d');
$now = time();

try {
    ensureAttendanceBreakColumns($pdo);

    $stmt = $pdo->prepare('
        SELECT id, punch_in, punch_out, date, working_hours, status,
               is_on_break, break_started_at, total_break_seconds
        FROM attendance
        WHERE user_id = :user_id AND date = :today
        ORDER BY id DESC
        LIMIT 1
    ');
    $stmt->execute(['user_id' => $userId, 'today' => $today]);
    $attendance = $stmt->fetch();

    if ($attendance) {
        $inTs = strtotime($attendance['punch_in']);
        $metrics = calculateAttendanceMetrics($attendance, $now);

        sendJsonResponse([
            'status' => 'success',
            'message' => 'Today attendance retrieved.',
            'data' => [
                'id' => (int) $attendance['id'],
                'user_id' => $userId,
                'date' => $today,
                'date_formatted' => date('D, M d, Y'),
                'is_punched_in' => $metrics['is_punched_in'],
                'is_on_break' => $metrics['is_on_break'],
                'break_started_at' => $metrics['break_started_at'],
                'total_break_seconds' => $metrics['total_break_seconds'],
                'status_label' => $metrics['status_label'],
                'punch_in' => $attendance['punch_in'],
                'punch_out' => $attendance['punch_out'],
                'clock_in_time' => $metrics['clock_in_time'],
                'clock_out_time' => $metrics['clock_out_time'],
                'seconds_elapsed' => $metrics['seconds_elapsed'],
                'hours_logged' => $metrics['hours_logged'],
                'percent_complete' => $metrics['percent_complete'],
                'remaining_text' => $metrics['remaining_text'],
                'working_hours' => $attendance['working_hours'] !== null ? (float) $attendance['working_hours'] : $metrics['working_hours'],
                'status' => $attendance['status'],
                'on_time' => ($inTs <= strtotime($today . ' 09:15:00')),
            ],
        ]);
    } else {
        sendJsonResponse([
            'status' => 'success',
            'message' => 'No attendance record for today yet.',
            'data' => [
                'id' => null,
                'user_id' => $userId,
                'date' => $today,
                'date_formatted' => date('D, M d, Y'),
                'is_punched_in' => false,
                'is_on_break' => false,
                'break_started_at' => null,
                'total_break_seconds' => 0,
                'status_label' => 'Not Punched In',
                'punch_in' => null,
                'punch_out' => null,
                'clock_in_time' => null,
                'clock_out_time' => null,
                'seconds_elapsed' => 0,
                'hours_logged' => '0h 00m',
                'percent_complete' => 0,
                'remaining_text' => '9h 00m remaining',
                'working_hours' => 0.0,
                'status' => 'not_punched_in',
                'on_time' => true,
            ],
        ]);
    }
} catch (PDOException $e) {
    error_log('Today attendance lookup failed: ' . $e->getMessage());
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Failed to load today attendance.',
        'data' => null,
    ], 500);
}
