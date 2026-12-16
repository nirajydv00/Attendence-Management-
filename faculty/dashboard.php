<?php
require_once __DIR__ . '/../config/session.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? null) !== 'faculty') {
    header('Location: ../login.php');
    exit;
}

header('Location: ../admin/dashboard.php');
exit;
?>
