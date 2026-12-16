<?php
require_once __DIR__ . '/../config/admin_auth.php';
try {
    require_once __DIR__ . '/../config/database.php';
} catch (RuntimeException $e) {
    error_log('Faculty account database initialization failed.');
    http_response_code(503);
    exit('Faculty account status is temporarily unavailable.');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method Not Allowed');
}

if (!admin_verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Invalid request token.');
}

$idInput = $_POST['id'] ?? '';
$actionInput = $_POST['action'] ?? '';
$facultyId = is_string($idInput) ? filter_var($idInput, FILTER_VALIDATE_INT) : false;
$action = is_string($actionInput) ? $actionInput : '';

if (!is_int($facultyId) || $facultyId < 1 || !in_array($action, ['activate', 'deactivate'], true)) {
    http_response_code(400);
    exit('Invalid faculty account action.');
}

try {
    $activeColumnQuery = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = ?
           AND column_name = ?'
    );
    $activeColumnQuery->execute(['users', 'is_active']);
    if ((int) $activeColumnQuery->fetchColumn() === 0) {
        http_response_code(503);
        exit('Faculty activation requires an approved users.is_active schema change.');
    }

    $accountQuery = $conn->prepare(
        "SELECT id FROM users WHERE id = ? AND role IN ('faculty', 'coordinator')"
    );
    $accountQuery->execute([$facultyId]);
    if ($accountQuery->fetchColumn() === false) {
        http_response_code(404);
        exit('Faculty account not found.');
    }

    $active = $action === 'activate' ? 1 : 0;
    $update = $conn->prepare(
        "UPDATE users SET is_active = ? WHERE id = ? AND role IN ('faculty', 'coordinator')"
    );
    $update->execute([$active, $facultyId]);

    $_SESSION['faculty_flash'] = $active === 1
        ? 'Staff account activated.'
        : 'Staff account deactivated.';
    header('Location: faculty.php');
    exit;
} catch (PDOException $e) {
    log_database_failure($e, 'Faculty account activation');
    http_response_code(503);
    exit('Faculty account status could not be changed.');
} catch (RuntimeException $e) {
    error_log('Faculty account status update failed.');
    http_response_code(503);
    exit('Faculty account status could not be changed.');
}
