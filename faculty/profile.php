<?php
require_once __DIR__ . '/../config/faculty_auth.php';
require_once __DIR__ . '/_layout.php';

$errors = [];
$flashMessage = $_SESSION['faculty_profile_flash'] ?? '';
unset($_SESSION['faculty_profile_flash']);
$profile = null;
$departments = [];
$profileSchemaReady = false;
$databaseError = false;

try {
    require_once __DIR__ . '/../config/database.php';
    $columnCheck = $conn->prepare(
        'SELECT COUNT(*)
         FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = ?
           AND column_name IN (?, ?, ?, ?)'
    );
    $columnCheck->execute(['users', 'full_name', 'email', 'phone', 'department_id']);
    $profileSchemaReady = (int) $columnCheck->fetchColumn() === 4;

    $departments = $conn->query(
        'SELECT department_id, department_name
         FROM departments
         ORDER BY department_name'
    )->fetchAll(PDO::FETCH_ASSOC);

    if ($profileSchemaReady) {
        $profileQuery = $conn->prepare(
            'SELECT u.username, u.role, u.is_active, u.full_name, u.email,
                    u.phone, u.department_id, u.created_at, d.department_name
             FROM users u
             LEFT JOIN departments d ON d.department_id = u.department_id
             WHERE u.id = ? AND u.role = \'faculty\' AND u.is_active = 1
             LIMIT 1'
        );
        $profileQuery->execute([(int) $_SESSION['user_id']]);
        $profile = $profileQuery->fetch(PDO::FETCH_ASSOC);
        if ($profile === false) {
            http_response_code(404);
            exit('Faculty account not found.');
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!portal_verify_csrf_token($_POST['csrf_token'] ?? null)) {
                http_response_code(403);
                exit('Invalid request token.');
            }
            $actionInput = $_POST['action'] ?? '';
            $action = is_string($actionInput) ? $actionInput : '';
            if ($action === 'save_profile') {
                $fullNameInput = $_POST['full_name'] ?? '';
                $emailInput = $_POST['email'] ?? '';
                $phoneInput = $_POST['phone'] ?? '';
                $departmentInput = $_POST['department_id'] ?? '';
                $fullName = is_string($fullNameInput) ? trim($fullNameInput) : '';
                $email = is_string($emailInput) ? trim($emailInput) : '';
                $phone = is_string($phoneInput) ? trim($phoneInput) : '';
                $departmentId = $departmentInput === '' ? null : (
                    is_string($departmentInput)
                        ? filter_var($departmentInput, FILTER_VALIDATE_INT)
                        : false
                );
                $profile['full_name'] = $fullName;
                $profile['email'] = $email;
                $profile['phone'] = $phone;
                $profile['department_id'] = is_int($departmentId) ? $departmentId : null;
                $validText = static function (string $value, int $maxLength, bool $required): bool {
                    $length = preg_match_all('/./us', $value);
                    return preg_match('//u', $value) === 1
                        && preg_match('/[\x00-\x1F\x7F]/u', $value) !== 1
                        && $length !== false
                        && $length <= $maxLength
                        && (!$required || $length > 0);
                };

                if (!is_string($fullNameInput) || !$validText($fullName, 160, true)) {
                    $errors[] = 'Enter a valid name up to 160 characters.';
                }
                if (
                    !is_string($emailInput)
                    || !$validText($email, 254, true)
                    || filter_var($email, FILTER_VALIDATE_EMAIL) === false
                ) {
                    $errors[] = 'Enter a valid email address.';
                }
                if (!is_string($phoneInput) || !$validText($phone, 30, false)) {
                    $errors[] = 'Enter a valid phone number up to 30 characters.';
                }
                if ($departmentId !== null && (!is_int($departmentId) || $departmentId < 1)) {
                    $errors[] = 'Select a valid department.';
                    $departmentId = false;
                }

                if ($errors === []) {
                    if ($departmentId !== null) {
                        $departmentCheck = $conn->prepare(
                            'SELECT 1 FROM departments WHERE department_id = ?'
                        );
                        $departmentCheck->execute([$departmentId]);
                        if ($departmentCheck->fetchColumn() === false) {
                            $errors[] = 'The selected department no longer exists.';
                        }
                    }
                    if ($errors === []) {
                        $update = $conn->prepare(
                            'UPDATE users
                             SET full_name = ?, email = ?, phone = ?, department_id = ?
                             WHERE id = ? AND role = \'faculty\''
                        );
                        $update->execute([
                            $fullName,
                            $email,
                            $phone === '' ? null : $phone,
                            $departmentId,
                            (int) $_SESSION['user_id'],
                        ]);
                        $_SESSION['faculty_profile_flash'] = 'Profile updated.';
                        header('Location: profile.php');
                        exit;
                    }
                }
            } elseif ($action === 'change_password') {
                $currentPasswordInput = $_POST['current_password'] ?? '';
                $newPasswordInput = $_POST['new_password'] ?? '';
                $confirmPasswordInput = $_POST['confirm_password'] ?? '';
                $currentPassword = is_string($currentPasswordInput) ? $currentPasswordInput : '';
                $newPassword = is_string($newPasswordInput) ? $newPasswordInput : '';
                $confirmPassword = is_string($confirmPasswordInput) ? $confirmPasswordInput : '';

                if (!is_string($currentPasswordInput) || $currentPassword === '') {
                    $errors[] = 'Enter your current password.';
                }
                if (strlen($newPassword) < 12 || strlen($newPassword) > 72) {
                    $errors[] = 'New password must be between 12 and 72 bytes.';
                }
                if ($newPassword !== $confirmPassword) {
                    $errors[] = 'New password and confirmation do not match.';
                }

                if ($errors === []) {
                    $passwordQuery = $conn->prepare(
                        'SELECT password_hash FROM users
                         WHERE id = ? AND role = \'faculty\' AND is_active = 1'
                    );
                    $passwordQuery->execute([(int) $_SESSION['user_id']]);
                    $passwordHash = $passwordQuery->fetchColumn();
                    if (!is_string($passwordHash) || !password_verify($currentPassword, $passwordHash)) {
                        $errors[] = 'Current password is incorrect.';
                    } else {
                        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
                        if (!is_string($newHash)) {
                            throw new RuntimeException('Unable to secure the new password.');
                        }
                        $updatePassword = $conn->prepare(
                            'UPDATE users SET password_hash = ? WHERE id = ? AND role = \'faculty\' AND is_active = 1'
                        );
                        $updatePassword->execute([$newHash, (int) $_SESSION['user_id']]);
                        if ($updatePassword->rowCount() !== 1) {
                            http_response_code(403);
                            exit('Faculty account is no longer active.');
                        }
                        session_regenerate_id(true);
                        $_SESSION['faculty_profile_flash'] = 'Password changed.';
                        header('Location: profile.php');
                        exit;
                    }
                }
            } else {
                http_response_code(400);
                exit('Unsupported profile action.');
            }
        }
    }
} catch (PDOException $e) {
    log_database_failure($e, 'Faculty profile');
    $databaseError = true;
} catch (RuntimeException $e) {
    error_log('Faculty profile database operation failed.');
    $databaseError = true;
}

render_faculty_page_start('Faculty Profile', 'profile');
?>
<?php if ($flashMessage !== ''): ?>
    <div class="notice success" role="status"><?= portal_escape($flashMessage) ?></div>
<?php endif; ?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= portal_escape($error) ?></div>
<?php endforeach; ?>
<?php if ($databaseError): ?>
    <div class="notice error" role="alert">Faculty profile could not be loaded or saved.</div>
<?php elseif (!$profileSchemaReady): ?>
    <div class="notice info" role="status">Editable profile fields are available after the approved faculty-module migration is applied.</div>
<?php else: ?>
    <section class="panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">Account details</p>
                <h2><?= portal_escape($profile['full_name'] ?: $profile['username']) ?></h2>
            </div>
            <span class="status-badge"><?= (int) $profile['is_active'] === 1 ? 'Active' : 'Inactive' ?></span>
        </div>
        <form method="post" action="profile.php" class="form-grid">
            <input type="hidden" name="csrf_token" value="<?= portal_escape(portal_csrf_token()) ?>">
            <input type="hidden" name="action" value="save_profile">
            <div class="form-field">
                <label for="full_name">Faculty name</label>
                <input id="full_name" name="full_name" maxlength="160" required value="<?= portal_escape($profile['full_name'] ?? '') ?>">
            </div>
            <div class="form-field">
                <label for="username">Username</label>
                <input id="username" value="<?= portal_escape($profile['username']) ?>" readonly>
                <span class="help">Username and role cannot be changed here.</span>
            </div>
            <div class="form-field">
                <label for="email">Email</label>
                <input id="email" name="email" type="email" maxlength="254" required value="<?= portal_escape($profile['email'] ?? '') ?>">
            </div>
            <div class="form-field">
                <label for="phone">Phone number</label>
                <input id="phone" name="phone" maxlength="30" value="<?= portal_escape($profile['phone'] ?? '') ?>">
            </div>
            <div class="form-field">
                <label for="department_id">Department</label>
                <select id="department_id" name="department_id">
                    <option value="">Not specified</option>
                    <?php foreach ($departments as $department): ?>
                        <option value="<?= (int) $department['department_id'] ?>"
                            <?= (int) ($profile['department_id'] ?? 0) === (int) $department['department_id'] ? 'selected' : '' ?>>
                            <?= portal_escape($department['department_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-field">
                <label for="role">Role</label>
                <input id="role" value="<?= portal_escape(ucfirst($profile['role'])) ?>" readonly>
            </div>
            <div class="form-actions">
                <button class="button" type="submit">Save Profile</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <h2>Change password</h2>
        <form method="post" action="profile.php" class="form-grid">
            <input type="hidden" name="csrf_token" value="<?= portal_escape(portal_csrf_token()) ?>">
            <input type="hidden" name="action" value="change_password">
            <div class="form-field">
                <label for="current_password">Current password</label>
                <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
            </div>
            <div class="form-field">
                <label for="new_password">New password</label>
                <input id="new_password" name="new_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
            </div>
            <div class="form-field">
                <label for="confirm_password">Confirm new password</label>
                <input id="confirm_password" name="confirm_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
            </div>
            <div class="form-actions">
                <button class="button" type="submit">Change Password</button>
            </div>
        </form>
    </section>
<?php endif; ?>
<?php render_faculty_page_end(); ?>
