<?php
require_once __DIR__ . '/../config/student_auth.php';
require_once __DIR__ . '/../config/attendance_analytics.php';
require_once __DIR__ . '/_layout.php';

try {
    $attendanceThreshold = attendance_warning_threshold();
} catch (RuntimeException $e) {
    error_log('Attendance warning threshold configuration is invalid.');
    http_response_code(500);
    exit('Attendance dashboard configuration is invalid.');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Method Not Allowed');
}

$monthInput = $_GET['month'] ?? date('Y-m');
$monthDate = is_string($monthInput)
    ? DateTimeImmutable::createFromFormat('!Y-m', $monthInput)
    : false;
$monthErrors = DateTimeImmutable::getLastErrors();
$monthValid = $monthDate !== false
    && $monthDate->format('Y-m') === $monthInput
    && ($monthErrors === false || ($monthErrors['warning_count'] === 0 && $monthErrors['error_count'] === 0));
$selectedMonth = $monthValid ? $monthDate : new DateTimeImmutable('first day of this month');
$selectedMonth = $selectedMonth->modify('first day of this month');
$monthStart = $selectedMonth->format('Y-m-01');
$nextMonthStart = $selectedMonth->modify('first day of next month')->format('Y-m-d');
$today = date('Y-m-d');
$attendanceStats = null;
$courses = [];
$monthCourses = [];
$calendarRecords = [];
$monthHistory = [];
$recentHistory = [];
$requestUpdates = [];
$requestNotificationsReady = false;
$studentTimetable = [];
$studentTimetableReady = false;
$databaseError = false;

try {
    $statsQuery = $conn->prepare(
        "SELECT COUNT(*) AS marked_count,
                SUM(CASE WHEN status = 'Present' THEN 1 ELSE 0 END) AS present_count,
                SUM(CASE WHEN status = 'Absent' THEN 1 ELSE 0 END) AS absent_count,
                SUM(CASE WHEN status = 'Late' THEN 1 ELSE 0 END) AS late_count,
                SUM(CASE WHEN status = 'Excused' THEN 1 ELSE 0 END) AS excused_count,
                ROUND(
                    100 * SUM(CASE WHEN status IN ('Present', 'Late') THEN 1 ELSE 0 END)
                    / NULLIF(SUM(CASE WHEN status <> 'Excused' THEN 1 ELSE 0 END), 0),
                    1
                ) AS attendance_percentage
         FROM attendance
         WHERE student_id = ?"
    );
    $statsQuery->execute([(int) $student['id']]);
    $attendanceStats = $statsQuery->fetch(PDO::FETCH_ASSOC);

    $courseQuery = $conn->prepare(
        "SELECT c.id, c.course_code, c.course_name,
                COUNT(a.id) AS marked_count,
                SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) AS present_count,
                SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) AS absent_count,
                SUM(CASE WHEN a.status = 'Late' THEN 1 ELSE 0 END) AS late_count,
                SUM(CASE WHEN a.status = 'Excused' THEN 1 ELSE 0 END) AS excused_count,
                ROUND(
                    100 * SUM(CASE WHEN a.status IN ('Present', 'Late') THEN 1 ELSE 0 END)
                    / NULLIF(SUM(CASE WHEN a.status <> 'Excused' THEN 1 ELSE 0 END), 0),
                    1
                ) AS attendance_percentage
         FROM course_enrollments ce
         JOIN courses c ON c.id = ce.course_id
         LEFT JOIN attendance a
           ON a.student_id = ce.student_id
          AND a.course_id = ce.course_id
         WHERE ce.student_id = ?
         GROUP BY c.id, c.course_code, c.course_name
         ORDER BY c.course_code"
    );
    $courseQuery->execute([(int) $student['id']]);
    $courses = $courseQuery->fetchAll(PDO::FETCH_ASSOC);

    $monthCourseQuery = $conn->prepare(
        "SELECT c.id, c.course_code, c.course_name,
                COUNT(a.id) AS marked_count,
                SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) AS present_count,
                SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) AS absent_count,
                SUM(CASE WHEN a.status = 'Late' THEN 1 ELSE 0 END) AS late_count,
                SUM(CASE WHEN a.status = 'Excused' THEN 1 ELSE 0 END) AS excused_count,
                ROUND(
                    100 * SUM(CASE WHEN a.status IN ('Present', 'Late') THEN 1 ELSE 0 END)
                    / NULLIF(SUM(CASE WHEN a.status <> 'Excused' THEN 1 ELSE 0 END), 0),
                    1
                ) AS attendance_percentage
         FROM course_enrollments ce
         JOIN courses c ON c.id = ce.course_id
         LEFT JOIN attendance a
           ON a.student_id = ce.student_id
          AND a.course_id = ce.course_id
          AND a.attendance_date >= ?
          AND a.attendance_date < ?
         WHERE ce.student_id = ?
         GROUP BY c.id, c.course_code, c.course_name
         ORDER BY c.course_code"
    );
    $monthCourseQuery->execute([$monthStart, $nextMonthStart, (int) $student['id']]);
    $monthCourses = $monthCourseQuery->fetchAll(PDO::FETCH_ASSOC);

    $calendarQuery = $conn->prepare(
        'SELECT attendance_date, status, COUNT(*) AS record_count
         FROM attendance
         WHERE student_id = ? AND attendance_date >= ? AND attendance_date < ?
         GROUP BY attendance_date, status'
    );
    $calendarQuery->execute([(int) $student['id'], $monthStart, $nextMonthStart]);
    foreach ($calendarQuery->fetchAll(PDO::FETCH_ASSOC) as $record) {
        $calendarRecords[$record['attendance_date']][$record['status']] = (int) $record['record_count'];
    }

    $monthHistoryQuery = $conn->prepare(
        'SELECT a.attendance_date, a.status, c.course_code, c.course_name
         FROM attendance a
         JOIN courses c ON c.id = a.course_id
         WHERE a.student_id = ? AND a.attendance_date >= ? AND a.attendance_date < ?
         ORDER BY a.attendance_date DESC, c.course_code'
    );
    $monthHistoryQuery->execute([(int) $student['id'], $monthStart, $nextMonthStart]);
    $monthHistory = $monthHistoryQuery->fetchAll(PDO::FETCH_ASSOC);

    $recentQuery = $conn->prepare(
        'SELECT a.attendance_date, a.status, c.course_code, c.course_name
         FROM attendance a
         JOIN courses c ON c.id = a.course_id
         WHERE a.student_id = ?
         ORDER BY a.attendance_date DESC, a.id DESC
         LIMIT 10'
    );
    $recentQuery->execute([(int) $student['id']]);
    $recentHistory = $recentQuery->fetchAll(PDO::FETCH_ASSOC);

    $timetableCheck = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $timetableCheck->execute(['faculty_timetable']);
    $studentTimetableReady = (int) $timetableCheck->fetchColumn() === 1;
    if ($studentTimetableReady) {
        $timetableQuery = $conn->prepare(
            "SELECT t.day_of_week, t.start_time, t.end_time, t.classroom,
                    c.course_code, c.course_name
             FROM faculty_timetable t
             JOIN course_enrollments ce
               ON ce.course_id = t.course_id AND ce.student_id = ?
             JOIN courses c ON c.id = t.course_id
             JOIN users u ON u.id = t.faculty_user_id
                        AND u.role = 'faculty' AND u.is_active = 1
             ORDER BY t.day_of_week, t.start_time, c.course_code"
        );
        $timetableQuery->execute([(int) $student['id']]);
        $studentTimetable = $timetableQuery->fetchAll(PDO::FETCH_ASSOC);
    }

    $requestTableCheck = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $requestTableCheck->execute(['student_requests']);
    $requestNotificationsReady = (int) $requestTableCheck->fetchColumn() === 1;
    if ($requestNotificationsReady) {
        $requestUpdatesQuery = $conn->prepare(
            "SELECT r.request_type, r.status, r.reviewed_at, r.review_notes,
                    c.course_code
             FROM student_requests r
             LEFT JOIN courses c ON c.id = r.course_id
             WHERE r.student_id = ?
               AND r.status IN ('Approved', 'Rejected')
               AND r.reviewed_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 30 DAY)
             ORDER BY r.reviewed_at DESC, r.id DESC
             LIMIT 5"
        );
        $requestUpdatesQuery->execute([(int) $student['id']]);
        $requestUpdates = $requestUpdatesQuery->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    log_database_failure($e, 'Student dashboard attendance queries');
    $databaseError = true;
}

$firstDay = $selectedMonth->modify('first day of this month');
$calendarCells = array_fill(0, (int) $firstDay->format('N') - 1, null);
for ($day = 1; $day <= (int) $firstDay->format('t'); $day++) {
    $calendarCells[] = $day;
}
while (count($calendarCells) % 7 !== 0) {
    $calendarCells[] = null;
}

$renderAttendanceStatus = static function (mixed $percentage) use ($attendanceThreshold): string {
    if ($percentage === null) {
        return 'No attendance data';
    }
    return (float) $percentage >= $attendanceThreshold
        ? 'Good Attendance'
        : 'Low Attendance Warning';
};
$overallPercentage = $attendanceStats['attendance_percentage'] ?? null;
$overallStatusClass = $overallPercentage === null
    ? 'notice info'
    : ((float) $overallPercentage < $attendanceThreshold ? 'notice error' : 'notice success');
$presentCount = (int) ($attendanceStats['present_count'] ?? 0);
$absentCount = (int) ($attendanceStats['absent_count'] ?? 0);
$lateCount = (int) ($attendanceStats['late_count'] ?? 0);
$eligibleCount = $presentCount + $absentCount + $lateCount;
$targetClasses = attendance_consecutive_classes_to_threshold(
    $presentCount,
    $absentCount,
    $lateCount,
    $attendanceThreshold
);
$weekdays = [
    1 => 'Monday',
    2 => 'Tuesday',
    3 => 'Wednesday',
    4 => 'Thursday',
    5 => 'Friday',
    6 => 'Saturday',
    7 => 'Sunday',
];

render_student_page_start('Student Dashboard', 'dashboard');
?>
<?php if (!$monthValid): ?>
    <div class="notice info" role="status">Invalid month selected; showing the current month.</div>
<?php endif; ?>
<?php if ($databaseError): ?>
    <div class="notice error" role="alert">Attendance information is temporarily unavailable.</div>
<?php endif; ?>
<?php if (!$databaseError): ?>
    <section class="panel student-notifications" aria-labelledby="student-notifications-heading">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">Updates</p>
                <h2 id="student-notifications-heading">Notifications</h2>
            </div>
            <a class="button secondary" href="requests.php">My requests</a>
        </div>
        <?php if ($overallPercentage !== null && (float) $overallPercentage < $attendanceThreshold): ?>
            <p class="notice error" role="status">
                Your overall attendance is below the <?= student_escape(number_format($attendanceThreshold, 1)) ?>% warning threshold.
            </p>
        <?php endif; ?>
        <?php if (!$requestNotificationsReady): ?>
            <p class="muted">Request updates are unavailable until the student-portal migration is applied.</p>
        <?php elseif ($requestUpdates === []): ?>
            <p class="muted">No recent request decisions.</p>
        <?php else: ?>
            <ul class="student-notification-list">
                <?php foreach ($requestUpdates as $requestUpdate): ?>
                    <li>
                        <strong class="request-status status-<?= strtolower(student_escape($requestUpdate['status'])) ?>">
                            <?= student_escape($requestUpdate['status']) ?>
                        </strong>
                        <span>
                            <?= student_escape(ucwords(str_replace('_', ' ', $requestUpdate['request_type']))) ?>
                            <?= $requestUpdate['course_code'] === null ? '' : ' · ' . student_escape($requestUpdate['course_code']) ?>
                        </span>
                        <time datetime="<?= student_escape($requestUpdate['reviewed_at']) ?>">
                            <?= student_escape($requestUpdate['reviewed_at']) ?>
                        </time>
                        <?php if ($requestUpdate['review_notes'] !== null && $requestUpdate['review_notes'] !== ''): ?>
                            <span class="muted"><?= student_escape($requestUpdate['review_notes']) ?></span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
<?php endif; ?>

<section class="welcome-banner student-welcome">
    <div>
        <p class="eyebrow"><?= student_escape(date('l, F j, Y')) ?></p>
        <h2><?= student_escape($student['first_name'] . ' ' . $student['last_name']) ?></h2>
        <p>USN: <?= student_escape($student['roll_number']) ?></p>
    </div>
    <div class="student-academics">
        <span>Department</span>
        <strong><?= student_escape($student['department'] ?: 'Not provided') ?></strong>
        <span>Email</span>
        <strong><?= student_escape($student['email'] ?: 'Not provided') ?></strong>
    </div>
</section>

<section class="overview-strip student-status-strip" aria-label="My attendance totals">
    <?php foreach ([
        'Present' => 'present_count',
        'Absent' => 'absent_count',
        'Late' => 'late_count',
        'Excused' => 'excused_count',
    ] as $status => $field): ?>
        <article class="overview-card">
            <span class="overview-label"><?= $status ?></span>
            <strong><?= $databaseError || $attendanceStats === null ? '—' : number_format((int) $attendanceStats[$field]) ?></strong>
            <span class="overview-caption">Attendance records</span>
        </article>
    <?php endforeach; ?>
</section>

<section class="panel student-overall">
    <div>
        <p class="eyebrow">Overall attendance</p>
        <h2>
            <?= $databaseError || $attendanceStats === null || $attendanceStats['attendance_percentage'] === null
                ? 'N/A'
                : student_escape($attendanceStats['attendance_percentage']) . '%' ?>
        </h2>
        <p class="<?= $overallStatusClass ?>">
            <?= $databaseError || $attendanceStats === null
                ? 'Attendance status unavailable'
                : student_escape($renderAttendanceStatus($overallPercentage)) ?>
        </p>
    </div>
    <p class="muted">
        Present and Late count as attended. Excused records are excluded from the percentage denominator.
        Attendance percentages use recorded attendance, not necessarily scheduled class sessions.
        Warnings use the configured <?= student_escape(number_format($attendanceThreshold, 1)) ?>% threshold.
    </p>
</section>

<section class="panel student-target-panel" aria-labelledby="attendance-target-heading">
    <div>
        <p class="eyebrow">Attendance target</p>
        <h2 id="attendance-target-heading">Your path to <?= student_escape(number_format($attendanceThreshold, 1)) ?>%</h2>
        <?php if ($databaseError || $attendanceStats === null): ?>
            <p class="muted">Your target calculation is temporarily unavailable.</p>
        <?php elseif ($eligibleCount === 0): ?>
            <p class="muted">No eligible attendance is recorded yet. Attend upcoming classes to build your attendance rate.</p>
        <?php elseif ($targetClasses === null): ?>
            <p class="notice error" role="status">
                Reaching 100% requires no further absences; a finite number of attended classes cannot offset recorded absences.
            </p>
        <?php elseif ($targetClasses === 0): ?>
            <p class="notice success" role="status">You have met the configured attendance target.</p>
        <?php else: ?>
            <p class="notice info" role="status">
                Attend the next <?= number_format($targetClasses) ?> eligible
                <?= $targetClasses === 1 ? 'class' : 'classes' ?> consecutively to reach the configured target.
            </p>
        <?php endif; ?>
    </div>
    <p class="muted">
        Estimate assumes each upcoming class is attended. Present and Late count as attended;
        Excused records are excluded from this calculation.
    </p>
</section>

<section class="panel">
    <div class="panel-heading">
        <div>
            <p class="eyebrow">Weekly schedule</p>
            <h2>My timetable</h2>
        </div>
    </div>
    <?php if ($databaseError): ?>
        <p class="muted">Your timetable is temporarily unavailable.</p>
    <?php elseif (!$studentTimetableReady): ?>
        <p class="muted">Your timetable will appear after the faculty-module migration is applied.</p>
    <?php elseif ($studentTimetable === []): ?>
        <p class="muted">No timetable entries are available for your enrolled courses.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="admin-table">
                <thead><tr><th>Day</th><th>Time</th><th>Course</th><th>Classroom</th></tr></thead>
                <tbody>
                    <?php foreach ($studentTimetable as $entry): ?>
                        <tr>
                            <td><?= student_escape($weekdays[(int) $entry['day_of_week']] ?? 'Unknown') ?></td>
                            <td><?= student_escape(substr((string) $entry['start_time'], 0, 5)) ?>–<?= student_escape(substr((string) $entry['end_time'], 0, 5)) ?></td>
                            <td><?= student_escape($entry['course_code'] . ' - ' . $entry['course_name']) ?></td>
                            <td><?= student_escape($entry['classroom']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="panel">
    <div class="panel-heading calendar-heading">
        <div>
            <p class="eyebrow">Monthly attendance</p>
            <h2><?= student_escape($selectedMonth->format('F Y')) ?></h2>
        </div>
        <nav class="calendar-nav" aria-label="Calendar month navigation">
            <a href="dashboard.php?month=<?= student_escape($selectedMonth->modify('-1 month')->format('Y-m')) ?>" aria-label="Previous month">‹</a>
            <a href="dashboard.php?month=<?= student_escape($selectedMonth->modify('+1 month')->format('Y-m')) ?>" aria-label="Next month">›</a>
        </nav>
    </div>
    <div class="calendar-grid" role="grid" aria-label="<?= student_escape($selectedMonth->format('F Y')) ?>">
        <?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $weekday): ?>
            <span class="calendar-weekday" role="columnheader"><?= $weekday ?></span>
        <?php endforeach; ?>
        <?php foreach ($calendarCells as $day): ?>
            <?php if ($day === null): ?>
                <span class="calendar-empty" aria-hidden="true"></span>
            <?php else: ?>
                <?php
                $dateValue = $selectedMonth->setDate(
                    (int) $selectedMonth->format('Y'),
                    (int) $selectedMonth->format('n'),
                    $day
                )->format('Y-m-d');
                $dateStatuses = $calendarRecords[$dateValue] ?? [];
                $recordCount = array_sum($dateStatuses);
                $statusSummary = implode(', ', array_map(
                    static fn (string $status, int $count): string => $status . ': ' . $count,
                    array_keys($dateStatuses),
                    array_values($dateStatuses)
                ));
                $classes = ['calendar-day'];
                if ($dateValue === $today) {
                    $classes[] = 'is-today';
                }
                if ($recordCount > 0) {
                    $classes[] = 'has-attendance';
                }
                ?>
                <span class="<?= implode(' ', $classes) ?>"
                    role="gridcell"
                    aria-label="<?= student_escape($dateValue) ?><?= $statusSummary === '' ? ', no attendance' : ', ' . student_escape($statusSummary) ?>">
                    <span><?= $day ?></span>
                    <?php if ($recordCount > 0): ?>
                        <span class="calendar-status-markers" aria-hidden="true">
                            <?php foreach ($dateStatuses as $status => $count): ?>
                                <i class="calendar-status-dot calendar-status-<?= strtolower(student_escape($status)) ?>"></i>
                            <?php endforeach; ?>
                        </span>
                        <span class="calendar-indicator"><?= number_format($recordCount) ?></span>
                    <?php endif; ?>
                </span>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
    <div class="calendar-legend">
        <span><i class="legend-dot today-dot"></i> Today</span>
        <span><i class="calendar-status-dot calendar-status-present"></i> Present</span>
        <span><i class="calendar-status-dot calendar-status-absent"></i> Absent</span>
        <span><i class="calendar-status-dot calendar-status-late"></i> Late</span>
        <span><i class="calendar-status-dot calendar-status-excused"></i> Excused</span>
    </div>
</section>

<section class="panel">
    <h2>Subject-wise attendance</h2>
    <?php if ($courses === []): ?>
        <p class="muted">No course enrollments are available.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>Course</th><th>Present</th><th>Absent</th><th>Late</th><th>Excused</th>
                        <th>Attendance</th><th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($courses as $course): ?>
                        <tr>
                            <td><?= student_escape($course['course_code'] . ' - ' . $course['course_name']) ?></td>
                            <td><?= (int) $course['present_count'] ?></td>
                            <td><?= (int) $course['absent_count'] ?></td>
                            <td><?= (int) $course['late_count'] ?></td>
                            <td><?= (int) $course['excused_count'] ?></td>
                            <td><?= $course['attendance_percentage'] === null ? 'N/A' : student_escape($course['attendance_percentage']) . '%' ?></td>
                            <td>
                                <?= student_escape($renderAttendanceStatus($course['attendance_percentage'])) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="panel">
    <h2>Attendance for <?= student_escape($selectedMonth->format('F Y')) ?></h2>
    <?php if ($monthCourses !== []): ?>
        <div class="table-wrap">
            <table class="admin-table">
                <thead>
                    <tr><th>Course</th><th>Present</th><th>Absent</th><th>Late</th><th>Excused</th><th>Monthly rate</th><th>Status</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($monthCourses as $course): ?>
                        <tr>
                            <td><?= student_escape($course['course_code'] . ' - ' . $course['course_name']) ?></td>
                            <td><?= (int) $course['present_count'] ?></td>
                            <td><?= (int) $course['absent_count'] ?></td>
                            <td><?= (int) $course['late_count'] ?></td>
                            <td><?= (int) $course['excused_count'] ?></td>
                            <td><?= $course['attendance_percentage'] === null ? 'N/A' : student_escape($course['attendance_percentage']) . '%' ?></td>
                            <td><?= student_escape($renderAttendanceStatus($course['attendance_percentage'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php if ($monthHistory === []): ?>
        <p class="muted">No attendance records were saved for this month.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="admin-table">
                <thead><tr><th>Date</th><th>Course</th><th>Status</th></tr></thead>
                <tbody>
                    <?php foreach ($monthHistory as $record): ?>
                        <tr>
                            <td><?= student_escape($record['attendance_date']) ?></td>
                            <td><?= student_escape($record['course_code'] . ' - ' . $record['course_name']) ?></td>
                            <td><?= student_escape($record['status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="panel">
    <h2>Recent attendance history</h2>
    <?php if ($recentHistory === []): ?>
        <p class="muted">No attendance records are available yet.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="admin-table">
                <thead><tr><th>Date</th><th>Course</th><th>Status</th></tr></thead>
                <tbody>
                    <?php foreach ($recentHistory as $record): ?>
                        <tr>
                            <td><?= student_escape($record['attendance_date']) ?></td>
                            <td><?= student_escape($record['course_code'] . ' - ' . $record['course_name']) ?></td>
                            <td><?= student_escape($record['status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php render_student_page_end(); ?>
