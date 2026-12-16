<?php

function record_attendance_audit(
    PDO $conn,
    ?int $attendanceId,
    int $studentId,
    int $courseId,
    string $attendanceDate,
    ?string $previousStatus,
    ?string $newStatus,
    string $actionType,
    int $actorUserId,
    string $actorRole,
    ?string $changeReason = null
): void {
    $validStatuses = ['Present', 'Absent', 'Late', 'Excused'];
    $validActions = ['created', 'status_changed', 'updated', 'correction', 'deleted'];

    if (
        ($previousStatus !== null && !in_array($previousStatus, $validStatuses, true))
        || ($newStatus !== null && !in_array($newStatus, $validStatuses, true))
        || !in_array($actionType, $validActions, true)
        || !in_array($actorRole, ['admin', 'faculty', 'coordinator'], true)
        || (
            in_array($actionType, ['status_changed', 'correction', 'updated'], true)
            && $changeReason === null
        )
        || ($changeReason !== null && (
            trim($changeReason) === ''
            || strlen($changeReason) > 4000
            || preg_match('//u', $changeReason) !== 1
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $changeReason) === 1
        ))
    ) {
        throw new InvalidArgumentException('Invalid attendance audit data.');
    }

    $auditQuery = $conn->prepare(
        'INSERT INTO attendance_audit
            (attendance_id, student_id, course_id, attendance_date,
             previous_status, new_status, action_type, change_reason,
             actor_user_id, actor_role)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $auditQuery->execute([
        $attendanceId,
        $studentId,
        $courseId,
        $attendanceDate,
        $previousStatus,
        $newStatus,
        $actionType,
        $changeReason,
        $actorUserId,
        $actorRole,
    ]);
}
