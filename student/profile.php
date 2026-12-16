<?php
require_once __DIR__ . '/../config/student_auth.php';
require_once __DIR__ . '/_layout.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method Not Allowed');
}

$errors = [];
$databaseError = false;
$flashMessage = $_SESSION['student_profile_flash'] ?? '';
unset($_SESSION['student_profile_flash']);
$email = (string) ($student['email'] ?? '');
$department = (string) ($student['department'] ?? '');

if ($method === 'POST') {
    if (!student_verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Invalid request token.');
    }

    $emailInput = $_POST['email'] ?? '';
    $departmentInput = $_POST['department'] ?? '';
    $email = is_string($emailInput) ? trim($emailInput) : '';
    $department = is_string($departmentInput) ? trim($departmentInput) : '';
    $validText = static function (string $value, int $maxLength): bool {
        $length = preg_match_all('/./us', $value);
        return preg_match('//u', $value) === 1
            && preg_match('/[\x00-\x1F\x7F]/u', $value) !== 1
            && $length !== false
            && $length <= $maxLength;
    };

    if (!is_string($emailInput) || !$validText($email, 254)) {
        $errors[] = 'Email must be valid text up to 254 characters.';
    } elseif ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $errors[] = 'Enter a valid email address.';
    }
    if (!is_string($departmentInput) || !$validText($department, 100)) {
        $errors[] = 'Department must be valid text up to 100 characters.';
    }

    if ($errors === []) {
        try {
            $updateProfile = $conn->prepare(
                'UPDATE students SET email = ?, department = ? WHERE id = ?'
            );
            $updateProfile->execute([
                $email === '' ? null : $email,
                $department === '' ? null : $department,
                (int) $student['id'],
            ]);
            $_SESSION['student_profile_flash'] = 'Profile updated.';
            header('Location: profile.php');
            exit;
        } catch (PDOException $e) {
            log_database_failure($e, 'Student profile update');
            $databaseError = true;
        }
    }
}

render_student_page_start('My Profile', 'profile');
?>
<?php if ($flashMessage !== ''): ?>
    <div class="notice success" role="status"><?= student_escape($flashMessage) ?></div>
<?php endif; ?>
<?php foreach ($errors as $error): ?>
    <div class="notice error" role="alert"><?= student_escape($error) ?></div>
<?php endforeach; ?>
<?php if ($databaseError): ?>
    <div class="notice error" role="alert">Your profile could not be saved. Please try again later.</div>
<?php endif; ?>

<section class="panel">
    <p class="muted">Your name and roll number are managed by the college. You can update your contact email and department details.</p>
    <form method="post" action="profile.php" class="form-grid top-gap">
        <input type="hidden" name="csrf_token" value="<?= student_escape(student_csrf_token()) ?>">
        <div class="form-field">
            <label for="profile_first_name">First name</label>
            <input id="profile_first_name" value="<?= student_escape($student['first_name']) ?>" readonly>
        </div>
        <div class="form-field">
            <label for="profile_last_name">Last name</label>
            <input id="profile_last_name" value="<?= student_escape($student['last_name']) ?>" readonly>
        </div>
        <div class="form-field">
            <label for="profile_roll_number">Roll number</label>
            <input id="profile_roll_number" value="<?= student_escape($student['roll_number']) ?>" readonly>
        </div>
        <div class="form-field">
            <label for="profile_email">Email</label>
            <input id="profile_email" type="email" name="email" maxlength="254"
                value="<?= student_escape($email) ?>" autocomplete="email">
        </div>
        <div class="form-field">
            <label for="profile_department">Department</label>
            <input id="profile_department" name="department" maxlength="100"
                value="<?= student_escape($department) ?>">
        </div>
        <div class="form-actions">
            <button class="button" type="submit">Save profile</button>
        </div>
    </form>
</section>
<?php render_student_page_end(); ?>
