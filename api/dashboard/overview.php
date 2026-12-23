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
require_once __DIR__ . '/../../includes/OfficeWorkflow.php';

ensureAttendanceBreakColumns($pdo);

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
    // 1. User Profile
    $userStmt = $pdo->prepare('SELECT id, employee_id, full_name, email, mobile, role, shift_id, department, designation, status, date_of_joining, work_location, employment_type, profile_photo, reporting_manager_id FROM users WHERE id = :id LIMIT 1');
    $userStmt->execute(['id' => $userId]);
    $user = $userStmt->fetch();

    if (!$user) {
        $fallbackUserStmt = $pdo->query('SELECT id, employee_id, full_name, email, mobile, role, shift_id, department, designation, status, date_of_joining, work_location, employment_type, profile_photo, reporting_manager_id FROM users ORDER BY id ASC LIMIT 1');
        $user = $fallbackUserStmt ? $fallbackUserStmt->fetch() : null;
    }

    if (!$user) {
        $user = [
            'id' => $userId,
            'employee_id' => 'EMP-' . str_pad((string)$userId, 4, '0', STR_PAD_LEFT),
            'full_name' => 'Employee',
            'email' => 'employee@workpulse.com',
            'mobile' => '',
            'role' => 'employee',
            'shift_id' => 1,
            'department' => 'Engineering',
            'designation' => 'Team Member',
            'status' => 'active',
            'date_of_joining' => date('Y-m-d'),
            'work_location' => 'HQ Office',
            'employment_type' => 'Full-time',
            'profile_photo' => null,
            'reporting_manager_id' => null,
        ];
    }

    // Fetch assigned shift details
    $userShiftId = (int) ($user['shift_id'] ?? 1);
    if ($userShiftId <= 0) $userShiftId = 1;
    $userShiftStmt = $pdo->prepare('SELECT * FROM shifts WHERE id = :id LIMIT 1');
    $userShiftStmt->execute(['id' => $userShiftId]);
    $assignedShift = $userShiftStmt->fetch(PDO::FETCH_ASSOC);
    if (!$assignedShift) {
        $assignedShift = $pdo->query('SELECT * FROM shifts ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    }
    if (!$assignedShift) {
        $assignedShift = [
            'id' => 1,
            'name' => 'Regular Shift (10 AM - 7 PM)',
            'start_time' => '10:00:00',
            'end_time' => '19:00:00',
            'lunch_start' => '14:15:00',
            'lunch_end' => '14:45:00',
            'personal_break_minutes' => 35,
        ];
    }

    $shiftStartFmt = date('h:i A', strtotime($assignedShift['start_time'] ?? '10:00:00'));
    $shiftEndFmt = date('h:i A', strtotime($assignedShift['end_time'] ?? '19:00:00'));
    $lunchStartFmt = date('h:i A', strtotime($assignedShift['lunch_start'] ?? '14:15:00'));
    $lunchEndFmt = date('h:i A', strtotime($assignedShift['lunch_end'] ?? '14:45:00'));
    $shiftName = $assignedShift['name'] ?? 'Regular Shift (10 AM - 7 PM)';
    $shiftTime = "$shiftStartFmt - $shiftEndFmt";

    $fullName = $user ? $user['full_name'] : 'Employee';
    $nameParts = explode(' ', trim($fullName));
    $initials = '';
    if (count($nameParts) >= 2) {
        $initials = strtoupper(substr($nameParts[0], 0, 1) . substr($nameParts[1], 0, 1));
    } elseif (count($nameParts) === 1 && strlen($nameParts[0]) > 0) {
        $initials = strtoupper(substr($nameParts[0], 0, 2));
    } else {
        $initials = 'WP';
    }

    $userRole = strtolower(trim($user['role'] ?? ''));
    $userDesig = strtolower(trim($user['designation'] ?? ''));
    $userDept = trim($user['department'] ?? '');

    // Team query according to role / designation:
    // Super Admin & HR -> Whole employee list
    // TL -> Own team (reporting to TL or in TL's department)
    // Employee -> Teammates in same department
    $isSuperAdminOrHr = ($userRole === 'super_admin' || $userRole === 'hr' || str_contains($userDesig, 'hr') || str_contains($userDesig, 'admin'));
    $isTl = ($userRole === 'tl' || str_contains($userDesig, 'tl') || str_contains($userDesig, 'team lead') || str_contains($userDesig, 'lead'));

    if ($isSuperAdminOrHr) {
        $teamScope = 'all_employees';
        $teamTitle = 'All Employees';
        $teamStmt = $pdo->prepare('
            SELECT id, employee_id, full_name, email, mobile, designation, department, role, status, profile_photo, work_location
            FROM users
            WHERE status = "active"
            ORDER BY full_name ASC
        ');
        $teamStmt->execute();
        $teamMembersRaw = $teamStmt->fetchAll();
    } elseif ($isTl) {
        $teamScope = 'own_team';
        $teamTitle = 'My Team';
        $teamStmt = $pdo->prepare('
            SELECT id, employee_id, full_name, email, mobile, designation, department, role, status, profile_photo, work_location
            FROM users
            WHERE status = "active"
              AND (reporting_manager_id = :manager_id OR (department = :dept AND department != "" AND department != "General"))
            ORDER BY full_name ASC
        ');
        $teamStmt->execute([
            'manager_id' => $userId,
            'dept' => $userDept,
        ]);
        $teamMembersRaw = $teamStmt->fetchAll();

        if (empty($teamMembersRaw)) {
            $teamStmt = $pdo->prepare('
                SELECT id, employee_id, full_name, email, mobile, designation, department, role, status, profile_photo, work_location
                FROM users
                WHERE status = "active" AND id != :my_id
                ORDER BY full_name ASC
                LIMIT 10
            ');
            $teamStmt->execute(['my_id' => $userId]);
            $teamMembersRaw = $teamStmt->fetchAll();
        }
    } else {
        $teamScope = 'teammates';
        $teamTitle = 'My Teammates';
        $teamStmt = $pdo->prepare('
            SELECT id, employee_id, full_name, email, mobile, designation, department, role, status, profile_photo, work_location
            FROM users
            WHERE status = "active"
              AND id != :my_id
              AND ((department = :dept AND department != "" AND department != "General") OR (reporting_manager_id IS NOT NULL AND reporting_manager_id = :manager_id))
            ORDER BY full_name ASC
        ');
        $teamStmt->execute([
            'my_id' => $userId,
            'dept' => $userDept,
            'manager_id' => $user['reporting_manager_id'] ?? 0,
        ]);
        $teamMembersRaw = $teamStmt->fetchAll();

        if (empty($teamMembersRaw)) {
            $teamStmt = $pdo->prepare('
                SELECT id, employee_id, full_name, email, mobile, designation, department, role, status, profile_photo, work_location
                FROM users
                WHERE status = "active" AND id != :my_id
                ORDER BY full_name ASC
                LIMIT 6
            ');
            $teamStmt->execute(['my_id' => $userId]);
            $teamMembersRaw = $teamStmt->fetchAll();
        }
    }

    $teamMembers = [];
    foreach ($teamMembersRaw as $m) {
        $mParts = explode(' ', trim($m['full_name']));
        $mInitials = '';
        if (count($mParts) >= 2) {
            $mInitials = strtoupper(substr($mParts[0], 0, 1) . substr($mParts[1], 0, 1));
        } elseif (count($mParts) === 1 && strlen($mParts[0]) > 0) {
            $mInitials = strtoupper(substr($mParts[0], 0, 2));
        } else {
            $mInitials = 'WP';
        }

        $teamMembers[] = [
            'id' => (int) $m['id'],
            'employee_id' => $m['employee_id'] ?? '',
            'full_name' => $m['full_name'],
            'name' => $m['full_name'],
            'email' => $m['email'] ?? '',
            'mobile' => $m['mobile'] ?? '',
            'designation' => !empty($m['designation']) ? $m['designation'] : 'Team Member',
            'department' => !empty($m['department']) ? $m['department'] : 'General',
            'role' => $m['role'] ?? 'member',
            'status' => $m['status'] ?? 'active',
            'profile_photo' => formatMediaUrl($m['profile_photo'] ?? null),
            'initials' => $mInitials,
        ];
    }

    // 2. Today's Attendance
    $attStmt = $pdo->prepare('
        SELECT id, punch_in, punch_out, working_hours, status,
               is_on_break, break_started_at, total_break_seconds
        FROM attendance
        WHERE user_id = :user_id AND date = :today
        ORDER BY id DESC
        LIMIT 1
    ');
    $attStmt->execute(['user_id' => $userId, 'today' => $today]);
    $attendance = officeOpenAttendance($pdo, $userId) ?: $attStmt->fetch();

    $isPunchedIn = false;
    $isOnBreak = false;
    $breakStartedAt = null;
    $totalBreakSeconds = 0;
    $statusLabel = 'Not Punched In';
    $clockInTime = null;
    $punchInDateTime = null;
    $punchOutDateTime = null;
    $elapsedSeconds = 0;
    $hoursLogged = '0h 00m';
    $percentComplete = 0;
    $totalShiftSeconds = officeRequiredSeconds($assignedShift);
    $remainingSeconds = $totalShiftSeconds;
    $requiredHours = sprintf('%dh %02dm', intdiv($totalShiftSeconds, 3600), intdiv($totalShiftSeconds % 3600, 60));
    $remainingText = $requiredHours . ' remaining';
    $onTime = true;

    if ($attendance) {
        $inTs = strtotime($attendance['punch_in']);
        $metrics = calculateAttendanceMetrics($attendance, $now, $totalShiftSeconds);

        $isPunchedIn = $metrics['is_punched_in'];
        $isOnBreak = $metrics['is_on_break'];
        $breakStartedAt = $metrics['break_started_at'];
        $totalBreakSeconds = $metrics['total_break_seconds'];
        $statusLabel = $metrics['status_label'];
        $punchInDateTime = $attendance['punch_in'];
        $punchOutDateTime = $attendance['punch_out'];
        $clockInTime = $metrics['clock_in_time'];
        $elapsedSeconds = $metrics['seconds_elapsed'];
        $hoursLogged = $metrics['hours_logged'];
        $percentComplete = $metrics['percent_complete'];
        $remainingSeconds = $metrics['remaining_seconds'];
        $remainingText = $metrics['remaining_text'];

        $onTime = ($inTs <= strtotime($today . ' 09:15:00'));
    }

    // 3. Monthly Days Count
    $monthStart = date('Y-m-01');
    $monthlyStmt = $pdo->prepare('
        SELECT COUNT(DISTINCT date) FROM attendance
        WHERE user_id = :user_id AND date >= :month_start
    ');
    $monthlyStmt->execute(['user_id' => $userId, 'month_start' => $monthStart]);
    $monthlyDaysCount = (int) $monthlyStmt->fetchColumn();
    if ($monthlyDaysCount === 0) {
        $monthlyDaysCount = 19; // demo fallback
    }

    // 4. Leave Balance
    $leaveStmt = $pdo->prepare('SELECT SUM(remaining) FROM leave_balance WHERE user_id = :user_id');
    $leaveStmt->execute(['user_id' => $userId]);
    $leaveBal = $leaveStmt->fetchColumn();
    $leaveBalanceValue = $leaveBal !== false && $leaveBal !== null ? (string) (float)$leaveBal : '14.5';

    // 5. Unread notifications
    $notifStmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND is_read = 0');
    $unreadCount = 3;
    try {
        $notifStmt->execute(['user_id' => $userId]);
        $cnt = $notifStmt->fetchColumn();
        if ($cnt !== false) $unreadCount = (int) $cnt;
    } catch (_) {}

    // 6. Latest Announcement / Circular
    $announcement = [
        'badge' => 'UPCOMING',
        'time_text' => 'Tomorrow 04:00 PM',
        'title' => 'Town Hall • Q4 Tech Roadmap',
        'icon' => 'campaign',
    ];
    try {
        $circStmt = $pdo->query('SELECT title, created_at FROM circulars ORDER BY id DESC LIMIT 1');
        $latestCirc = $circStmt->fetch();
        if ($latestCirc) {
            $announcement['title'] = $latestCirc['title'];
            $announcement['time_text'] = date('D, h:i A', strtotime($latestCirc['created_at']));
        }
    } catch (_) {}

    sendJsonResponse([
        'status' => 'success',
        'message' => 'Dashboard overview retrieved successfully.',
        'data' => [
            'user' => [
                'id' => $user ? (int) $user['id'] : $userId,
                'name' => $fullName,
                'full_name' => $fullName,
                'email' => $user['email'] ?? 'employee@workpulse.com',
                'mobile' => $user['mobile'] ?? '',
                'employee_id' => $user['employee_id'] ?? 'WP-8921',
                'role' => $user['role'] ?? 'member',
                'department' => $user['department'] ?? 'General',
                'designation' => $user['designation'] ?? 'Employee',
                'status' => $user['status'] ?? 'active',
                'date_of_joining' => $user['date_of_joining'] ?? null,
                'work_location' => $user['work_location'] ?? 'HQ Office',
                'employment_type' => $user['employment_type'] ?? 'Full-Time',
                'profile_photo' => formatMediaUrl($user['profile_photo'] ?? null),
                'initials' => $initials,
            ],
            'unread_notifications' => $unreadCount,
            'attendance' => [
                'is_punched_in' => $isPunchedIn,
                'is_on_break' => $isOnBreak,
                'break_started_at' => $breakStartedAt,
                'total_break_seconds' => $totalBreakSeconds,
                'status_label' => $statusLabel,
                'clock_in_time' => $clockInTime ?? '09:12 AM',
                'punch_in_datetime' => $punchInDateTime,
                'punch_out_datetime' => $punchOutDateTime,
                'seconds_elapsed' => $elapsedSeconds,
                'hours_logged' => $hoursLogged,
                'on_time' => $onTime,
                'date_formatted' => date('D, M d, Y'),
                'shift' => [
                    'title' => "$shiftName: $shiftTime",
                    'name' => $shiftName,
                    'time' => $shiftTime,
                    'start' => substr($assignedShift['start_time'] ?? '10:00', 0, 5),
                    'end' => substr($assignedShift['end_time'] ?? '19:00', 0, 5),
                    'total_shift_seconds' => $totalShiftSeconds,
                    'percent_complete' => $percentComplete,
                    'remaining_text' => $remainingText,
                ],
            ],
            'assigned_shift' => [
                'id' => (int) ($assignedShift['id'] ?? 1),
                'name' => $shiftName,
                'shift_name' => $shiftName,
                'time' => $shiftTime,
                'shift_time' => $shiftTime,
                'start_time' => $shiftStartFmt,
                'end_time' => $shiftEndFmt,
                'lunch_start' => $lunchStartFmt,
                'lunch_end' => $lunchEndFmt,
                'lunch_time' => "$lunchStartFmt - $lunchEndFmt",
                'personal_break' => "{$assignedShift['personal_break_minutes']} Mins",
                'personal_break_minutes' => (int) ($assignedShift['personal_break_minutes'] ?? 35),
                'total_hours' => $requiredHours,
            ],
            'metrics' => [
                'logged_today' => [
                    'label' => 'Logged Today',
                    'value' => $hoursLogged,
                    'subvalue' => null,
                    'icon' => 'timelapse',
                ],
                'monthly_days' => [
                    'label' => 'Monthly Days',
                    'value' => (string) $monthlyDaysCount,
                    'subvalue' => '/22',
                    'icon' => 'calendar_month',
                ],
                'leave_balance' => [
                    'label' => 'Leave Balance',
                    'value' => $leaveBalanceValue,
                    'subvalue' => 'd',
                    'icon' => 'flight_takeoff',
                ],
            ],
            'announcement' => $announcement,
            'team_pulse' => [
                'title' => 'Team Pulse Today',
                'checked_in_count' => 42,
                'checked_in_text' => '42 Checked In',
                'department' => 'Dev & Design Core',
                'standup_text' => 'Daily standup at 10:30 AM',
            ],
            'team' => [
                'scope' => $teamScope,
                'title' => $teamTitle,
                'total_count' => count($teamMembers),
                'members' => $teamMembers,
            ],
        ],
    ], 200);
} catch (PDOException $e) {
    error_log('Dashboard overview error: ' . $e->getMessage());
    sendJsonResponse([
        'status' => 'error',
        'message' => 'Unable to load dashboard data: ' . $e->getMessage(),
        'data' => null,
    ], 500);
}
