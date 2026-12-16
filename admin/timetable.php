<?php
require_once __DIR__ . '/../config/admin_auth.php';
require_once __DIR__ . '/_layout.php';

$errors = [];
$flashMessage = $_SESSION['timetable_flash'] ?? '';
unset($_SESSION['timetable_flash']);
$tableReady = false;
$databaseError = false;
$assignments = [];
$facultyMembers = [];
$entries = [];
$editEntry = null;
$editIdInput = $_GET['id'] ?? '';
$editId = $editIdInput === '' ? null : (
    is_string($editIdInput) ? filter_var($editIdInput, FILTER_VALIDATE_INT) : false
);
$values = [
    'faculty_user_id' => '',
    'course_id' => '',
    'day_of_week' => '',
    'start_time' => '',
    'end_time' => '',
    'classroom' => '',
];
$weekdays = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

try {
    require_once __DIR__ . '/../config/database.php';
    $tableCheck = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $tableCheck->execute(['faculty_timetable']);
    $tableReady = (int) $tableCheck->fetchColumn() === 1;
    if ($tableReady) {
        $assignmentQuery = $conn->query(
            "SELECT a.faculty_user_id, a.course_id, u.username,
                    c.course_code, c.course_name
             FROM faculty_course_assignments a
             JOIN users u ON u.id = a.faculty_user_id
                        AND u.role = 'faculty' AND u.is_active = 1
             JOIN courses c ON c.id = a.course_id
             ORDER BY u.username, c.course_code"
        );
        $assignments = $assignmentQuery->fetchAll(PDO::FETCH_ASSOC);
        foreach ($assignments as $assignment) {
            $facultyMembers[(int) $assignment['faculty_user_id']] = [
                'id' => (int) $assignment['faculty_user_id'],
                'username' => (string) $assignment['username'],
            ];
        }
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        http_response_code(405);
        exit('Method Not Allowed');
    }
    if ($tableReady && $method === 'POST') {
        if (!admin_verify_csrf_token($_POST['csrf_token'] ?? null)) {
            http_response_code(403);
            exit('Invalid request token.');
        }

        $actionInput = $_POST['action'] ?? 'save';
        $action = is_string($actionInput) ? $actionInput : '';
        if ($action === 'delete') {
            $deleteInput = $_POST['id'] ?? '';
            $deleteId = is_string($deleteInput) ? filter_var($deleteInput, FILTER_VALIDATE_INT) : false;
            if (!is_int($deleteId) || $deleteId < 1) {
                http_response_code(400);
                exit('Invalid timetable entry.');
            }
            $deleteQuery = $conn->prepare('DELETE FROM faculty_timetable WHERE id = ?');
            $deleteQuery->execute([$deleteId]);
            if ($deleteQuery->rowCount() !== 1) {
                http_response_code(404);
                exit('Timetable entry not found.');
            }
            $_SESSION['timetable_flash'] = 'Timetable entry removed.';
            header('Location: timetable.php');
            exit;
        }
        if ($action !== 'save') {
            http_response_code(400);
            exit('Unsupported timetable action.');
        }

        $idInput = $_POST['id'] ?? '';
        $entryId = $idInput === '' ? null : (
            is_string($idInput) ? filter_var($idInput, FILTER_VALIDATE_INT) : false
        );
        $facultyInput = $_POST['faculty_user_id'] ?? '';
        $courseInput = $_POST['course_id'] ?? '';
        $dayInput = $_POST['day_of_week'] ?? '';
        $facultyId = is_string($facultyInput) ? filter_var($facultyInput, FILTER_VALIDATE_INT) : false;
        $courseId = is_string($courseInput) ? filter_var($courseInput, FILTER_VALIDATE_INT) : false;
        $day = is_string($dayInput) ? filter_var($dayInput, FILTER_VALIDATE_INT) : false;
        $startTime = is_string($_POST['start_time'] ?? null) ? $_POST['start_time'] : '';
        $endTime = is_string($_POST['end_time'] ?? null) ? $_POST['end_time'] : '';
        $classroomInput = $_POST['classroom'] ?? '';
        $classroom = is_string($classroomInput) ? trim($classroomInput) : '';
        $values = [
            'faculty_user_id' => $facultyInput,
            'course_id' => $courseInput,
            'day_of_week' => $dayInput,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'classroom' => $classroom,
        ];
        if (is_int($entryId) && $entryId > 0) {
            $editEntry = ['id' => $entryId];
        }

        if (
            ($entryId !== null && (!is_int($entryId) || $entryId < 1))
            || !is_int($facultyId) || $facultyId < 1
            || !is_int($courseId) || $courseId < 1
            || !is_int($day) || $day < 1 || $day > 7
        ) {
            $errors[] = 'Select a valid faculty member, assigned course, and weekday.';
        }
        $validTime = static fn (string $time): bool => preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $time) === 1;
        if (
            !$validTime($startTime)
            || !$validTime($endTime)
            || ($validTime($startTime) && $validTime($endTime) && $startTime >= $endTime)
        ) {
            $errors[] = 'Enter a valid start and end time; end time must be later.';
        }
        if (
            !is_string($classroomInput)
            || $classroom === ''
            || strlen($classroom) > 100
            || preg_match('//u', $classroom) !== 1
            || preg_match('/[\x00-\x1F\x7F]/u', $classroom) === 1
        ) {
            $errors[] = 'Enter a valid classroom up to 100 characters.';
        }

        if ($errors === []) {
            $conn->beginTransaction();
            $facultyLock = $conn->prepare(
                "SELECT id FROM users
                 WHERE id = ? AND role = 'faculty' AND is_active = 1
                 FOR UPDATE"
            );
            $facultyLock->execute([$facultyId]);
            if ($facultyLock->fetchColumn() === false) {
                $errors[] = 'The selected faculty member is no longer active.';
            }

            $assignmentCheck = $conn->prepare(
                "SELECT 1
                 FROM faculty_course_assignments a
                 JOIN users u ON u.id = a.faculty_user_id
                 WHERE a.faculty_user_id = ? AND a.course_id = ?
                   AND u.role = 'faculty' AND u.is_active = 1"
            );
            $assignmentCheck->execute([$facultyId, $courseId]);
            if ($errors === [] && $assignmentCheck->fetchColumn() === false) {
                $errors[] = 'The selected course is not assigned to that active faculty member.';
            }

            if ($errors === []) {
                $conflictQuery = $conn->prepare(
                    'SELECT COUNT(*)
                     FROM faculty_timetable
                     WHERE faculty_user_id = ? AND day_of_week = ?
                       AND id <> COALESCE(?, 0)
                       AND start_time < ? AND end_time > ?'
                );
                $conflictQuery->execute([
                    $facultyId,
                    $day,
                    $entryId,
                    $endTime,
                    $startTime,
                ]);
                if ((int) $conflictQuery->fetchColumn() > 0) {
                    $errors[] = 'This faculty member already has a timetable entry that overlaps that time.';
                }
            }
        }

        if ($errors === []) {
            if ($entryId === null) {
                $saveQuery = $conn->prepare(
                    'INSERT INTO faculty_timetable
                        (faculty_user_id, course_id, day_of_week, start_time, end_time, classroom)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                $saveQuery->execute([$facultyId, $courseId, $day, $startTime, $endTime, $classroom]);
                $_SESSION['timetable_flash'] = 'Timetable entry created.';
            } else {
                $existsQuery = $conn->prepare('SELECT id FROM faculty_timetable WHERE id = ?');
                $existsQuery->execute([$entryId]);
                if ($existsQuery->fetchColumn() === false) {
                    http_response_code(404);
                    exit('Timetable entry not found.');
                }
                $saveQuery = $conn->prepare(
                    'UPDATE faculty_timetable
                     SET faculty_user_id = ?, course_id = ?, day_of_week = ?,
                         start_time = ?, end_time = ?, classroom = ?
                     WHERE id = ?'
                );
                $saveQuery->execute([
                    $facultyId,
                    $courseId,
                    $day,
                    $startTime,
                    $endTime,
                    $classroom,
                    $entryId,
                ]);
                $_SESSION['timetable_flash'] = 'Timetable entry updated.';
            }
            $conn->commit();
            header('Location: timetable.php');
            exit;
        } elseif (isset($conn) && $conn->inTransaction()) {
            $conn->rollBack();
        }
    }

    if ($tableReady) {
        if ($method === 'GET' && $editId !== null) {
            if (!is_int($editId) || $editId < 1) {
                http_response_code(400);
                exit('Invalid timetable entry.');
            }
            $editQuery = $conn->prepare(
                'SELECT id, faculty_user_id, course_id, day_of_week,
                        start_time, end_time, classroom
                 FROM faculty_timetable WHERE id = ?'
            );
            $editQuery->execute([$editId]);
            $editEntry = $editQuery->fetch(PDO::FETCH_ASSOC);
            if ($editEntry === false) {
                http_response_code(404);
                exit('Timetable entry not found.');
            }
            $values = [
                'faculty_user_id' => (string) $editEntry['faculty_user_id'],
                'course_id' => (string) $editEntry['course_id'],
                'day_of_week' => (string) $editEntry['day_of_week'],
                'start_time' => substr((string) $editEntry['start_time'], 0, 5),
                'end_time' => substr((string) $editEntry['end_time'], 0, 5),
                'classroom' => (string) $editEntry['classroom'],
            ];
        }

        $entriesQuery = $conn->query(
            'SELECT t.id, t.faculty_user_id, t.course_id, t.day_of_week,
                    t.start_time, t.end_time, t.classroom,
                    u.username, c.course_code, c.course_name
             FROM faculty_timetable t
             JOIN users u ON u.id = t.faculty_user_id
             JOIN courses c ON c.id = t.course_id
             ORDER BY u.username, t.day_of_week, t.start_time'
        );
        $entries = $entriesQuery->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }
    log_database_failure($e, 'Timetable management');
    $databaseError = true;
} catch (RuntimeException $e) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }
    error_log('Timetable database initialization failed.');
    $databaseError = true;
}

render_admin_page_start('Timetable Management', 'timetable');
?>
<?php if ($flashMessage !== ''): ?>
    <div class="notice success" role="status"><?= admin_escape($flashMessage) ?></div>
<?php endif; ?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= admin_escape($error) ?></div>
<?php endforeach; ?>
<?php if ($databaseError): ?>
    <div class="notice error" role="alert">Timetable could not be loaded or saved.</div>
<?php elseif (!$tableReady): ?>
    <div class="notice info" role="status">Timetable management is available after the approved faculty-module migration is applied.</div>
<?php else: ?>
    <section class="panel">
        <h2><?= $editEntry === null ? 'Create timetable entry' : 'Edit timetable entry' ?></h2>
        <?php if ($assignments === []): ?>
            <p class="notice info">Assign courses to active faculty before creating timetable entries.</p>
        <?php else: ?>
            <form method="post" action="timetable.php<?= $editEntry === null ? '' : '?id=' . (int) $editEntry['id'] ?>" class="form-grid">
                <input type="hidden" name="csrf_token" value="<?= admin_escape(admin_csrf_token()) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="<?= $editEntry === null ? '' : (int) $editEntry['id'] ?>">
                <div class="form-field">
                    <label for="faculty_user_id">Faculty and assigned course</label>
                    <select id="faculty_user_id" name="faculty_user_id" required>
                        <option value="">Choose faculty</option>
                        <?php foreach ($facultyMembers as $facultyMember): ?>
                            <option value="<?= $facultyMember['id'] ?>"
                                <?= (string) $values['faculty_user_id'] === (string) $facultyMember['id'] ? 'selected' : '' ?>>
                                <?= admin_escape($facultyMember['username']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-field">
                    <label for="course_id">Course</label>
                    <select id="course_id" name="course_id" required>
                        <option value="">Choose assigned course</option>
                        <?php foreach ($assignments as $assignment): ?>
                            <option value="<?= (int) $assignment['course_id'] ?>"
                                data-faculty-id="<?= (int) $assignment['faculty_user_id'] ?>"
                                <?= (string) $values['course_id'] === (string) $assignment['course_id']
                                    && (string) $values['faculty_user_id'] === (string) $assignment['faculty_user_id']
                                    ? 'selected' : '' ?>>
                                <?= admin_escape($assignment['course_code'] . ' - ' . $assignment['course_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-field">
                    <label for="day_of_week">Day</label>
                    <select id="day_of_week" name="day_of_week" required>
                        <option value="">Choose day</option>
                        <?php foreach ($weekdays as $day => $weekday): ?>
                            <option value="<?= $day ?>" <?= (string) $values['day_of_week'] === (string) $day ? 'selected' : '' ?>>
                                <?= admin_escape($weekday) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-field">
                    <label for="start_time">Start time</label>
                    <input id="start_time" type="time" name="start_time" required value="<?= admin_escape($values['start_time']) ?>">
                </div>
                <div class="form-field">
                    <label for="end_time">End time</label>
                    <input id="end_time" type="time" name="end_time" required value="<?= admin_escape($values['end_time']) ?>">
                </div>
                <div class="form-field">
                    <label for="classroom">Classroom</label>
                    <input id="classroom" name="classroom" maxlength="100" required value="<?= admin_escape($values['classroom']) ?>">
                </div>
                <div class="form-actions">
                    <button class="button" type="submit"><?= $editEntry === null ? 'Create entry' : 'Save changes' ?></button>
                    <?php if ($editEntry !== null): ?><a class="button secondary" href="timetable.php">Cancel</a><?php endif; ?>
                </div>
            </form>
        <?php endif; ?>
    </section>

    <section class="panel">
        <h2>Weekly timetable</h2>
        <?php if ($entries === []): ?>
            <p class="muted">No timetable entries have been created.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead><tr><th>Faculty</th><th>Day</th><th>Time</th><th>Course</th><th>Classroom</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach ($entries as $entry): ?>
                            <tr>
                                <td><?= admin_escape($entry['username']) ?></td>
                                <td><?= admin_escape($weekdays[(int) $entry['day_of_week']] ?? 'Unknown') ?></td>
                                <td><?= admin_escape(substr((string) $entry['start_time'], 0, 5)) ?>–<?= admin_escape(substr((string) $entry['end_time'], 0, 5)) ?></td>
                                <td><?= admin_escape($entry['course_code'] . ' - ' . $entry['course_name']) ?></td>
                                <td><?= admin_escape($entry['classroom']) ?></td>
                                <td class="actions">
                                    <a class="button" href="timetable.php?id=<?= (int) $entry['id'] ?>">Edit</a>
                                    <form method="post" action="timetable.php" onsubmit="return confirm('Remove this timetable entry?');">
                                        <input type="hidden" name="csrf_token" value="<?= admin_escape(admin_csrf_token()) ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int) $entry['id'] ?>">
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
    <script>
    const facultySelect = document.getElementById('faculty_user_id');
    const courseSelect = document.getElementById('course_id');
    if (facultySelect && courseSelect) {
        const filterCourses = () => {
            const facultyId = facultySelect.value;
            Array.from(courseSelect.options).forEach((option) => {
                if (!option.value) return;
                option.hidden = option.dataset.facultyId !== facultyId;
                if (option.hidden && option.selected) courseSelect.value = '';
            });
        };
        facultySelect.addEventListener('change', filterCourses);
        filterCourses();
    }
    </script>
<?php endif; ?>
<?php render_admin_page_end(); ?>
