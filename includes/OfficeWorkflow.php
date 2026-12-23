<?php

require_once __DIR__ . '/AttendanceHelper.php';

const OFFICE_LOCATION_REQUIRED = 'Keeping your live location ON is mandatory.';
const OFFICE_OUT_OF_RANGE = 'You are outside the office coordinate range. Please send a request to HR for approval.';
const OFFICE_DEACTIVATED = 'Your account has been deactivated. Please contact HR.';

class OfficeWorkflowError extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, int $status = 409)
    {
        parent::__construct($message, $status);
    }
}

function officeQuery(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement;
}

function officeEmployee(PDO $pdo, int $userId, bool $lock = false): array
{
    $sql = 'SELECT * FROM users WHERE id = ?' . ($lock ? ' FOR UPDATE' : '');
    $employee = officeQuery($pdo, $sql, [$userId])->fetch(PDO::FETCH_ASSOC);
    if (!$employee || $employee['status'] !== 'active') {
        throw new OfficeWorkflowError('ACCOUNT_DEACTIVATED', OFFICE_DEACTIVATED, 401);
    }
    return $employee;
}

function officeIsSales(array $employee): bool
{
    return !empty($employee['is_field_sales']) || strtolower($employee['role']) === 'sales_executive';
}

function officeIsHr(array $employee): bool
{
    return in_array(strtolower($employee['role']), ['hr', 'admin', 'super_admin'], true);
}

function officeRecipients(PDO $pdo): array
{
    return $pdo->query("SELECT id FROM users WHERE status = 'active' AND role IN ('hr','admin','super_admin')")->fetchAll(PDO::FETCH_COLUMN);
}

function officeNotify(PDO $pdo, array $recipients, string $kind, string $key, string $title, string $body, ?int $attendanceId = null): void
{
    if (officeQuery($pdo, 'SELECT 1 FROM office_notification_outbox WHERE event_key = ? LIMIT 1', [$key])->fetchColumn()) {
        return;
    }
    foreach (array_unique($recipients) as $recipient) {
        officeQuery($pdo, 'INSERT INTO notifications (user_id,title,message,is_read,created_at) VALUES (?,?,?,0,NOW())', [$recipient,$title,$body]);
        $id = (int) $pdo->lastInsertId();
        officeQuery($pdo, 'INSERT INTO office_notification_outbox (notification_id,event_key,kind,attendance_id,next_attempt) VALUES (?,?,?,?,NOW())', [$id,$key,$kind,$attendanceId]);
    }
}

function officeLocation(PDO $pdo, array $employee, array $input): array
{
    $lat = filter_var($input['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
    $lng = filter_var($input['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
    if ($lat === false || $lng === false || !is_finite($lat) || !is_finite($lng) || abs($lat) > 90 || abs($lng) > 180) {
        throw new OfficeWorkflowError('GPS_REQUIRED', OFFICE_LOCATION_REQUIRED, 422);
    }
    $office = $pdo->query('SELECT latitude,longitude,radius_meters FROM company_locations WHERE is_active = 1 ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if (!$office || $office['latitude'] === null || $office['longitude'] === null || (int) $office['radius_meters'] <= 0) {
        throw new OfficeWorkflowError('GEOFENCE_UNAVAILABLE', 'The office location is unavailable. Please contact HR.', 503);
    }
    $centerLat = (float) ($employee['registered_lat'] ?? $office['latitude']);
    $centerLng = (float) ($employee['registered_lng'] ?? $office['longitude']);
    $a = sin(deg2rad($lat - $centerLat) / 2) ** 2
        + cos(deg2rad($centerLat)) * cos(deg2rad($lat)) * sin(deg2rad($lng - $centerLng) / 2) ** 2;
    $distance = 6371000 * 2 * asin(sqrt(min(1, max(0, $a))));
    return ['latitude' => $lat, 'longitude' => $lng, 'outside' => $distance > (int) $office['radius_meters']];
}

function officeOpenAttendance(PDO $pdo, int $userId): ?array
{
    return officeQuery($pdo, 'SELECT * FROM attendance WHERE user_id=? AND punch_in IS NOT NULL AND punch_out IS NULL AND date >= CURRENT_DATE - INTERVAL 1 DAY ORDER BY id DESC LIMIT 1', [$userId])->fetch(PDO::FETCH_ASSOC) ?: null;
}

function officeBreakChange(PDO $pdo, array $employee, ?array $attendance, string $kind, bool $start, string $now): void
{
    if (!$attendance) throw new OfficeWorkflowError('NO_ATTENDANCE', 'Punch in before managing a break.');
    $record = officeQuery($pdo, 'SELECT * FROM attendance_breaks WHERE attendance_id=? AND kind=?', [$attendance['id'],$kind])->fetch(PDO::FETCH_ASSOC);
    $title = ucfirst($kind) . ' Break ' . ($start ? 'In' : 'Out');
    $seconds = 0;
    if ($start) {
        $alreadyTaken = officeQuery($pdo, 'SELECT 1 FROM attendance_breaks b JOIN attendance a ON a.id=b.attendance_id WHERE a.user_id=? AND a.date=? AND b.kind=? LIMIT 1', [$employee['id'],$attendance['date'],$kind])->fetchColumn();
        if ($alreadyTaken || $attendance['is_on_break']) throw new OfficeWorkflowError('BREAK_ALREADY_STARTED', 'This break was already taken or another break is active.');
        officeQuery($pdo, 'INSERT INTO attendance_breaks (attendance_id,kind,started_at) VALUES (?,?,?)', [$attendance['id'],$kind,$now]);
        $id = (int) $pdo->lastInsertId();
        officeQuery($pdo, 'UPDATE attendance SET is_on_break=1, break_started_at=? WHERE id=?', [$now,$attendance['id']]);
    } else {
        if (!$record || $record['ended_at'] || !$attendance['is_on_break']) throw new OfficeWorkflowError('NO_ACTIVE_BREAK', 'Start this break before ending it.');
        $id = (int) $record['id'];
        $seconds = max(0, strtotime($now) - strtotime($record['started_at']));
        officeQuery($pdo, 'UPDATE attendance_breaks SET ended_at=?, duration_seconds=? WHERE id=?', [$now,$seconds,$id]);
        officeQuery($pdo, 'UPDATE attendance SET is_on_break=0, break_started_at=NULL, total_break_seconds=COALESCE(total_break_seconds,0)+? WHERE id=?', [$seconds,$attendance['id']]);
    }
    $phase = $start ? 'in' : 'out';
    $body = "{$employee['full_name']} recorded $title at $now." . ($start ? '' : " Duration: " . intdiv($seconds,60) . " min " . ($seconds%60) . " sec.");
    officeNotify($pdo, officeRecipients($pdo), "{$kind}_break_$phase", "break:$id:$phase", $title, $body);
}

function officeCloseActiveTypedBreak(PDO $pdo, array $employee, array $attendance, string $now): array
{
    $kind = officeQuery($pdo, 'SELECT kind FROM attendance_breaks WHERE attendance_id=? AND ended_at IS NULL LIMIT 1', [$attendance['id']])->fetchColumn();
    if (!$kind) return $attendance;
    officeBreakChange($pdo, $employee, $attendance, $kind, false, $now);
    return officeQuery($pdo, 'SELECT * FROM attendance WHERE id=?', [$attendance['id']])->fetch(PDO::FETCH_ASSOC);
}

function officeAction(PDO $pdo, array $employee, string $action, array $location, string $now): void
{
    $attendance = officeOpenAttendance($pdo, (int) $employee['id']);
    if ($action === 'punch_in') {
        if ($attendance) throw new OfficeWorkflowError('ALREADY_PUNCHED_IN', 'An active punch-in already exists.');
        officeQuery($pdo, "INSERT INTO attendance (user_id,date,punch_in,status,latitude,longitude) VALUES (?,DATE(?),?,'punched_in',?,?)", [$employee['id'],$now,$now,$location['latitude'],$location['longitude']]);
        return;
    }
    if ($action === 'punch_out') {
        if (!$attendance) throw new OfficeWorkflowError('NO_ATTENDANCE', 'No active punch-in was found.');
        $attendance = officeCloseActiveTypedBreak($pdo,$employee,$attendance,$now);
        $metrics = calculateAttendanceMetrics($attendance, strtotime($now));
        officeQuery($pdo, "UPDATE attendance SET punch_out=?,working_hours=?,status='completed',is_on_break=0,break_started_at=NULL,total_break_seconds=?,punch_out_latitude=?,punch_out_longitude=? WHERE id=?", [$now,$metrics['working_hours'],$metrics['total_break_seconds'],$location['latitude'],$location['longitude'],$attendance['id']]);
        return;
    }
    [$kind,$phase] = explode('_',$action,2);
    officeBreakChange($pdo,$employee,$attendance,$kind,$phase === 'in',$now);
}

function officeBreakSummary(PDO $pdo, ?array $attendance): array
{
    $summary = ['tea' => ['status'=>'not_taken'], 'lunch' => ['status'=>'not_taken']];
    if ($attendance) {
        $records = officeQuery($pdo, 'SELECT b.* FROM attendance_breaks b JOIN attendance a ON a.id=b.attendance_id WHERE a.user_id=? AND a.date=? ORDER BY b.started_at', [$attendance['user_id'],$attendance['date']]);
        foreach ($records as $row) {
            $row['status'] = $row['ended_at'] ? 'completed' : 'on_break';
            if (!$row['ended_at']) $row['duration_seconds'] = max(0, time() - strtotime($row['started_at']));
            $summary[$row['kind']] = $row;
        }
    }
    return $summary;
}

function officeRequiredSeconds(array $shift): int
{
    $duration = static function (?string $from, ?string $to): int {
        if (!$from || !$to) return 0;
        return (strtotime("2000-01-02 $to") - strtotime("2000-01-01 $from")) % 86400;
    };
    // The target is the full assigned span. Actual breaks pause worked time once.
    return $duration($shift['start_time'] ?? null, $shift['end_time'] ?? null);
}
