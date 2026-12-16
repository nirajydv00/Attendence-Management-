<?php
require_once __DIR__ . '/config/session.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method Not Allowed');
}

$sessionToken = $_SESSION['csrf_token'] ?? null;
$requestToken = $_POST['csrf_token'] ?? null;

if (
    !is_string($sessionToken)
    || $sessionToken === ''
    || !is_string($requestToken)
    || !hash_equals($sessionToken, $requestToken)
) {
    http_response_code(403);
    exit('Invalid request token.');
}

$_SESSION = [];

if (!session_destroy()) {
    error_log('Unable to destroy the session during logout.');
    http_response_code(500);
    exit('Unable to log out. Please try again.');
}

if (ini_get('session.use_cookies')) {
    $cookieParams = session_get_cookie_params();
    $cookieExpired = setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $cookieParams['path'],
        'domain' => $cookieParams['domain'],
        'secure' => $cookieParams['secure'],
        'httponly' => $cookieParams['httponly'],
        'samesite' => $cookieParams['samesite'] ?? 'Lax',
    ]);

    if (!$cookieExpired) {
        error_log('Unable to expire the session cookie during logout.');
    }
}

header('Location: login.php');
exit;
