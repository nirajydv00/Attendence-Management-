<?php
require_once __DIR__ . '/../config/admin_auth.php';
require_once __DIR__ . '/_layout.php';

try {
    require_once __DIR__ . '/../config/database.php';

    if (!student_account_schema_ready($conn)) {
        http_response_code(503);
        exit('Student account migration is pending. Apply it only after verifying a database backup.');
    }
} catch (PDOException $e) {
    log_database_failure($e, 'Student management schema check');
    http_response_code(503);
    exit('Student management is temporarily unavailable.');
} catch (RuntimeException $e) {
    error_log('Student management database initialization failed.');
    http_response_code(503);
    exit('Student management is temporarily unavailable.');
}

$errors = [];
$searchInput = $_GET['q'] ?? '';
$departmentInput = $_GET['department'] ?? '';
$pageInput = $_GET['page'] ?? '1';

$search = is_string($searchInput) ? trim($searchInput) : '';
$department = is_string($departmentInput) ? trim($departmentInput) : '';
$page = is_string($pageInput) ? filter_var($pageInput, FILTER_VALIDATE_INT) : false;
$page = is_int($page) && $page > 0 ? $page : 1;

if (!is_string($searchInput) || !admin_valid_text($search, 100)) {
    $errors[] = 'Search must be valid text up to 100 characters.';
    $search = '';
}

if (!is_string($departmentInput) || !admin_valid_text($department, 100)) {
    $errors[] = 'Department filter must be valid text up to 100 characters.';
    $department = '';
}

$students = [];
$departments = [];
$totalPages = 1;
$totalStudents = 0;
$databaseError = false;
$pageSize = 20;
$offset = ($page - 1) * $pageSize;

$conditions = [];
$parameters = [];

if ($search !== '') {
    $conditions[] = '(s.roll_number LIKE :roll_search
        OR s.first_name LIKE :first_search
        OR s.last_name LIKE :last_search)';
    $searchPattern = '%' . $search . '%';
    $parameters['roll_search'] = $searchPattern;
    $parameters['first_search'] = $searchPattern;
    $parameters['last_search'] = $searchPattern;
}

if ($department !== '') {
    $conditions[] = 's.department = :department';
    $parameters['department'] = $department;
}

$whereSql = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);

try {
    $departmentQuery = $conn->query(
        "SELECT DISTINCT department
         FROM students
         WHERE department IS NOT NULL AND TRIM(department) <> ''
         ORDER BY department"
    );
    $departments = $departmentQuery->fetchAll(PDO::FETCH_COLUMN);

    $countQuery = $conn->prepare(
        'SELECT COUNT(*) FROM students s' . $whereSql
    );
    $countQuery->execute($parameters);
    $totalStudents = (int) $countQuery->fetchColumn();
    $totalPages = max(1, (int) ceil($totalStudents / $pageSize));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $pageSize;

    $listQuery = $conn->prepare(
        'SELECT s.id, s.roll_number, s.first_name, s.last_name,
                s.email, s.department, s.created_at, u.is_active
         FROM students s
         LEFT JOIN users u
           ON u.student_id = s.id AND u.role = \'student\''
         . $whereSql .
        ' ORDER BY s.last_name, s.first_name, s.roll_number
         LIMIT :page_size OFFSET :page_offset'
    );

    foreach ($parameters as $name => $value) {
        $listQuery->bindValue(':' . $name, $value, PDO::PARAM_STR);
    }
    $listQuery->bindValue(':page_size', $pageSize, PDO::PARAM_INT);
    $listQuery->bindValue(':page_offset', $offset, PDO::PARAM_INT);
    $listQuery->execute();
    $students = $listQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    log_database_failure($e, 'Student list query');
    $databaseError = true;
}

$flashMessage = $_SESSION['student_flash'] ?? '';
unset($_SESSION['student_flash']);
$queryParameters = array_filter(
    ['q' => $search, 'department' => $department],
    static fn (string $value): bool => $value !== ''
);

render_admin_page_start('Students', 'students');
?>
<?php if ($flashMessage !== ''): ?>
    <div class="notice success" role="status"><?= admin_escape($flashMessage) ?></div>
<?php endif; ?>

<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= admin_escape($error) ?></div>
<?php endforeach; ?>

<?php if ($databaseError): ?>
    <div class="notice error" role="alert">
        Student records are temporarily unavailable. Please try again later.
    </div>
<?php else: ?>
    <section class="panel">
        <div class="toolbar">
            <div>
                <h2>Student Records</h2>
                <p class="muted"><?= $totalStudents ?> student(s) found</p>
            </div>
            <a class="button" href="student_form.php">Add Student</a>
        </div>

        <form class="filters" method="get" action="students.php">
            <input
                type="search"
                name="q"
                value="<?= admin_escape($search) ?>"
                placeholder="Search by name or USN"
                aria-label="Search by student name or USN"
            >
            <select name="department" aria-label="Filter by department">
                <option value="">All departments</option>
                <?php foreach ($departments as $departmentOption): ?>
                    <option
                        value="<?= admin_escape($departmentOption) ?>"
                        <?= $departmentOption === $department ? 'selected' : '' ?>
                    ><?= admin_escape($departmentOption) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="button">Search / Filter</button>
            <a class="button secondary" href="students.php">Clear</a>
        </form>

        <div class="table-wrap">
            <table class="student-table">
                <thead>
                    <tr>
                        <th>USN</th>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Department</th>
                        <th>Account</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($students === []): ?>
                        <tr>
                            <td colspan="6">No students match these filters.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($students as $student): ?>
                            <tr>
                                <td><?= admin_escape($student['roll_number']) ?></td>
                                <td>
                                    <?= admin_escape($student['first_name'] . ' ' . $student['last_name']) ?>
                                </td>
                                <td><?= admin_escape($student['email'] ?? '') ?: '-' ?></td>
                                <td><?= admin_escape($student['department'] ?? '') ?: '-' ?></td>
                                <td>
                                    <?php if ($student['is_active'] === null): ?>
                                        Not linked
                                    <?php elseif ((int) $student['is_active'] === 1): ?>
                                        Active
                                    <?php else: ?>
                                        Inactive
                                    <?php endif; ?>
                                </td>
                                <td class="actions">
                                    <a class="button secondary" href="student_profile.php?id=<?= (int) $student['id'] ?>">View</a>
                                    <a class="button" href="student_form.php?id=<?= (int) $student['id'] ?>">Edit</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <nav class="pagination" aria-label="Student pagination">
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
