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
    log_database_failure($e, 'Student form schema check');
    http_response_code(503);
    exit('Student management is temporarily unavailable.');
} catch (RuntimeException $e) {
    error_log('Student form database initialization failed.');
    http_response_code(503);
    exit('Student management is temporarily unavailable.');
}

$errors = [];
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$idInput = $method === 'POST' ? ($_POST['id'] ?? '') : ($_GET['id'] ?? '');
$studentId = null;

if (!is_string($idInput) || ($idInput !== '' && filter_var($idInput, FILTER_VALIDATE_INT) === false)) {
    http_response_code(400);
    exit('Invalid student identifier.');
}

if ($idInput !== '') {
    $studentId = (int) $idInput;

    if ($studentId < 1) {
        http_response_code(400);
        exit('Invalid student identifier.');
    }
}

$values = [
    'roll_number' => '',
    'first_name' => '',
    'last_name' => '',
    'email' => '',
    'department' => '',
];
$password = '';
$passwordConfirmation = '';
$databaseError = false;

if ($method === 'POST') {
    if (!admin_verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Invalid request token.');
    }

    foreach (array_keys($values) as $field) {
        $input = $_POST[$field] ?? '';

        if (!is_string($input)) {
            $errors[] = 'All fields must contain text values.';
            continue;
        }

        $values[$field] = trim($input);
    }

    $passwordInput = $_POST['password'] ?? '';
    $confirmationInput = $_POST['password_confirmation'] ?? '';
    $password = is_string($passwordInput) ? $passwordInput : '';
    $passwordConfirmation = is_string($confirmationInput) ? $confirmationInput : '';

    if (!admin_valid_text($values['roll_number'], 30, true)) {
        $errors[] = 'USN is required and must be 30 characters or fewer.';
    }
    if (!admin_valid_text($values['first_name'], 80, true)) {
        $errors[] = 'First name is required and must be 80 characters or fewer.';
    }
    if (!admin_valid_text($values['last_name'], 80, true)) {
        $errors[] = 'Last name is required and must be 80 characters or fewer.';
    }
    if (!admin_valid_text($values['email'], 254)) {
        $errors[] = 'Email must be 254 characters or fewer.';
    } elseif ($values['email'] !== '' && filter_var($values['email'], FILTER_VALIDATE_EMAIL) === false) {
        $errors[] = 'Enter a valid email address.';
    }
    if (!admin_valid_text($values['department'], 100)) {
        $errors[] = 'Department must be 100 characters or fewer.';
    }

    if ($studentId === null) {
        if (strlen($password) < 12 || strlen($password) > 72) {
            $errors[] = 'Set an initial password between 12 and 72 bytes.';
        } elseif ($password !== $passwordConfirmation) {
            $errors[] = 'Password confirmation does not match.';
        }
    }

    if ($errors === []) {
        try {
            $conn->beginTransaction();

            $duplicateStudent = $conn->prepare(
                'SELECT id FROM students WHERE roll_number = ? AND (? IS NULL OR id <> ?) LIMIT 1'
            );
            $duplicateStudent->execute([$values['roll_number'], $studentId, $studentId]);

            if ($duplicateStudent->fetchColumn() !== false) {
                $errors[] = 'A student with this USN already exists.';
            }

            $duplicateAccount = $conn->prepare(
                'SELECT id FROM users
                 WHERE username = ?
                   AND (? IS NULL OR student_id IS NULL OR student_id <> ?)
                 LIMIT 1'
            );
            $duplicateAccount->execute([$values['roll_number'], $studentId, $studentId]);

            if ($duplicateAccount->fetchColumn() !== false) {
                $errors[] = 'This USN is already used by another account.';
            }

            if ($errors !== []) {
                $conn->rollBack();
            } elseif ($studentId === null) {
                $insertStudent = $conn->prepare(
                    'INSERT INTO students (roll_number, first_name, last_name, email, department)
                     VALUES (?, ?, ?, ?, ?)'
                );
                $insertStudent->execute([
                    $values['roll_number'],
                    $values['first_name'],
                    $values['last_name'],
                    $values['email'] === '' ? null : $values['email'],
                    $values['department'] === '' ? null : $values['department'],
                ]);
                $newStudentId = (int) $conn->lastInsertId();

                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                if (!is_string($passwordHash)) {
                    throw new RuntimeException('Unable to secure the new student password.');
                }

                $insertAccount = $conn->prepare(
                    "INSERT INTO users (username, password_hash, role, student_id, is_active)
                     VALUES (?, ?, 'student', ?, 1)"
                );
                $insertAccount->execute([
                    $values['roll_number'],
                    $passwordHash,
                    $newStudentId,
                ]);
                $conn->commit();

                $_SESSION['student_flash'] = 'Student and login account created.';
                header('Location: student_profile.php?id=' . $newStudentId);
                exit;
            } else {
                $studentExists = $conn->prepare('SELECT id FROM students WHERE id = ? FOR UPDATE');
                $studentExists->execute([$studentId]);

                if ($studentExists->fetchColumn() === false) {
                    $conn->rollBack();
                    http_response_code(404);
                    exit('Student not found.');
                }

                $updateStudent = $conn->prepare(
                    'UPDATE students
                     SET roll_number = ?, first_name = ?, last_name = ?, email = ?, department = ?
                     WHERE id = ?'
                );
                $updateStudent->execute([
                    $values['roll_number'],
                    $values['first_name'],
                    $values['last_name'],
                    $values['email'] === '' ? null : $values['email'],
                    $values['department'] === '' ? null : $values['department'],
                    $studentId,
                ]);

                $updateAccount = $conn->prepare(
                    "UPDATE users
                     SET username = ?
                     WHERE student_id = ? AND role = 'student'"
                );
                $updateAccount->execute([$values['roll_number'], $studentId]);
                $conn->commit();

                $_SESSION['student_flash'] = 'Student record updated.';
                header('Location: student_profile.php?id=' . $studentId);
                exit;
            }
        } catch (PDOException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }

            log_database_failure($e, 'Student record save');
            if ($e->getCode() === '23000') {
                $errors[] = 'USN or login username already exists, or the student is linked to another account.';
            } else {
                $databaseError = true;
            }
        } catch (RuntimeException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }

            error_log('Student record save failed.');
            $databaseError = true;
        }
    }
} elseif ($method !== 'GET') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method Not Allowed');
} elseif ($studentId !== null) {
    try {
        $studentQuery = $conn->prepare(
            'SELECT roll_number, first_name, last_name, email, department
             FROM students WHERE id = ?'
        );
        $studentQuery->execute([$studentId]);
        $student = $studentQuery->fetch(PDO::FETCH_ASSOC);

        if ($student === false) {
            http_response_code(404);
            exit('Student not found.');
        }

        foreach (array_keys($values) as $field) {
            $values[$field] = (string) ($student[$field] ?? '');
        }
    } catch (PDOException $e) {
        log_database_failure($e, 'Student edit form query');
        http_response_code(503);
        exit('Student details are temporarily unavailable.');
    }
}

render_admin_page_start($studentId === null ? 'Add Student' : 'Edit Student', 'students');
?>
<?php if ($databaseError): ?>
    <div class="notice error" role="alert">
        Student details could not be saved or loaded. Please try again later.
    </div>
<?php endif; ?>

<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= admin_escape($error) ?></div>
<?php endforeach; ?>

<section class="panel">
    <h2><?= $studentId === null ? 'New Student' : 'Edit Student Details' ?></h2>
    <form method="post" action="student_form.php<?= $studentId === null ? '' : '?id=' . $studentId ?>">
        <input type="hidden" name="csrf_token" value="<?= admin_escape(admin_csrf_token()) ?>">
        <input type="hidden" name="id" value="<?= $studentId === null ? '' : $studentId ?>">

        <div class="form-grid">
            <div class="form-field">
                <label for="roll_number">USN</label>
                <input id="roll_number" name="roll_number" maxlength="30" required
                    value="<?= admin_escape($values['roll_number']) ?>" autocomplete="off">
            </div>
            <div class="form-field">
                <label for="first_name">First name</label>
                <input id="first_name" name="first_name" maxlength="80" required
                    value="<?= admin_escape($values['first_name']) ?>" autocomplete="given-name">
            </div>
            <div class="form-field">
                <label for="last_name">Last name</label>
                <input id="last_name" name="last_name" maxlength="80" required
                    value="<?= admin_escape($values['last_name']) ?>" autocomplete="family-name">
            </div>
            <div class="form-field">
                <label for="email">Email (optional)</label>
                <input id="email" name="email" type="email" maxlength="254"
                    value="<?= admin_escape($values['email']) ?>" autocomplete="email">
            </div>
            <div class="form-field">
                <label for="department">Department (optional)</label>
                <input id="department" name="department" maxlength="100"
                    value="<?= admin_escape($values['department']) ?>">
            </div>
            <?php if ($studentId === null): ?>
                <div class="form-field">
                    <label for="password">Initial student password</label>
                    <input id="password" name="password" type="password" minlength="12" maxlength="72" required
                        autocomplete="new-password">
                    <span class="help">Use 12 to 72 bytes. The password is stored as a hash.</span>
                </div>
                <div class="form-field">
                    <label for="password_confirmation">Confirm password</label>
                    <input id="password_confirmation" name="password_confirmation" type="password"
                        minlength="12" maxlength="72" required autocomplete="new-password">
                </div>
            <?php endif; ?>
        </div>

        <div class="form-actions">
            <button type="submit" class="button">Save Student</button>
            <a class="button secondary" href="<?= $studentId === null ? 'students.php' : 'student_profile.php?id=' . $studentId ?>">Cancel</a>
        </div>
    </form>

    <?php if ($studentId !== null): ?>
        <p class="muted top-gap">
            Login username follows the USN. Use Account Management to activate, deactivate, or reset the password.
        </p>
        <a class="button secondary" href="student_account.php?id=<?= $studentId ?>">Account Management</a>
    <?php endif; ?>
</section>
<?php render_admin_page_end(); ?>
