<?php
require_once __DIR__ . '/../config/portal_auth.php';
require_once __DIR__ . '/_layout.php';

if (!in_array($_SESSION['role'] ?? null, ['admin', 'faculty'], true)) {
    http_response_code(403);
    exit('Reports are not available for this account.');
}

$studentSearchInput = $_GET['student_search'] ?? '';
$studentSearch = is_string($studentSearchInput) ? trim($studentSearchInput) : '';
$errors = [];
if (
    !is_string($studentSearchInput)
    || strlen($studentSearch) > 80
    || preg_match('//u', $studentSearch) !== 1
    || preg_match('/[\x00-\x1F\x7F]/u', $studentSearch) === 1
) {
    $errors[] = 'Student search must be valid text up to 80 characters.';
    $studentSearch = '';
}

try {
    require_once __DIR__ . '/../config/database.php';
    $courseScope = portal_course_scope_clause($conn, 'c.id');
    $courseQuery = $conn->prepare(
        'SELECT c.id, c.course_code, c.course_name
         FROM courses c
         WHERE 1 = 1' . $courseScope['sql'] . '
         ORDER BY c.course_code'
    );
    $courseQuery->execute($courseScope['parameters']);
    $courses = $courseQuery->fetchAll(PDO::FETCH_ASSOC);

    $studentScope = portal_course_scope_clause($conn, 'c.id');
    $studentSearchClause = $studentSearch === ''
        ? ''
        : ' AND (s.roll_number LIKE ? OR CONCAT(s.first_name, \' \', s.last_name) LIKE ?)';
    $studentSearchParameters = $studentSearch === ''
        ? []
        : ['%' . $studentSearch . '%', '%' . $studentSearch . '%'];
    $studentQuery = $conn->prepare(
        'SELECT DISTINCT s.id, s.roll_number, s.first_name, s.last_name
         FROM students s
         JOIN course_enrollments ce ON ce.student_id = s.id
         JOIN courses c ON c.id = ce.course_id
         WHERE 1 = 1' . $studentSearchClause . $studentScope['sql'] . '
         ORDER BY s.last_name, s.first_name, s.roll_number'
    );
    $studentQuery->execute(array_merge($studentSearchParameters, $studentScope['parameters']));
    $students = $studentQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    log_database_failure($e, 'Report filters');
    http_response_code(503);
    exit('Report filters are temporarily unavailable.');
} catch (RuntimeException $e) {
    error_log('Report database initialization failed.');
    http_response_code(503);
    exit('Reports are temporarily unavailable.');
}

$reportInput = $_GET['report'] ?? '';
$report = is_string($reportInput) ? $reportInput : '';
$allowedReports = ['daily', 'monthly', 'student', 'course'];
$reportError = false;
$rows = [];
$summary = null;
$selectedCourse = null;
$selectedStudent = null;
$today = date('Y-m-d');
$currentMonth = date('Y-m');
$selectedDate = $_GET['date'] ?? $today;
$selectedMonth = $_GET['month'] ?? $currentMonth;
$fromDate = $_GET['from'] ?? date('Y-m-01');
$toDate = $_GET['to'] ?? date('Y-m-t');

$parseId = static function (mixed $value): ?int {
    if ($value === '' || $value === null) {
        return null;
    }

    if (!is_string($value)) {
        return -1;
    }

    $id = filter_var($value, FILTER_VALIDATE_INT);
    return is_int($id) && $id > 0 ? $id : -1;
};
$validDate = static function (mixed $value): bool {
    if (!is_string($value)) {
        return false;
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $dateErrors = DateTimeImmutable::getLastErrors();
    return $parsed !== false
        && $parsed->format('Y-m-d') === $value
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0));
};

if ($report !== '' && !in_array($report, $allowedReports, true)) {
    $errors[] = 'Select a valid report type.';
    $report = '';
}

$courseId = $parseId($_GET['course_id'] ?? '');
$studentId = $parseId($_GET['student_id'] ?? '');
if ($courseId === -1) {
    $errors[] = 'Select a valid course.';
    $courseId = null;
}
if ($studentId === -1) {
    $errors[] = 'Select a valid student.';
    $studentId = null;
}

if ($report === 'daily') {
    if (!$validDate($selectedDate)) {
        $errors[] = 'Select a valid report date.';
    } elseif ($courseId !== null) {
        foreach ($courses as $course) {
            if ((int) $course['id'] === $courseId) {
                $selectedCourse = $course;
                break;
            }
        }
        if ($selectedCourse === null) {
            $errors[] = 'The selected course was not found.';
        }
    }
} elseif ($report === 'monthly') {
    $monthDate = is_string($selectedMonth)
        ? DateTimeImmutable::createFromFormat('!Y-m', $selectedMonth)
        : false;
    $monthErrors = DateTimeImmutable::getLastErrors();
    if (
        $monthDate === false
        || $monthDate->format('Y-m') !== $selectedMonth
        || ($monthErrors !== false && ($monthErrors['warning_count'] > 0 || $monthErrors['error_count'] > 0))
    ) {
        $errors[] = 'Select a valid report month.';
    }
    if ($courseId !== null) {
        foreach ($courses as $course) {
            if ((int) $course['id'] === $courseId) {
                $selectedCourse = $course;
                break;
            }
        }
        if ($selectedCourse === null) {
            $errors[] = 'The selected course was not found.';
        }
    }
} elseif ($report === 'student') {
    foreach ($students as $student) {
        if ((int) $student['id'] === $studentId) {
            $selectedStudent = $student;
            break;
        }
    }
    if ($selectedStudent === null) {
        $errors[] = 'Select an existing student.';
    }
    if (!$validDate($fromDate) || !$validDate($toDate) || $fromDate > $toDate) {
        $errors[] = 'Select a valid date range.';
    }
} elseif ($report === 'course') {
    foreach ($courses as $course) {
        if ((int) $course['id'] === $courseId) {
            $selectedCourse = $course;
            break;
        }
    }
    if ($selectedCourse === null) {
        $errors[] = 'Select an existing course.';
    }
    if (!$validDate($fromDate) || !$validDate($toDate) || $fromDate > $toDate) {
        $errors[] = 'Select a valid date range.';
    }
}

$percentageSelect = "
    COUNT(a.id) AS marked_count,
    SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) AS present_count,
    SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) AS absent_count,
    SUM(CASE WHEN a.status = 'Late' THEN 1 ELSE 0 END) AS late_count,
    SUM(CASE WHEN a.status = 'Excused' THEN 1 ELSE 0 END) AS excused_count,
    ROUND(
        100 * SUM(CASE WHEN a.status IN ('Present', 'Late') THEN 1 ELSE 0 END)
        / NULLIF(SUM(CASE WHEN a.status <> 'Excused' THEN 1 ELSE 0 END), 0),
        1
    ) AS attendance_percentage";

if ($report !== '' && $errors === []) {
    try {
        if ($report === 'daily') {
            $whereCourse = $courseId === null ? '' : ' AND a.course_id = ?';
            $courseScope = portal_course_scope_clause($conn, 'a.course_id');
            $parameters = [$selectedDate];
            if ($courseId !== null) {
                $parameters[] = $courseId;
            }
            $parameters = array_merge($parameters, $courseScope['parameters']);

            $summaryQuery = $conn->prepare(
                'SELECT ' . $percentageSelect . '
                 FROM attendance a
                 WHERE a.attendance_date = ?' . $whereCourse . $courseScope['sql']
            );
            $summaryQuery->execute($parameters);
            $summary = $summaryQuery->fetch(PDO::FETCH_ASSOC);

            $rowsQuery = $conn->prepare(
                'SELECT a.attendance_date, a.status, a.marked_at,
                        s.roll_number, s.first_name, s.last_name,
                        c.course_code, c.course_name, u.username AS marked_by_username
                 FROM attendance a
                 JOIN students s ON s.id = a.student_id
                 JOIN courses c ON c.id = a.course_id
                 JOIN users u ON u.id = a.marked_by
                 WHERE a.attendance_date = ?' . $whereCourse . $courseScope['sql'] . '
                 ORDER BY c.course_code, s.last_name, s.first_name, s.roll_number'
            );
            $rowsQuery->execute($parameters);
            $rows = $rowsQuery->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($report === 'monthly') {
            $monthStart = $monthDate->format('Y-m-01');
            $monthEnd = $monthDate->modify('first day of next month')->format('Y-m-d');
            $whereCourse = $courseId === null ? '' : ' AND c.id = ?';
            $courseScope = portal_course_scope_clause($conn, 'c.id');
            $parameters = [$monthStart, $monthEnd];
            if ($courseId !== null) {
                $parameters[] = $courseId;
            }
            $parameters = array_merge($parameters, $courseScope['parameters']);

            $query = $conn->prepare(
                'SELECT s.roll_number, s.first_name, s.last_name,
                        c.course_code, c.course_name, ' . $percentageSelect . '
                 FROM course_enrollments ce
                 JOIN students s ON s.id = ce.student_id
                 JOIN courses c ON c.id = ce.course_id
                 LEFT JOIN attendance a
                   ON a.student_id = ce.student_id
                  AND a.course_id = ce.course_id
                  AND a.attendance_date >= ?
                  AND a.attendance_date < ?
                 WHERE 1 = 1' . $whereCourse . $courseScope['sql'] . '
                 GROUP BY s.id, s.roll_number, s.first_name, s.last_name,
                          c.id, c.course_code, c.course_name
                 ORDER BY s.last_name, s.first_name, s.roll_number, c.course_code'
            );
            $query->execute($parameters);
            $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($report === 'student') {
            $courseScope = portal_course_scope_clause($conn, 'a.course_id');
            $query = $conn->prepare(
                'SELECT c.course_code, c.course_name, ' . $percentageSelect . '
                 FROM attendance a
                 JOIN courses c ON c.id = a.course_id
                 WHERE a.student_id = ?
                   AND a.attendance_date >= ?
                   AND a.attendance_date <= ?' . $courseScope['sql'] . '
                 GROUP BY c.id, c.course_code, c.course_name
                 ORDER BY c.course_code'
            );
            $query->execute(array_merge([$studentId, $fromDate, $toDate], $courseScope['parameters']));
            $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($report === 'course') {
            $courseScope = portal_course_scope_clause($conn, 'a.course_id');
            $query = $conn->prepare(
                'SELECT s.roll_number, s.first_name, s.last_name, ' . $percentageSelect . '
                 FROM attendance a
                 JOIN students s ON s.id = a.student_id
                 WHERE a.course_id = ?
                   AND a.attendance_date >= ?
                   AND a.attendance_date <= ?' . $courseScope['sql'] . '
                 GROUP BY s.id, s.roll_number, s.first_name, s.last_name
                 ORDER BY s.last_name, s.first_name, s.roll_number'
            );
            $query->execute(array_merge([$courseId, $fromDate, $toDate], $courseScope['parameters']));
            $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (PDOException $e) {
        log_database_failure($e, 'Attendance report query');
        $reportError = true;
    }
}

$renderRate = static function (mixed $value): string {
    return $value === null ? 'N/A' : portal_escape($value) . '%';
};
$renderStatusSummary = static function (array $row) use ($renderRate): void {
    ?>
    <p class="muted">
        Present: <?= (int) $row['present_count'] ?> |
        Absent: <?= (int) $row['absent_count'] ?> |
        Late: <?= (int) $row['late_count'] ?> |
        Excused: <?= (int) $row['excused_count'] ?> |
        Attendance: <?= $renderRate($row['attendance_percentage']) ?>
    </p>
    <?php
};

render_admin_page_start('Reports', 'reports');
?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= portal_escape($error) ?></div>
<?php endforeach; ?>
<?php if ($reportError): ?>
    <div class="notice error" role="alert">The report could not be generated. Please try again later.</div>
<?php endif; ?>

<section class="panel report-filters no-print">
    <h2>Choose a Report</h2>
    <div class="report-grid">
        <form class="report-filter" method="get" action="reports.php">
            <fieldset>
                <legend>Daily attendance</legend>
                <input type="hidden" name="report" value="daily">
                <div class="form-field">
                    <label for="daily_date">Date</label>
                    <input id="daily_date" type="date" name="date" value="<?= portal_escape(is_string($selectedDate) ? $selectedDate : $today) ?>" required>
                </div>
                <div class="form-field">
                    <label for="daily_course">Course (optional)</label>
                    <select id="daily_course" name="course_id">
                        <option value=""><?= $_SESSION['role'] === 'faculty' ? 'All assigned courses' : 'All courses' ?></option>
                        <?php foreach ($courses as $course): ?>
                            <option value="<?= (int) $course['id'] ?>"
                                <?= $report === 'daily' && $courseId === (int) $course['id'] ? 'selected' : '' ?>>
                                <?= portal_escape($course['course_code'] . ' - ' . $course['course_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button class="button top-gap" type="submit">Run Daily Report</button>
            </fieldset>
        </form>

        <form class="report-filter" method="get" action="reports.php">
            <fieldset>
                <legend>Monthly attendance</legend>
                <input type="hidden" name="report" value="monthly">
                <div class="form-field">
                    <label for="monthly_month">Month</label>
                    <input id="monthly_month" type="month" name="month"
                        value="<?= portal_escape(is_string($selectedMonth) ? $selectedMonth : $currentMonth) ?>" required>
                </div>
                <div class="form-field">
                    <label for="monthly_course">Course (optional)</label>
                    <select id="monthly_course" name="course_id">
                        <option value=""><?= $_SESSION['role'] === 'faculty' ? 'All assigned courses' : 'All courses' ?></option>
                        <?php foreach ($courses as $course): ?>
                            <option value="<?= (int) $course['id'] ?>"
                                <?= $report === 'monthly' && $courseId === (int) $course['id'] ? 'selected' : '' ?>>
                                <?= portal_escape($course['course_code'] . ' - ' . $course['course_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button class="button top-gap" type="submit">Run Monthly Report</button>
            </fieldset>
        </form>

        <form class="report-filter" method="get" action="reports.php">
            <fieldset>
                <legend>Student-wise attendance</legend>
                <input type="hidden" name="report" value="student">
                <div class="form-field">
                    <label for="student_search">Search by name or roll number</label>
                    <input id="student_search" name="student_search" type="search" maxlength="80"
                        value="<?= portal_escape($studentSearch) ?>">
                </div>
                <div class="form-field">
                    <label for="student_id">Student</label>
                    <select id="student_id" name="student_id" required>
                        <option value="">Choose student</option>
                        <?php foreach ($students as $student): ?>
                            <option value="<?= (int) $student['id'] ?>"
                                <?= $report === 'student' && $studentId === (int) $student['id'] ? 'selected' : '' ?>>
                                <?= portal_escape($student['roll_number'] . ' - ' . $student['first_name'] . ' ' . $student['last_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-field">
                    <label for="student_from">From</label>
                    <input id="student_from" type="date" name="from" value="<?= portal_escape(is_string($fromDate) ? $fromDate : '') ?>" required>
                </div>
                <div class="form-field">
                    <label for="student_to">To</label>
                    <input id="student_to" type="date" name="to" value="<?= portal_escape(is_string($toDate) ? $toDate : '') ?>" required>
                </div>
                <button class="button top-gap" type="submit">Run Student Report</button>
            </fieldset>
        </form>

        <form class="report-filter" method="get" action="reports.php">
            <fieldset>
                <legend>Course-wise attendance</legend>
                <input type="hidden" name="report" value="course">
                <div class="form-field">
                    <label for="course_id">Course</label>
                    <select id="course_id" name="course_id" required>
                        <option value="">Choose course</option>
                        <?php foreach ($courses as $course): ?>
                            <option value="<?= (int) $course['id'] ?>"
                                <?= $report === 'course' && $courseId === (int) $course['id'] ? 'selected' : '' ?>>
                                <?= portal_escape($course['course_code'] . ' - ' . $course['course_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-field">
                    <label for="course_from">From</label>
                    <input id="course_from" type="date" name="from" value="<?= portal_escape(is_string($fromDate) ? $fromDate : '') ?>" required>
                </div>
                <div class="form-field">
                    <label for="course_to">To</label>
                    <input id="course_to" type="date" name="to" value="<?= portal_escape(is_string($toDate) ? $toDate : '') ?>" required>
                </div>
                <button class="button top-gap" type="submit">Run Course Report</button>
            </fieldset>
        </form>
    </div>
    <p class="muted top-gap">
        Attendance rate counts Present and Late as attended and excludes Excused records from the denominator.
        Rates are based on saved attendance records, not scheduled timetable sessions.
    </p>
</section>

<?php if ($report !== '' && $errors === [] && !$reportError): ?>
    <section class="panel">
        <h2>
            <?php
            $reportTitles = [
                'daily' => 'Daily Attendance',
                'monthly' => 'Monthly Student Attendance',
                'student' => 'Student-wise Attendance by Course',
                'course' => 'Course-wise Attendance by Student',
            ];
            echo portal_escape($reportTitles[$report]);
            ?>
        </h2>
        <div class="report-toolbar no-print">
            <p class="muted">
                <?= $report === 'monthly'
                    ? portal_escape($monthDate->format('F Y')) . ($selectedCourse === null ? ' | All courses' : ' | ' . portal_escape($selectedCourse['course_code']))
                    : 'Generated from saved attendance records' ?>
            </p>
            <button type="button" class="button secondary" onclick="window.print()">Print report</button>
        </div>
        <?php if ($report === 'daily'): ?>
            <p class="muted">
                Date: <?= portal_escape($selectedDate) ?>
                <?= $selectedCourse === null ? ' | All courses' : ' | ' . portal_escape($selectedCourse['course_code']) ?>
            </p>
            <?php if ((int) $summary['marked_count'] === 0): ?>
                <p>No attendance records found for this date and filter.</p>
            <?php else: ?>
                <?php $renderStatusSummary($summary); ?>
                <div class="table-wrap">
                    <table class="admin-table">
                        <thead>
                            <tr><th>Course</th><th>USN</th><th>Student</th><th>Status</th><th>Marked by</th><th>Marked at</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <td><?= portal_escape($row['course_code'] . ' - ' . $row['course_name']) ?></td>
                                    <td><?= portal_escape($row['roll_number']) ?></td>
                                    <td><?= portal_escape($row['first_name'] . ' ' . $row['last_name']) ?></td>
                                    <td><?= portal_escape($row['status']) ?></td>
                                    <td><?= portal_escape($row['marked_by_username']) ?></td>
                                    <td><?= portal_escape($row['marked_at']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php elseif ($rows === []): ?>
            <p>No attendance records found for this report.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead>
                        <tr>
                            <?php if ($report === 'monthly'): ?>
                                <th>Course</th><th>USN</th><th>Student</th>
                            <?php elseif ($report === 'student'): ?>
                                <th>Course</th>
                            <?php else: ?>
                                <th>USN</th><th>Student</th>
                            <?php endif; ?>
                            <th>Present</th><th>Absent</th><th>Late</th><th>Excused</th><th>Attendance rate</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <?php if ($report === 'monthly'): ?>
                                    <td><?= portal_escape($row['course_code'] . ' - ' . $row['course_name']) ?></td>
                                    <td><?= portal_escape($row['roll_number']) ?></td>
                                    <td><?= portal_escape($row['first_name'] . ' ' . $row['last_name']) ?></td>
                                <?php elseif ($report === 'student'): ?>
                                    <td><?= portal_escape($row['course_code'] . ' - ' . $row['course_name']) ?></td>
                                <?php else: ?>
                                    <td><?= portal_escape($row['roll_number']) ?></td>
                                    <td><?= portal_escape($row['first_name'] . ' ' . $row['last_name']) ?></td>
                                <?php endif; ?>
                                <td><?= (int) $row['present_count'] ?></td>
                                <td><?= (int) $row['absent_count'] ?></td>
                                <td><?= (int) $row['late_count'] ?></td>
                                <td><?= (int) $row['excused_count'] ?></td>
                                <td><?= $renderRate($row['attendance_percentage']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php render_admin_page_end(); ?>
