<?php
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/login_rate_limit.php';

$csrfToken = session_csrf_token();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$error = '';
$csrfValid = $method !== 'POST'
    || session_verify_csrf_token($_POST['csrf_token'] ?? null);
if (!$csrfValid) {
    http_response_code(403);
    $error = 'Invalid request token. Please refresh the page and try again.';
}
$databaseReady = true;

if ($csrfValid) {
    try {
        require_once __DIR__ . '/config/database.php';
    } catch (RuntimeException $e) {
        error_log('Login database initialization failed.');
        $databaseReady = false;
    }
}

$usernameInput = $_POST['username'] ?? '';
$username = is_string($usernameInput) ? trim($usernameInput) : '';
$passwordInput = $_POST['password'] ?? '';
$password = is_string($passwordInput) ? $passwordInput : '';

if ($method === 'POST' && $csrfValid) {
    if (!$databaseReady) {
        $error = 'Login is temporarily unavailable. Please check the database configuration.';
    } elseif ($username === '' || $password === '') {
        $error = 'Please enter username and password.';
    } else {
        try {
            $attempt = run_limited_login_attempt(
                $_SERVER['REMOTE_ADDR'] ?? 'unknown',
                static function () use ($conn, $username, $password): ?array {
                    $activeColumnQuery = $conn->prepare(
                        'SELECT COUNT(*)
                         FROM information_schema.columns
                         WHERE table_schema = DATABASE()
                           AND table_name = ?
                           AND column_name = ?'
                    );
                    $activeColumnQuery->execute(['users', 'is_active']);
                    $hasActiveColumn = (int) $activeColumnQuery->fetchColumn() > 0;

                    $userFields = 'id, username, password_hash, role';
                    if ($hasActiveColumn) {
                        $userFields .= ', is_active';
                    }

                    $userSql = 'SELECT ' . $userFields . ' FROM users WHERE username = ?';
                    if ($hasActiveColumn) {
                        $userSql .= ' AND is_active = 1';
                    }
                    $userSql .= ' LIMIT 1';

                    $stmt = $conn->prepare($userSql);
                    $stmt->execute([$username]);
                    $user = $stmt->fetch(PDO::FETCH_ASSOC);

                    if ($user && password_verify($password, $user['password_hash'])) {
                        return $user;
                    }

                    return null;
                }
            );

            if ($attempt['limited']) {
                $minutes = (int) ceil($attempt['retry_after'] / 60);
                $error = 'Too many failed login attempts. Try again in '
                    . $minutes
                    . ' minutes.';
            } elseif ($attempt['user'] !== null) {
                $user = $attempt['user'];

                if (in_array($user['role'], ['admin', 'faculty', 'student', 'coordinator'], true)) {
                    session_regenerate_id(true);

                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['username'] = $user['username'];
                    $_SESSION['role'] = $user['role'];

                    if ($user['role'] === 'admin') {
                        header('Location: admin/dashboard.php');
                        exit;
                    }

                    if ($user['role'] === 'faculty') {
                        header('Location: faculty/dashboard.php');
                    } elseif ($user['role'] === 'coordinator') {
                        header('Location: admin/attendance.php');
                    } else {
                        header('Location: student/dashboard.php');
                    }
                    exit;
                }
                $error = 'Invalid user role.';
            } else {
                $error = 'Invalid username or password.';
            }
        } catch (PDOException $e) {
            log_database_failure($e, 'Login query');
            $error = 'Login is temporarily unavailable. Please check the database configuration.';
        } catch (RuntimeException $e) {
            error_log('Login rate limiting failed.');
            $error = 'Login is temporarily unavailable. Please try again later.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Attendance Management - Login</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body class="login-page">
<main class="login-shell">
    <a class="login-brand" href="index.php">
        <span class="site-brand-mark" aria-hidden="true">A</span>
        <span>Attendance Management</span>
    </a>
    <section class="login-box" aria-labelledby="login-heading">
        <h1 id="login-heading">Welcome back</h1>
        <p class="subtitle">Sign in to your attendance portal</p>

        <?php if ($error !== ''): ?>
            <p class="error" role="alert">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </p>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <label for="username">Username</label>
            <input
                type="text"
                id="username"
                name="username"
                placeholder="Enter username"
                value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>"
                autocomplete="username"
                required
            >

            <label for="password">Password</label>
            <input
                type="password"
                id="password"
                name="password"
                placeholder="Enter password"
                autocomplete="current-password"
                required
            >

            <button type="submit">Sign in</button>
        </form>
    </section>
    <a class="login-back" href="index.php">Return to home</a>
</main>
</body>
</html>
