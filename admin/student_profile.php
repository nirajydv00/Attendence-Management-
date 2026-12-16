<?php
require_once __DIR__ . '/../config/admin_auth.php';
require_once __DIR__ . '/_layout.php';

try {
    require_once __DIR__ . '/../config/database.php';

    if (!student_account_schema_ready($conn)) {
        http_response_code(503);
        exit('Student account migration is pending. Apply it only after verifying a database backup.');
    }
} catch (PDOException $e) {
    log_database_failure($e, 'Student profile schema check');
    http_response_code(503);
    exit('Student management is temporarily unavailable.');
} catch (RuntimeException $e) {
    error_log('Student profile database initialization failed.');
    http_response_code(503);
    exit('Student management is temporarily unavailable.');
}

$idInput = $_GET['id'] ?? '';
$studentId = is_string($idInput) ? filter_var($idInput, FILTER_VALIDATE_INT) : false;

if (!is_int($studentId) || $studentId < 1) {
    http_response_code(400);
    exit('Invalid student identifier.');
}

try {
    $studentQuery = $conn->prepare(
        'SELECT s.id, s.roll_number, s.first_name, s.last_name,
                s.email, s.department, s.created_at,
                u.username, u.is_active
         FROM students s
         LEFT JOIN users u
           ON u.student_id = s.id AND u.role = \'student\'
         WHERE s.id = ?
         LIMIT 1'
    );
    $studentQuery->execute([$studentId]);
    $student = $studentQuery->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    log_database_failure($e, 'Student profile query');
    http_response_code(503);
    exit('Student details are temporarily unavailable.');
}

if ($student === false) {
    http_response_code(404);
    exit('Student not found.');
}

$flashMessage = $_SESSION['student_flash'] ?? '';
unset($_SESSION['student_flash']);

render_admin_page_start('Student Profile', 'students');
?>
<?php if ($flashMessage !== ''): ?>
    <div class="notice success" role="status"><?= admin_escape($flashMessage) ?></div>
<?php endif; ?>

<section class="panel">
    <div class="toolbar">
        <div>
            <h2><?= admin_escape($student['first_name'] . ' ' . $student['last_name']) ?></h2>
            <p class="muted">Student profile and account status</p>
        </div>
        <div class="actions">
            <a class="button" href="student_form.php?id=<?= $studentId ?>">Edit Student</a>
            <a class="button secondary" href="student_account.php?id=<?= $studentId ?>">Account Management</a>
            <a class="button danger" href="student_delete.php?id=<?= $studentId ?>">Delete Student</a>
        </div>
    </div>

    <dl class="details-grid">
        <div class="detail">
            <dt>USN</dt>
            <dd><?= admin_escape($student['roll_number']) ?></dd>
        </div>
        <div class="detail">
            <dt>Name</dt>
            <dd><?= admin_escape($student['first_name'] . ' ' . $student['last_name']) ?></dd>
        </div>
        <div class="detail">
            <dt>Email</dt>
            <dd><?= admin_escape($student['email'] ?? '') ?: '-' ?></dd>
        </div>
        <div class="detail">
            <dt>Department</dt>
            <dd><?= admin_escape($student['department'] ?? '') ?: '-' ?></dd>
        </div>
        <div class="detail">
            <dt>Login username</dt>
            <dd><?= admin_escape($student['username'] ?? '') ?: 'Account not created' ?></dd>
        </div>
        <div class="detail">
            <dt>Account status</dt>
            <dd>
                <?php if ($student['is_active'] === null): ?>
                    Not linked
                <?php elseif ((int) $student['is_active'] === 1): ?>
                    Active
                <?php else: ?>
                    Inactive
                <?php endif; ?>
            </dd>
        </div>
        <div class="detail">
            <dt>Record created</dt>
            <dd><?= admin_escape($student['created_at']) ?></dd>
        </div>
    </dl>
</section>
<?php render_admin_page_end(); ?>
