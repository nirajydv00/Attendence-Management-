<?php
require_once __DIR__ . '/../config/admin_auth.php';
require_once __DIR__ . '/_layout.php';

try {
    require_once __DIR__ . '/../config/database.php';

    $activeColumnQuery = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = ?
           AND column_name = ?'
    );
    $activeColumnQuery->execute(['users', 'is_active']);
    $hasActiveColumn = (int) $activeColumnQuery->fetchColumn() > 0;
    $fullNameColumnQuery = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = ? AND column_name = ?'
    );
    $fullNameColumnQuery->execute(['users', 'full_name']);
    $hasFullNameColumn = (int) $fullNameColumnQuery->fetchColumn() > 0;
    $roleColumnQuery = $conn->prepare(
        'SELECT column_type
         FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = ? AND column_name = ?'
    );
    $roleColumnQuery->execute(['users', 'role']);
    $roleColumnType = $roleColumnQuery->fetchColumn();
    $coordinatorRoleReady = is_string($roleColumnType)
        && str_contains($roleColumnType, "'coordinator'");
} catch (PDOException $e) {
    log_database_failure($e, 'Faculty schema check');
    http_response_code(503);
    exit('Faculty accounts are temporarily unavailable.');
} catch (RuntimeException $e) {
    error_log('Faculty database initialization failed.');
    http_response_code(503);
    exit('Faculty accounts are temporarily unavailable.');
}

$searchInput = $_GET['q'] ?? '';
$pageInput = $_GET['page'] ?? '1';
$search = is_string($searchInput) ? trim($searchInput) : '';
$page = is_string($pageInput) ? filter_var($pageInput, FILTER_VALIDATE_INT) : false;
$page = is_int($page) && $page > 0 ? $page : 1;
$errors = [];

if (!is_string($searchInput) || !admin_valid_text($search, 80)) {
    $errors[] = 'Search must be valid text up to 80 characters.';
    $search = '';
}

$pageSize = 20;
$offset = 0;
$totalStaff = 0;
$totalPages = 1;
$faculty = [];
$databaseError = false;

try {
    $whereSql = $search === '' ? '' : ' AND username LIKE :search';
    $parameters = $search === '' ? [] : ['search' => '%' . $search . '%'];

    $countQuery = $conn->prepare(
        "SELECT COUNT(*) FROM users WHERE role IN ('faculty', 'coordinator')" . $whereSql
    );
    $countQuery->execute($parameters);
    $totalStaff = (int) $countQuery->fetchColumn();
    $totalPages = max(1, (int) ceil($totalStaff / $pageSize));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $pageSize;

    $statusSelection = $hasActiveColumn ? 'is_active' : 'NULL AS is_active';
    $nameSelection = $hasFullNameColumn ? 'full_name' : 'NULL AS full_name';
    $listQuery = $conn->prepare(
        "SELECT id, username, $nameSelection, role, created_at, $statusSelection
         FROM users
         WHERE role IN ('faculty', 'coordinator')" . $whereSql . '
         ORDER BY username
         LIMIT :page_size OFFSET :page_offset'
    );

    foreach ($parameters as $name => $value) {
        $listQuery->bindValue(':' . $name, $value, PDO::PARAM_STR);
    }
    $listQuery->bindValue(':page_size', $pageSize, PDO::PARAM_INT);
    $listQuery->bindValue(':page_offset', $offset, PDO::PARAM_INT);
    $listQuery->execute();
    $faculty = $listQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    log_database_failure($e, 'Faculty list query');
    $databaseError = true;
}

$flashMessage = $_SESSION['faculty_flash'] ?? '';
unset($_SESSION['faculty_flash']);
$queryParameters = $search === '' ? [] : ['q' => $search];

render_admin_page_start('Faculty', 'faculty');
?>
<?php if ($flashMessage !== ''): ?>
    <div class="notice success" role="status"><?= admin_escape($flashMessage) ?></div>
<?php endif; ?>

<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= admin_escape($error) ?></div>
<?php endforeach; ?>

<?php if (!$hasActiveColumn): ?>
    <div class="notice info">
        Faculty activation controls require the approved <code>users.is_active</code> schema change.
        No database migration has been run.
    </div>
<?php endif; ?>

<?php if ($databaseError): ?>
    <div class="notice error" role="alert">
        Faculty accounts could not be loaded. Please try again later.
    </div>
<?php else: ?>
    <section class="panel">
        <div class="toolbar">
            <div>
                <h2>Faculty and Coordinator Accounts</h2>
                <p class="muted"><?= $totalStaff ?> account(s) found</p>
            </div>
            <div class="actions">
                <a class="button" href="faculty_form.php?role=faculty">Add Faculty</a>
                <?php if ($coordinatorRoleReady): ?>
                    <a class="button secondary" href="faculty_form.php?role=coordinator">Add Coordinator</a>
                <?php endif; ?>
            </div>
        </div>

        <form class="filters" method="get" action="faculty.php">
            <input
                type="search"
                name="q"
                value="<?= admin_escape($search) ?>"
                placeholder="Search faculty username"
                aria-label="Search faculty username"
            >
            <button type="submit" class="button">Search</button>
            <a class="button secondary" href="faculty.php">Clear</a>
        </form>

        <div class="table-wrap">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>Username</th>
                        <th>Name</th>
                        <th>Role</th>
                        <th>Created</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($faculty === []): ?>
                        <tr><td colspan="6">No faculty or coordinator accounts found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($faculty as $member): ?>
                            <tr>
                                <td><?= admin_escape($member['username']) ?></td>
                                <td><?= admin_escape(($member['full_name'] ?? '') !== '' ? $member['full_name'] : $member['username']) ?></td>
                                <td><?= admin_escape(ucfirst($member['role'])) ?></td>
                                <td><?= admin_escape($member['created_at']) ?></td>
                                <td>
                                    <?php if (!$hasActiveColumn): ?>
                                        Status unavailable
                                    <?php elseif ((int) $member['is_active'] === 1): ?>
                                        Active
                                    <?php else: ?>
                                        Inactive
                                    <?php endif; ?>
                                </td>
                                <td class="actions">
                                    <a class="button" href="faculty_form.php?id=<?= (int) $member['id'] ?>&amp;role=<?= admin_escape($member['role']) ?>">Edit</a>
                                    <?php if ($hasActiveColumn): ?>
                                        <form method="post" action="faculty_account.php">
                                            <input type="hidden" name="csrf_token" value="<?= admin_escape(admin_csrf_token()) ?>">
                                            <input type="hidden" name="id" value="<?= (int) $member['id'] ?>">
                                            <input
                                                type="hidden"
                                                name="action"
                                                value="<?= (int) $member['is_active'] === 1 ? 'deactivate' : 'activate' ?>"
                                            >
                                            <button
                                                class="button <?= (int) $member['is_active'] === 1 ? 'danger' : '' ?>"
                                                type="submit"
                                            ><?= (int) $member['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <nav class="pagination" aria-label="Faculty pagination">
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
        <?php if (!$coordinatorRoleReady): ?>
            <p class="notice info top-gap">Coordinator accounts require the separately approved faculty-module migration.</p>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php render_admin_page_end(); ?>
