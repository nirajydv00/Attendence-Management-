<?php

require_once __DIR__ . '/session.php';

$studentUserId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
if (
    ($_SESSION['role'] ?? null) !== 'student'
    || !is_int($studentUserId)
    || $studentUserId < 1
) {
    header('Location: ../login.php');
    exit;
}

session_csrf_token();

try {
    require_once __DIR__ . '/database.php';
    $studentQuery = $conn->prepare(
        "SELECT s.id, s.roll_number, s.first_name, s.last_name,
                s.email, s.department, s.created_at
         FROM users u
         JOIN students s ON s.id = u.student_id
         WHERE u.id = ? AND u.role = 'student' AND u.is_active = 1
         LIMIT 1"
    );
    $studentQuery->execute([$studentUserId]);
    $student = $studentQuery->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    log_database_failure($e, 'Student portal identity query');
    http_response_code(503);
    exit('Student information is temporarily unavailable.');
} catch (RuntimeException $e) {
    error_log('Student portal database initialization failed.');
    http_response_code(503);
    exit('Student information is temporarily unavailable.');
}

if ($student === false) {
    unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['role']);
    session_regenerate_id(true);
    header('Location: ../login.php');
    exit;
}

function student_csrf_token(): string
{
    return session_csrf_token();
}

function student_verify_csrf_token(mixed $submittedToken): bool
{
    return session_verify_csrf_token($submittedToken);
}

function student_escape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
