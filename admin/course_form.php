<?php
require_once __DIR__ . '/../config/admin_auth.php';
require_once __DIR__ . '/_layout.php';

try {
    require_once __DIR__ . '/../config/database.php';
} catch (RuntimeException $e) {
    error_log('Course form database initialization failed.');
    http_response_code(503);
    exit('Course details are temporarily unavailable.');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method Not Allowed');
}

$idInput = $method === 'POST' ? ($_POST['id'] ?? '') : ($_GET['id'] ?? '');
if (!is_string($idInput) || ($idInput !== '' && filter_var($idInput, FILTER_VALIDATE_INT) === false)) {
    http_response_code(400);
    exit('Invalid course identifier.');
}

$courseId = $idInput === '' ? null : (int) $idInput;
if ($courseId !== null && $courseId < 1) {
    http_response_code(400);
    exit('Invalid course identifier.');
}

$assignmentTableReady = false;
$hasTimetableTable = false;
$hasActiveColumn = false;
$hasFullNameColumn = false;
try {
    $tableCheck = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $tableCheck->execute(['faculty_course_assignments']);
    $assignmentTableReady = (int) $tableCheck->fetchColumn() === 1;
    $tableCheck->execute(['faculty_timetable']);
    $hasTimetableTable = (int) $tableCheck->fetchColumn() === 1;

    $columnQuery = $conn->prepare(
        'SELECT column_name
         FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = ? AND column_name IN (?, ?)'
    );
    $columnQuery->execute(['users', 'is_active', 'full_name']);
    $userColumns = $columnQuery->fetchAll(PDO::FETCH_COLUMN);
    $hasActiveColumn = in_array('is_active', $userColumns, true);
    $hasFullNameColumn = in_array('full_name', $userColumns, true);
} catch (PDOException $e) {
    log_database_failure($e, 'Course instructor schema check');
    http_response_code(503);
    exit('Course instructor options are temporarily unavailable.');
}

$assignmentFeatureReady = $assignmentTableReady && $hasActiveColumn;
$values = ['course_code' => '', 'course_name' => ''];
$legacyInstructor = null;
$faculty = [];
$currentAssignments = [];
$facultySelection = '';
$errors = [];
$databaseError = false;

if ($assignmentFeatureReady) {
    try {
        $nameSelection = $hasFullNameColumn ? 'full_name' : 'NULL AS full_name';
        $facultyQuery = $conn->query(
            "SELECT id, username, $nameSelection
             FROM users
             WHERE role = 'faculty' AND is_active = 1
             ORDER BY username"
        );
        $faculty = $facultyQuery->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        log_database_failure($e, 'Course instructor options');
        http_response_code(503);
        exit('Course instructor options are temporarily unavailable.');
    }
}

if ($courseId !== null) {
    try {
        $query = $conn->prepare(
            'SELECT course_code, course_name, instructor FROM courses WHERE id = ?'
        );
        $query->execute([$courseId]);
        $course = $query->fetch(PDO::FETCH_ASSOC);
        if ($course === false) {
            http_response_code(404);
            exit('Course not found.');
        }
        $legacyInstructor = $course['instructor'];
        if ($method === 'GET') {
            $values['course_code'] = (string) $course['course_code'];
            $values['course_name'] = (string) $course['course_name'];
        }

        if ($assignmentFeatureReady) {
            $nameSelection = $hasFullNameColumn ? 'u.full_name' : 'NULL AS full_name';
            $assignmentQuery = $conn->prepare(
                "SELECT a.faculty_user_id, u.username, $nameSelection,
                        u.role, u.is_active
                 FROM faculty_course_assignments a
                 LEFT JOIN users u ON u.id = a.faculty_user_id
                 WHERE a.course_id = ?
                 ORDER BY a.faculty_user_id"
            );
            $assignmentQuery->execute([$courseId]);
            $currentAssignments = $assignmentQuery->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (PDOException $e) {
        log_database_failure($e, 'Course edit form query');
        http_response_code(503);
        exit('Course details are temporarily unavailable.');
    }
}

if ($method === 'POST') {
    if (!admin_verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Invalid request token.');
    }

    foreach (array_keys($values) as $field) {
        $input = $_POST[$field] ?? '';
        $values[$field] = is_string($input) ? trim($input) : '';
    }
    $facultySelectionInput = $_POST['faculty_user_id'] ?? null;
    if ($courseId !== null && $assignmentFeatureReady) {
        if (!is_string($facultySelectionInput)) {
            $errors[] = 'Choose an instructor or select no instructor.';
        } else {
            $facultySelection = $facultySelectionInput;
            if (
                $facultySelection !== ''
                && $facultySelection !== '__keep__'
                && filter_var($facultySelection, FILTER_VALIDATE_INT) === false
            ) {
                $errors[] = 'Choose a valid active faculty member.';
            } elseif (
                $facultySelection !== ''
                && $facultySelection !== '__keep__'
                && (int) $facultySelection < 1
            ) {
                $errors[] = 'Choose a valid active faculty member.';
            }
        }
    }

    if (!is_string($_POST['course_code'] ?? null) || !admin_valid_text($values['course_code'], 30, true)) {
        $errors[] = 'Course code is required and must be valid text up to 30 characters.';
    }
    if (!is_string($_POST['course_name'] ?? null) || !admin_valid_text($values['course_name'], 120, true)) {
        $errors[] = 'Course name is required and must be valid text up to 120 characters.';
    }

    if ($errors === []) {
        try {
            $duplicate = $conn->prepare(
                'SELECT id FROM courses WHERE course_code = ? AND (? IS NULL OR id <> ?) LIMIT 1'
            );
            $duplicate->execute([$values['course_code'], $courseId, $courseId]);

            if ($duplicate->fetchColumn() !== false) {
                $errors[] = 'A course with this code already exists.';
            } elseif ($courseId === null) {
                $insert = $conn->prepare(
                    'INSERT INTO courses (course_code, course_name) VALUES (?, ?)'
                );
                $insert->execute([$values['course_code'], $values['course_name']]);
                $_SESSION['course_flash'] = 'Course created.';
                header('Location: courses.php');
                exit;
            } else {
                $conn->beginTransaction();
                $courseExists = $conn->prepare('SELECT id FROM courses WHERE id = ? FOR UPDATE');
                $courseExists->execute([$courseId]);
                if ($courseExists->fetchColumn() === false) {
                    $conn->rollBack();
                    http_response_code(404);
                    exit('Course not found.');
                }

                $currentFacultyId = null;
                if ($assignmentFeatureReady) {
                    $currentAssignmentQuery = $conn->prepare(
                        'SELECT faculty_user_id
                         FROM faculty_course_assignments
                         WHERE course_id = ?
                         FOR UPDATE'
                    );
                    $currentAssignmentQuery->execute([$courseId]);
                    $currentFacultyIds = $currentAssignmentQuery->fetchAll(PDO::FETCH_COLUMN);

                    if (count($currentFacultyIds) > 1 && $facultySelection !== '__keep__') {
                        $errors[] = 'This course has multiple instructor assignments. Resolve them on Faculty Course Assignments before changing the instructor here.';
                    } elseif (count($currentFacultyIds) === 1) {
                        $currentFacultyId = (int) $currentFacultyIds[0];
                    }

                    if ($facultySelection !== '__keep__' && $facultySelection !== '') {
                        $selectedFacultyId = (int) $facultySelection;
                        $activeFacultyCheck = $conn->prepare(
                            "SELECT id FROM users
                             WHERE id = ? AND role = 'faculty' AND is_active = 1"
                        );
                        $activeFacultyCheck->execute([$selectedFacultyId]);
                        if ($activeFacultyCheck->fetchColumn() === false) {
                            $errors[] = 'The selected active faculty account was not found.';
                        }
                    } else {
                        $selectedFacultyId = null;
                    }

                    $assignmentWillChange = $facultySelection !== '__keep__'
                        && $currentFacultyId !== $selectedFacultyId;
                    if (
                        $errors === []
                        && $assignmentWillChange
                        && $currentFacultyId !== null
                        && $hasTimetableTable
                    ) {
                        $scheduleQuery = $conn->prepare(
                            'SELECT COUNT(*)
                             FROM faculty_timetable
                             WHERE faculty_user_id = ? AND course_id = ?'
                        );
                        $scheduleQuery->execute([$currentFacultyId, $courseId]);
                        if ((int) $scheduleQuery->fetchColumn() > 0) {
                            $errors[] = 'Remove this instructor’s timetable entries before changing or removing the assignment.';
                        }
                    }
                }

                if ($errors !== []) {
                    $conn->rollBack();
                } else {
                    $update = $conn->prepare(
                        'UPDATE courses SET course_code = ?, course_name = ? WHERE id = ?'
                    );
                    $update->execute([$values['course_code'], $values['course_name'], $courseId]);

                    if (
                        $assignmentFeatureReady
                        && $facultySelection !== '__keep__'
                        && $currentFacultyId !== $selectedFacultyId
                    ) {
                        if ($currentFacultyId !== null) {
                            $remove = $conn->prepare(
                                'DELETE FROM faculty_course_assignments
                                 WHERE faculty_user_id = ? AND course_id = ?'
                            );
                            $remove->execute([$currentFacultyId, $courseId]);
                        }
                        if ($selectedFacultyId !== null) {
                            $assign = $conn->prepare(
                                'INSERT INTO faculty_course_assignments
                                    (faculty_user_id, course_id, assigned_by)
                                 VALUES (?, ?, ?)'
                            );
                            $assign->execute([
                                $selectedFacultyId,
                                $courseId,
                                (int) $_SESSION['user_id'],
                            ]);
                        }
                    }

                    $conn->commit();
                    $_SESSION['course_flash'] = $assignmentFeatureReady
                        ? 'Course details and instructor assignment saved.'
                        : 'Course updated.';
                    header('Location: courses.php');
                    exit;
                }
            }
        } catch (PDOException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            log_database_failure($e, 'Course save');
            if ($e->getCode() === '23000') {
                $errors[] = 'The course code is already used or the instructor assignment conflicts with an existing record.';
            } else {
                $databaseError = true;
            }
        }
    }
} elseif (
    $courseId !== null
    && $assignmentFeatureReady
    && count($currentAssignments) === 1
) {
    $currentAssignment = $currentAssignments[0];
    if (
        $currentAssignment['role'] === 'faculty'
        && (int) $currentAssignment['is_active'] === 1
    ) {
        $facultySelection = (string) $currentAssignment['faculty_user_id'];
    } else {
        $facultySelection = '__keep__';
    }
}

render_admin_page_start($courseId === null ? 'Add Course' : 'Edit Course', 'courses');
?>
<?php if ($databaseError): ?>
    <div class="notice error" role="alert">Course could not be saved. Please try again later.</div>
<?php endif; ?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= admin_escape($error) ?></div>
<?php endforeach; ?>
<?php if ($courseId !== null && !$assignmentTableReady): ?>
    <div class="notice info" role="status">
        Instructor assignment is unavailable because <code>faculty_course_assignments</code> is not installed. No migration has been run.
    </div>
<?php elseif ($courseId !== null && !$hasActiveColumn): ?>
    <div class="notice info" role="status">
        Instructor assignment requires the active-faculty account field.
    </div>
<?php endif; ?>

<section class="panel">
    <h2><?= $courseId === null ? 'New Course' : 'Edit Course Details' ?></h2>
    <form method="post" action="course_form.php<?= $courseId === null ? '' : '?id=' . $courseId ?>">
        <input type="hidden" name="csrf_token" value="<?= admin_escape(admin_csrf_token()) ?>">
        <input type="hidden" name="id" value="<?= $courseId ?? '' ?>">
        <div class="form-grid">
            <div class="form-field">
                <label for="course_code">Course code</label>
                <input id="course_code" name="course_code" maxlength="30" required
                    value="<?= admin_escape($values['course_code']) ?>">
            </div>
            <div class="form-field">
                <label for="course_name">Course name</label>
                <input id="course_name" name="course_name" maxlength="120" required
                    value="<?= admin_escape($values['course_name']) ?>">
            </div>
            <?php if ($courseId !== null): ?>
                <?php if ($assignmentFeatureReady && count($currentAssignments) > 1): ?>
                    <div class="form-field">
                        <label for="faculty_user_id">Existing instructor</label>
                        <input id="faculty_user_id" value="Multiple instructors assigned" readonly>
                        <input type="hidden" name="faculty_user_id" value="__keep__">
                        <span class="help">
                            Resolve multiple assignments on <a href="faculty_courses.php">Faculty Course Assignments</a> before changing the instructor here.
                        </span>
                    </div>
                <?php elseif ($assignmentFeatureReady): ?>
                    <div class="form-field">
                        <label for="faculty_user_id">Existing Instructor</label>
                        <select id="faculty_user_id" name="faculty_user_id">
                            <?php if ($facultySelection === '__keep__' && $currentAssignments !== []): ?>
                                <?php
                                $assignedMember = $currentAssignments[0];
                                $assignedName = trim((string) ($assignedMember['full_name'] ?? ''));
                                if ($assignedName === '') {
                                    $assignedName = (string) ($assignedMember['username'] ?? 'Unknown account');
                                }
                                ?>
                                <option value="__keep__" selected>
                                    Keep current assignment (inactive or unavailable): <?= admin_escape($assignedName) ?>
                                </option>
                            <?php endif; ?>
                            <option value="" <?= $facultySelection === '' ? 'selected' : '' ?>>No instructor</option>
                            <?php foreach ($faculty as $member): ?>
                                <?php
                                $facultyName = trim((string) ($member['full_name'] ?? ''));
                                if ($facultyName === '') {
                                    $facultyName = (string) $member['username'];
                                }
                                ?>
                                <option value="<?= (int) $member['id'] ?>"
                                    <?= $facultySelection === (string) $member['id'] ? 'selected' : '' ?>>
                                    <?= admin_escape($facultyName) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <span class="help">Choose an active faculty member or “No instructor” to remove the assignment.</span>
                    </div>
                <?php endif; ?>
                <?php if ($legacyInstructor !== null && trim((string) $legacyInstructor) !== ''): ?>
                    <p class="help">
                        Legacy instructor text (unchanged): <?= admin_escape($legacyInstructor) ?>
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <div class="form-actions">
            <button type="submit" class="button">Save Course</button>
            <a class="button secondary" href="courses.php">Cancel</a>
        </div>
    </form>
</section>
<?php render_admin_page_end(); ?>
