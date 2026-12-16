<?php
require_once __DIR__ . '/../config/faculty_auth.php';
require_once __DIR__ . '/_layout.php';

$entries = [];
$tableReady = false;
$databaseError = false;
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
        $query = $conn->prepare(
            'SELECT t.day_of_week, t.start_time, t.end_time, t.classroom,
                    c.course_code, c.course_name
             FROM faculty_timetable t
             JOIN courses c ON c.id = t.course_id
             JOIN users u ON u.id = t.faculty_user_id
             WHERE t.faculty_user_id = ? AND u.role = \'faculty\' AND u.is_active = 1
             ORDER BY t.day_of_week, t.start_time, c.course_code'
        );
        $query->execute([(int) $_SESSION['user_id']]);
        $entries = $query->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    log_database_failure($e, 'Faculty timetable');
    $databaseError = true;
} catch (RuntimeException $e) {
    error_log('Faculty timetable database initialization failed.');
    $databaseError = true;
}

render_faculty_page_start('My Timetable', 'timetable');
?>
<?php if ($databaseError): ?>
    <div class="notice error" role="alert">Your timetable could not be loaded.</div>
<?php elseif (!$tableReady): ?>
    <div class="notice info" role="status">Weekly timetable entries will appear after the approved faculty-module migration is applied.</div>
<?php elseif ($entries === []): ?>
    <section class="panel"><p class="muted">No timetable entries have been assigned to you.</p></section>
<?php else: ?>
    <section class="panel">
        <div class="table-wrap">
            <table class="admin-table">
                <thead><tr><th>Day</th><th>Time</th><th>Course</th><th>Classroom</th></tr></thead>
                <tbody>
                    <?php foreach ($entries as $entry): ?>
                        <tr>
                            <td><?= portal_escape($weekdays[(int) $entry['day_of_week']] ?? 'Unknown') ?></td>
                            <td><?= portal_escape(substr((string) $entry['start_time'], 0, 5)) ?>–<?= portal_escape(substr((string) $entry['end_time'], 0, 5)) ?></td>
                            <td><?= portal_escape($entry['course_code'] . ' - ' . $entry['course_name']) ?></td>
                            <td><?= portal_escape($entry['classroom']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
<?php render_faculty_page_end(); ?>
