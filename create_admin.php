<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/config/database.php';

$username = getenv('ADMIN_USERNAME') ?: 'admin';
$password = getenv('ADMIN_PASSWORD');

if ($password === false || $password === '') {
    fwrite(STDERR, "Set ADMIN_PASSWORD before creating the admin account.\n");
    exit(1);
}

$check = $conn->prepare('SELECT id FROM users WHERE username = ?');
$check->execute([$username]);

if ($check->fetch()) {
    fwrite(STDERR, "Admin account already exists.\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);
$stmt = $conn->prepare(
    "INSERT INTO users (username, password_hash, role) VALUES (?, ?, 'admin')"
);
$stmt->execute([$username, $hash]);

fwrite(STDOUT, "Admin account created successfully.\n");
