<?php
require_once __DIR__ . '/../config/faculty_auth.php';
require_once __DIR__ . '/_layout.php';

$errors = [];
$records = [];
$courses = [];
$fromDate = $_GET['from'] ?? '';
$toDate = $_GET['to'] ?? '';
$courseInput = $_GET['course_id'] ?? '';
$searchInput = $_GET['q'] ?? '';
$courseId = $courseInput === '' ? null : (
    is_string($courseInput) ? filter_var($courseInput, FILTER_VALIDATE_INT) : false
);
$search = is_string($searchInput) ? trim($searchInput) : '';
$validDate = static function (mixed $date): bool {
    if (!is_string($date) || $date === '') {
        return false;
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $dateErrors = DateTimeImmutable::getLastErrors();
    return $parsed !== false
        && $parsed->format('Y-m-d') === $date
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0));
};

try {
    require_once __DIR__ . '/../config/database.php';
    $courseQuery = $conn->prepare(
        'SELECT c.id, c.course_code, c.course_name
         FROM faculty_course_assignments a
         JOIN users u ON u.id = a.faculty_user_id AND u.role = \'faculty\' AND u.is_active = 1
         JOIN courses c ON c.id = a.course_id
         WHERE a.faculty_user_id = ?
         ORDER BY c.course_code'
    );
    $courseQuery->execute([(int) $_SESSION['user_id']]);
    $courses = $courseQuery->fetchAll(PDO::FETCH_ASSOC);

    if ($courseInput !== '' && (!is_int($courseId) || $courseId < 1)) {
        $errors[] = 'Select a valid course.';
        $courseId = null;
    } elseif ($courseId !== null && !portal_course_is_authorized($conn, $courseId)) {
        http_response_code(403);
        exit('You are not authorized to view this course.');
    }
    if ($fromDate !== '' && !$validDate($fromDate)) {
        $errors[] = 'Enter a valid start date.';
        $fromDate = '';
    }
    if ($toDate !== '' && !$validDate($toDate)) {
        $errors[] = 'Enter a valid end date.';
        $toDate = '';
    }
    if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) {
        $errors[] = 'The start date must not be after the end date.';
    }
    if (
        !is_string($searchInput)
        || strlen($search) > 80
        || preg_match('//u', $search) !== 1
        || preg_match('/[\x00-\x1F\x7F]/u', $search) === 1
    ) {
        $errors[] = 'Search must be valid text up to 80 characters.';
        $search = '';
    }

    if ($errors === []) {
        $recordScope = portal_course_scope_clause($conn, 'a.course_id');
        $conditions = ['1 = 1' . $recordScope['sql']];
        $parameters = $recordScope['parameters'];
        if ($courseId !== null) {
            $conditions[] = 'a.course_id = ?';
            $parameters[] = $courseId;
        }
        if ($fromDate !== '') {
            $conditions[] = 'a.attendance_date >= ?';
            $parameters[] = $fromDate;
        }
        if ($toDate !== '') {
            $conditions[] = 'a.attendance_date <= ?';
            $parameters[] = $toDate;
        }
        if ($search !== '') {
            $conditions[] = '(s.roll_number LIKE ? OR CONCAT(s.first_name, \' \', s.last_name) LIKE ?)';
            $parameters[] = '%' . $search . '%';
            $parameters[] = '%' . $search . '%';
        }
        $recordsQuery = $conn->prepare(
            'SELECT a.id, a.attendance_date, a.status, a.marked_at,
                    s.roll_number, s.first_name, s.last_name,
                    c.id AS course_id, c.course_code, c.course_name,
                    u.username AS marked_by
             FROM attendance a
             JOIN students s ON s.id = a.student_id
             JOIN courses c ON c.id = a.course_id
             JOIN users u ON u.id = a.marked_by
             WHERE ' . implode(' AND ', $conditions) . '
             ORDER BY a.attendance_date DESC, c.course_code, s.last_name, s.first_name
             LIMIT 500'
        );
        $recordsQuery->execute($parameters);
        $records = $recordsQuery->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    log_database_failure($e, 'Faculty attendance records');
    $errors[] = 'Attendance records could not be loaded.';
} catch (RuntimeException $e) {
    error_log('Faculty attendance records database initialization failed.');
    $errors[] = 'Attendance records could not be loaded.';
}

render_faculty_page_start('Attendance Records', 'records');
?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= portal_escape($error) ?></div>
<?php endforeach; ?>
<section class="panel">
    <form class="filters" method="get" action="records.php">
        <label for="records_course">Course</label>
        <select id="records_course" name="course_id">
            <option value="">All assigned courses</option>
            <?php foreach ($courses as $course): ?>
                <option value="<?= (int) $course['id'] ?>" <?= $courseId === (int) $course['id'] ? 'selected' : '' ?>>
                    <?= portal_escape($course['course_code'] . ' - ' . $course['course_name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <label for="records_from">From</label>
        <input id="records_from" type="date" name="from" value="<?= portal_escape($fromDate) ?>">
        <label for="records_to">To</label>
        <input id="records_to" type="date" name="to" value="<?= portal_escape($toDate) ?>">
        <label for="records_search">Student name or roll number</label>
        <input id="records_search" type="search" name="q" maxlength="80" value="<?= portal_escape($search) ?>">
        <button class="button" type="submit">Filter</button>
    </form>
    <?php if ($records === []): ?>
        <p class="muted top-gap">No attendance records match these filters.</p>
    <?php else: ?>
        <div class="table-wrap top-gap">
            <table class="admin-table">
                <thead><tr><th>Date</th><th>Course</th><th>Roll number</th><th>Student</th><th>Status</th><th>Marked by</th><th>Marked at</th></tr></thead>
                <tbody>
                    <?php foreach ($records as $record): ?>
                        <tr>
                            <td><?= portal_escape($record['attendance_date']) ?></td>
                            <td><?= portal_escape($record['course_code'] . ' - ' . $record['course_name']) ?></td>
                            <td><?= portal_escape($record['roll_number']) ?></td>
                            <td><?= portal_escape($record['first_name'] . ' ' . $record['last_name']) ?></td>
                            <td><?= portal_escape($record['status']) ?></td>
                            <td><?= portal_escape($record['marked_by']) ?></td>
                            <td><?= portal_escape($record['marked_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (count($records) === 500): ?>
            <p class="muted top-gap">Showing the latest 500 records. Narrow the date range for more precise results.</p>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php render_faculty_page_end(); ?>
