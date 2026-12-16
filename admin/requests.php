<?php
require_once __DIR__ . '/../config/admin_auth.php';
require_once __DIR__ . '/../config/attendance_audit.php';
require_once __DIR__ . '/_layout.php';

try {
    require_once __DIR__ . '/../config/database.php';
    $tableCheck = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $tableCheck->execute(['student_requests']);
    $requestTableReady = (int) $tableCheck->fetchColumn() === 1;
    $auditTableCheck = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $auditTableCheck->execute(['attendance_audit']);
    $auditTableReady = (int) $auditTableCheck->fetchColumn() === 1;
    if ($auditTableReady) {
        $reasonColumnCheck = $conn->prepare(
            'SELECT COUNT(*)
             FROM information_schema.columns
             WHERE table_schema = DATABASE()
               AND table_name = ? AND column_name = ?'
        );
        $reasonColumnCheck->execute(['attendance_audit', 'change_reason']);
        $auditTableReady = (int) $reasonColumnCheck->fetchColumn() === 1;
    }
} catch (PDOException $e) {
    log_database_failure($e, 'Student request schema check');
    http_response_code(503);
    exit('Student requests are temporarily unavailable.');
} catch (RuntimeException $e) {
    error_log('Student request database initialization failed.');
    http_response_code(503);
    exit('Student requests are temporarily unavailable.');
}

$errors = [];
$flashMessage = $_SESSION['staff_request_flash'] ?? '';
unset($_SESSION['staff_request_flash']);
$requests = [];
$databaseError = false;
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method Not Allowed');
}
if ($method === 'POST' && !admin_verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Invalid request token.');
}
if ($method === 'POST' && !$requestTableReady) {
    http_response_code(503);
    exit('The student-portal migration must be separately authorized and applied before reviewing requests.');
}

if ($method === 'POST') {
    $requestInput = $_POST['request_id'] ?? '';
    $decisionInput = $_POST['decision'] ?? '';
    $notesInput = $_POST['review_notes'] ?? '';
    $requestId = is_string($requestInput) ? filter_var($requestInput, FILTER_VALIDATE_INT) : false;
    $decision = is_string($decisionInput) ? $decisionInput : '';
    $reviewNotes = is_string($notesInput) ? trim($notesInput) : '';

    if (!is_int($requestId) || $requestId < 1) {
        $errors[] = 'Choose a valid request.';
    }
    if (!in_array($decision, ['Approved', 'Rejected'], true)) {
        $errors[] = 'Choose Approved or Rejected.';
    }
    if (!is_string($notesInput)) {
        $errors[] = 'Review notes must be text.';
    }
    if (strlen($reviewNotes) > 4000 || preg_match('//u', $reviewNotes) !== 1) {
        $errors[] = 'Review notes must be valid text up to 4000 bytes.';
    }

    $creatingMissingAttendance = false;
    if ($errors === []) {
        try {
            $conn->beginTransaction();
            $requestQuery = $conn->prepare(
                'SELECT id, student_id, request_type, course_id, attendance_date,
                        requested_status, reason, status
                 FROM student_requests
                 WHERE id = ?
                 FOR UPDATE'
            );
            $requestQuery->execute([$requestId]);
            $request = $requestQuery->fetch(PDO::FETCH_ASSOC);

            if ($request === false) {
                $conn->rollBack();
                http_response_code(404);
                exit('Request not found.');
            }
            if ($request['status'] !== 'Pending') {
                $conn->rollBack();
                $errors[] = 'This request has already been reviewed.';
            } else {
                if ($decision === 'Approved' && $request['request_type'] === 'attendance_correction') {
                    if (!$auditTableReady) {
                        $conn->rollBack();
                        $errors[] = 'Correction approval is disabled until the attendance audit schema is separately authorized and applied.';
                    } elseif (
                        $request['course_id'] === null
                        || $request['attendance_date'] === null
                        || $request['requested_status'] === null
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
                            $errors[] = 'The saved attendance record no longer exists; the request was not approved.';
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
                                'admin',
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

                if ($decision === 'Approved' && $request['request_type'] === 'missing_attendance') {
                    if (!$auditTableReady) {
                        $conn->rollBack();
                        $errors[] = 'Missing-attendance approval is disabled until the attendance audit schema is separately authorized and applied.';
                    } elseif (
                        $request['course_id'] === null
                        || $request['attendance_date'] === null
                        || !in_array($request['requested_status'], ['Present', 'Late'], true)
                    ) {
                        $conn->rollBack();
                        $errors[] = 'The missing-attendance request is incomplete and cannot be approved.';
                    } else {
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
                            $errors[] = 'The student is no longer enrolled in this course; the request was not approved.';
                        } else {
                            $attendanceQuery = $conn->prepare(
                                'SELECT id
                                 FROM attendance
                                 WHERE student_id = ? AND course_id = ? AND attendance_date = ?
                                 FOR UPDATE'
                            );
                            $attendanceQuery->execute([
                                (int) $request['student_id'],
                                (int) $request['course_id'],
                                $request['attendance_date'],
                            ]);
                            if ($attendanceQuery->fetchColumn() !== false) {
                                $conn->rollBack();
                                $errors[] = 'Attendance now exists for this course and date; the missing-attendance request was not approved.';
                            } else {
                                $creatingMissingAttendance = true;
                                $insertAttendance = $conn->prepare(
                                    'INSERT INTO attendance
                                        (student_id, course_id, attendance_date, status, marked_by)
                                     VALUES (?, ?, ?, ?, ?)'
                                );
                                $insertAttendance->execute([
                                    (int) $request['student_id'],
                                    (int) $request['course_id'],
                                    $request['attendance_date'],
                                    $request['requested_status'],
                                    (int) $_SESSION['user_id'],
                                ]);
                                record_attendance_audit(
                                    $conn,
                                    (int) $conn->lastInsertId(),
                                    (int) $request['student_id'],
                                    (int) $request['course_id'],
                                    (string) $request['attendance_date'],
                                    null,
                                    (string) $request['requested_status'],
                                    'created',
                                    (int) $_SESSION['user_id'],
                                    'admin',
                                    (string) $request['reason']
                                );
                            }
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
                    $conn->commit();
                    $_SESSION['staff_request_flash'] = $decision === 'Approved'
                        ? 'Request approved.'
                        : 'Request rejected.';
                    header('Location: requests.php');
                    exit;
                }
            }
        } catch (PDOException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            if ($creatingMissingAttendance && (int) ($e->errorInfo[1] ?? 0) === 1062) {
                $errors[] = 'Attendance now exists for this course and date; the missing-attendance request was not approved.';
            } else {
                log_database_failure($e, 'Student request review');
                $databaseError = true;
            }
        }
    }
}

if ($requestTableReady) {
    try {
        $requestListQuery = $conn->prepare(
            'SELECT r.id, r.student_id, r.request_type, r.course_id, r.attendance_date,
                    r.requested_status, r.reason, r.status, r.reviewed_at,
                    r.review_notes, r.created_at,
                    s.roll_number, s.first_name, s.last_name,
                    c.course_code, c.course_name
             FROM student_requests r
             JOIN students s ON s.id = r.student_id
             LEFT JOIN courses c ON c.id = r.course_id
             ORDER BY r.status = \'Pending\' DESC, r.created_at DESC, r.id DESC'
        );
        $requestListQuery->execute();
        $requests = $requestListQuery->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        log_database_failure($e, 'Student request list');
        $databaseError = true;
    }
}

render_admin_page_start('Student Requests', 'requests');
?>
<?php if ($flashMessage !== ''): ?>
    <div class="notice success" role="status"><?= admin_escape($flashMessage) ?></div>
<?php endif; ?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= admin_escape($error) ?></div>
<?php endforeach; ?>
<?php if (!$requestTableReady): ?>
    <div class="notice info" role="status">
        Student requests are unavailable until the student-portal migration is separately authorized and applied.
        No migration has been run.
    </div>
<?php elseif ($databaseError): ?>
    <div class="notice error" role="alert">Requests could not be loaded or reviewed.</div>
<?php else: ?>
    <section class="panel">
        <h2>Requests for all students</h2>
        <?php if ($requests === []): ?>
            <p class="muted">No requests are available.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>Student</th><th>Request</th><th>Course/date</th>
                            <th>Reason</th><th>Status</th><th>Review</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($requests as $request): ?>
                            <tr>
                                <td><?= admin_escape($request['first_name'] . ' ' . $request['last_name']) ?>
                                    <br><?= admin_escape($request['roll_number']) ?></td>
                                <td>
                                    <?= admin_escape(ucwords(str_replace('_', ' ', $request['request_type']))) ?>
                                    <?php if ($request['requested_status'] !== null): ?>
                                        <br>Requested: <?= admin_escape($request['requested_status']) ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= admin_escape($request['course_code'] === null
                                        ? '—'
                                        : $request['course_code'] . ' - ' . $request['course_name']) ?>
                                    <?= $request['attendance_date'] === null
                                        ? ''
                                        : '<br>' . admin_escape($request['attendance_date']) ?>
                                </td>
                                <td><?= nl2br(admin_escape($request['reason'])) ?></td>
                                <td>
                                    <span class="request-status status-<?= strtolower(admin_escape($request['status'])) ?>">
                                        <?= admin_escape($request['status']) ?>
                                    </span>
                                    <?php if ($request['review_notes'] !== null && $request['review_notes'] !== ''): ?>
                                        <br><?= nl2br(admin_escape($request['review_notes'])) ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($request['status'] === 'Pending'): ?>
                                        <form method="post" action="requests.php" class="request-review-form">
                                            <input type="hidden" name="csrf_token" value="<?= admin_escape(admin_csrf_token()) ?>">
                                            <input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
                                            <label class="sr-only" for="review_notes_<?= (int) $request['id'] ?>">Review note</label>
                                            <textarea id="review_notes_<?= (int) $request['id'] ?>"
                                                name="review_notes" rows="2" maxlength="4000"
                                                placeholder="Optional review note"></textarea>
                                            <div class="form-actions">
                                                <button class="button" type="submit" name="decision" value="Approved">Approve</button>
                                                <button class="button danger" type="submit" name="decision" value="Rejected">Reject</button>
                                            </div>
                                        </form>
                                    <?php else: ?>
                                        <?= admin_escape($request['reviewed_at'] ?? '') ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php render_admin_page_end(); ?>
