<?php
require_once __DIR__ . '/../config/admin_auth.php';
require_once __DIR__ . '/_layout.php';

try {
    require_once __DIR__ . '/../config/database.php';
    $tableCheck = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $tableCheck->execute(['faculty_course_assignments']);
    $assignmentTableReady = (int) $tableCheck->fetchColumn() === 1;
} catch (PDOException $e) {
    log_database_failure($e, 'Faculty course assignment schema check');
    http_response_code(503);
    exit('Faculty course assignments are temporarily unavailable.');
} catch (RuntimeException $e) {
    error_log('Faculty course assignment database initialization failed.');
    http_response_code(503);
    exit('Faculty course assignments are temporarily unavailable.');
}

$errors = [];
$flashMessage = $_SESSION['faculty_courses_flash'] ?? '';
unset($_SESSION['faculty_courses_flash']);
$faculty = [];
$courses = [];
$assignments = [];
$databaseError = false;

if ($assignmentTableReady && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!admin_verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Invalid request token.');
    }

    $actionInput = $_POST['action'] ?? '';
    $facultyInput = $_POST['faculty_user_id'] ?? '';
    $courseInput = $_POST['course_id'] ?? '';
    $action = is_string($actionInput) ? $actionInput : '';
    $facultyId = is_string($facultyInput) ? filter_var($facultyInput, FILTER_VALIDATE_INT) : false;
    $courseId = is_string($courseInput) ? filter_var($courseInput, FILTER_VALIDATE_INT) : false;

    if (
        !in_array($action, ['assign', 'remove'], true)
        || !is_int($facultyId) || $facultyId < 1
        || !is_int($courseId) || $courseId < 1
    ) {
        $errors[] = 'Choose a valid faculty member, course, and action.';
    } else {
        try {
            $facultyCheck = $conn->prepare(
                "SELECT id FROM users
                 WHERE id = ? AND role = 'faculty' AND is_active = 1"
            );
            $facultyCheck->execute([$facultyId]);
            $courseCheck = $conn->prepare('SELECT id FROM courses WHERE id = ?');
            $courseCheck->execute([$courseId]);

            if ($facultyCheck->fetchColumn() === false || $courseCheck->fetchColumn() === false) {
                $errors[] = 'The selected active faculty account or course was not found.';
            } elseif ($action === 'assign') {
                $assignmentCheck = $conn->prepare(
                    'SELECT 1 FROM faculty_course_assignments
                     WHERE faculty_user_id = ? AND course_id = ?'
                );
                $assignmentCheck->execute([$facultyId, $courseId]);
                if ($assignmentCheck->fetchColumn() === false) {
                    $insert = $conn->prepare(
                        'INSERT INTO faculty_course_assignments
                            (faculty_user_id, course_id, assigned_by)
                         VALUES (?, ?, ?)'
                    );
                    $insert->execute([$facultyId, $courseId, (int) $_SESSION['user_id']]);
                    $_SESSION['faculty_courses_flash'] = 'Course assignment saved.';
                } else {
                    $_SESSION['faculty_courses_flash'] = 'This faculty member is already assigned to that course.';
                }
                header('Location: faculty_courses.php');
                exit;
            } else {
                $timetableCheck = $conn->prepare(
                    'SELECT COUNT(*)
                     FROM information_schema.tables
                     WHERE table_schema = DATABASE() AND table_name = ?'
                );
                $timetableCheck->execute(['faculty_timetable']);
                if ((int) $timetableCheck->fetchColumn() === 1) {
                    $scheduleQuery = $conn->prepare(
                        'SELECT COUNT(*)
                         FROM faculty_timetable
                         WHERE faculty_user_id = ? AND course_id = ?'
                    );
                    $scheduleQuery->execute([$facultyId, $courseId]);
                    if ((int) $scheduleQuery->fetchColumn() > 0) {
                        $errors[] = 'Remove this faculty member’s timetable entries before removing the course assignment.';
                    }
                }
                if ($errors === []) {
                    $remove = $conn->prepare(
                        'DELETE FROM faculty_course_assignments
                         WHERE faculty_user_id = ? AND course_id = ?'
                    );
                    $remove->execute([$facultyId, $courseId]);
                    $_SESSION['faculty_courses_flash'] = 'Course assignment removed.';
                    header('Location: faculty_courses.php');
                    exit;
                }
            }
        } catch (PDOException $e) {
            log_database_failure($e, 'Faculty course assignment update');
            $databaseError = true;
        }
    }
} elseif (!$assignmentTableReady && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Method Not Allowed');
}

if ($assignmentTableReady) {
    try {
        $faculty = $conn->query(
            "SELECT id, username FROM users
             WHERE role = 'faculty' AND is_active = 1
             ORDER BY username"
        )->fetchAll(PDO::FETCH_ASSOC);
        $courses = $conn->query(
            'SELECT id, course_code, course_name FROM courses ORDER BY course_code'
        )->fetchAll(PDO::FETCH_ASSOC);
        $assignments = $conn->query(
            "SELECT a.faculty_user_id, a.course_id, a.assigned_at,
                    f.username, c.course_code, c.course_name
             FROM faculty_course_assignments a
             JOIN users f ON f.id = a.faculty_user_id AND f.role = 'faculty'
             JOIN courses c ON c.id = a.course_id
             ORDER BY f.username, c.course_code"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        log_database_failure($e, 'Faculty course assignment list');
        $databaseError = true;
    }
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method Not Allowed');
}

render_admin_page_start('Faculty Course Assignments', 'faculty_courses');
?>
<?php if ($flashMessage !== ''): ?>
    <div class="notice success" role="status"><?= admin_escape($flashMessage) ?></div>
<?php endif; ?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= admin_escape($error) ?></div>
<?php endforeach; ?>
<?php if (!$assignmentTableReady): ?>
    <div class="notice info" role="status">
        Faculty course assignments are unavailable until the student-portal migration is separately authorized and applied.
        No migration has been run.
    </div>
<?php elseif ($databaseError): ?>
    <div class="notice error" role="alert">Assignments could not be loaded or saved.</div>
<?php else: ?>
    <section class="panel">
        <h2>Assign a course</h2>
        <?php if ($faculty === []): ?>
            <p class="notice info">No active faculty accounts are available to assign.</p>
        <?php elseif ($courses === []): ?>
            <p class="notice info">No courses are available to assign.</p>
        <?php else: ?>
            <form method="post" action="faculty_courses.php" class="form-grid">
                <input type="hidden" name="csrf_token" value="<?= admin_escape(admin_csrf_token()) ?>">
                <input type="hidden" name="action" value="assign">
                <div class="form-field">
                    <label for="faculty_user_id">Faculty</label>
                    <select id="faculty_user_id" name="faculty_user_id" required>
                        <option value="">Choose faculty</option>
                        <?php foreach ($faculty as $member): ?>
                            <option value="<?= (int) $member['id'] ?>"><?= admin_escape($member['username']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-field">
                    <label for="course_id">Course</label>
                    <select id="course_id" name="course_id" required>
                        <option value="">Choose course</option>
                        <?php foreach ($courses as $course): ?>
                            <option value="<?= (int) $course['id'] ?>">
                                <?= admin_escape($course['course_code'] . ' - ' . $course['course_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-actions">
                    <button class="button" type="submit">Assign course</button>
                </div>
            </form>
        <?php endif; ?>
    </section>

    <section class="panel">
        <h2>Current assignments</h2>
        <?php if ($assignments === []): ?>
            <p class="muted">No faculty-course assignments exist. Faculty access is limited until assignments are created.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead><tr><th>Faculty</th><th>Course</th><th>Assigned</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach ($assignments as $assignment): ?>
                            <tr>
                                <td><?= admin_escape($assignment['username']) ?></td>
                                <td><?= admin_escape($assignment['course_code'] . ' - ' . $assignment['course_name']) ?></td>
                                <td><?= admin_escape($assignment['assigned_at']) ?></td>
                                <td>
                                    <form method="post" action="faculty_courses.php">
                                        <input type="hidden" name="csrf_token" value="<?= admin_escape(admin_csrf_token()) ?>">
                                        <input type="hidden" name="action" value="remove">
                                        <input type="hidden" name="faculty_user_id" value="<?= (int) $assignment['faculty_user_id'] ?>">
                                        <input type="hidden" name="course_id" value="<?= (int) $assignment['course_id'] ?>">
                                        <button class="button danger" type="submit">Remove</button>
                                    </form>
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
