<?php

require_once __DIR__ . '/session.php';

$portalUserId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
$portalRole = $_SESSION['role'] ?? null;

if (
    !is_int($portalUserId)
    || $portalUserId < 1
    || !in_array($portalRole, ['admin', 'faculty', 'coordinator'], true)
) {
    header('Location: ../login.php');
    exit;
}

// Fail closed: every protected portal request must verify the
// current account status in the database.
try {
    require_once __DIR__ . '/database.php';

    $activeAccountQuery = $conn->prepare(
        'SELECT id FROM users
         WHERE id = ? AND role = ? AND is_active = 1
         LIMIT 1'
    );
    $activeAccountQuery->execute([$portalUserId, $portalRole]);

    if ($activeAccountQuery->fetchColumn() === false) {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: ../login.php');
        exit;
    }
} catch (Throwable $e) {
    if ($e instanceof PDOException) {
        log_database_failure($e, 'Portal active-account validation');
    } else {
        error_log('Portal active-account validation could not initialize.');
    }

    http_response_code(503);
    exit('Portal authentication is temporarily unavailable. Please try again later.');
}

session_csrf_token();

function portal_csrf_token(): string
{
    return session_csrf_token();
}

function portal_verify_csrf_token(mixed $submittedToken): bool
{
    return session_verify_csrf_token($submittedToken);
}

function portal_escape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function portal_faculty_course_ids(PDO $conn): array
{
    if (($_SESSION['role'] ?? null) !== 'faculty') {
        return [];
    }

    $accountQuery = $conn->prepare(
        "SELECT id
         FROM users
         WHERE id = ? AND role = 'faculty' AND is_active = 1
         LIMIT 1"
    );
    $accountQuery->execute([(int) $_SESSION['user_id']]);
    if ($accountQuery->fetchColumn() === false) {
        return [];
    }

    $assignmentQuery = $conn->prepare(
        'SELECT course_id
         FROM faculty_course_assignments
         WHERE faculty_user_id = ?
         ORDER BY course_id'
    );
    $assignmentQuery->execute([(int) $_SESSION['user_id']]);
    return array_map('intval', $assignmentQuery->fetchAll(PDO::FETCH_COLUMN));
}

function portal_course_scope_clause(PDO $conn, string $courseColumn): array
{
    if (in_array($_SESSION['role'] ?? null, ['admin', 'coordinator'], true)) {
        return ['sql' => '', 'parameters' => []];
    }
    if (
        ($_SESSION['role'] ?? null) !== 'faculty'
        || preg_match('/\A(?:[a-z][a-z0-9_]*\.)?[a-z][a-z0-9_]*\z/i', $courseColumn) !== 1
    ) {
        return ['sql' => ' AND 1 = 0', 'parameters' => []];
    }

    $courseIds = portal_faculty_course_ids($conn);
    if ($courseIds === []) {
        return ['sql' => ' AND 1 = 0', 'parameters' => []];
    }

    return [
        'sql' => ' AND ' . $courseColumn . ' IN (' . implode(',', array_fill(0, count($courseIds), '?')) . ')',
        'parameters' => $courseIds,
    ];
}

function portal_course_is_authorized(PDO $conn, int $courseId): bool
{
    if (in_array($_SESSION['role'] ?? null, ['admin', 'coordinator'], true)) {
        return true;
    }
    if (($_SESSION['role'] ?? null) !== 'faculty') {
        return false;
    }

    $assignmentQuery = $conn->prepare(
        "SELECT 1
         FROM faculty_course_assignments a
         JOIN users u ON u.id = a.faculty_user_id
         WHERE a.faculty_user_id = ?
           AND a.course_id = ?
           AND u.role = 'faculty'
           AND u.is_active = 1
         LIMIT 1"
    );
    $assignmentQuery->execute([(int) $_SESSION['user_id'], $courseId]);
    return $assignmentQuery->fetchColumn() !== false;
}
