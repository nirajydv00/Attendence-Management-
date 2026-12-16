<?php

function render_admin_page_start(string $title, string $activePage): void
{
    $escape = static fn (mixed $value): string => htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    $safeTitle = $escape($title);
    $safeUsername = $escape($_SESSION['username'] ?? 'Admin');
    $safeCsrfToken = $escape($_SESSION['csrf_token'] ?? '');
    $isFaculty = ($_SESSION['role'] ?? null) === 'faculty';
    $isAdmin = ($_SESSION['role'] ?? null) === 'admin';
    $isCoordinator = ($_SESSION['role'] ?? null) === 'coordinator';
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
    <aside class="sidebar" id="app-sidebar" aria-label="Primary navigation">
        <div class="sidebar-heading">
            <div class="logo">
                <span class="logo-mark" aria-hidden="true">A</span>
                <span>Attendance <small><?= $isFaculty ? 'Faculty' : ($isCoordinator ? 'Coordinator' : 'Admin') ?></small></span>
            </div>
            <button class="sidebar-close" type="button" data-nav-close aria-label="Close navigation">
                <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-close"></use></svg>
            </button>
        </div>
        <nav class="sidebar-nav">
            <?php if (!$isCoordinator): ?>
                <a href="dashboard.php"<?= $activePage === 'dashboard' ? ' class="active" aria-current="page"' : '' ?>>
                    <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-dashboard"></use></svg>
                    <span>Dashboard</span>
                </a>
            <?php endif; ?>
            <?php if ($isAdmin): ?>
                <a href="students.php"<?= $activePage === 'students' ? ' class="active" aria-current="page"' : '' ?>>
                    <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-students"></use></svg>
                    <span>Students</span>
                </a>
                <a href="faculty.php"<?= $activePage === 'faculty' ? ' class="active" aria-current="page"' : '' ?>>
                    <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-faculty"></use></svg>
                    <span>Faculty</span>
                </a>
                <a href="courses.php"<?= $activePage === 'courses' ? ' class="active" aria-current="page"' : '' ?>>
                    <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-courses"></use></svg>
                    <span>Courses</span>
                </a>
                <a href="faculty_courses.php"<?= $activePage === 'faculty_courses' ? ' class="active" aria-current="page"' : '' ?>>
                    <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-assignments"></use></svg>
                    <span>Faculty Courses</span>
                </a>
                <a href="timetable.php"<?= $activePage === 'timetable' ? ' class="active" aria-current="page"' : '' ?>>
                    <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-calendar"></use></svg>
                    <span>Timetable</span>
                </a>
            <?php endif; ?>
            <a href="attendance.php"<?= $activePage === 'attendance' ? ' class="active" aria-current="page"' : '' ?>>
                <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-attendance"></use></svg>
                <span>Attendance</span>
            </a>
            <?php if (!$isCoordinator): ?>
                <a href="reports.php"<?= $activePage === 'reports' ? ' class="active" aria-current="page"' : '' ?>>
                    <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-reports"></use></svg>
                    <span>Reports</span>
                </a>
            <?php endif; ?>
            <?php if ($isFaculty): ?>
                <a href="../faculty/courses.php"<?= $activePage === 'faculty_courses' ? ' class="active" aria-current="page"' : '' ?>>
                    <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-courses"></use></svg>
                    <span>My Courses</span>
                </a>
                <a href="../faculty/records.php"<?= $activePage === 'attendance_records' ? ' class="active" aria-current="page"' : '' ?>>
                    <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-history"></use></svg>
                    <span>Attendance Records</span>
                </a>
                <a href="../faculty/timetable.php"<?= $activePage === 'faculty_timetable' ? ' class="active" aria-current="page"' : '' ?>>
                    <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-calendar"></use></svg>
                    <span>My Timetable</span>
                </a>
                <a href="../faculty/profile.php"<?= $activePage === 'profile' ? ' class="active" aria-current="page"' : '' ?>>
                    <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-profile"></use></svg>
                    <span>Profile</span>
                </a>
            <?php endif; ?>
            <?php if ($isAdmin): ?>
                <a href="requests.php"<?= $activePage === 'requests' ? ' class="active" aria-current="page"' : '' ?>>
                    <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-requests"></use></svg>
                    <span>Student Requests</span>
                </a>
                <a href="attendance_history.php"<?= $activePage === 'attendance_history' ? ' class="active" aria-current="page"' : '' ?>>
                    <svg class="nav-icon" aria-hidden="true"><use href="../images/icons.svg#icon-history"></use></svg>
                    <span>Attendance History</span>
                </a>
            <?php endif; ?>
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
                    <p class="topbar-context"><?= $isFaculty ? 'Faculty workspace' : ($isCoordinator ? 'Attendance desk' : 'Administration') ?></p>
                    <h1><?= $safeTitle ?></h1>
                    <p class="welcome">Welcome back, <?= $safeUsername ?>.</p>
                </div>
            </div>
        </header>
<?php
}

function render_admin_page_end(): void
{
    ?>
    </main>
    <script src="../js/app.js" defer></script>
</body>
</html>
<?php
}
