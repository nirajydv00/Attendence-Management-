<?php
require_once __DIR__ . '/../config/faculty_auth.php';
require_once __DIR__ . '/_layout.php';

$courses = [];
$databaseError = false;

try {
    require_once __DIR__ . '/../config/database.php';
    $courseQuery = $conn->prepare(
        'SELECT c.id, c.course_code, c.course_name, a.assigned_at,
                COUNT(DISTINCT ce.student_id) AS enrolled_students,
                COUNT(DISTINCT att.id) AS attendance_records
         FROM faculty_course_assignments a
         JOIN users u ON u.id = a.faculty_user_id
                    AND u.role = \'faculty\' AND u.is_active = 1
         JOIN courses c ON c.id = a.course_id
         LEFT JOIN course_enrollments ce ON ce.course_id = c.id
         LEFT JOIN attendance att ON att.course_id = c.id
         WHERE a.faculty_user_id = ?
         GROUP BY c.id, c.course_code, c.course_name, a.assigned_at
         ORDER BY c.course_code'
    );
    $courseQuery->execute([(int) $_SESSION['user_id']]);
    $courses = $courseQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    log_database_failure($e, 'Faculty course list');
    $databaseError = true;
} catch (RuntimeException $e) {
    error_log('Faculty course database initialization failed.');
    $databaseError = true;
}

render_faculty_page_start('My Courses', 'courses');
?>
<?php if ($databaseError): ?>
    <div class="notice error" role="alert">Your assigned courses could not be loaded.</div>
<?php elseif ($courses === []): ?>
    <section class="panel">
        <h2>No courses assigned</h2>
        <p class="muted">An Administrator must assign courses before they appear here.</p>
    </section>
<?php else: ?>
    <section class="panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">Admin-managed assignments</p>
                <h2><?= count($courses) ?> assigned course(s)</h2>
            </div>
        </div>
        <div class="table-wrap">
            <table class="admin-table">
                <thead>
                    <tr><th>Course</th><th>Enrolled students</th><th>Attendance records</th><th>Assigned</th><th>Action</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($courses as $course): ?>
                        <tr>
                            <td>
                                <strong><?= portal_escape($course['course_code']) ?></strong>
                                <br><?= portal_escape($course['course_name']) ?>
                            </td>
                            <td><?= number_format((int) $course['enrolled_students']) ?></td>
                            <td><?= number_format((int) $course['attendance_records']) ?></td>
                            <td><?= portal_escape($course['assigned_at']) ?></td>
                            <td>
                                <a class="button" href="../admin/attendance.php?course_id=<?= (int) $course['id'] ?>">
                                    Mark attendance
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
<?php render_faculty_page_end(); ?>
