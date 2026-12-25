<?php
require_once __DIR__ . '/../config/compreface_service.php';

const ATTENDANCE_FACE_POLICY = 'subject_match_v1';

function attendanceSubject(array $user): ?string
{
    $subject = trim((string)($user['compreface_subject'] ?? ''));
    $image = trim((string)($user['compreface_image_id'] ?? ''));
    if (empty($user['face_registered']) || ($subject === '' && $image === '')) return null;
    if ($subject !== '' && $image !== '' && $subject !== $image) return null;
    $id = $subject !== '' ? $subject : $image;
    // Current service subjects are scoped to the employee who enrolled.
    if (preg_match('/^wp_(\d+)(?:_|$)/D', $id, $m) && (int)$m[1] !== (int)$user['id']) return null;
    return $id;
}

function assertAttendanceEnrollmentUnchanged(array $user, array $match): void
{
    if (attendanceSubject($user) !== $match['subject']) {
        throw new OfficeWorkflowError('FACE_CHANGED', 'Your face enrollment changed. Please retry.', 409);
    }
}

// Shared by both direct punches. Only the server's 1:1 result can authorize a punch.
function verifyAttendanceFace(PDO $pdo, array $config, array $user, array $input, string $purpose): array
{
    if (FACE_VERIFICATION_LOCKED) {
        throw new OfficeWorkflowError('FACE_VERIFICATION_LOCKED','Face verification is disabled. Please contact HR.',503);
    }
    $subject = attendanceSubject($user);
    if ($subject === null) {
        throw new OfficeWorkflowError('FACE_NOT_REGISTERED', 'Register your face in Face Management first.', 403);
    }
    $file = $_FILES['file'] ?? $_FILES['image'] ?? $_FILES['face_image'] ?? null;
    $temporary = null;
    try {
        if ($file && $file['error'] === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name'])) {
            $path = $file['tmp_name'];
        } else {
            $encoded = $input['face_image'] ?? $input['face_data'] ?? null;
            if (!is_string($encoded) || !$encoded || strlen($encoded) > 14000000) {
                throw new OfficeWorkflowError('FACE_IMAGE_REQUIRED', 'Capture a fresh face photo to record attendance.', 422);
            }
            $bytes = base64_decode(preg_replace('~^data:image/\w+;base64,~i', '', $encoded), true);
            if (!$bytes || !($temporary = tempnam(sys_get_temp_dir(), 'wp_face_')) ||
                file_put_contents($temporary, $bytes) !== strlen($bytes)) {
                throw new OfficeWorkflowError('FACE_IMAGE_REQUIRED', 'Capture a clear face photo and retry.', 422);
            }
            $path = $temporary;
        }
        if (filesize($path) > 10485760 || !@getimagesize($path)) {
            throw new OfficeWorkflowError('FACE_IMAGE_REQUIRED', 'Capture a clear face photo and retry.', 422);
        }
        $service = new CompreFaceService($config);
        $stored = json_decode((string)($user['face_data'] ?? ''), true);
        $template = $stored['node_template'] ?? null;
        $result = $service->verifyFace($path, (string)$subject, null, is_string($template) ? $template : null);
    } finally {
        if ($temporary) @unlink($temporary);
    }
    $matched = !empty($result['success']) && !empty($result['matched']);
    $score = (float)($result['similarity'] ?? 0);
    $code = $result['code'] ?? 'FACE_MISMATCH';
    $offline = in_array($code, ['SERVICE_UNAVAILABLE','SERVICE_NOT_CONFIGURED','RECOGNITION_ERROR'], true);
    $reason = $offline ? 'Face verification is unavailable. Please try again or contact HR.'
        : ($result['error'] ?? 'Face verification failed. Please try again.');
    officeQuery($pdo, 'INSERT INTO face_verification_logs
        (user_id,purpose,compreface_similarity,matched,status,failure_reason,ip_address,created_at)
        VALUES (?,?,?,?,?,?,?,NOW())',
        [$user['id'],$purpose,$score,(int)$matched,$matched?'success':'rejected',
         $matched?null:mb_substr($reason,0,255),$_SERVER['REMOTE_ADDR'] ?? null]);
    if (!$matched) {
        sendJsonResponse(['status'=>'error','error_code'=>$code,'message'=>$reason,
            'data'=>['face_matched'=>false,'similarity'=>$score,'threshold'=>$result['threshold'] ?? $service->getThreshold()]],
            $offline ? 503 : 403);
    }
    return ['subject'=>$subject, 'similarity'=>$score, 'threshold'=>$result['threshold']];
}
