<?php

if (session_status() === PHP_SESSION_NONE) {
    $httpsEnabled = isset($_SERVER['HTTPS'])
        && $_SERVER['HTTPS'] !== ''
        && strtolower((string) $_SERVER['HTTPS']) !== 'off';

    if (
        ini_set('session.use_strict_mode', '1') === false
        || ini_set('session.use_only_cookies', '1') === false
    ) {
        error_log('Unable to enforce secure PHP session settings.');
        throw new RuntimeException('Secure session configuration is unavailable.');
    }

    if (!session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $httpsEnabled,
        'httponly' => true,
        'samesite' => 'Lax',
    ])) {
        error_log('Unable to configure secure PHP session cookies.');
        throw new RuntimeException('Secure session configuration is unavailable.');
    }

    session_start();
}

function session_csrf_token(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function session_verify_csrf_token(mixed $submittedToken): bool
{
    $sessionToken = $_SESSION['csrf_token'] ?? null;

    return is_string($sessionToken)
        && is_string($submittedToken)
        && hash_equals($sessionToken, $submittedToken);
}
