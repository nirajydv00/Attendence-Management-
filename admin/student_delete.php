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
    log_database_failure($e, 'Student delete schema check');
    http_response_code(503);
    exit('Student management is temporarily unavailable.');
} catch (RuntimeException $e) {
    error_log('Student delete database initialization failed.');
    http_response_code(503);
    exit('Student management is temporarily unavailable.');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$idInput = $method === 'POST' ? ($_POST['id'] ?? '') : ($_GET['id'] ?? '');
$studentId = is_string($idInput) ? filter_var($idInput, FILTER_VALIDATE_INT) : false;

if (!is_int($studentId) || $studentId < 1) {
    http_response_code(400);
    exit('Invalid student identifier.');
}

if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method Not Allowed');
}

if ($method === 'POST' && !admin_verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Invalid request token.');
}

$student = null;
$history = [
    'attendance_count' => 0,
    'enrollment_count' => 0,
    'marked_attendance_count' => 0,
    'attendance_audit_count' => 0,
    'request_count' => 0,
];
$accountId = false;
$errors = [];
$deletionBlocked = false;

try {
    if ($method === 'POST') {
        $conn->beginTransaction();
        $studentQuery = $conn->prepare(
            'SELECT id, roll_number, first_name, last_name
             FROM students WHERE id = ? FOR UPDATE'
        );
    } else {
        $studentQuery = $conn->prepare(
            'SELECT id, roll_number, first_name, last_name
             FROM students WHERE id = ?'
        );
    }
    $studentQuery->execute([$studentId]);
    $student = $studentQuery->fetch(PDO::FETCH_ASSOC);

    if ($student === false) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        http_response_code(404);
        exit('Student not found.');
    }

    $accountQuery = $conn->prepare(
        "SELECT id FROM users WHERE student_id = ? AND role = 'student' LIMIT 1"
    );
    $accountQuery->execute([$studentId]);
    $accountId = $accountQuery->fetchColumn();

    $requestTableCheck = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $requestTableCheck->execute(['student_requests']);
    $hasRequestTable = (int) $requestTableCheck->fetchColumn() === 1;
    $auditTableCheck = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $auditTableCheck->execute(['attendance_audit']);
    $hasAuditTable = (int) $auditTableCheck->fetchColumn() === 1;
    $auditHistoryField = $hasAuditTable
        ? '(SELECT COUNT(*) FROM attendance_audit WHERE student_id = ?) AS attendance_audit_count'
        : '0 AS attendance_audit_count';
    $requestHistoryField = $hasRequestTable
        ? '(SELECT COUNT(*) FROM student_requests WHERE student_id = ?) AS request_count'
        : '0 AS request_count';
    $historyParameters = [$studentId, $studentId, $accountId === false ? null : $accountId];
    if ($hasAuditTable) {
        $historyParameters[] = $studentId;
    }
    if ($hasRequestTable) {
        $historyParameters[] = $studentId;
    }

    $historyQuery = $conn->prepare(
        'SELECT
            (SELECT COUNT(*) FROM attendance WHERE student_id = ?) AS attendance_count,
            (SELECT COUNT(*) FROM course_enrollments WHERE student_id = ?) AS enrollment_count,
            (SELECT COUNT(*) FROM attendance WHERE marked_by = ?) AS marked_attendance_count,
            ' . $auditHistoryField . ',
            ' . $requestHistoryField
    );
    $historyQuery->execute($historyParameters);
    $history = $historyQuery->fetch(PDO::FETCH_ASSOC);

    $hasHistory = (int) $history['attendance_count'] > 0
        || (int) $history['enrollment_count'] > 0
        || (int) $history['marked_attendance_count'] > 0
        || (int) $history['attendance_audit_count'] > 0
        || (int) $history['request_count'] > 0;

    if ($method === 'POST') {
        if ($hasHistory) {
            $conn->rollBack();
            $deletionBlocked = true;
            $errors[] = 'This student has academic, request, or audit history and cannot be permanently deleted. Deactivate the login account instead.';
        } else {
            if ($accountId !== false) {
                $deleteAccount = $conn->prepare(
                    "DELETE FROM users
                     WHERE id = ? AND student_id = ? AND role = 'student'"
                );
                $deleteAccount->execute([(int) $accountId, $studentId]);
            }

            $deleteStudent = $conn->prepare('DELETE FROM students WHERE id = ?');
            $deleteStudent->execute([$studentId]);
            $conn->commit();

            $_SESSION['student_flash'] = 'Student record and linked login account deleted.';
            header('Location: students.php');
            exit;
        }
    } elseif ($conn->inTransaction()) {
        $conn->rollBack();
    }
} catch (PDOException $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }

    log_database_failure($e, 'Student deletion');
    if ($e->getCode() === '23000') {
        $deletionBlocked = true;
        $errors[] = 'The student has linked records and cannot be deleted. Deactivate the login account instead.';
    } else {
        http_response_code(503);
        exit('Student deletion is temporarily unavailable.');
    }
}

render_admin_page_start('Delete Student', 'students');
?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= admin_escape($error) ?></div>
<?php endforeach; ?>

<section class="panel">
    <h2>Confirm Student Deletion</h2>
    <p>
        Student: <strong><?= admin_escape($student['first_name'] . ' ' . $student['last_name']) ?></strong>
        (<?= admin_escape($student['roll_number']) ?>)
    </p>

    <?php if (
        $deletionBlocked
        || (int) $history['attendance_count'] > 0
        || (int) $history['enrollment_count'] > 0
        || (int) $history['marked_attendance_count'] > 0
        || (int) $history['attendance_audit_count'] > 0
        || (int) $history['request_count'] > 0
    ): ?>
        <div class="notice info top-gap">
            Academic history or database relationships prevent permanent deletion.
        </div>
        <div class="form-actions">
            <?php if ($accountId !== false): ?>
                <a class="button secondary" href="student_account.php?id=<?= $studentId ?>">Manage Account</a>
            <?php endif; ?>
            <a class="button secondary" href="student_profile.php?id=<?= $studentId ?>">Back to Profile</a>
        </div>
    <?php else: ?>
        <div class="notice error top-gap">
            This permanently deletes the student record and its linked login account. This cannot be undone.
        </div>
        <form method="post" action="student_delete.php?id=<?= $studentId ?>">
            <input type="hidden" name="csrf_token" value="<?= admin_escape(admin_csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= $studentId ?>">
            <div class="form-actions">
                <button class="button danger" type="submit">Confirm Delete</button>
                <a class="button secondary" href="student_profile.php?id=<?= $studentId ?>">Cancel</a>
            </div>
        </form>
    <?php endif; ?>
</section>
<?php render_admin_page_end(); ?>
