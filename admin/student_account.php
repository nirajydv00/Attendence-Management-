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
    log_database_failure($e, 'Student account schema check');
    http_response_code(503);
    exit('Student account management is temporarily unavailable.');
} catch (RuntimeException $e) {
    error_log('Student account database initialization failed.');
    http_response_code(503);
    exit('Student account management is temporarily unavailable.');
}

$idInput = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    ? ($_POST['id'] ?? '')
    : ($_GET['id'] ?? '');
$studentId = is_string($idInput) ? filter_var($idInput, FILTER_VALIDATE_INT) : false;

if (!is_int($studentId) || $studentId < 1) {
    http_response_code(400);
    exit('Invalid student identifier.');
}

$errors = [];
$databaseError = false;
$password = '';
$passwordConfirmation = '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'POST') {
    if (!admin_verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Invalid request token.');
    }

    $actionInput = $_POST['action'] ?? '';
    $action = is_string($actionInput) ? $actionInput : '';

    if ($action === 'create' || $action === 'reset_password') {
        $passwordInput = $_POST['password'] ?? '';
        $confirmationInput = $_POST['password_confirmation'] ?? '';
        $password = is_string($passwordInput) ? $passwordInput : '';
        $passwordConfirmation = is_string($confirmationInput) ? $confirmationInput : '';

        if (strlen($password) < 12 || strlen($password) > 72) {
            $errors[] = 'Password must be between 12 and 72 bytes.';
        } elseif ($password !== $passwordConfirmation) {
            $errors[] = 'Password confirmation does not match.';
        }
    } elseif (!in_array($action, ['activate', 'deactivate'], true)) {
        $errors[] = 'Unsupported account action.';
    }

    if ($errors === []) {
        try {
            $conn->beginTransaction();

            $studentQuery = $conn->prepare(
                'SELECT id, roll_number FROM students WHERE id = ? FOR UPDATE'
            );
            $studentQuery->execute([$studentId]);
            $student = $studentQuery->fetch(PDO::FETCH_ASSOC);

            if ($student === false) {
                $conn->rollBack();
                http_response_code(404);
                exit('Student not found.');
            }

            $accountQuery = $conn->prepare(
                "SELECT id, username, is_active
                 FROM users
                 WHERE student_id = ? AND role = 'student'
                 LIMIT 1
                 FOR UPDATE"
            );
            $accountQuery->execute([$studentId]);
            $account = $accountQuery->fetch(PDO::FETCH_ASSOC);

            if ($action === 'create') {
                if ($account !== false) {
                    $errors[] = 'This student already has a login account.';
                    $conn->rollBack();
                } else {
                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

                    if (!is_string($passwordHash)) {
                        throw new RuntimeException('Unable to secure the student password.');
                    }

                    $insertAccount = $conn->prepare(
                        "INSERT INTO users (username, password_hash, role, student_id, is_active)
                         VALUES (?, ?, 'student', ?, 1)"
                    );
                    $insertAccount->execute([
                        $student['roll_number'],
                        $passwordHash,
                        $studentId,
                    ]);
                    $conn->commit();
                    $_SESSION['student_flash'] = 'Student login account created.';
                    header('Location: student_account.php?id=' . $studentId);
                    exit;
                }
            } elseif ($account === false) {
                $errors[] = 'This student does not have a login account yet.';
                $conn->rollBack();
            } elseif ($action === 'activate' || $action === 'deactivate') {
                $active = $action === 'activate' ? 1 : 0;
                $updateAccount = $conn->prepare(
                    "UPDATE users
                     SET username = ?, is_active = ?
                     WHERE id = ? AND student_id = ? AND role = 'student'"
                );
                $updateAccount->execute([
                    $student['roll_number'],
                    $active,
                    $account['id'],
                    $studentId,
                ]);
                $conn->commit();
                $_SESSION['student_flash'] = $active === 1
                    ? 'Student account activated.'
                    : 'Student account deactivated.';
                header('Location: student_account.php?id=' . $studentId);
                exit;
            } else {
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);

                if (!is_string($passwordHash)) {
                    throw new RuntimeException('Unable to secure the student password.');
                }

                $updatePassword = $conn->prepare(
                    "UPDATE users
                     SET username = ?, password_hash = ?
                     WHERE id = ? AND student_id = ? AND role = 'student'"
                );
                $updatePassword->execute([
                    $student['roll_number'],
                    $passwordHash,
                    $account['id'],
                    $studentId,
                ]);
                $conn->commit();
                $_SESSION['student_flash'] = 'Student password reset successfully.';
                header('Location: student_account.php?id=' . $studentId);
                exit;
            }
        } catch (PDOException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }

            log_database_failure($e, 'Student account update');
            if ($e->getCode() === '23000') {
                $errors[] = 'USN is already used by another account.';
            } else {
                $databaseError = true;
            }
        } catch (RuntimeException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }

            error_log('Student account update failed.');
            $databaseError = true;
        }
    }
} elseif ($method !== 'GET') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method Not Allowed');
}

try {
    $detailsQuery = $conn->prepare(
        'SELECT s.id, s.roll_number, s.first_name, s.last_name,
                u.id AS user_id, u.username, u.is_active
         FROM students s
         LEFT JOIN users u
           ON u.student_id = s.id AND u.role = \'student\'
         WHERE s.id = ?
         LIMIT 1'
    );
    $detailsQuery->execute([$studentId]);
    $student = $detailsQuery->fetch(PDO::FETCH_ASSOC);

    if ($student === false) {
        http_response_code(404);
        exit('Student not found.');
    }
} catch (PDOException $e) {
    log_database_failure($e, 'Student account details query');
    http_response_code(503);
    exit('Student account details are temporarily unavailable.');
}

$flashMessage = $_SESSION['student_flash'] ?? '';
unset($_SESSION['student_flash']);
$isLinked = $student['user_id'] !== null;

render_admin_page_start('Student Account', 'students');
?>
<?php if ($flashMessage !== ''): ?>
    <div class="notice success" role="status"><?= admin_escape($flashMessage) ?></div>
<?php endif; ?>

<?php if ($databaseError): ?>
    <div class="notice error" role="alert">
        The account update could not be completed. Please try again later.
    </div>
<?php endif; ?>

<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= admin_escape($error) ?></div>
<?php endforeach; ?>

<section class="panel">
    <div class="toolbar">
        <div>
            <h2><?= admin_escape($student['first_name'] . ' ' . $student['last_name']) ?></h2>
            <p class="muted">USN/login username: <?= admin_escape($student['roll_number']) ?></p>
        </div>
        <a class="button secondary" href="student_profile.php?id=<?= $studentId ?>">Back to Profile</a>
    </div>

    <?php if (!$isLinked): ?>
        <div class="notice info">
            No login account is linked to this student yet. Creating one will use the USN as the username.
        </div>
        <form method="post" action="student_account.php?id=<?= $studentId ?>">
            <input type="hidden" name="csrf_token" value="<?= admin_escape(admin_csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= $studentId ?>">
            <input type="hidden" name="action" value="create">
            <div class="form-grid">
                <div class="form-field">
                    <label for="password">Initial password</label>
                    <input id="password" name="password" type="password" minlength="12" maxlength="72"
                        required autocomplete="new-password">
                </div>
                <div class="form-field">
                    <label for="password_confirmation">Confirm password</label>
                    <input id="password_confirmation" name="password_confirmation" type="password"
                        minlength="12" maxlength="72" required autocomplete="new-password">
                </div>
            </div>
            <div class="form-actions">
                <button class="button" type="submit">Create Account</button>
            </div>
        </form>
    <?php else: ?>
        <dl class="details-grid">
            <div class="detail">
                <dt>Username</dt>
                <dd><?= admin_escape($student['username']) ?></dd>
            </div>
            <div class="detail">
                <dt>Status</dt>
                <dd><?= (int) $student['is_active'] === 1 ? 'Active' : 'Inactive' ?></dd>
            </div>
        </dl>

        <div class="form-actions">
            <form method="post" action="student_account.php?id=<?= $studentId ?>">
                <input type="hidden" name="csrf_token" value="<?= admin_escape(admin_csrf_token()) ?>">
                <input type="hidden" name="id" value="<?= $studentId ?>">
                <input type="hidden" name="action" value="<?= (int) $student['is_active'] === 1 ? 'deactivate' : 'activate' ?>">
                <button class="button <?= (int) $student['is_active'] === 1 ? 'danger' : '' ?>" type="submit">
                    <?= (int) $student['is_active'] === 1 ? 'Deactivate Account' : 'Activate Account' ?>
                </button>
            </form>
        </div>

        <h2>Password Reset</h2>
        <p class="muted">The existing password is never displayed. Set a new password below.</p>
        <form method="post" action="student_account.php?id=<?= $studentId ?>">
            <input type="hidden" name="csrf_token" value="<?= admin_escape(admin_csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= $studentId ?>">
            <input type="hidden" name="action" value="reset_password">
            <div class="form-grid">
                <div class="form-field">
                    <label for="password">New password</label>
                    <input id="password" name="password" type="password" minlength="12" maxlength="72"
                        required autocomplete="new-password">
                </div>
                <div class="form-field">
                    <label for="password_confirmation">Confirm new password</label>
                    <input id="password_confirmation" name="password_confirmation" type="password"
                        minlength="12" maxlength="72" required autocomplete="new-password">
                </div>
            </div>
            <div class="form-actions">
                <button class="button" type="submit">Reset Password</button>
            </div>
        </form>
    <?php endif; ?>
</section>
<?php render_admin_page_end(); ?>
