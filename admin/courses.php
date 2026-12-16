<?php
require_once __DIR__ . '/../config/admin_auth.php';
require_once __DIR__ . '/_layout.php';

try {
    require_once __DIR__ . '/../config/database.php';
} catch (RuntimeException $e) {
    error_log('Course database initialization failed.');
    http_response_code(503);
    exit('Courses are temporarily unavailable.');
}

$searchInput = $_GET['q'] ?? '';
$pageInput = $_GET['page'] ?? '1';
$search = is_string($searchInput) ? trim($searchInput) : '';
$page = is_string($pageInput) ? filter_var($pageInput, FILTER_VALIDATE_INT) : false;
$page = is_int($page) && $page > 0 ? $page : 1;
$errors = [];

if (!is_string($searchInput) || !admin_valid_text($search, 120)) {
    $errors[] = 'Search must be valid text up to 120 characters.';
    $search = '';
}

$pageSize = 20;
$totalCourses = 0;
$totalPages = 1;
$courses = [];
$databaseError = false;

try {
    $whereSql = $search === '' ? '' : ' WHERE course_code LIKE :code_search OR course_name LIKE :name_search';
    $parameters = $search === ''
        ? []
        : [
            'code_search' => '%' . $search . '%',
            'name_search' => '%' . $search . '%',
        ];

    $countQuery = $conn->prepare('SELECT COUNT(*) FROM courses' . $whereSql);
    $countQuery->execute($parameters);
    $totalCourses = (int) $countQuery->fetchColumn();
    $totalPages = max(1, (int) ceil($totalCourses / $pageSize));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $pageSize;

    $listQuery = $conn->prepare(
        'SELECT id, course_code, course_name, instructor, created_at
         FROM courses' . $whereSql . '
         ORDER BY course_code
         LIMIT :page_size OFFSET :page_offset'
    );
    foreach ($parameters as $name => $value) {
        $listQuery->bindValue(':' . $name, $value, PDO::PARAM_STR);
    }
    $listQuery->bindValue(':page_size', $pageSize, PDO::PARAM_INT);
    $listQuery->bindValue(':page_offset', $offset, PDO::PARAM_INT);
    $listQuery->execute();
    $courses = $listQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    log_database_failure($e, 'Course list query');
    $databaseError = true;
}

$flashMessage = $_SESSION['course_flash'] ?? '';
unset($_SESSION['course_flash']);
$queryParameters = $search === '' ? [] : ['q' => $search];

render_admin_page_start('Courses', 'courses');
?>
<?php if ($flashMessage !== ''): ?>
    <div class="notice success" role="status"><?= admin_escape($flashMessage) ?></div>
<?php endif; ?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= admin_escape($error) ?></div>
<?php endforeach; ?>

<?php if ($databaseError): ?>
    <div class="notice error" role="alert">Course records could not be loaded. Please try again later.</div>
<?php else: ?>
    <section class="panel">
        <div class="toolbar">
            <div>
                <h2>Course Records</h2>
                <p class="muted"><?= $totalCourses ?> course(s) found</p>
            </div>
            <a class="button" href="course_form.php">Add Course</a>
        </div>

        <form class="filters" method="get" action="courses.php">
            <input
                type="search"
                name="q"
                value="<?= admin_escape($search) ?>"
                placeholder="Search course code or name"
                aria-label="Search course code or name"
            >
            <button type="submit" class="button">Search</button>
            <a class="button secondary" href="courses.php">Clear</a>
        </form>

        <div class="table-wrap">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>Course code</th>
                        <th>Course name</th>
                        <th>Existing instructor text</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($courses === []): ?>
                        <tr><td colspan="4">No courses found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($courses as $course): ?>
                            <tr>
                                <td><?= admin_escape($course['course_code']) ?></td>
                                <td><?= admin_escape($course['course_name']) ?></td>
                                <td><?= admin_escape($course['instructor'] ?? '') ?: '-' ?></td>
                                <td class="actions">
                                    <a class="button" href="course_form.php?id=<?= (int) $course['id'] ?>">Edit</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <p class="muted top-gap">
            Faculty assignment is deferred; the existing instructor field is displayed as read-only text.
        </p>
        <nav class="pagination" aria-label="Course pagination">
            <span>Page <?= $page ?> of <?= $totalPages ?></span>
            <div class="pagination-links">
                <?php if ($page > 1): ?>
                    <a href="?<?= admin_escape(http_build_query($queryParameters + ['page' => $page - 1])) ?>">Previous</a>
                <?php endif; ?>
                <?php if ($page < $totalPages): ?>
                    <a href="?<?= admin_escape(http_build_query($queryParameters + ['page' => $page + 1])) ?>">Next</a>
                <?php endif; ?>
            </div>
        </nav>
    </section>
<?php endif; ?>
<?php render_admin_page_end(); ?>
