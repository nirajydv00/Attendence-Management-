<?php
require_once __DIR__ . '/../config/admin_auth.php';
require_once __DIR__ . '/_layout.php';

try {
    require_once __DIR__ . '/../config/database.php';
} catch (RuntimeException $e) {
    error_log('Faculty form database initialization failed.');
    http_response_code(503);
    exit('Faculty accounts are temporarily unavailable.');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method Not Allowed');
}

$roleInput = $method === 'POST' ? ($_POST['role'] ?? 'faculty') : ($_GET['role'] ?? 'faculty');
$accountRole = is_string($roleInput) ? $roleInput : '';
if (!in_array($accountRole, ['faculty', 'coordinator'], true)) {
    http_response_code(400);
    exit('Invalid staff account role.');
}
if ($accountRole === 'coordinator') {
    $roleColumnQuery = $conn->prepare(
        'SELECT column_type
         FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = ? AND column_name = ?'
    );
    $roleColumnQuery->execute(['users', 'role']);
    $roleColumnType = $roleColumnQuery->fetchColumn();
    if (!is_string($roleColumnType) || !str_contains($roleColumnType, "'coordinator'")) {
        http_response_code(503);
        exit('Coordinator accounts require the separately approved faculty-module migration.');
    }
}

$fullNameColumnQuery = $conn->prepare(
    'SELECT COUNT(*)
     FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = ? AND column_name = ?'
);
$fullNameColumnQuery->execute(['users', 'full_name']);
$hasFullNameColumn = (int) $fullNameColumnQuery->fetchColumn() > 0;

$idInput = $method === 'POST' ? ($_POST['id'] ?? '') : ($_GET['id'] ?? '');
if (!is_string($idInput) || ($idInput !== '' && filter_var($idInput, FILTER_VALIDATE_INT) === false)) {
    http_response_code(400);
    exit('Invalid faculty account identifier.');
}

$facultyId = $idInput === '' ? null : (int) $idInput;
if ($facultyId !== null && $facultyId < 1) {
    http_response_code(400);
    exit('Invalid faculty account identifier.');
}

$username = '';
$fullName = '';
$password = '';
$errors = [];
$databaseError = false;

if ($method === 'POST') {
    if (!admin_verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Invalid request token.');
    }

    $postedRole = $_POST['role'] ?? '';
    if (!is_string($postedRole) || $postedRole !== $accountRole) {
        http_response_code(400);
        exit('Staff account role cannot be changed through this form.');
    }

    $usernameInput = $_POST['username'] ?? '';
    $fullNameInput = $_POST['full_name'] ?? '';
    $passwordInput = $_POST['password'] ?? '';
    $username = is_string($usernameInput) ? trim($usernameInput) : '';
    $fullName = is_string($fullNameInput) ? trim($fullNameInput) : '';
    $password = is_string($passwordInput) ? $passwordInput : '';

    if (!is_string($usernameInput) || !admin_valid_text($username, 80, true)) {
        $errors[] = 'Username is required and must be valid text up to 80 characters.';
    }
    if (
        $facultyId !== null
        && $hasFullNameColumn
        && (!is_string($fullNameInput) || !admin_valid_text($fullName, 160, true))
    ) {
        $errors[] = 'Name is required and must be valid text up to 160 characters.';
    }
    if (!is_string($passwordInput)) {
        $errors[] = 'Password must be submitted as text.';
    }
    if ($facultyId === null && (strlen($password) < 12 || strlen($password) > 72)) {
        $errors[] = 'Initial password must be between 12 and 72 bytes.';
    } elseif ($facultyId !== null && $password !== '' && (strlen($password) < 12 || strlen($password) > 72)) {
        $errors[] = 'New password must be between 12 and 72 bytes.';
    }

    if ($errors === []) {
        try {
            $duplicateQuery = $conn->prepare(
                'SELECT id FROM users
                 WHERE username = ? AND (? IS NULL OR id <> ?)
                 LIMIT 1'
            );
            $duplicateQuery->execute([$username, $facultyId, $facultyId]);

            if ($duplicateQuery->fetchColumn() !== false) {
                $errors[] = 'This username is already used by another account.';
            }

            if ($errors === [] && $facultyId === null) {
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                if (!is_string($passwordHash)) {
                    throw new RuntimeException('Unable to secure the faculty password.');
                }

                $insert = $conn->prepare(
                    'INSERT INTO users (username, password_hash, role)
                     VALUES (?, ?, ?)'
                );
                $insert->execute([$username, $passwordHash, $accountRole]);
                $_SESSION['faculty_flash'] = ucfirst($accountRole) . ' account created.';
                header('Location: faculty.php');
                exit;
            }

            if ($errors === [] && $facultyId !== null) {
                $accountQuery = $conn->prepare(
                    'SELECT id FROM users WHERE id = ? AND role = ?'
                );
                $accountQuery->execute([$facultyId, $accountRole]);
                if ($accountQuery->fetchColumn() === false) {
                    http_response_code(404);
                    exit('Faculty account not found.');
                }

                if ($password !== '') {
                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                    if (!is_string($passwordHash)) {
                        throw new RuntimeException('Unable to secure the faculty password.');
                    }
                    if ($hasFullNameColumn) {
                        $update = $conn->prepare(
                            'UPDATE users
                             SET username = ?, full_name = ?, password_hash = ?
                             WHERE id = ? AND role = ?'
                        );
                        $update->execute([$username, $fullName, $passwordHash, $facultyId, $accountRole]);
                    } else {
                        $update = $conn->prepare(
                            "UPDATE users
                             SET username = ?, password_hash = ?
                             WHERE id = ? AND role = ?"
                        );
                        $update->execute([$username, $passwordHash, $facultyId, $accountRole]);
                    }
                } else {
                    if ($hasFullNameColumn) {
                        $update = $conn->prepare(
                            'UPDATE users SET username = ?, full_name = ? WHERE id = ? AND role = ?'
                        );
                        $update->execute([$username, $fullName, $facultyId, $accountRole]);
                    } else {
                        $update = $conn->prepare(
                            'UPDATE users SET username = ? WHERE id = ? AND role = ?'
                        );
                        $update->execute([$username, $facultyId, $accountRole]);
                    }
                }

                $_SESSION['faculty_flash'] = ucfirst($accountRole) . ' account updated.';
                header('Location: faculty.php');
                exit;
            }
        } catch (PDOException $e) {
            log_database_failure($e, 'Faculty account save');
            if ($e->getCode() === '23000') {
                $errors[] = 'This username is already used by another account.';
            } else {
                $databaseError = true;
            }
        } catch (RuntimeException $e) {
            error_log('Faculty account save failed.');
            $databaseError = true;
        }
    }
} elseif ($facultyId !== null) {
    try {
        $nameSelection = $hasFullNameColumn ? 'full_name' : 'NULL AS full_name';
        $query = $conn->prepare(
            "SELECT username, $nameSelection FROM users WHERE id = ? AND role = ?"
        );
        $query->execute([$facultyId, $accountRole]);
        $account = $query->fetch(PDO::FETCH_ASSOC);
        if ($account === false) {
            http_response_code(404);
            exit('Faculty account not found.');
        }
        $username = (string) $account['username'];
        $fullName = (string) ($account['full_name'] ?? '');
    } catch (PDOException $e) {
        log_database_failure($e, 'Faculty edit form query');
        http_response_code(503);
        exit('Faculty account details are temporarily unavailable.');
    }
}

render_admin_page_start(
    ($facultyId === null ? 'Add ' : 'Edit ') . ucfirst($accountRole),
    'faculty'
);
?>
<?php if ($databaseError): ?>
    <div class="notice error" role="alert">Faculty account could not be saved. Please try again later.</div>
<?php endif; ?>
<?php if ($facultyId !== null && !$hasFullNameColumn): ?>
    <div class="notice info" role="status">
        Name editing is unavailable because the <code>users.full_name</code> column from migration 005 is not installed.
    </div>
<?php endif; ?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= admin_escape($error) ?></div>
<?php endforeach; ?>

<section class="panel">
    <h2><?= $facultyId === null ? 'New ' . ucfirst($accountRole) . ' Account' : 'Edit ' . ucfirst($accountRole) . ' Account' ?></h2>
    <p class="muted">
        Coordinator accounts receive attendance deletion access only. Faculty profile details are managed by each faculty member.
    </p>
    <form method="post" action="faculty_form.php?role=<?= admin_escape($accountRole) ?><?= $facultyId === null ? '' : '&amp;id=' . $facultyId ?>">
        <input type="hidden" name="csrf_token" value="<?= admin_escape(admin_csrf_token()) ?>">
        <input type="hidden" name="id" value="<?= $facultyId ?? '' ?>">
        <input type="hidden" name="role" value="<?= admin_escape($accountRole) ?>">
        <div class="form-grid">
            <?php if ($facultyId !== null && $hasFullNameColumn): ?>
                <div class="form-field">
                    <label for="full_name">Teacher name</label>
                    <input id="full_name" name="full_name" maxlength="160" required
                        value="<?= admin_escape($fullName) ?>" autocomplete="name">
                </div>
            <?php endif; ?>
            <div class="form-field">
                <label for="username"><?= ucfirst($accountRole) ?> username</label>
                <input id="username" name="username" maxlength="80" required
                    value="<?= admin_escape($username) ?>" autocomplete="username">
            </div>
            <div class="form-field">
                <label for="password"><?= $facultyId === null ? 'Initial password' : 'New password (optional)' ?></label>
                <input id="password" name="password" type="password"
                    <?= $facultyId === null ? 'required' : '' ?>
                    minlength="12" maxlength="72" autocomplete="new-password">
                <?php if ($facultyId !== null): ?>
                    <span class="help">Leave blank to keep the current password.</span>
                <?php endif; ?>
            </div>
        </div>
        <div class="form-actions">
            <button type="submit" class="button">Save <?= ucfirst($accountRole) ?> Account</button>
            <a class="button secondary" href="faculty.php">Cancel</a>
        </div>
    </form>
</section>
<?php render_admin_page_end(); ?>
