<?php

require_once __DIR__ . '/session.php';

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? null) !== 'admin'
) {
    header('Location: ../login.php');
    exit;
}

session_csrf_token();

function admin_csrf_token(): string
{
    return session_csrf_token();
}

function admin_verify_csrf_token(mixed $submittedToken): bool
{
    return session_verify_csrf_token($submittedToken);
}

function admin_escape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function admin_valid_text(string $value, int $maxLength, bool $required = false): bool
{
    if (
        preg_match('//u', $value) !== 1
        || preg_match('/[\x00-\x1F\x7F]/u', $value) === 1
    ) {
        return false;
    }

    $length = preg_match_all('/./us', $value);

    return $length !== false
        && $length <= $maxLength
        && (!$required || $length > 0);
}

function student_account_schema_ready(PDO $conn): bool
{
    $columnQuery = $conn->prepare(
        'SELECT column_name, column_type
         FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = ?
           AND column_name IN (?, ?, ?)'
    );
    $columnQuery->execute(['users', 'role', 'student_id', 'is_active']);
    $columns = $columnQuery->fetchAll(PDO::FETCH_KEY_PAIR);

    if (
        !isset($columns['role'], $columns['student_id'], $columns['is_active'])
        || !str_contains($columns['role'], "'student'")
    ) {
        return false;
    }

    $uniqueQuery = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.statistics
         WHERE table_schema = DATABASE()
           AND table_name = ?
           AND index_name = ?
           AND non_unique = 0
           AND column_name = ?'
    );
    $uniqueQuery->execute(['users', 'uq_users_student_id', 'student_id']);

    $foreignKeyQuery = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.key_column_usage
         WHERE constraint_schema = DATABASE()
           AND table_name = ?
           AND column_name = ?
           AND referenced_table_name = ?
           AND referenced_column_name = ?'
    );
    $foreignKeyQuery->execute(['users', 'student_id', 'students', 'id']);

    return (int) $uniqueQuery->fetchColumn() > 0
        && (int) $foreignKeyQuery->fetchColumn() > 0;
}
