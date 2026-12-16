<?php
require_once __DIR__ . '/../config/portal_auth.php';
require_once __DIR__ . '/../config/attendance_audit.php';

if (!in_array($_SESSION['role'], ['admin', 'coordinator'], true)) {
    http_response_code(403);
    exit('Only administrators or coordinators may delete attendance records.');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method Not Allowed');
}
if (!portal_verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Invalid request token.');
}

$attendanceInput = $_POST['attendance_id'] ?? '';
$attendanceId = is_string($attendanceInput)
    ? filter_var($attendanceInput, FILTER_VALIDATE_INT)
    : false;
if (!is_int($attendanceId) || $attendanceId < 1) {
    http_response_code(400);
    exit('Invalid attendance record.');
}

try {
    require_once __DIR__ . '/../config/database.php';
    $activeQuery = $conn->prepare(
        'SELECT id FROM users WHERE id = ? AND role = ? AND is_active = 1'
    );
    $activeQuery->execute([(int) $_SESSION['user_id'], (string) $_SESSION['role']]);
    if ($activeQuery->fetchColumn() === false) {
        http_response_code(403);
        exit('Account is inactive.');
    }
    $conn->beginTransaction();

    $attendanceQuery = $conn->prepare(
        'SELECT id, student_id, course_id, attendance_date, status
         FROM attendance
         WHERE id = ?
         FOR UPDATE'
    );
    $attendanceQuery->execute([$attendanceId]);
    $attendance = $attendanceQuery->fetch(PDO::FETCH_ASSOC);
    if ($attendance === false) {
        $conn->rollBack();
        http_response_code(404);
        exit('Attendance record not found.');
    }

    record_attendance_audit(
        $conn,
        (int) $attendance['id'],
        (int) $attendance['student_id'],
        (int) $attendance['course_id'],
        (string) $attendance['attendance_date'],
        (string) $attendance['status'],
        null,
        'deleted',
        (int) $_SESSION['user_id'],
        (string) $_SESSION['role']
    );

    $deleteQuery = $conn->prepare(
        'DELETE FROM attendance
         WHERE id = ? AND student_id = ? AND course_id = ? AND attendance_date = ?'
    );
    $deleteQuery->execute([
        (int) $attendance['id'],
        (int) $attendance['student_id'],
        (int) $attendance['course_id'],
        (string) $attendance['attendance_date'],
    ]);
    if ($deleteQuery->rowCount() !== 1) {
        $conn->rollBack();
        http_response_code(409);
        exit('Attendance record changed before it could be deleted.');
    }

    $conn->commit();
    header(
        'Location: attendance.php?course_id=' . (int) $attendance['course_id']
        . '&date=' . rawurlencode((string) $attendance['attendance_date'])
    );
    exit;
} catch (PDOException $e) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }
    log_database_failure($e, 'Attendance deletion and audit');
    http_response_code(503);
    exit('Attendance could not be deleted. No change was committed.');
} catch (RuntimeException $e) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }
    error_log('Attendance deletion initialization failed.');
    http_response_code(503);
    exit('Attendance could not be deleted. No change was committed.');
}
