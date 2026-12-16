<?php
require_once __DIR__ . '/../config/faculty_auth.php';
require_once __DIR__ . '/../config/attendance_audit.php';
require_once __DIR__ . '/_layout.php';

$errors = [];
$requests = [];
$databaseError = false;
$requestTableReady = false;
$auditReady = false;
$flashMessage = $_SESSION['faculty_request_flash'] ?? '';
unset($_SESSION['faculty_request_flash']);

try {
    require_once __DIR__ . '/../config/database.php';
    $accountQuery = $conn->prepare(
        "SELECT 1
         FROM users
         WHERE id = ? AND role = 'faculty' AND is_active = 1
         LIMIT 1"
    );
    $accountQuery->execute([(int) $_SESSION['user_id']]);
    if ($accountQuery->fetchColumn() === false) {
        http_response_code(403);
        exit('Faculty access is no longer active.');
    }

    $tableCheck = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $tableCheck->execute(['student_requests']);
    $requestTableReady = (int) $tableCheck->fetchColumn() === 1;

    $auditSchemaCheck = $conn->prepare(
        "SELECT
            (SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = ?) AS table_ready,
            (SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = ?
               AND column_name = ? AND column_type LIKE ?) AS reason_ready,
            (SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = ?
               AND column_name = ? AND column_type LIKE ?) AS faculty_actor_ready"
    );
    $auditSchemaCheck->execute([
        'attendance_audit',
        'attendance_audit',
        'change_reason',
        '%text%',
        'attendance_audit',
        'actor_role',
        "%'faculty'%",
    ]);
    $auditSchema = $auditSchemaCheck->fetch(PDO::FETCH_ASSOC);
    $auditReady = $auditSchema !== false
        && (int) $auditSchema['table_ready'] === 1
        && (int) $auditSchema['reason_ready'] === 1
        && (int) $auditSchema['faculty_actor_ready'] === 1;
} catch (PDOException $e) {
    log_database_failure($e, 'Faculty request schema check');
    http_response_code(503);
    exit('Correction requests are temporarily unavailable.');
} catch (RuntimeException $e) {
    error_log('Faculty request database initialization failed.');
    http_response_code(503);
    exit('Correction requests are temporarily unavailable.');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method Not Allowed');
}
if ($method === 'POST' && !portal_verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Invalid request token.');
}
if ($method === 'POST' && !$requestTableReady) {
    http_response_code(503);
    exit('Student requests are unavailable until the existing student-portal migration is applied.');
}

if ($method === 'POST') {
    $requestInput = $_POST['request_id'] ?? '';
    $decisionInput = $_POST['decision'] ?? '';
    $notesInput = $_POST['review_notes'] ?? '';
    $requestId = is_string($requestInput) ? filter_var($requestInput, FILTER_VALIDATE_INT) : false;
    $decision = is_string($decisionInput) ? $decisionInput : '';
    $reviewNotes = is_string($notesInput) ? trim($notesInput) : '';

    if (!is_int($requestId) || $requestId < 1) {
        $errors[] = 'Select a valid request.';
    }
    if (!in_array($decision, ['Approved', 'Rejected'], true)) {
        $errors[] = 'Choose Approved or Rejected.';
    }
    if (
        !is_string($notesInput)
        || strlen($reviewNotes) > 4000
        || preg_match('//u', $reviewNotes) !== 1
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $reviewNotes) === 1
    ) {
        $errors[] = 'Review notes must be valid text up to 4000 bytes.';
    }
    if ($decision === 'Approved' && !$auditReady) {
        $errors[] = 'Approving corrections requires the existing attendance audit schema.';
    }

    if ($errors === []) {
        try {
            $conn->beginTransaction();
            $requestQuery = $conn->prepare(
                "SELECT r.id, r.student_id, r.course_id, r.attendance_date,
                        r.requested_status, r.reason
                 FROM student_requests r
                 JOIN faculty_course_assignments a ON a.course_id = r.course_id
                 JOIN users u ON u.id = a.faculty_user_id
                 WHERE r.id = ?
                   AND r.request_type = 'attendance_correction'
                   AND r.status = 'Pending'
                   AND a.faculty_user_id = ?
                   AND u.role = 'faculty'
                   AND u.is_active = 1
                 FOR UPDATE"
            );
            $requestQuery->execute([$requestId, (int) $_SESSION['user_id']]);
            $request = $requestQuery->fetch(PDO::FETCH_ASSOC);

            if ($request === false) {
                $conn->rollBack();
                http_response_code(404);
                $errors[] = 'That pending correction request is not available to your account.';
            } elseif ($decision === 'Approved') {
                $enrollmentQuery = $conn->prepare(
                    'SELECT 1
                     FROM course_enrollments
                     WHERE student_id = ? AND course_id = ?
                     LIMIT 1
                     FOR UPDATE'
                );
                $enrollmentQuery->execute([
                    (int) $request['student_id'],
                    (int) $request['course_id'],
                ]);
                if ($enrollmentQuery->fetchColumn() === false) {
                    $conn->rollBack();
                    $errors[] = 'The student is no longer enrolled in this course.';
                } elseif (
                    $request['attendance_date'] === null
                    || !in_array($request['requested_status'], ['Present', 'Absent', 'Late', 'Excused'], true)
                ) {
                    $conn->rollBack();
                    $errors[] = 'The correction request is incomplete and cannot be approved.';
                } else {
                    $attendanceQuery = $conn->prepare(
                        'SELECT id, status
                         FROM attendance
                         WHERE student_id = ? AND course_id = ? AND attendance_date = ?
                         FOR UPDATE'
                    );
                    $attendanceQuery->execute([
                        (int) $request['student_id'],
                        (int) $request['course_id'],
                        $request['attendance_date'],
                    ]);
                    $attendance = $attendanceQuery->fetch(PDO::FETCH_ASSOC);
                    if ($attendance === false) {
                        $conn->rollBack();
                        $errors[] = 'The saved attendance record no longer exists.';
                    } else {
                        record_attendance_audit(
                            $conn,
                            (int) $attendance['id'],
                            (int) $request['student_id'],
                            (int) $request['course_id'],
                            (string) $request['attendance_date'],
                            (string) $attendance['status'],
                            (string) $request['requested_status'],
                            'correction',
                            (int) $_SESSION['user_id'],
                            'faculty',
                            (string) $request['reason']
                        );
                        $updateAttendance = $conn->prepare(
                            'UPDATE attendance
                             SET status = ?, marked_by = ?, marked_at = CURRENT_TIMESTAMP
                             WHERE id = ? AND student_id = ? AND course_id = ? AND attendance_date = ?'
                        );
                        $updateAttendance->execute([
                            $request['requested_status'],
                            (int) $_SESSION['user_id'],
                            (int) $attendance['id'],
                            (int) $request['student_id'],
                            (int) $request['course_id'],
                            $request['attendance_date'],
                        ]);
                    }
                }
            }

            if ($conn->inTransaction()) {
                $reviewQuery = $conn->prepare(
                    "UPDATE student_requests
                     SET status = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP,
                         review_notes = ?
                     WHERE id = ? AND status = 'Pending'"
                );
                $reviewQuery->execute([
                    $decision,
                    (int) $_SESSION['user_id'],
                    $reviewNotes === '' ? null : $reviewNotes,
                    $requestId,
                ]);
                if ($reviewQuery->rowCount() !== 1) {
                    $conn->rollBack();
                    $errors[] = 'The request was already reviewed. Reload the page and try again.';
                } else {
                    $conn->commit();
                    $_SESSION['faculty_request_flash'] = $decision === 'Approved'
                        ? 'Correction approved and attendance updated.'
                        : 'Correction request rejected.';
                    header('Location: requests.php');
                    exit;
                }
            }
        } catch (PDOException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            log_database_failure($e, 'Faculty request review');
            $errors[] = 'The correction request could not be reviewed.';
        }
    }
}

if ($requestTableReady) {
    try {
        $requestListQuery = $conn->prepare(
            "SELECT r.id, r.attendance_date, r.requested_status, r.reason,
                    r.status, r.reviewed_at, r.review_notes, r.created_at,
                    s.roll_number, s.first_name, s.last_name,
                    c.course_code, c.course_name
             FROM student_requests r
             JOIN faculty_course_assignments a ON a.course_id = r.course_id
             JOIN users u ON u.id = a.faculty_user_id
             JOIN students s ON s.id = r.student_id
             JOIN courses c ON c.id = r.course_id
             WHERE r.request_type = 'attendance_correction'
               AND a.faculty_user_id = ?
               AND u.role = 'faculty' AND u.is_active = 1
             ORDER BY r.status = 'Pending' DESC, r.created_at DESC, r.id DESC
             LIMIT 200"
        );
        $requestListQuery->execute([(int) $_SESSION['user_id']]);
        $requests = $requestListQuery->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        log_database_failure($e, 'Faculty request list');
        $databaseError = true;
    }
}

render_faculty_page_start('Correction Requests', 'requests');
?>
<?php if ($flashMessage !== ''): ?>
    <div class="notice success" role="status"><?= portal_escape($flashMessage) ?></div>
<?php endif; ?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= portal_escape($error) ?></div>
<?php endforeach; ?>
<?php if (!$requestTableReady): ?>
    <div class="notice info" role="status">Correction requests are unavailable until the student-portal migration is applied.</div>
<?php elseif ($databaseError): ?>
    <div class="notice error" role="alert">Correction requests could not be loaded.</div>
<?php elseif ($requests === []): ?>
    <section class="panel"><p class="muted">No correction requests are assigned to your courses.</p></section>
<?php else: ?>
    <section class="panel">
        <p class="muted">You can review attendance corrections only for courses assigned to your account.</p>
        <?php if (!$auditReady): ?>
            <p class="notice error" role="status">
                Approval is disabled because the attendance audit schema is incomplete. Rejection remains available.
            </p>
        <?php endif; ?>
        <div class="table-wrap">
            <table class="admin-table">
                <thead>
                    <tr><th>Student</th><th>Course/date</th><th>Requested status</th><th>Reason</th><th>Status</th><th>Review</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($requests as $request): ?>
                        <tr>
                            <td>
                                <?= portal_escape($request['first_name'] . ' ' . $request['last_name']) ?>
                                <br><span class="muted"><?= portal_escape($request['roll_number']) ?></span>
                            </td>
                            <td>
                                <?= portal_escape($request['course_code'] . ' - ' . $request['course_name']) ?>
                                <br><?= portal_escape($request['attendance_date']) ?>
                            </td>
                            <td><?= portal_escape($request['requested_status']) ?></td>
                            <td><?= nl2br(portal_escape($request['reason'])) ?></td>
                            <td>
                                <span class="request-status status-<?= strtolower(portal_escape($request['status'])) ?>">
                                    <?= portal_escape($request['status']) ?>
                                </span>
                                <?php if ($request['review_notes'] !== null && $request['review_notes'] !== ''): ?>
                                    <br><?= nl2br(portal_escape($request['review_notes'])) ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($request['status'] === 'Pending'): ?>
                                    <form method="post" action="requests.php" class="request-review-form">
                                        <input type="hidden" name="csrf_token" value="<?= portal_escape(portal_csrf_token()) ?>">
                                        <input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
                                        <label class="sr-only" for="review_notes_<?= (int) $request['id'] ?>">Review note</label>
                                        <textarea id="review_notes_<?= (int) $request['id'] ?>"
                                            name="review_notes" rows="2" maxlength="4000"
                                            placeholder="Optional review note"></textarea>
                                        <div class="form-actions">
                                            <button class="button" type="submit" name="decision" value="Approved"
                                                <?= !$auditReady ? 'disabled' : '' ?>>Approve</button>
                                            <button class="button danger" type="submit" name="decision" value="Rejected">Reject</button>
                                        </div>
                                    </form>
                                <?php else: ?>
                                    <?= portal_escape($request['reviewed_at'] ?? '') ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
<?php render_faculty_page_end(); ?>
