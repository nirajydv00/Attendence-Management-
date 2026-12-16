<?php
require_once __DIR__ . '/../config/portal_auth.php';
require_once __DIR__ . '/../config/attendance_audit.php';
require_once __DIR__ . '/_layout.php';

try {
    require_once __DIR__ . '/../config/database.php';
} catch (RuntimeException $e) {
    error_log('Attendance database initialization failed.');
    http_response_code(503);
    exit('Attendance records are temporarily unavailable.');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method Not Allowed');
}
if ($method === 'POST' && $_SESSION['role'] === 'coordinator') {
    http_response_code(403);
    exit('Coordinator accounts may only delete attendance records.');
}
if ($method === 'POST') {
    $actionInput = $_POST['action'] ?? 'save';
    if ($actionInput !== 'save') {
        if ($actionInput === 'delete') {
            http_response_code(403);
            exit('Use the protected attendance deletion endpoint.');
        }
        http_response_code(400);
        exit('Unsupported attendance action.');
    }
}
$auditTableReady = false;
$changeReasonReady = false;
$auditWriteReady = false;
try {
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
        $changeReasonReady = (int) $reasonColumnCheck->fetchColumn() === 1;
    }
    $auditWriteReady = $auditTableReady && $changeReasonReady;
} catch (PDOException $e) {
    log_database_failure($e, 'Attendance audit schema check');
    http_response_code(503);
    exit('Attendance audit availability could not be verified.');
}

$courseInput = $method === 'POST'
    ? ($_POST['course_id'] ?? '')
    : ($_GET['course_id'] ?? '');
$courseId = $courseInput === '' ? null : (
    is_string($courseInput) ? filter_var($courseInput, FILTER_VALIDATE_INT) : false
);
$dateInput = $method === 'POST'
    ? ($_POST['attendance_date'] ?? '')
    : ($_GET['date'] ?? date('Y-m-d'));
$attendanceDate = is_string($dateInput) ? $dateInput : '';
$errors = [];
$databaseError = false;
$roster = [];
$courses = [];
$submittedStatuses = [];
$statusCounts = array_fill_keys(['Present', 'Absent', 'Late', 'Excused'], 0);
$flashMessage = $_SESSION['attendance_flash'] ?? '';
unset($_SESSION['attendance_flash']);

$validDate = static function (string $date): bool {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $dateErrors = DateTimeImmutable::getLastErrors();

    return $parsed !== false
        && $parsed->format('Y-m-d') === $date
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0));
};

if ($courseInput !== '' && (!is_int($courseId) || $courseId < 1)) {
    $errors[] = 'Select a valid course.';
    $courseId = null;
}
if ($attendanceDate === '' || !$validDate($attendanceDate)) {
    $errors[] = 'Select a valid attendance date.';
}

try {
    $courseScope = portal_course_scope_clause($conn, 'c.id');
    $courseQuery = $conn->prepare(
        'SELECT c.id, c.course_code, c.course_name
         FROM courses c
         WHERE 1 = 1' . $courseScope['sql'] . '
         ORDER BY c.course_code'
    );
    $courseQuery->execute($courseScope['parameters']);
    $courses = $courseQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    log_database_failure($e, 'Attendance course list');
    http_response_code(503);
    exit('Course assignments are unavailable. The student-portal migration must be separately authorized and applied before faculty attendance access.');
}

if (
    $courseId !== null
    && $_SESSION['role'] === 'faculty'
    && !portal_course_is_authorized($conn, $courseId)
) {
    http_response_code(403);
    exit('You are not authorized to access this course.');
}

if ($method === 'POST') {
    if (!portal_verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Invalid request token.');
    }
    if (!$auditTableReady) {
        $errors[] = 'Attendance changes require the audit table from migration 003.';
    } elseif (!$changeReasonReady) {
        $errors[] = 'Attendance changes require migration 005 to add the change_reason column.';
    }
    if ($courseId !== null && !portal_course_is_authorized($conn, $courseId)) {
        http_response_code(403);
        exit('You are not authorized to manage attendance for this course.');
    }

    $rawStatuses = $_POST['statuses'] ?? null;
    $submittedStatuses = is_array($rawStatuses) ? $rawStatuses : [];

    if ($courseId === null) {
        $errors[] = 'Select a course before saving attendance.';
    }

    if ($errors === []) {
        try {
            $conn->beginTransaction();

            if ($_SESSION['role'] === 'faculty') {
                $selectedCourse = $conn->prepare(
                    "SELECT c.id
                     FROM courses c
                     JOIN faculty_course_assignments a ON a.course_id = c.id
                     JOIN users u ON u.id = a.faculty_user_id
                     WHERE c.id = ? AND a.faculty_user_id = ?
                       AND u.role = 'faculty' AND u.is_active = 1
                     FOR UPDATE"
                );
                $selectedCourse->execute([$courseId, (int) $_SESSION['user_id']]);
            } else {
                $selectedCourse = $conn->prepare('SELECT id FROM courses WHERE id = ? FOR UPDATE');
                $selectedCourse->execute([$courseId]);
            }
            if ($selectedCourse->fetchColumn() === false) {
                $errors[] = $_SESSION['role'] === 'faculty'
                    ? 'You are no longer authorized to manage this course.'
                    : 'The selected course no longer exists.';
            } else {
                $enrollmentQuery = $conn->prepare(
                    'SELECT student_id
                     FROM course_enrollments
                     WHERE course_id = ?
                     ORDER BY student_id
                     FOR UPDATE'
                );
                $enrollmentQuery->execute([$courseId]);
                $enrolledStudentIds = $enrollmentQuery->fetchAll(PDO::FETCH_COLUMN);

                if ($enrolledStudentIds === []) {
                    $errors[] = 'This course has no enrolled students.';
                } elseif (!is_array($rawStatuses)) {
                    $errors[] = 'Choose a status for every enrolled student.';
                } else {
                    foreach ($enrolledStudentIds as $studentId) {
                        $status = $rawStatuses[(string) $studentId] ?? null;
                        if (
                            !is_string($status)
                            || !in_array($status, ['Present', 'Absent', 'Late', 'Excused'], true)
                        ) {
                            $errors[] = 'Choose a valid status for every enrolled student.';
                            break;
                        }
                    }
                }

                if ($errors === []) {
                    $existingAttendanceQuery = $conn->prepare(
                        'SELECT id, status
                         FROM attendance
                         WHERE student_id = ? AND course_id = ? AND attendance_date = ?
                         FOR UPDATE'
                    );
                    $existingAttendanceByStudent = [];
                    $hasExistingStatusChange = false;
                    foreach ($enrolledStudentIds as $studentId) {
                        $studentId = (int) $studentId;
                        $existingAttendanceQuery->execute([$studentId, $courseId, $attendanceDate]);
                        $existingAttendance = $existingAttendanceQuery->fetch(PDO::FETCH_ASSOC);
                        $existingAttendanceByStudent[$studentId] = $existingAttendance === false
                            ? null
                            : $existingAttendance;
                        if (
                            $existingAttendance !== false
                            && $existingAttendance['status'] !== $rawStatuses[(string) $studentId]
                        ) {
                            $hasExistingStatusChange = true;
                        }
                    }

                    $reasonInput = $_POST['change_reason'] ?? '';
                    $changeReason = is_string($reasonInput) ? trim($reasonInput) : '';
                    if (
                        !is_string($reasonInput)
                        || strlen($changeReason) > 4000
                        || preg_match('//u', $changeReason) !== 1
                        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $changeReason) === 1
                    ) {
                        $errors[] = 'Enter a valid reason of no more than 4000 characters.';
                    } elseif ($hasExistingStatusChange && $changeReason === '') {
                        $errors[] = 'A reason is required when changing a saved attendance status.';
                    }

                    $insertAttendance = $conn->prepare(
                        'INSERT INTO attendance
                            (student_id, course_id, attendance_date, status, marked_by)
                         VALUES (?, ?, ?, ?, ?)'
                    );
                    $updateAttendance = $conn->prepare(
                        'UPDATE attendance
                         SET status = ?, marked_by = ?, marked_at = CURRENT_TIMESTAMP
                         WHERE id = ?'
                    );

                    if ($errors === []) {
                        foreach ($enrolledStudentIds as $studentId) {
                            $status = $rawStatuses[(string) $studentId];
                            $studentId = (int) $studentId;
                            $existingAttendance = $existingAttendanceByStudent[$studentId];

                            if ($existingAttendance === null) {
                                $insertAttendance->execute([
                                    $studentId,
                                    $courseId,
                                    $attendanceDate,
                                    $status,
                                    (int) $_SESSION['user_id'],
                                ]);
                                $attendanceId = (int) $conn->lastInsertId();
                                record_attendance_audit(
                                    $conn,
                                    $attendanceId > 0 ? $attendanceId : null,
                                    $studentId,
                                    $courseId,
                                    $attendanceDate,
                                    null,
                                    $status,
                                    'created',
                                    (int) $_SESSION['user_id'],
                                    (string) $_SESSION['role']
                                );
                                continue;
                            }

                            $previousStatus = (string) $existingAttendance['status'];
                            if ($previousStatus === $status) {
                                continue;
                            }
                            $updateAttendance->execute([
                                $status,
                                (int) $_SESSION['user_id'],
                                (int) $existingAttendance['id'],
                            ]);
                            record_attendance_audit(
                                $conn,
                                (int) $existingAttendance['id'],
                                $studentId,
                                $courseId,
                                $attendanceDate,
                                $previousStatus,
                                $status,
                                'status_changed',
                                (int) $_SESSION['user_id'],
                                (string) $_SESSION['role'],
                                $changeReason
                            );
                        }

                        $conn->commit();
                        $_SESSION['attendance_flash'] = 'Attendance saved for all enrolled students.';
                        header('Location: attendance.php?course_id=' . $courseId . '&date=' . rawurlencode($attendanceDate));
                        exit;
                    }
                }
            }

            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
        } catch (PDOException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            log_database_failure($e, 'Attendance save');
            if ($e->getCode() === '23000') {
                $errors[] = 'Attendance could not be saved because a related record changed. Reload and try again.';
            } else {
                $databaseError = true;
            }
        }
    }
}

if ($courseId !== null && $validDate($attendanceDate)) {
    try {
        $rosterQuery = $conn->prepare(
            'SELECT s.id, s.roll_number, s.first_name, s.last_name,
                    a.id AS attendance_id, a.status
             FROM course_enrollments ce
             JOIN students s ON s.id = ce.student_id
             LEFT JOIN attendance a
               ON a.student_id = ce.student_id
              AND a.course_id = ce.course_id
              AND a.attendance_date = ?
             WHERE ce.course_id = ?
             ORDER BY s.last_name, s.first_name, s.roll_number'
        );
        $rosterQuery->execute([$attendanceDate, $courseId]);
        $roster = $rosterQuery->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        log_database_failure($e, 'Attendance roster query');
        $databaseError = true;
    }
}

$selectedCourseName = 'All courses';
foreach ($courses as $course) {
    if ($courseId === (int) $course['id']) {
        $selectedCourseName = $course['course_code'] . ' - ' . $course['course_name'];
        break;
    }
}

if ($validDate($attendanceDate)) {
    try {
        $summaryScope = portal_course_scope_clause($conn, 'course_id');
        $summaryCourseClause = $courseId === null ? '' : ' AND course_id = ?';
        $summaryQuery = $conn->prepare(
            'SELECT status, COUNT(*) AS status_count
             FROM attendance
             WHERE attendance_date = ?' . $summaryCourseClause . $summaryScope['sql'] . '
             GROUP BY status'
        );
        $summaryParameters = [$attendanceDate];
        if ($courseId !== null) {
            $summaryParameters[] = $courseId;
        }
        $summaryParameters = array_merge($summaryParameters, $summaryScope['parameters']);
        $summaryQuery->execute($summaryParameters);
        foreach ($summaryQuery->fetchAll(PDO::FETCH_ASSOC) as $summaryRow) {
            if (array_key_exists($summaryRow['status'], $statusCounts)) {
                $statusCounts[$summaryRow['status']] = (int) $summaryRow['status_count'];
            }
        }
    } catch (PDOException $e) {
        log_database_failure($e, 'Attendance status summary');
        $databaseError = true;
    }
}

render_admin_page_start('Attendance', 'attendance');
?>
<?php if ($flashMessage !== ''): ?>
    <div class="notice success" role="status"><?= portal_escape($flashMessage) ?></div>
<?php endif; ?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= portal_escape($error) ?></div>
<?php endforeach; ?>
<?php if ($databaseError): ?>
    <div class="notice error" role="alert">Attendance could not be loaded or saved. Please try again later.</div>
<?php endif; ?>
<?php if (!$auditTableReady): ?>
    <div class="notice info" role="status">
        Attendance marking, editing, and deletion are unavailable because the attendance_audit table from migration 003 was not found.
    </div>
<?php elseif (!$changeReasonReady): ?>
    <div class="notice info" role="status">
        Migration 003 is installed. Attendance marking, editing, and deletion remain disabled until migration 005 adds the change_reason column.
    </div>
<?php endif; ?>

<section class="panel">
    <div class="panel-heading">
        <div>
            <p class="eyebrow">Daily register</p>
            <h2>Attendance summary</h2>
            <p class="muted"><?= portal_escape($attendanceDate) ?> <span class="dot-separator">•</span> <?= portal_escape($selectedCourseName) ?></p>
        </div>
        <form class="course-filter" method="get" action="attendance.php">
            <label class="sr-only" for="attendance_course">Course</label>
            <select id="attendance_course" name="course_id" aria-label="Select course">
                <option value=""><?= $_SESSION['role'] === 'faculty' ? 'All assigned courses' : 'All courses' ?></option>
                <?php foreach ($courses as $course): ?>
                    <option value="<?= (int) $course['id'] ?>" <?= $courseId === (int) $course['id'] ? 'selected' : '' ?>>
                        <?= portal_escape($course['course_code'] . ' - ' . $course['course_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <label class="sr-only" for="attendance_date">Attendance date</label>
            <input id="attendance_date" type="date" name="date" value="<?= portal_escape($attendanceDate) ?>" required>
            <button type="submit" class="button">Load roster</button>
        </form>
    </div>
    <div class="status-cards compact-status-cards">
        <?php foreach ([
            'Present' => 'present',
            'Absent' => 'absent',
            'Late' => 'late',
            'Excused' => 'excused',
        ] as $status => $tone): ?>
            <article class="status-card status-<?= $tone ?>">
                <span class="status-label"><?= $status ?></span>
                <strong><?= $databaseError ? '—' : number_format($statusCounts[$status]) ?></strong>
                <span class="status-caption">records</span>
            </article>
        <?php endforeach; ?>
    </div>
</section>

<?php if ($courseId !== null && $validDate($attendanceDate) && !$databaseError): ?>
    <section class="panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">Enrolled students</p>
                <h2>Attendance roster</h2>
                <p class="muted">Choose a status for each student. Existing records will be corrected in place.</p>
            </div>
            <span class="date-pill"><?= portal_escape($attendanceDate) ?></span>
        </div>
        <?php if ($roster === []): ?>
            <div class="notice info top-gap">
                No enrolled students are available for this course. Attendance uses the existing course enrollment records.
            </div>
        <?php else: ?>
            <?php if ($_SESSION['role'] !== 'coordinator'): ?>
            <form method="post" action="attendance.php">
                <input type="hidden" name="csrf_token" value="<?= portal_escape(portal_csrf_token()) ?>">
                <input type="hidden" name="course_id" value="<?= $courseId ?>">
                <input type="hidden" name="attendance_date" value="<?= portal_escape($attendanceDate) ?>">
            <?php endif; ?>
            <div class="form-actions no-print">
                <?php if ($_SESSION['role'] !== 'coordinator'): ?>
                    <span class="muted">Set all students to:</span>
                    <?php foreach (['Present', 'Absent', 'Late', 'Excused'] as $bulkStatus): ?>
                        <button class="button secondary" type="button"
                            data-bulk-status="<?= $bulkStatus ?>"
                            <?= !$auditWriteReady ? 'disabled' : '' ?>><?= $bulkStatus ?></button>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
                <div class="table-tools">
                    <label class="sr-only" for="attendance-student-search">Search students in this roster</label>
                    <input
                        id="attendance-student-search"
                        type="search"
                        placeholder="Search by student name or roll number"
                        data-table-search="#attendance-roster"
                        aria-controls="attendance-roster"
                        aria-describedby="attendance-search-count"
                    >
                    <span id="attendance-search-count" class="muted" aria-live="polite">
                        <?= count($roster) ?> students
                    </span>
                </div>
                <div class="table-wrap">
                    <table class="admin-table" id="attendance-roster">
                        <thead>
                            <tr>
                                <th>USN</th><th>Student</th><th>Saved status</th>
                                <?php if ($_SESSION['role'] !== 'coordinator'): ?><th>Mark / correct status</th><?php endif; ?>
                                <?php if (in_array($_SESSION['role'], ['admin', 'coordinator'], true)): ?><th>Actions</th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($roster as $student): ?>
                                <?php
                                $studentKey = (string) $student['id'];
                                $selectedStatus = $student['status'];
                                if (isset($submittedStatuses[$studentKey]) && is_string($submittedStatuses[$studentKey])) {
                                    $selectedStatus = $submittedStatuses[$studentKey];
                                }
                                ?>
                                <tr
                                    data-search-row
                                    data-search-text="<?= portal_escape($student['roll_number'] . ' ' . $student['first_name'] . ' ' . $student['last_name']) ?>"
                                >
                                    <td><?= portal_escape($student['roll_number']) ?></td>
                                    <td><?= portal_escape($student['first_name'] . ' ' . $student['last_name']) ?></td>
                                    <td>
                                        <?php if ($student['status'] === null): ?>
                                            <span class="status-badge status-unmarked">Not marked</span>
                                        <?php else: ?>
                                            <span class="status-badge status-<?= strtolower(portal_escape($student['status'])) ?>">
                                                <?= portal_escape($student['status']) ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <?php if ($_SESSION['role'] !== 'coordinator'): ?>
                                        <td>
                                            <select class="status-select"
                                                data-saved-status="<?= portal_escape($student['status'] ?? '') ?>"
                                                name="statuses[<?= (int) $student['id'] ?>]" required
                                                <?= !$auditWriteReady ? 'disabled' : '' ?>>
                                                <option value="">Choose status</option>
                                                <?php foreach (['Present', 'Absent', 'Late', 'Excused'] as $status): ?>
                                                    <option value="<?= $status ?>"
                                                        <?= $selectedStatus === $status ? 'selected' : '' ?>>
                                                        <?= $status ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                    <?php endif; ?>
                                    <?php if (in_array($_SESSION['role'], ['admin', 'coordinator'], true)): ?>
                                        <td>
                                            <?php if ($student['attendance_id'] !== null && $auditWriteReady): ?>
                                                <button class="button danger" type="submit"
                                                    form="delete_attendance_<?= (int) $student['attendance_id'] ?>">
                                                    Delete
                                                </button>
                                            <?php else: ?>
                                                <span class="muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($_SESSION['role'] !== 'coordinator'): ?>
                    <div class="form-field top-gap">
                        <label for="change_reason">Reason for any correction</label>
                        <textarea id="change_reason" name="change_reason" rows="3" maxlength="4000"
                            aria-describedby="change_reason_help"
                            <?= !$auditWriteReady ? 'disabled' : '' ?>></textarea>
                        <span id="change_reason_help" class="help">A reason is required only when changing a saved status.</span>
                    </div>
                    <div class="form-actions">
                        <button class="button" type="submit" <?= !$auditWriteReady ? 'disabled' : '' ?>>Save attendance</button>
                    </div>
                    </form>
                <?php endif; ?>
            <?php if (in_array($_SESSION['role'], ['admin', 'coordinator'], true) && $auditWriteReady): ?>
                <?php foreach ($roster as $student): ?>
                    <?php if ($student['attendance_id'] !== null): ?>
                        <form id="delete_attendance_<?= (int) $student['attendance_id'] ?>"
                            method="post" action="attendance_delete.php"
                            onsubmit="return confirm('Delete this attendance record? This action will be recorded in audit history.');"
                            hidden>
                            <input type="hidden" name="csrf_token" value="<?= portal_escape(portal_csrf_token()) ?>">
                            <input type="hidden" name="attendance_id" value="<?= (int) $student['attendance_id'] ?>">
                        </form>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php endif; ?>
    </section>
<?php endif; ?>
<script>
document.querySelectorAll('[data-bulk-status]').forEach((button) => {
    button.addEventListener('click', () => {
        document.querySelectorAll('.status-select').forEach((select) => {
            select.value = button.dataset.bulkStatus;
            select.dispatchEvent(new Event('change'));
        });
    });
});

const reasonField = document.getElementById('change_reason');
if (reasonField) {
    const updateReasonRequirement = () => {
        reasonField.required = Array.from(document.querySelectorAll('.status-select')).some((select) =>
            select.dataset.savedStatus !== '' && select.value !== select.dataset.savedStatus
        );
    };
    document.querySelectorAll('.status-select').forEach((select) =>
        select.addEventListener('change', updateReasonRequirement)
    );
    updateReasonRequirement();
}
</script>
<?php render_admin_page_end(); ?>
