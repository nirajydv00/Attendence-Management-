<?php
require_once __DIR__ . '/../config/faculty_auth.php';
require_once __DIR__ . '/../config/attendance_analytics.php';
require_once __DIR__ . '/_layout.php';

try {
    $attendanceThreshold = attendance_warning_threshold();
} catch (RuntimeException $e) {
    error_log('Attendance warning threshold configuration is invalid.');
    http_response_code(500);
    exit('Attendance dashboard configuration is invalid.');
}
$today = date('Y-m-d');
$dayOfWeek = (int) date('N');
$weekdays = [
    1 => 'Monday',
    2 => 'Tuesday',
    3 => 'Wednesday',
    4 => 'Thursday',
    5 => 'Friday',
    6 => 'Saturday',
    7 => 'Sunday',
];
$courses = [];
$lowAttendanceStudents = [];
$todaySchedule = [];
$pendingRequests = 0;
$unmarkedStudents = 0;
$unmarkedCountReady = false;
$timetableReady = false;
$requestsReady = false;
$databaseError = false;

try {
    require_once __DIR__ . '/../config/database.php';
    $facultyUserId = (int) $_SESSION['user_id'];

    $courseQuery = $conn->prepare(
        "SELECT c.id, c.course_code, c.course_name,
                COUNT(DISTINCT ce.student_id) AS enrolled_students,
                COUNT(DISTINCT att.student_id) AS marked_today
         FROM faculty_course_assignments a
         JOIN users u ON u.id = a.faculty_user_id
                    AND u.role = 'faculty' AND u.is_active = 1
         JOIN courses c ON c.id = a.course_id
         LEFT JOIN course_enrollments ce ON ce.course_id = c.id
         LEFT JOIN attendance att
           ON att.course_id = c.id
          AND att.attendance_date = ?
          AND att.student_id = ce.student_id
         WHERE a.faculty_user_id = ?
         GROUP BY c.id, c.course_code, c.course_name
         ORDER BY c.course_code"
    );
    $courseQuery->execute([$today, $facultyUserId]);
    $courses = $courseQuery->fetchAll(PDO::FETCH_ASSOC);

    $lowAttendanceQuery = $conn->prepare(
        "                SELECT c.id AS course_id, c.course_code, c.course_name,
                s.roll_number, s.first_name, s.last_name,
                SUM(CASE WHEN att.status IN ('Present', 'Late') THEN 1 ELSE 0 END)
                    AS attended_count,
                COUNT(CASE WHEN att.status IN ('Present', 'Absent', 'Late') THEN 1 END)
                    AS eligible_count,
                ROUND(
                    100 * SUM(CASE WHEN att.status IN ('Present', 'Late') THEN 1 ELSE 0 END)
                    / NULLIF(COUNT(CASE WHEN att.status IN ('Present', 'Absent', 'Late') THEN 1 END), 0),
                    1
                ) AS attendance_percentage
         FROM faculty_course_assignments a
         JOIN users u ON u.id = a.faculty_user_id
                    AND u.role = 'faculty' AND u.is_active = 1
         JOIN course_enrollments ce ON ce.course_id = a.course_id
         JOIN students s ON s.id = ce.student_id
         JOIN courses c ON c.id = a.course_id
         LEFT JOIN attendance att
           ON att.course_id = ce.course_id
          AND att.student_id = ce.student_id
         WHERE a.faculty_user_id = ?
         GROUP BY c.id, c.course_code, c.course_name,
                  s.id, s.roll_number, s.first_name, s.last_name
         HAVING COUNT(CASE WHEN att.status IN ('Present', 'Absent', 'Late') THEN 1 END) > 0
            AND 100 * SUM(CASE WHEN att.status IN ('Present', 'Late') THEN 1 ELSE 0 END)
                / COUNT(CASE WHEN att.status IN ('Present', 'Absent', 'Late') THEN 1 END) < ?
         ORDER BY attendance_percentage, s.roll_number
         LIMIT 10"
    );
    $lowAttendanceQuery->execute([$facultyUserId, $attendanceThreshold]);
    $lowAttendanceStudents = $lowAttendanceQuery->fetchAll(PDO::FETCH_ASSOC);

    $tableCheck = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $tableCheck->execute(['faculty_timetable']);
    $timetableReady = (int) $tableCheck->fetchColumn() === 1;
    if ($timetableReady) {
        $unmarkedQuery = $conn->prepare(
            "SELECT COUNT(*)
             FROM (
                 SELECT DISTINCT ce.course_id, ce.student_id
                 FROM faculty_timetable t
                 JOIN faculty_course_assignments a
                   ON a.faculty_user_id = t.faculty_user_id
                  AND a.course_id = t.course_id
                 JOIN users u ON u.id = t.faculty_user_id
                            AND u.role = 'faculty' AND u.is_active = 1
                 JOIN course_enrollments ce ON ce.course_id = t.course_id
                 WHERE t.faculty_user_id = ? AND t.day_of_week = ?
             ) scheduled
             LEFT JOIN attendance att
               ON att.course_id = scheduled.course_id
              AND att.student_id = scheduled.student_id
              AND att.attendance_date = ?
             WHERE att.id IS NULL"
        );
        $unmarkedQuery->execute([$facultyUserId, $dayOfWeek, $today]);
        $unmarkedStudents = (int) $unmarkedQuery->fetchColumn();
        $unmarkedCountReady = true;

        $scheduleQuery = $conn->prepare(
            "SELECT t.start_time, t.end_time, t.classroom,
                    c.id AS course_id, c.course_code, c.course_name
             FROM faculty_timetable t
             JOIN faculty_course_assignments a
               ON a.faculty_user_id = t.faculty_user_id
              AND a.course_id = t.course_id
             JOIN users u ON u.id = t.faculty_user_id
                        AND u.role = 'faculty' AND u.is_active = 1
             JOIN courses c ON c.id = t.course_id
             WHERE t.faculty_user_id = ? AND t.day_of_week = ?
             ORDER BY t.start_time, c.course_code"
        );
        $scheduleQuery->execute([$facultyUserId, $dayOfWeek]);
        $todaySchedule = $scheduleQuery->fetchAll(PDO::FETCH_ASSOC);
    }

    $tableCheck->execute(['student_requests']);
    $requestsReady = (int) $tableCheck->fetchColumn() === 1;
    if ($requestsReady) {
        $requestQuery = $conn->prepare(
            "SELECT COUNT(*)
             FROM student_requests r
             JOIN faculty_course_assignments a ON a.course_id = r.course_id
             JOIN users u ON u.id = a.faculty_user_id
                        AND u.role = 'faculty' AND u.is_active = 1
             WHERE a.faculty_user_id = ?
               AND r.request_type = 'attendance_correction'
               AND r.status = 'Pending'"
        );
        $requestQuery->execute([$facultyUserId]);
        $pendingRequests = (int) $requestQuery->fetchColumn();
    }
} catch (PDOException $e) {
    log_database_failure($e, 'Faculty dashboard');
    $databaseError = true;
} catch (RuntimeException $e) {
    error_log('Faculty dashboard database initialization failed.');
    $databaseError = true;
}

$enrolledStudents = array_sum(array_map(
    static fn (array $course): int => (int) $course['enrolled_students'],
    $courses
));
render_faculty_page_start('Faculty Dashboard', 'dashboard');
?>
<?php if ($databaseError): ?>
    <div class="notice error" role="alert">
        Some faculty dashboard information could not be loaded. Please try again later.
    </div>
<?php endif; ?>

<section class="welcome-banner" aria-label="Faculty welcome">
    <div>
        <p class="eyebrow"><?= portal_escape(date('l, F j, Y')) ?></p>
        <h2>Your teaching overview</h2>
        <p>Review your assigned courses, take attendance, and support students who need help.</p>
    </div>
    <a class="button button-light" href="../admin/attendance.php?date=<?= portal_escape($today) ?>">
        Mark attendance
    </a>
</section>

<section class="overview-strip faculty-overview" aria-label="Faculty summary">
    <article class="overview-card">
        <span class="overview-label">Assigned courses</span>
        <strong><?= $databaseError ? '—' : number_format(count($courses)) ?></strong>
        <span class="overview-caption">Admin-managed assignments</span>
    </article>
    <article class="overview-card">
        <span class="overview-label">Enrolled students</span>
        <strong><?= $databaseError ? '—' : number_format($enrolledStudents) ?></strong>
        <span class="overview-caption">Across assigned courses</span>
    </article>
    <article class="overview-card">
        <span class="overview-label">Today's unmarked</span>
        <strong><?= $databaseError || !$unmarkedCountReady ? '—' : number_format($unmarkedStudents) ?></strong>
        <span class="overview-caption">
            <?= $unmarkedCountReady ? 'Students in courses scheduled today' : 'Requires timetable entries' ?>
        </span>
    </article>
    <article class="overview-card">
        <span class="overview-label">Pending requests</span>
        <strong><?= $databaseError || !$requestsReady ? '—' : number_format($pendingRequests) ?></strong>
        <span class="overview-caption"><?= !$requestsReady ? 'Requests module not installed' : 'Attendance corrections' ?></span>
        <?php if ($requestsReady): ?>
            <a href="requests.php">Review correction requests</a>
        <?php endif; ?>
    </article>
</section>

<div class="analytics-grid">
    <section class="panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">Course workload</p>
                <h2>My assigned courses</h2>
            </div>
            <a class="button secondary" href="courses.php">View all courses</a>
        </div>
        <?php if ($databaseError): ?>
            <p class="muted">Course assignments are temporarily unavailable.</p>
        <?php elseif ($courses === []): ?>
            <p class="muted">No courses have been assigned to your faculty account.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead>
                        <tr><th>Course</th><th>Enrolled</th><th>Marked today</th><th>Action</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($courses as $course): ?>
                            <tr>
                                <td>
                                    <strong><?= portal_escape($course['course_code']) ?></strong>
                                    <br><?= portal_escape($course['course_name']) ?>
                                </td>
                                <td><?= number_format((int) $course['enrolled_students']) ?></td>
                                <td><?= number_format((int) $course['marked_today']) ?></td>
                                <td>
                                    <a class="button" href="../admin/attendance.php?course_id=<?= (int) $course['id'] ?>&amp;date=<?= portal_escape($today) ?>">
                                        Take attendance
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">Today</p>
                <h2><?= portal_escape($weekdays[$dayOfWeek]) ?>'s timetable</h2>
            </div>
            <a class="button secondary" href="timetable.php">Full timetable</a>
        </div>
        <?php if ($databaseError): ?>
            <p class="muted">Today's timetable is temporarily unavailable.</p>
        <?php elseif (!$timetableReady): ?>
            <p class="muted">Timetable entries will appear after the faculty-module migration is applied.</p>
        <?php elseif ($todaySchedule === []): ?>
            <p class="muted">No classes are scheduled for today.</p>
        <?php else: ?>
            <ul class="dashboard-schedule">
                <?php foreach ($todaySchedule as $entry): ?>
                    <li>
                        <strong><?= portal_escape(substr((string) $entry['start_time'], 0, 5)) ?>
                            – <?= portal_escape(substr((string) $entry['end_time'], 0, 5)) ?></strong>
                        <span><?= portal_escape($entry['course_code'] . ' - ' . $entry['course_name']) ?></span>
                        <span class="muted"><?= portal_escape($entry['classroom']) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<section class="panel">
    <div class="panel-heading">
        <div>
            <p class="eyebrow">Student support</p>
            <h2>Low-attendance alerts</h2>
            <p class="muted">
                Students below the configured <?= portal_escape(number_format($attendanceThreshold, 1)) ?>% threshold.
                Present and Late count as attended; Excused records are excluded.
            </p>
        </div>
        <a class="button secondary" href="../admin/reports.php">Attendance reports</a>
    </div>
    <?php if ($databaseError): ?>
        <p class="muted">Attendance alerts are temporarily unavailable.</p>
    <?php elseif ($lowAttendanceStudents === []): ?>
        <p class="muted">No students with recorded attendance are below the warning threshold.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="admin-table">
                <thead>
                    <tr><th>Student</th><th>Course</th><th>Attended</th><th>Eligible classes</th><th>Attendance</th><th>Action</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($lowAttendanceStudents as $student): ?>
                        <tr>
                            <td>
                                <?= portal_escape($student['first_name'] . ' ' . $student['last_name']) ?>
                                <br><span class="muted"><?= portal_escape($student['roll_number']) ?></span>
                            </td>
                            <td><?= portal_escape($student['course_code'] . ' - ' . $student['course_name']) ?></td>
                            <td><?= number_format((int) $student['attended_count']) ?></td>
                            <td><?= number_format((int) $student['eligible_count']) ?></td>
                            <td><?= portal_escape(number_format((float) $student['attendance_percentage'], 1)) ?>%</td>
                            <td>
                                <a class="button secondary" href="../admin/attendance.php?course_id=<?= (int) $student['course_id'] ?>">View course</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php render_faculty_page_end(); ?>
