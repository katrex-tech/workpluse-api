<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../includes/OfficeWorkflow.php';
require_once __DIR__.'/../config/fcm_helper.php';

if (!$pdo->query("SELECT GET_LOCK('workpulse_office_notification_worker',0)")->fetchColumn()) exit;
try {
    $configuredInterval = getenv('WORKPULSE_PUNCH_REMINDER_MINUTES');
    $interval = max(0, $configuredInterval === false ? 15 : (int)$configuredInterval);
    $active = $pdo->query("SELECT a.*,u.full_name,s.start_time,s.end_time,s.lunch_start,s.lunch_end,s.personal_break_minutes
        FROM attendance a JOIN users u ON u.id=a.user_id AND u.status='active'
        JOIN shifts s ON s.id=u.shift_id
        WHERE a.punch_out IS NULL AND a.punch_in IS NOT NULL AND a.date >= CURRENT_DATE - INTERVAL 1 DAY")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($active as $row) {
        $required=officeRequiredSeconds($row);
        $worked=calculateAttendanceMetrics($row,time(),$required)['seconds_elapsed'];
        if (!$required || $worked<$required) continue;
        $bucket = !$interval ? 0 : intdiv($worked-$required,$interval*60);
        $pdo->beginTransaction();
        try {
            $current=officeQuery($pdo,'SELECT punch_out,is_on_break FROM attendance WHERE id=? FOR UPDATE',[$row['id']])->fetch(PDO::FETCH_ASSOC);
            if ($current && !$current['punch_out'] && !$current['is_on_break']) {
                officeNotify($pdo,[$row['user_id']],'working_hours_completed',"reminder:{$row['id']}:$bucket",'Punch Out Reminder','Your working hours are complete. Please remember to Punch Out.',(int)$row['id']);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }
    if (in_array('--no-push', $argv, true)) exit;
    $pending=$pdo->query("SELECT o.*,n.title,n.message,u.fcm_token,u.status,a.punch_out
        FROM office_notification_outbox o JOIN notifications n ON n.id=o.notification_id
        JOIN users u ON u.id=n.user_id
        LEFT JOIN attendance a ON a.id=o.attendance_id
        WHERE o.sent_at IS NULL AND o.next_attempt<=NOW() ORDER BY o.notification_id LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($pending as $item) {
        $obsolete=$item['status']!=='active' || ($item['attendance_id'] && $item['punch_out']);
        $delivered=false;
        if (!$obsolete && $item['fcm_token']) {
            $delivered=sendFcmNotification($item['fcm_token'],$item['title'],$item['message'],[
                'type'=>$item['kind'],'notification_id'=>(string)$item['notification_id'],
            ]);
        }
        officeQuery($pdo,$obsolete || $delivered
            ? 'UPDATE office_notification_outbox SET sent_at=NOW() WHERE notification_id=?'
            : 'UPDATE office_notification_outbox SET next_attempt=DATE_ADD(NOW(),INTERVAL 2 MINUTE) WHERE notification_id=?',[$item['notification_id']]);
    }
} finally {
    $pdo->query("SELECT RELEASE_LOCK('workpulse_office_notification_worker')");
}
