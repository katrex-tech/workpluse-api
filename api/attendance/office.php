<?php
require_once __DIR__.'/../../config/auth_check.php';
require_once __DIR__.'/../../includes/OfficeWorkflow.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') sendJsonResponse([], 204);
$read = $method === 'GET';
$input = $read ? $_GET : json_decode(file_get_contents('php://input'), true);
if (!in_array($method, ['GET','POST'],true)) sendJsonResponse(['status'=>'error','message'=>'Method not allowed.'],405);
if (!is_array($input)) sendJsonResponse(['status'=>'error','message'=>'Invalid request body.'],400);
$operation = $input['operation'] ?? 'session';
$userId = getAuthenticatedUserId(true);
$now = date('Y-m-d H:i:s');

try {
    if (!$read) $pdo->beginTransaction();
    $employee = officeEmployee($pdo,$userId,!$read && $operation !== 'review');
    $attendance = officeOpenAttendance($pdo,$userId);
    $data = [];
    if (!$read && in_array($operation, ['break', 'request'], true) && isset($input['attendance_id'])
        && (!$attendance || (int)$input['attendance_id'] !== (int)$attendance['id'])) {
        throw new OfficeWorkflowError('ATTENDANCE_CHANGED','Punch session changed. Refresh your breaks and try again.');
    }

    if ($read && $operation === 'session') {
        $data = ['active'=>true, 'is_punched_in'=>$attendance !== null, 'is_field_sales'=>officeIsSales($employee)];
    } elseif ($read && $operation === 'breaks') {
        $period = $attendance ?: officeQuery($pdo, 'SELECT * FROM attendance WHERE user_id=? AND date=CURRENT_DATE ORDER BY id DESC LIMIT 1', [$userId])->fetch(PDO::FETCH_ASSOC);
        $breaks = officeBreakSummary($pdo,$period ?: null);
        $legacy = $attendance && $attendance['is_on_break']
            && $breaks['tea']['status'] !== 'on_break' && $breaks['lunch']['status'] !== 'on_break';
        $data = ['is_punched_in'=>$attendance !== null,
            'attendance_id'=>$period ? (int)$period['id'] : null,'punch_in'=>$period['punch_in'] ?? null,
            'breaks'=>$breaks,'legacy_on_break'=>$legacy];
    } elseif ($read && $operation === 'dashboard') {
        if (!officeIsHr($employee)) throw new OfficeWorkflowError('FORBIDDEN','HR access required.',403);
        $date = $input['date'] ?? date('Y-m-d');
        $parsed = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d',$date) : false;
        if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new OfficeWorkflowError('INVALID_DATE','Select a valid date.',422);
        $workers = $pdo->query("SELECT id,employee_id,full_name,department,designation,status FROM users ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);
        $rows = officeQuery($pdo,'SELECT * FROM attendance WHERE date=? ORDER BY id',[$date])->fetchAll(PDO::FETCH_ASSOC);
        $breakRows = officeQuery($pdo,'SELECT b.*,a.user_id FROM attendance_breaks b JOIN attendance a ON a.id=b.attendance_id WHERE a.date=? ORDER BY b.id',[$date])->fetchAll(PDO::FETCH_ASSOC);
        $events = officeQuery($pdo,"SELECT e.* FROM office_location_events e JOIN attendance a ON a.id=e.attendance_id WHERE a.date=? AND event IN ('outside','returned') ORDER BY e.id",[$date])->fetchAll(PDO::FETCH_ASSOC);
        $requests = officeQuery($pdo,'SELECT r.*,u.full_name,u.employee_id,u.department,u.designation FROM office_action_requests r LEFT JOIN users u ON u.id=r.user_id WHERE requested_at>=? AND requested_at<DATE_ADD(?, INTERVAL 1 DAY) ORDER BY r.id DESC',[$date,$date])->fetchAll(PDO::FETCH_ASSOC);
        $sessions = [];
        $asOf = strtotime($now);
        foreach ($rows as $session) {
            if (empty($session['punch_in'])) continue;
            $incomplete = !$session['punch_out'] && $date !== substr($now, 0, 10);
            $sessions[$session['user_id']][] = [
                'punch_in' => $session['punch_in'],
                'punch_out' => $session['punch_out'],
                'worked_seconds' => $incomplete ? null : calculateAttendanceMetrics($session, $asOf)['seconds_elapsed'],
            ];
        }
        $attendanceByUser = array_column($rows,null,'user_id');
        $lastLocationByAttendance = array_column($events,null,'attendance_id');
        $breaksByUser = [];
        $breaksByAttendance = [];
        foreach ($breakRows as $record) {
            $record['status'] = $record['ended_at'] ? 'completed' : 'on_break';
            if (!$record['ended_at']) $record['duration_seconds'] = max(0, time() - strtotime($record['started_at']));
            $breaksByUser[$record['user_id']][$record['kind']] = $record;
            $breaksByAttendance[$record['attendance_id']][$record['kind']] = $record;
        }
        $workers = array_values(array_filter($workers,static fn($w)=>$w['status']==='active' || isset($attendanceByUser[$w['id']])));
        foreach ($workers as &$worker) {
            $worker['sessions'] = $sessions[$worker['id']] ?? [];
            $record = $attendanceByUser[$worker['id']] ?? null;
            $present = $record && $record['punch_in'];
            $active = $date === date('Y-m-d') && $present && !$record['punch_out'];
            $worker['attendance'] = !$present ? 'absent' : ($active ? 'working' : 'present');
            $worker['outside'] = $active && ($lastLocationByAttendance[$record['id']]['event'] ?? '') === 'outside';
            // The daily lunch lists include earlier shifts. Current punch details must not inherit them.
            $empty = officeBreakSummary($pdo,null);
            $worker['breaks'] = ($breaksByUser[$worker['id']] ?? []) + $empty;
            $worker['current_breaks'] = $active ? (($breaksByAttendance[$record['id']] ?? []) + $empty) : null;
        }
        unset($worker);
        $data = ['employees'=>$workers,'requests'=>$requests];
    } elseif (!$read && $operation === 'break') {
        $action = $input['action'] ?? '';
        if (!in_array($action,['tea_in','tea_out','lunch_in','lunch_out'],true)) throw new OfficeWorkflowError('INVALID_ACTION','Invalid break action.',422);
        $coordinates = ['latitude'=>null,'longitude'=>null];
        if (str_starts_with($action,'lunch') && !officeIsSales($employee)) {
            $coordinates = officeLocation($pdo,$employee,$input);
            if ($coordinates['outside']) throw new OfficeWorkflowError('OUT_OF_RANGE',OFFICE_OUT_OF_RANGE,403);
        }
        officeAction($pdo,$employee,$action,$coordinates,$now);
        $data = ['is_punched_in'=>true,'attendance_id'=>(int)$attendance['id'],'punch_in'=>$attendance['punch_in'],
            'breaks'=>officeBreakSummary($pdo,$attendance)];
    } elseif (!$read && $operation === 'request') {
        $action = $input['action'] ?? '';
        $reason = trim(is_string($input['reason'] ?? null) ? $input['reason'] : '');
        if (!in_array($action,['punch_in','punch_out','lunch_in','lunch_out'],true) || $reason === '' || mb_strlen($reason)>1000) {
            throw new OfficeWorkflowError('INVALID_REQUEST','Choose an action and enter a reason of up to 1,000 characters.',422);
        }
        if (officeIsSales($employee)) throw new OfficeWorkflowError('INVALID_ROLE','Use the Field Sales attendance workflow.',403);
        $site = officeLocation($pdo,$employee,$input);
        if (!$site['outside']) throw new OfficeWorkflowError('INSIDE_OFFICE','You are within office range. Use the normal attendance action.');
        if (($action === 'punch_in') === ($attendance !== null)) throw new OfficeWorkflowError('ATTENDANCE_CHANGED','This action does not match your current attendance.');
        if (str_starts_with($action,'lunch')) {
            $lunch = officeBreakSummary($pdo,$attendance)['lunch'];
            $required = $action === 'lunch_in' ? 'not_taken' : 'on_break';
            if ($lunch['status'] !== $required || ($action === 'lunch_in' && $attendance['is_on_break'])) {
                throw new OfficeWorkflowError('BREAK_STATE_CHANGED','This action does not match your current lunch status.');
            }
        }
        if (officeQuery($pdo,"SELECT id FROM office_action_requests WHERE user_id=? AND action=? AND status='pending' AND DATE(requested_at)=CURRENT_DATE",[$userId,$action])->fetchColumn()) {
            throw new OfficeWorkflowError('REQUEST_PENDING','An equivalent request is already pending.');
        }
        officeQuery($pdo,'INSERT INTO office_action_requests (user_id,action,reason,latitude,longitude,requested_at) VALUES (?,?,?,?,?,?)',[$userId,$action,$reason,$site['latitude'],$site['longitude'],$now]);
        $id=(int)$pdo->lastInsertId();
        $label=ucwords(str_replace('_',' ',$action));
        officeNotify($pdo,officeRecipients($pdo),$action.'_request',"request:$id","$label Request","{$employee['full_name']} requested $label at $now. Reason: $reason");
        $data=['id'=>$id];
    } elseif (!$read && $operation === 'review') {
        if (!officeIsHr($employee)) throw new OfficeWorkflowError('FORBIDDEN','HR access required.',403);
        $id=filter_var($input['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $decision=$input['decision'] ?? '';
        $remarks=trim(is_string($input['remarks'] ?? null) ? $input['remarks'] : '');
        if (!$id || !in_array($decision,['approved','rejected'],true) || mb_strlen($remarks)>1000) throw new OfficeWorkflowError('INVALID_REVIEW','Select a valid decision and remarks.',422);
        $request=officeQuery($pdo,"SELECT * FROM office_action_requests WHERE id=? FOR UPDATE",[$id])->fetch(PDO::FETCH_ASSOC);
        if (!$request || $request['status'] !== 'pending') throw new OfficeWorkflowError('REQUEST_CLOSED','This request is unavailable or already reviewed.');
        if ((int)$request['user_id'] === $userId) throw new OfficeWorkflowError('SELF_REVIEW','Another HR reviewer must decide this request.',403);
        if ($decision === 'approved') {
            if (substr($request['requested_at'],0,10) !== date('Y-m-d')) throw new OfficeWorkflowError('STALE_REQUEST','Use attendance regularization for an earlier date.');
            $target=officeEmployee($pdo,(int)$request['user_id'],true);
            if (officeIsSales($target)) throw new OfficeWorkflowError('INVALID_ROLE','The employee is now assigned to Field Sales.');
            $open=officeOpenAttendance($pdo,(int)$target['id']);
            if ($request['action'] !== 'punch_in' && (!$open || $open['punch_in'] > $request['requested_at'])) throw new OfficeWorkflowError('ATTENDANCE_CHANGED','The attendance record changed after this request.');
            $occurred=$request['requested_at'];
            if ($request['action'] === 'punch_in' && officeQuery($pdo,
                'SELECT id FROM attendance WHERE user_id=? AND punch_in IS NOT NULL AND (punch_in>=? OR punch_out>=?) LIMIT 1',
                [$target['id'],$occurred,$occurred])->fetchColumn()) {
                throw new OfficeWorkflowError('ATTENDANCE_CHANGED','A later attendance record overlaps this request.');
            }
            if ($request['action'] === 'lunch_out') {
                $break=officeBreakSummary($pdo,$open)['lunch'];
                if (($break['started_at'] ?? $now) > $occurred) throw new OfficeWorkflowError('BREAK_STATE_CHANGED','The lunch break changed after this request.');
            }
            if ($request['action'] === 'punch_out' && $open['break_started_at'] && $open['break_started_at'] > $occurred) throw new OfficeWorkflowError('BREAK_STATE_CHANGED','The employee started a break after this request.');
            officeAction($pdo,$target,$request['action'],$request,$occurred);
        }
        officeQuery($pdo,'UPDATE office_action_requests SET status=?,reviewed_by=?,reviewed_at=?,remarks=? WHERE id=?',[$decision,$userId,$now,$remarks,$id]);
        officeNotify($pdo,[(int)$request['user_id']],'request_'.$decision,"review:$id",'Attendance Request '.ucfirst($decision),"Your request from {$request['requested_at']} was $decision by {$employee['full_name']} at $now. $remarks");
    } elseif (!$read && $operation === 'location') {
        if ($attendance && !officeIsSales($employee)) {
            $unavailable=($input['unavailable'] ?? false) === true;
            $site=$unavailable ? ['latitude'=>null,'longitude'=>null] : officeLocation($pdo,$employee,$input);
            $event=$unavailable ? 'location_unavailable' : ($site['outside'] ? 'outside' : 'returned');
            $last=officeQuery($pdo,'SELECT event FROM office_location_events WHERE attendance_id=? ORDER BY id DESC LIMIT 1',[$attendance['id']])->fetchColumn();
            $range=officeQuery($pdo,"SELECT event FROM office_location_events WHERE attendance_id=? AND event IN ('outside','returned') ORDER BY id DESC LIMIT 1",[$attendance['id']])->fetchColumn();
            if (($unavailable && $last !== $event) || (!$unavailable && ($event === 'outside' ? $range !== 'outside' : ($range === 'outside' || $last === 'location_unavailable')))) {
                officeQuery($pdo,'INSERT INTO office_location_events (attendance_id,user_id,employee_name,event,latitude,longitude,created_at) VALUES (?,?,?,?,?,?,?)',[$attendance['id'],$userId,$employee['full_name'],$event,$site['latitude'],$site['longitude'],$now]);
                $eventId=(int)$pdo->lastInsertId();
                if ($unavailable || $event==='outside' || $range==='outside') {
                    $body=match($event) {
                        'outside'=>'Please be in your office coordinate range.',
                        'returned'=>'Employee returned within office range.',
                        default=>OFFICE_LOCATION_REQUIRED,
                    };
                    $body.=" {$employee['full_name']} at $now." . ($unavailable ? '' : " GPS: {$site['latitude']}, {$site['longitude']}.");
                    officeNotify($pdo,array_merge([$userId],officeRecipients($pdo)),'office_'.$event,"location:$eventId",'Office Location',$body);
                }
            }
            $data=['outside'=>!$unavailable && $site['outside']];
        }
    } elseif (!$read && $operation === 'deactivate') {
        if (!officeIsHr($employee)) throw new OfficeWorkflowError('FORBIDDEN','HR access required.',403);
        $targetId=filter_var($input['employee_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $reason=trim(is_string($input['reason'] ?? null) ? $input['reason'] : '');
        if (!$targetId || $targetId === $userId || $reason === '' || mb_strlen($reason)>1000) throw new OfficeWorkflowError('INVALID_EMPLOYEE','Select another employee and enter a reason.',422);
        $target=officeEmployee($pdo,$targetId,true);
        if (officeIsHr($target) && $employee['role'] !== 'super_admin') throw new OfficeWorkflowError('FORBIDDEN','Only a super admin may deactivate an administrator.',403);
        officeQuery($pdo,"UPDATE users SET status='inactive',fcm_token=NULL,session_version=session_version+1 WHERE id=?",[$targetId]);
        officeQuery($pdo,'INSERT INTO employee_deactivation_audit (user_id,reviewed_by,reason,created_at) VALUES (?,?,?,?)',[$targetId,$userId,$reason,$now]);
    } else {
        throw new OfficeWorkflowError('UNKNOWN_OPERATION','Unknown office workflow operation.',404);
    }
    if (!$read) $pdo->commit();
    sendJsonResponse(['status'=>'success','message'=>'OK','data'=>$data],200);
} catch (OfficeWorkflowError $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    sendJsonResponse(['status'=>'error','error_code'=>$error->errorCode,'message'=>$error->getMessage()],$error->getCode());
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Office workflow: '.$error->getMessage());
    sendJsonResponse(['status'=>'error','message'=>'Unable to complete the office workflow.'],500);
}
