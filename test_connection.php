<?php

$remoteAddress = $_SERVER['REMOTE_ADDR'] ?? '';

if (!in_array($remoteAddress, ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit;
}

$connectionError = null;

try {
    require __DIR__ . '/config/database.php';
    $conn->query('SELECT 1');
} catch (PDOException $e) {
    log_database_failure($e, 'Database connection test');
    $connectionError = 'Database connection failed. Check your database settings and make sure MySQL is running.';
} catch (RuntimeException $e) {
    error_log('Database connection test failed.');
    $connectionError = 'Database connection failed. Check your database settings and make sure MySQL is running.';
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Database Connection Test</title>
</head>
<body>
    <?php if ($connectionError === null): ?>
        <p>Database Connected Successfully!</p>
    <?php else: ?>
        <p><?= htmlspecialchars($connectionError, ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
</body>
</html>
