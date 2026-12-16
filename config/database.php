<?php

function log_database_failure(PDOException $exception, string $operation): void
{
    $sqlState = $exception->errorInfo[0] ?? $exception->getCode();

    if (!is_string($sqlState) || preg_match('/\A[A-Z0-9]{5}\z/i', $sqlState) !== 1) {
        $sqlState = 'unknown';
    }

    error_log($operation . ' failed; SQLSTATE=' . $sqlState);
}

$host = getenv('DB_HOST') ?: '127.0.0.1';
$dbname = getenv('DB_NAME') ?: 'attendance_db';
$username = getenv('DB_USER') ?: 'root';
$password = getenv('DB_PASSWORD');

if ($password === false) {
    error_log('Database connection not attempted; DB_PASSWORD is unset.');
    throw new RuntimeException('Set the DB_PASSWORD environment variable before connecting to MySQL.');
}

try {
    $conn = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password
    );
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    log_database_failure($e, 'Database connection');
    throw new RuntimeException(
        'Database connection failed. Check DB_HOST, DB_NAME, DB_USER, and DB_PASSWORD.'
    );
}
