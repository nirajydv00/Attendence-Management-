<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="A clear, reliable portal for managing student attendance.">
    <title>Attendance Management System</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body class="home-page">
<header class="site-header">
    <a class="site-brand" href="index.php">
        <span class="site-brand-mark" aria-hidden="true">A</span>
        <span>Attendance Management</span>
    </a>
    <nav class="site-nav" aria-label="Main navigation">
        <a href="index.php" aria-current="page">Home</a>
        <a href="#features">Features</a>
        <a class="site-nav-cta" href="login.php">Sign in</a>
    </nav>
</header>

<main class="home-main">
    <section class="hero">
        <div class="hero-copy">
            <span class="hero-kicker">
                <svg class="icon" aria-hidden="true"><use href="images/icons.svg#icon-shield"></use></svg>
                Clear, reliable attendance workflows
            </span>
            <h1>Attendance management, made simple.</h1>
            <p>
                A shared space for administrators, faculty and students to manage,
                record and review attendance.
            </p>
            <div class="hero-actions">
                <a class="btn-primary" href="login.php">Sign in to your portal</a>
                <a class="btn-secondary" href="#features">Explore the system</a>
            </div>
        </div>
        <div class="hero-aside" aria-label="Portal overview">
            <article class="hero-feature">
                <span class="icon" aria-hidden="true">
                    <svg><use href="images/icons.svg#icon-dashboard"></use></svg>
                </span>
                <div>
                    <h2>Admin workspace</h2>
                    <p>Manage students, faculty, courses and attendance reports.</p>
                </div>
            </article>
            <article class="hero-feature">
                <span class="icon" aria-hidden="true">
                    <svg><use href="images/icons.svg#icon-attendance"></use></svg>
                </span>
                <div>
                    <h2>Faculty tools</h2>
                    <p>Work with assigned courses and record attendance securely.</p>
                </div>
            </article>
            <article class="hero-feature">
                <span class="icon" aria-hidden="true">
                    <svg><use href="images/icons.svg#icon-profile"></use></svg>
                </span>
                <div>
                    <h2>Student portal</h2>
                    <p>Review saved attendance and submit requests for staff review.</p>
                </div>
            </article>
        </div>
    </section>

    <section class="features" id="features">
        <div class="section-heading">
            <p class="eyebrow">One connected system</p>
            <h2>Tools for every role</h2>
            <p>Each portal presents the features and records relevant to its users.</p>
        </div>
        <div class="feature-grid">
            <article class="feature-card">
                <span class="icon" aria-hidden="true">
                    <svg><use href="images/icons.svg#icon-assignments"></use></svg>
                </span>
                <h3>Administration</h3>
                <p>Manage accounts, courses, assignments, records and reporting.</p>
            </article>
            <article class="feature-card">
                <span class="icon" aria-hidden="true">
                    <svg><use href="images/icons.svg#icon-courses"></use></svg>
                </span>
                <h3>Faculty</h3>
                <p>Access assigned courses, mark attendance and review course records.</p>
            </article>
            <article class="feature-card">
                <span class="icon" aria-hidden="true">
                    <svg><use href="images/icons.svg#icon-requests"></use></svg>
                </span>
                <h3>Students</h3>
                <p>View personal attendance history and follow submitted requests.</p>
            </article>
        </div>
    </section>
</main>

<footer class="site-footer">
    <p>&copy; 2026 Student Attendance Management System</p>
</footer>
</body>
</html>
