<?php

require_once __DIR__ . '/portal_auth.php';

if (($_SESSION['role'] ?? null) !== 'faculty') {
    http_response_code(403);
    exit('Faculty access only.');
}
