<?php

if (!function_exists('ensureAttendanceBreakColumns')) {
    function ensureAttendanceBreakColumns(PDO $pdo): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        try {
            $colCheck = $pdo->query("SHOW COLUMNS FROM attendance LIKE 'is_on_break'");
            if (!$colCheck || !$colCheck->fetch()) {
                $pdo->exec("
                    ALTER TABLE attendance
                    ADD COLUMN is_on_break TINYINT(1) NOT NULL DEFAULT 0 AFTER status,
                    ADD COLUMN break_started_at DATETIME NULL DEFAULT NULL AFTER is_on_break,
                    ADD COLUMN total_break_seconds INT NOT NULL DEFAULT 0 AFTER break_started_at
                ");
            }
        } catch (Throwable $e) {
            error_log('ensureAttendanceBreakColumns notice: ' . $e->getMessage());
        }
    }
}

if (!function_exists('calculateAttendanceMetrics')) {
    function calculateAttendanceMetrics(array $attendance, int $nowTs, int $totalShiftSeconds = 32400): array
    {
        $inTs = !empty($attendance['punch_in']) ? strtotime($attendance['punch_in']) : $nowTs;
        $outTs = !empty($attendance['punch_out']) ? strtotime($attendance['punch_out']) : null;
        $isPunchedIn = ($outTs === null);

        $isOnBreak = $isPunchedIn && !empty($attendance['is_on_break']);
        $storedBreakSeconds = max(0, (int) ($attendance['total_break_seconds'] ?? 0));
        $breakStartedAt = !empty($attendance['break_started_at']) ? (string) $attendance['break_started_at'] : null;

        $activeBreakSeconds = 0;
        if ($isOnBreak && $breakStartedAt !== null) {
            $breakStartTs = strtotime($breakStartedAt);
            if ($breakStartTs !== false) {
                $activeBreakSeconds = max(0, $nowTs - $breakStartTs);
            }
        }

        $totalBreakSeconds = $storedBreakSeconds + $activeBreakSeconds;
        $rawSpanSeconds = $isPunchedIn ? max(0, $nowTs - $inTs) : max(0, $outTs - $inTs);
        $elapsedSeconds = max(0, $rawSpanSeconds - $totalBreakSeconds);

        $hours = (int) floor($elapsedSeconds / 3600);
        $mins = (int) floor(($elapsedSeconds % 3600) / 60);
        $hoursLogged = "{$hours}h " . str_pad((string) $mins, 2, '0', STR_PAD_LEFT) . 'm';

        $percentComplete = $totalShiftSeconds > 0
            ? min(100, (int) round(($elapsedSeconds / $totalShiftSeconds) * 100))
            : 0;
        $remainingSeconds = max(0, $totalShiftSeconds - $elapsedSeconds);
        $remHours = (int) floor($remainingSeconds / 3600);
        $remMins = (int) floor(($remainingSeconds % 3600) / 60);
        $remainingText = "{$remHours}h " . str_pad((string) $remMins, 2, '0', STR_PAD_LEFT) . 'm remaining';

        $statusLabel = 'Not Punched In';
        if ($isPunchedIn) {
            $statusLabel = $isOnBreak ? 'On Break (Paused)' : 'Punched In (Active)';
        }

        return [
            'is_punched_in' => $isPunchedIn,
            'is_on_break' => $isOnBreak,
            'break_started_at' => $breakStartedAt,
            'total_break_seconds' => $totalBreakSeconds,
            'status_label' => $statusLabel,
            'clock_in_time' => date('h:i A', $inTs),
            'clock_out_time' => $outTs ? date('h:i A', $outTs) : null,
            'seconds_elapsed' => $elapsedSeconds,
            'hours_logged' => $hoursLogged,
            'percent_complete' => $percentComplete,
            'remaining_seconds' => $remainingSeconds,
            'remaining_text' => $remainingText,
            'working_hours' => round($elapsedSeconds / 3600, 2),
        ];
    }
}
