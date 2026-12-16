<?php

function render_faculty_page_start(string $title, string $activePage): void
{
    $safeTitle = portal_escape($title);
    $safeUsername = portal_escape($_SESSION['username'] ?? 'Faculty');
    $safeCsrfToken = portal_escape(portal_csrf_token());
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $safeTitle ?> | Attendance Management</title>
    <link rel="stylesheet" href="../css/admin.css">
</head>
<body class="app-body">
    <a class="skip-link" href="#main-content">Skip to content</a>
    <div class="sidebar-scrim" data-nav-close aria-hidden="true"></div>
    <aside class="sidebar" id="app-sidebar" aria-label="Faculty navigation">
        <div class="sidebar-heading">
            <div class="logo">
                <span class="logo-mark" aria-hidden="true">A</span>
                <span>Attendance <small>Faculty</small></span>
            </div>
            <button class="sidebar-close" type="button" data-nav-close aria-label="Close navigation">
                <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-close"></use></svg>
            </button>
        </div>
        <nav class="sidebar-nav">
            <a href="dashboard.php"<?= $activePage === 'dashboard' ? ' class="active" aria-current="page"' : '' ?>>
                <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-dashboard"></use></svg>
                <span>Dashboard</span>
            </a>
            <a href="courses.php"<?= $activePage === 'courses' ? ' class="active" aria-current="page"' : '' ?>>
                <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-courses"></use></svg>
                <span>My Courses</span>
            </a>
            <a href="../admin/attendance.php"<?= $activePage === 'attendance' ? ' class="active" aria-current="page"' : '' ?>>
                <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-attendance"></use></svg>
                <span>Mark Attendance</span>
            </a>
            <a href="records.php"<?= $activePage === 'records' ? ' class="active" aria-current="page"' : '' ?>>
                <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-history"></use></svg>
                <span>Attendance Records</span>
            </a>
            <a href="requests.php"<?= $activePage === 'requests' ? ' class="active" aria-current="page"' : '' ?>>
                <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-requests"></use></svg>
                <span>Correction Requests</span>
            </a>
            <a href="../admin/reports.php"<?= $activePage === 'reports' ? ' class="active" aria-current="page"' : '' ?>>
                <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-reports"></use></svg>
                <span>Reports</span>
            </a>
            <a href="timetable.php"<?= $activePage === 'timetable' ? ' class="active" aria-current="page"' : '' ?>>
                <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-calendar"></use></svg>
                <span>My Timetable</span>
            </a>
            <a href="profile.php"<?= $activePage === 'profile' ? ' class="active" aria-current="page"' : '' ?>>
                <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-profile"></use></svg>
                <span>Profile</span>
            </a>
        </nav>
        <form class="sidebar-logout" action="../logout.php" method="post">
            <input type="hidden" name="csrf_token" value="<?= $safeCsrfToken ?>">
            <button type="submit">
                <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-logout"></use></svg>
                <span>Sign out</span>
            </button>
        </form>
    </aside>
    <main class="main" id="main-content">
        <header class="topbar">
            <div class="topbar-leading">
                <button class="nav-toggle" type="button" data-nav-toggle aria-expanded="false" aria-controls="app-sidebar">
                    <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-menu"></use></svg>
                    <span class="sr-only">Open navigation</span>
                </button>
                <div>
                    <p class="topbar-context">Faculty workspace</p>
                    <h1><?= $safeTitle ?></h1>
                    <p class="welcome">Welcome back, <?= $safeUsername ?>.</p>
                </div>
            </div>
        </header>
<?php
}

function render_faculty_page_end(): void
{
    ?>
    </main>
    <script src="../js/app.js" defer></script>
</body>
</html>
<?php
}
