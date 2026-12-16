<?php
require_once __DIR__ . '/../config/admin_auth.php';
require_once __DIR__ . '/_layout.php';

$auditTableReady = false;
$reasonColumnReady = false;
$databaseError = false;
$errors = [];
$students = [];
$courses = [];
$entries = [];
$totalPages = 1;
$currentPage = 1;
$pageSize = 50;

try {
    require_once __DIR__ . '/../config/database.php';
    $tableCheck = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $tableCheck->execute(['attendance_audit']);
    $auditTableReady = (int) $tableCheck->fetchColumn() === 1;
    if ($auditTableReady) {
        $reasonColumnCheck = $conn->prepare(
            'SELECT COUNT(*)
             FROM information_schema.columns
             WHERE table_schema = DATABASE()
               AND table_name = ? AND column_name = ?'
        );
        $reasonColumnCheck->execute(['attendance_audit', 'change_reason']);
        $reasonColumnReady = (int) $reasonColumnCheck->fetchColumn() === 1;
    }
    if (!$auditTableReady) {
        http_response_code(503);
    }
} catch (PDOException $e) {
    log_database_failure($e, 'Attendance audit schema check');
    $databaseError = true;
    http_response_code(503);
} catch (RuntimeException $e) {
    error_log('Attendance audit database initialization failed.');
    $databaseError = true;
    http_response_code(503);
}

$studentInput = $_GET['student_id'] ?? '';
$courseInput = $_GET['course_id'] ?? '';
$actionInput = $_GET['action'] ?? '';
$fromDateInput = $_GET['date_from'] ?? '';
$toDateInput = $_GET['date_to'] ?? '';
$studentId = $studentInput === '' ? null : (
    is_string($studentInput) ? filter_var($studentInput, FILTER_VALIDATE_INT) : false
);
$courseId = $courseInput === '' ? null : (
    is_string($courseInput) ? filter_var($courseInput, FILTER_VALIDATE_INT) : false
);
$action = is_string($actionInput) ? $actionInput : '';
$dateFrom = is_string($fromDateInput) ? $fromDateInput : '';
$dateTo = is_string($toDateInput) ? $toDateInput : '';
$validDate = static function (string $date): bool {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $dateErrors = DateTimeImmutable::getLastErrors();

    return $parsed !== false
        && $parsed->format('Y-m-d') === $date
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0));
};

if ($studentId !== null && (!is_int($studentId) || $studentId < 1)) {
    $errors[] = 'Select a valid student.';
    $studentId = null;
}
if ($courseId !== null && (!is_int($courseId) || $courseId < 1)) {
    $errors[] = 'Select a valid course.';
    $courseId = null;
}
$validActions = ['created', 'status_changed', 'updated', 'correction', 'deleted'];
if ($action !== '' && !in_array($action, $validActions, true)) {
    $errors[] = 'Select a valid action.';
    $action = '';
}
if ($dateFrom !== '' && !$validDate($dateFrom)) {
    $errors[] = 'Enter a valid start date.';
    $dateFrom = '';
}
if ($dateTo !== '' && !$validDate($dateTo)) {
    $errors[] = 'Enter a valid end date.';
    $dateTo = '';
}
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    $errors[] = 'The start date must not be after the end date.';
}

$pageInput = $_GET['page'] ?? '1';
$pageValue = is_string($pageInput) ? filter_var($pageInput, FILTER_VALIDATE_INT) : false;
$currentPage = is_int($pageValue) && $pageValue > 0 ? $pageValue : 1;

if ($auditTableReady && !$databaseError) {
    try {
        $students = $conn->query(
            'SELECT id, roll_number, first_name, last_name
             FROM students
             ORDER BY last_name, first_name, roll_number'
        )->fetchAll(PDO::FETCH_ASSOC);
        $courses = $conn->query(
            'SELECT id, course_code, course_name
             FROM courses
             ORDER BY course_code'
        )->fetchAll(PDO::FETCH_ASSOC);

        if ($errors === []) {
            $conditions = [];
            $parameters = [];
            if ($studentId !== null) {
                $conditions[] = 'h.student_id = ?';
                $parameters[] = $studentId;
            }
            if ($courseId !== null) {
                $conditions[] = 'h.course_id = ?';
                $parameters[] = $courseId;
            }
            if ($action !== '') {
                $conditions[] = 'h.action_type = ?';
                $parameters[] = $action;
            }
            if ($dateFrom !== '') {
                $conditions[] = 'h.attendance_date >= ?';
                $parameters[] = $dateFrom;
            }
            if ($dateTo !== '') {
                $conditions[] = 'h.attendance_date <= ?';
                $parameters[] = $dateTo;
            }
            $whereClause = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);

            $countQuery = $conn->prepare('SELECT COUNT(*) FROM attendance_audit h' . $whereClause);
            $countQuery->execute($parameters);
            $totalEntries = (int) $countQuery->fetchColumn();
            $totalPages = max(1, (int) ceil($totalEntries / $pageSize));
            $currentPage = min($currentPage, $totalPages);
            $offset = ($currentPage - 1) * $pageSize;
            $reasonSelection = $reasonColumnReady
                ? 'h.change_reason'
                : 'NULL AS change_reason';

            $entriesQuery = $conn->prepare(
                'SELECT h.id, h.attendance_id, h.student_id, h.course_id, h.attendance_date,
                    h.previous_status, h.new_status, h.action_type, ' . $reasonSelection . ',
                        h.actor_user_id, h.actor_role, h.changed_at,
                        s.roll_number, s.first_name, s.last_name,
                        c.course_code, c.course_name, u.username AS actor_username
                 FROM attendance_audit h
                 JOIN students s ON s.id = h.student_id
                 JOIN courses c ON c.id = h.course_id
                 JOIN users u ON u.id = h.actor_user_id' . $whereClause . '
                 ORDER BY h.changed_at DESC, h.id DESC
                 LIMIT ? OFFSET ?'
            );
            foreach ($parameters as $index => $parameter) {
                $entriesQuery->bindValue(
                    $index + 1,
                    $parameter,
                    is_int($parameter) ? PDO::PARAM_INT : PDO::PARAM_STR
                );
            }
            $entriesQuery->bindValue(count($parameters) + 1, $pageSize, PDO::PARAM_INT);
            $entriesQuery->bindValue(count($parameters) + 2, $offset, PDO::PARAM_INT);
            $entriesQuery->execute();
            $entries = $entriesQuery->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (PDOException $e) {
        log_database_failure($e, 'Attendance audit history');
        $databaseError = true;
        http_response_code(503);
    }
}

$paginationFilters = array_filter([
    'student_id' => $studentId,
    'course_id' => $courseId,
    'action' => $action,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
], static fn (mixed $value): bool => $value !== null && $value !== '');

render_admin_page_start('Attendance History', 'attendance_history');
?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= admin_escape($error) ?></div>
<?php endforeach; ?>
<?php if ($databaseError): ?>
    <div class="notice error" role="alert">Attendance history could not be loaded.</div>
<?php elseif (!$auditTableReady): ?>
    <div class="notice info" role="status">
        Attendance audit history is unavailable because the attendance_audit table was not found in the connected database.
    </div>
<?php else: ?>
    <section class="panel">
        <?php if (!$reasonColumnReady): ?>
            <div class="notice info" role="status">
                Attendance history is available. Reason details will appear after migration 005 adds the change_reason column.
            </div>
        <?php endif; ?>
        <form method="get" action="attendance_history.php" class="course-filter">
            <label for="history_student">Student</label>
            <select id="history_student" name="student_id">
                <option value="">All students</option>
                <?php foreach ($students as $student): ?>
                    <option value="<?= (int) $student['id'] ?>"
                        <?= $studentId === (int) $student['id'] ? 'selected' : '' ?>>
                        <?= admin_escape($student['roll_number'] . ' - ' . $student['first_name'] . ' ' . $student['last_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <label for="history_course">Course</label>
            <select id="history_course" name="course_id">
                <option value="">All courses</option>
                <?php foreach ($courses as $course): ?>
                    <option value="<?= (int) $course['id'] ?>"
                        <?= $courseId === (int) $course['id'] ? 'selected' : '' ?>>
                        <?= admin_escape($course['course_code'] . ' - ' . $course['course_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <label for="history_action">Action</label>
            <select id="history_action" name="action">
                <option value="">All actions</option>
                <?php foreach ($validActions as $validAction): ?>
                    <option value="<?= admin_escape($validAction) ?>"
                        <?= $action === $validAction ? 'selected' : '' ?>>
                        <?= admin_escape(ucwords(str_replace('_', ' ', $validAction))) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <label for="history_date_from">Attendance date from</label>
            <input id="history_date_from" type="date" name="date_from" value="<?= admin_escape($dateFrom) ?>">
            <label for="history_date_to">to</label>
            <input id="history_date_to" type="date" name="date_to" value="<?= admin_escape($dateTo) ?>">
            <button type="submit" class="button">Filter</button>
            <a class="button secondary" href="attendance_history.php">Clear</a>
        </form>

        <?php if ($entries === []): ?>
            <p class="muted top-gap">No attendance changes match these filters.</p>
        <?php else: ?>
            <div class="table-wrap top-gap">
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>Student</th><th>Course</th><th>Attendance date</th>
                            <th>Previous</th><th>New</th><th>Action</th><th>Reason</th><th>Actor</th><th>Changed at</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($entries as $entry): ?>
                            <tr>
                                <td>
                                    <?= admin_escape($entry['first_name'] . ' ' . $entry['last_name']) ?>
                                    <br><?= admin_escape($entry['roll_number']) ?>
                                </td>
                                <td><?= admin_escape($entry['course_code'] . ' - ' . $entry['course_name']) ?></td>
                                <td><?= admin_escape($entry['attendance_date']) ?></td>
                                <td><?= admin_escape($entry['previous_status'] ?? '—') ?></td>
                                <td><?= admin_escape($entry['new_status'] ?? '—') ?></td>
                                <td><?= admin_escape(ucwords(str_replace('_', ' ', $entry['action_type']))) ?></td>
                                <td><?= admin_escape($entry['change_reason'] ?? '—') ?></td>
                                <td>
                                    <?= admin_escape($entry['actor_username']) ?>
                                    <br><?= admin_escape(strtoupper($entry['actor_role'])) ?>
                                    <small>#<?= (int) $entry['actor_user_id'] ?></small>
                                </td>
                                <td><?= admin_escape($entry['changed_at']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <nav class="form-actions" aria-label="Attendance history pages">
                <span class="muted">Page <?= $currentPage ?> of <?= $totalPages ?></span>
                <?php if ($currentPage > 1): ?>
                    <a class="button secondary" href="attendance_history.php?<?= admin_escape(http_build_query($paginationFilters + ['page' => $currentPage - 1])) ?>">Previous</a>
                <?php endif; ?>
                <?php if ($currentPage < $totalPages): ?>
                    <a class="button secondary" href="attendance_history.php?<?= admin_escape(http_build_query($paginationFilters + ['page' => $currentPage + 1])) ?>">Next</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php render_admin_page_end(); ?>
