<?php
require_once __DIR__ . '/../config/student_auth.php';
require_once __DIR__ . '/_layout.php';

$errors = [];
$flashMessage = $_SESSION['student_request_flash'] ?? '';
unset($_SESSION['student_request_flash']);
$courses = [];
$requests = [];
$requestTableReady = false;
$missingAttendanceReady = false;
$databaseError = false;

try {
    $tableCheck = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $tableCheck->execute(['student_requests']);
    $requestTableReady = (int) $tableCheck->fetchColumn() === 1;

    if ($requestTableReady) {
        $featureSchemaQuery = $conn->prepare(
            'SELECT c.column_type AS column_type,
                    (SELECT COUNT(*)
                     FROM information_schema.statistics i
                     WHERE i.table_schema = DATABASE()
                       AND i.table_name = ?
                       AND i.index_name = ?) AS duplicate_guard_ready
             FROM information_schema.columns c
             WHERE c.table_schema = DATABASE()
               AND c.table_name = ?
               AND c.column_name = ?'
        );
        $featureSchemaQuery->execute([
            'student_requests',
            'uq_student_requests_pending_duplicate',
            'student_requests',
            'request_type',
        ]);
        $featureSchema = $featureSchemaQuery->fetch(PDO::FETCH_ASSOC);
        $missingAttendanceReady = $featureSchema !== false
            && is_string($featureSchema['column_type'] ?? null)
            && str_contains($featureSchema['column_type'], "'missing_attendance'")
            && (int) ($featureSchema['duplicate_guard_ready'] ?? 0) > 0;
    }

    $courseQuery = $conn->prepare(
        'SELECT c.id, c.course_code, c.course_name
         FROM course_enrollments ce
         JOIN courses c ON c.id = ce.course_id
         WHERE ce.student_id = ?
         ORDER BY c.course_code'
    );
    $courseQuery->execute([(int) $student['id']]);
    $courses = $courseQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    log_database_failure($e, 'Student request form data');
    $databaseError = true;
}

$validDate = static function (mixed $value): bool {
    if (!is_string($value) || $value === '') {
        return false;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $dateErrors = DateTimeImmutable::getLastErrors();
    return $date !== false
        && $date->format('Y-m-d') === $value
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0));
};

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method Not Allowed');
}
if ($method === 'GET' && !$requestTableReady) {
    http_response_code(503);
}

if ($method === 'POST' && !student_verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Invalid request token.');
}

if ($method === 'POST' && !$requestTableReady) {
    http_response_code(503);
} elseif ($method === 'POST' && !$databaseError) {
    $typeInput = $_POST['request_type'] ?? '';
    $courseInput = $_POST['course_id'] ?? '';
    $dateInput = $_POST['attendance_date'] ?? '';
    $statusInput = $_POST['requested_status'] ?? '';
    $reasonInput = $_POST['reason'] ?? '';
    $requestType = is_string($typeInput) ? $typeInput : '';
    $courseValue = is_string($courseInput) ? $courseInput : '';
    $attendanceDate = is_string($dateInput) ? $dateInput : '';
    $requestedStatus = is_string($statusInput) ? $statusInput : '';
    $reason = is_string($reasonInput) ? trim($reasonInput) : '';
    $courseId = null;

    if (
        !is_string($typeInput)
        || !is_string($courseInput)
        || !is_string($dateInput)
        || !is_string($statusInput)
        || !is_string($reasonInput)
    ) {
        $errors[] = 'Request fields must contain valid text values.';
    }
    $validRequestTypes = ['attendance_correction', 'leave', 'academic'];
    if ($missingAttendanceReady) {
        $validRequestTypes[] = 'missing_attendance';
    } elseif ($requestType === 'missing_attendance') {
        $errors[] = 'Missing attendance requests are unavailable until migration 004 is separately authorized and applied.';
    }
    if (!in_array($requestType, $validRequestTypes, true)) {
        $errors[] = 'Choose a valid request type.';
    }
    if (
        strlen($reason) < 10
        || strlen($reason) > 4000
        || preg_match('//u', $reason) !== 1
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $reason) === 1
    ) {
        $errors[] = 'Reason must be valid text between 10 and 4000 bytes.';
    }

    if ($courseValue !== '') {
        $parsedCourseId = filter_var($courseValue, FILTER_VALIDATE_INT);
        if (!is_int($parsedCourseId) || $parsedCourseId < 1) {
            $errors[] = 'Choose a valid course.';
        } else {
            foreach ($courses as $course) {
                if ((int) $course['id'] === $parsedCourseId) {
                    $courseId = $parsedCourseId;
                    break;
                }
            }
            if ($courseId === null) {
                $errors[] = 'The selected course is not one of your enrollments.';
            }
        }
    }

    $savedDate = null;
    if ($attendanceDate !== '') {
        if (!$validDate($attendanceDate)) {
            $errors[] = 'Enter a valid attendance date.';
        } else {
            $savedDate = $attendanceDate;
        }
    }

    $savedStatus = null;
    if (in_array($requestType, ['attendance_correction', 'missing_attendance'], true)) {
        if ($courseId === null || $savedDate === null) {
            $errors[] = 'Attendance requests require an enrolled course and attendance date.';
        }
        if ($requestType === 'missing_attendance') {
            if (!in_array($requestedStatus, ['Present', 'Late'], true)) {
                $errors[] = 'Choose Present or Late for a missing-attendance request.';
            } else {
                $savedStatus = $requestedStatus;
            }
        } elseif (!in_array($requestedStatus, ['Present', 'Absent', 'Late', 'Excused'], true)) {
            $errors[] = 'Choose the status you are requesting.';
        } else {
            $savedStatus = $requestedStatus;
        }
    } elseif ($requestedStatus !== '') {
        $errors[] = 'A requested attendance status is only valid for an attendance request.';
    }

    if (
        in_array($requestType, ['attendance_correction', 'missing_attendance'], true)
        && $errors === []
    ) {
        try {
            $attendanceCheck = $conn->prepare(
                'SELECT id FROM attendance
                 WHERE student_id = ? AND course_id = ? AND attendance_date = ?
                 LIMIT 1'
            );
            $attendanceCheck->execute([(int) $student['id'], $courseId, $savedDate]);
            $attendanceExists = $attendanceCheck->fetchColumn() !== false;
            if ($requestType === 'attendance_correction' && !$attendanceExists) {
                $errors[] = 'No saved attendance exists for that course and date to correct.';
            } elseif ($requestType === 'missing_attendance' && $attendanceExists) {
                $errors[] = 'Attendance already exists for that course and date. Choose Correct Existing Attendance instead.';
            }
        } catch (PDOException $e) {
            log_database_failure($e, 'Student attendance correction request validation');
            $databaseError = true;
        }
    }

    if ($errors === [] && !$databaseError) {
        try {
            $pendingRequestCheck = $conn->prepare(
                "SELECT id
                 FROM student_requests
                 WHERE student_id = ? AND request_type = ?
                   AND course_id <=> ? AND attendance_date <=> ?
                   AND status = 'Pending'
                 LIMIT 1"
            );
            $pendingRequestCheck->execute([
                (int) $student['id'],
                $requestType,
                $courseId,
                $savedDate,
            ]);
            if ($pendingRequestCheck->fetchColumn() !== false) {
                $errors[] = 'You already have a pending request of this type for the selected course and date.';
            }
        } catch (PDOException $e) {
            log_database_failure($e, 'Student pending request duplicate check');
            $databaseError = true;
        }
    }

    if ($errors === [] && !$databaseError) {
        try {
            $insertRequest = $conn->prepare(
                'INSERT INTO student_requests
                    (student_id, request_type, course_id, attendance_date, requested_status, reason)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $insertRequest->execute([
                (int) $student['id'],
                $requestType,
                $courseId,
                $savedDate,
                $savedStatus,
                $reason,
            ]);
            $_SESSION['student_request_flash'] = 'Your request was submitted. Attendance has not been changed.';
            header('Location: requests.php');
            exit;
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                $errors[] = 'You already have a pending request of this type for the selected course and date.';
            } else {
                log_database_failure($e, 'Student request submission');
                $databaseError = true;
            }
        }
    }
}

if ($requestTableReady && !$databaseError) {
    try {
        $requestsQuery = $conn->prepare(
            'SELECT r.id, r.request_type, r.attendance_date, r.requested_status,
                    r.reason, r.status, r.reviewed_at, r.review_notes, r.created_at,
                    c.course_code, c.course_name
             FROM student_requests r
             LEFT JOIN courses c ON c.id = r.course_id
             WHERE r.student_id = ?
             ORDER BY r.created_at DESC, r.id DESC'
        );
        $requestsQuery->execute([(int) $student['id']]);
        $requests = $requestsQuery->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        log_database_failure($e, 'Student request history');
        $databaseError = true;
    }
}

render_student_page_start('My Requests', 'requests');
?>
<?php if ($flashMessage !== ''): ?>
    <div class="notice success" role="status"><?= student_escape($flashMessage) ?></div>
<?php endif; ?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= student_escape($error) ?></div>
<?php endforeach; ?>
<?php if (!$requestTableReady && !$databaseError): ?>
    <div class="notice info" role="status">
        Request features are unavailable until the student-portal migration is separately authorized and applied after a verified backup.
        No migration has been run.
    </div>
<?php elseif ($databaseError): ?>
    <div class="notice error" role="alert">
        Request information is temporarily unavailable.
    </div>
<?php endif; ?>
<?php if ($requestTableReady && !$missingAttendanceReady && !$databaseError): ?>
    <div class="notice info" role="status">
        Report Missing Attendance is unavailable until migration 004 is separately authorized and applied.
        No migration has been run.
    </div>
<?php endif; ?>

<?php if ($requestTableReady && !$databaseError): ?>
    <section class="panel">
        <h2>Submit a request</h2>
        <p class="muted">
            Requests are reviewed by authorized staff. Submitting a request never changes attendance.
        </p>
        <form method="post" action="requests.php">
            <input type="hidden" name="csrf_token" value="<?= student_escape(student_csrf_token()) ?>">
            <div class="form-grid">
                <div class="form-field">
                    <label for="request_type">Request type</label>
                    <select id="request_type" name="request_type" required>
                        <option value="">Choose request type</option>
                        <option value="attendance_correction">Correct Existing Attendance</option>
                        <?php if ($missingAttendanceReady): ?>
                            <option value="missing_attendance">Report Missing Attendance</option>
                        <?php endif; ?>
                        <option value="leave">Leave application</option>
                        <option value="academic">General academic request</option>
                    </select>
                </div>
                <div class="form-field">
                    <label for="course_id">Related course (required for attendance requests)</label>
                    <select id="course_id" name="course_id">
                        <option value="">No course</option>
                        <?php foreach ($courses as $course): ?>
                            <option value="<?= (int) $course['id'] ?>">
                                <?= student_escape($course['course_code'] . ' - ' . $course['course_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-field">
                    <label for="attendance_date">Attendance/leave date (required for attendance requests; optional otherwise)</label>
                    <input id="attendance_date" type="date" name="attendance_date">
                </div>
                <div class="form-field">
                    <label for="requested_status">Requested attendance status (correction: all statuses; missing attendance: Present or Late)</label>
                    <select id="requested_status" name="requested_status">
                        <option value="">Choose status</option>
                        <option value="Present">Present</option>
                        <option value="Absent">Absent</option>
                        <option value="Late">Late</option>
                        <option value="Excused">Excused</option>
                    </select>
                </div>
            </div>
            <div class="form-field top-gap">
                <label for="reason">Reason or description</label>
                <textarea id="reason" name="reason" rows="5" maxlength="4000" required></textarea>
            </div>
            <div class="form-actions">
                <button class="button" type="submit">Submit request</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <h2>My request history</h2>
        <?php if ($requests === []): ?>
            <p class="muted">You have not submitted any requests.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead>
                        <tr><th>Submitted</th><th>Type</th><th>Course/date</th><th>Details</th><th>Status</th><th>Review note</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($requests as $request): ?>
                            <tr>
                                <td><?= student_escape($request['created_at']) ?></td>
                                <td><?= student_escape(ucwords(str_replace('_', ' ', $request['request_type']))) ?></td>
                                <td>
                                    <?= student_escape($request['course_code'] === null
                                        ? '—'
                                        : $request['course_code'] . ' - ' . $request['course_name']) ?>
                                    <?= $request['attendance_date'] === null
                                        ? ''
                                        : '<br>' . student_escape($request['attendance_date']) ?>
                                </td>
                                <td>
                                    <?= student_escape($request['reason']) ?>
                                    <?= $request['requested_status'] === null
                                        ? ''
                                        : '<br>Requested status: ' . student_escape($request['requested_status']) ?>
                                </td>
                                <td><span class="request-status status-<?= strtolower(student_escape($request['status'])) ?>">
                                    <?= student_escape($request['status']) ?>
                                </span></td>
                                <td><?= student_escape($request['review_notes'] ?? '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php render_student_page_end(); ?>
