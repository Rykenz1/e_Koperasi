<?php
// profile.php - Account/profile management for all roles
require_once 'includes/db_connect.php';
require_once 'includes/csrf_helpers.php';
require_once 'includes/otp_helpers.php';
require_once 'includes/mailer.php';

$user_id = isset($_SESSION['user_id']) ? intval($_SESSION['user_id']) : 0;
if (!$user_id) {
    header('Location: login.php?redirect=' . rawurlencode('profile.php'));
    exit();
}

$role = $_SESSION['role'] ?? '';
$allowed_roles = ['Admin', 'Staff', 'Delivery', 'Customer'];
if (!in_array($role, $allowed_roles, true)) {
    header('Location: login.php');
    exit();
}

function profile_redirect_target(string $role): string
{
    if ($role === 'Admin') {
        return 'admin_dashboard.php';
    }
    if ($role === 'Staff') {
        return 'outlet_dashboard.php';
    }
    if ($role === 'Delivery') {
        return 'delivery_dashboard.php';
    }
    return 'index.php';
}

function profile_flash(string $type, string $message): void
{
    $_SESSION['profile_flash'] = ['type' => $type, 'message' => $message];
}

function profile_take_flash(): ?array
{
    $flash = $_SESSION['profile_flash'] ?? null;
    unset($_SESSION['profile_flash']);
    return is_array($flash) ? $flash : null;
}

function profile_load_user(mysqli $conn, int $user_id): ?array
{
    $stmt = $conn->prepare(
        "SELECT u.user_id, u.username, u.fullname, u.email, u.phone_number, u.role, u.outlet_id,
                o.outlet_name
         FROM user u
         LEFT JOIN outlet o ON o.outlet_id = u.outlet_id
         WHERE u.user_id = ?
         LIMIT 1"
    );
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $user ?: null;
}

$current_user = profile_load_user($conn, $user_id);
if (!$current_user) {
    $_SESSION = [];
    header('Location: login.php');
    exit();
}

$errors = [
    'profile'  => '',
    'email'    => '',
    'password' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!csrf_valid($_POST['csrf_token'] ?? '')) {
        $action = '';
        $errors['profile'] = 'Your session expired. Please refresh the page and try again.';
    }

    // Reload latest user state before sensitive checks.
    $fresh_user = profile_load_user($conn, $user_id);
    if (!$fresh_user) {
        $_SESSION = [];
        header('Location: login.php');
        exit();
    }
    $current_user = $fresh_user;

    if ($action === 'update_profile') {
        $username     = trim((string)($_POST['username'] ?? ''));
        $fullname     = trim((string)($_POST['fullname'] ?? ''));
        $phone_number = trim((string)($_POST['phone_number'] ?? ''));

        if ($username === '' || $fullname === '' || $phone_number === '') {
            $errors['profile'] = 'Username, full name, and phone number are required.';
        } elseif (strlen($username) > 100 || strlen($fullname) > 150 || strlen($phone_number) > 20) {
            $errors['profile'] = 'One or more fields are too long.';
        } else {
            $stmt = $conn->prepare('SELECT user_id FROM user WHERE username = ? AND user_id <> ? LIMIT 1');
            $stmt->bind_param('si', $username, $user_id);
            $stmt->execute();
            $stmt->store_result();
            $username_taken = $stmt->num_rows > 0;
            $stmt->close();

            if ($username_taken) {
                $errors['profile'] = 'That username is already in use.';
            } else {
                $stmt = $conn->prepare('UPDATE user SET username = ?, fullname = ?, phone_number = ? WHERE user_id = ?');
                $stmt->bind_param('sssi', $username, $fullname, $phone_number, $user_id);
                if ($stmt->execute()) {
                    $_SESSION['username'] = $username;
                    $_SESSION['fullname'] = $fullname;
                    $stmt->close();
                    profile_flash('success', 'Profile details updated.');
                    header('Location: profile.php');
                    exit();
                }
                $stmt->close();
                $errors['profile'] = 'Could not update profile details. Please try again.';
            }
        }

        // Keep entered values in the form on error.
        $current_user['username'] = $username;
        $current_user['fullname'] = $fullname;
        $current_user['phone_number'] = $phone_number;
    }

    if ($action === 'change_email') {
        $new_email = trim((string)($_POST['new_email'] ?? ''));
        $current_password = (string)($_POST['current_password_email'] ?? '');

        if ($new_email === '' || $current_password === '') {
            $errors['email'] = 'New email and current password are required.';
        } elseif (strlen($new_email) > 150 || !filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Please enter a valid email address.';
        } elseif (strcasecmp($new_email, (string)$current_user['email']) === 0) {
            $errors['email'] = 'The new email is the same as your current email.';
        } else {
            $stmt = $conn->prepare('SELECT password FROM user WHERE user_id = ? LIMIT 1');
            $stmt->bind_param('i', $user_id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $hash = $row['password'] ?? '';

            if (!$hash || !password_verify($current_password, $hash)) {
                $errors['email'] = 'Current password is incorrect.';
            } else {
                $stmt = $conn->prepare('SELECT user_id FROM user WHERE email = ? AND user_id <> ? LIMIT 1');
                $stmt->bind_param('si', $new_email, $user_id);
                $stmt->execute();
                $stmt->store_result();
                $email_taken = $stmt->num_rows > 0;
                $stmt->close();

                if ($email_taken) {
                    $errors['email'] = 'An account with this email already exists.';
                } else {
                    $stmt = $conn->prepare('UPDATE user SET email = ?, email_verified_at = NULL WHERE user_id = ?');
                    $stmt->bind_param('si', $new_email, $user_id);
                    if ($stmt->execute()) {
                        $stmt->close();

                        // The old address's pending code is no longer valid.
                        $invalidate = $conn->prepare(
                            'UPDATE email_otp SET consumed_at = NOW() WHERE user_id = ? AND purpose = ? AND consumed_at IS NULL'
                        );
                        $purpose = EMAIL_OTP_PURPOSE;
                        $invalidate->bind_param('is', $user_id, $purpose);
                        $invalidate->execute();
                        $invalidate->close();

                        $issue = otp_issue($conn, $user_id, $new_email);
                        $sent = $issue['ok']
                            && send_otp_email(
                                $new_email,
                                (string)($current_user['fullname'] ?? ''),
                                $issue['code']
                            );

                        otp_begin_verification($user_id);
                        if (!$issue['ok']) {
                            otp_set_flash('error', 'Your email address was updated, but a verification code could not be created. ' . $issue['message']);
                        } elseif (!$sent) {
                            otp_set_flash('error', 'Your email address was updated, but we could not send the verification code. Use Resend code to try again.');
                        } else {
                            otp_set_flash('success', "Email address updated. We sent a 6-digit verification code to $new_email.");
                        }

                        $conn->close();
                        header('Location: verify_otp.php');
                        exit();
                    }
                    $stmt->close();
                    $errors['email'] = 'Could not update email address. Please try again.';
                }
            }
        }

        $current_user['pending_email'] = $new_email;
    }

    if ($action === 'change_password') {
        $current_password = (string)($_POST['current_password'] ?? '');
        $new_password = (string)($_POST['new_password'] ?? '');
        $confirm_password = (string)($_POST['confirm_password'] ?? '');

        if ($current_password === '' || $new_password === '' || $confirm_password === '') {
            $errors['password'] = 'All password fields are required.';
        } elseif (strlen($new_password) < 6) {
            $errors['password'] = 'New password must be at least 6 characters long.';
        } elseif ($new_password !== $confirm_password) {
            $errors['password'] = 'New password and confirmation do not match.';
        } else {
            $stmt = $conn->prepare('SELECT password FROM user WHERE user_id = ? LIMIT 1');
            $stmt->bind_param('i', $user_id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $hash = $row['password'] ?? '';

            if (!$hash || !password_verify($current_password, $hash)) {
                $errors['password'] = 'Current password is incorrect.';
            } elseif (password_verify($new_password, $hash)) {
                $errors['password'] = 'New password must be different from your current password.';
            } else {
                $new_hash = password_hash($new_password, PASSWORD_DEFAULT);
                $stmt = $conn->prepare('UPDATE user SET password = ? WHERE user_id = ?');
                $stmt->bind_param('si', $new_hash, $user_id);
                if ($stmt->execute()) {
                    $stmt->close();
                    session_regenerate_id(true);
                    profile_flash('success', 'Password updated.');
                    header('Location: profile.php');
                    exit();
                }
                $stmt->close();
                $errors['password'] = 'Could not update password. Please try again.';
            }
        }
    }
}

$flash = profile_take_flash();
$back_url = profile_redirect_target($role);
$back_label = $role === 'Customer' ? 'Back to store' : 'Back to dashboard';
$display_name = trim((string)($current_user['fullname'] ?? $current_user['username'] ?? 'User'));
$pending_email = (string)($current_user['pending_email'] ?? $current_user['email'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile - e-Koperasi</title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/profile.css">
</head>
<body class="profile-body">
    <div class="profile-page">
        <header class="profile-header">
            <a class="profile-brand" href="<?php echo htmlspecialchars($back_url, ENT_QUOTES, 'UTF-8'); ?>">
                <span class="profile-brand-mark">e</span>
                <span>e-Koperasi</span>
            </a>
            <div class="profile-header-actions">
                <span class="profile-user-name">Hi, <?php echo htmlspecialchars($display_name, ENT_QUOTES, 'UTF-8'); ?></span>
                <a class="profile-link" href="<?php echo htmlspecialchars($back_url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($back_label, ENT_QUOTES, 'UTF-8'); ?></a>
                <a class="profile-link profile-link-muted" href="logout.php">Logout</a>
            </div>
        </header>

        <main class="profile-main">
            <div class="profile-intro">
                <p class="profile-eyebrow">Account settings</p>
                <h1>My Profile</h1>
                <p class="profile-subtitle">Manage your personal details, email address, and password.</p>
            </div>

            <?php if ($flash): ?>
                <div class="alert alert-<?php echo $flash['type'] === 'success' ? 'success' : 'error'; ?> profile-alert">
                    <?php echo htmlspecialchars($flash['message'], ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <section class="profile-card">
                <div class="profile-card-header">
                    <div>
                        <h2>Account summary</h2>
                        <p>Your account information.</p>
                    </div>
                    <span class="profile-role-badge"><?php echo htmlspecialchars($role, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <dl class="profile-summary">
                    <div class="profile-summary-row">
                        <dt>Username</dt>
                        <dd><?php echo htmlspecialchars((string)$current_user['username'], ENT_QUOTES, 'UTF-8'); ?></dd>
                    </div>
                    <div class="profile-summary-row">
                        <dt>Email</dt>
                        <dd><?php echo htmlspecialchars((string)$current_user['email'], ENT_QUOTES, 'UTF-8'); ?></dd>
                    </div>
                    <div class="profile-summary-row">
                        <dt>Role</dt>
                        <dd><?php echo htmlspecialchars((string)$current_user['role'], ENT_QUOTES, 'UTF-8'); ?></dd>
                    </div>
                    <?php if (!empty($current_user['outlet_name'])): ?>
                        <div class="profile-summary-row">
                            <dt>Assigned outlet</dt>
                            <dd><?php echo htmlspecialchars((string)$current_user['outlet_name'], ENT_QUOTES, 'UTF-8'); ?></dd>
                        </div>
                    <?php endif; ?>
                </dl>
            </section>

            <section class="profile-card">
                <div class="profile-card-header">
                    <div>
                        <h2>Profile details</h2>
                        <p>Update the name and contact details shown on your account.</p>
                    </div>
                </div>

                <?php if ($errors['profile'] !== ''): ?>
                    <div class="alert alert-error profile-alert"><?php echo htmlspecialchars($errors['profile'], ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>

                <form method="POST" action="profile.php" class="profile-form">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="update_profile">

                    <div class="form-group">
                        <label for="username">Username</label>
                        <input type="text" id="username" name="username" maxlength="100" required
                               value="<?php echo htmlspecialchars((string)$current_user['username'], ENT_QUOTES, 'UTF-8'); ?>">
                    </div>

                    <div class="form-group">
                        <label for="fullname">Full Name</label>
                        <input type="text" id="fullname" name="fullname" maxlength="150" required
                               value="<?php echo htmlspecialchars((string)$current_user['fullname'], ENT_QUOTES, 'UTF-8'); ?>">
                    </div>

                    <div class="form-group">
                        <label for="phone_number">Phone Number</label>
                        <input type="tel" id="phone_number" name="phone_number" maxlength="20" required
                               value="<?php echo htmlspecialchars((string)$current_user['phone_number'], ENT_QUOTES, 'UTF-8'); ?>">
                    </div>

                    <div class="profile-form-actions">
                        <button type="submit" class="btn-primary">Save details</button>
                    </div>
                </form>
            </section>

            <section class="profile-card">
                <div class="profile-card-header">
                    <div>
                        <h2>Email address</h2>
                        <p>Use your current password to confirm an email change.</p>
                    </div>
                </div>

                <?php if ($errors['email'] !== ''): ?>
                    <div class="alert alert-error profile-alert"><?php echo htmlspecialchars($errors['email'], ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>

                <form method="POST" action="profile.php" class="profile-form">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="change_email">

                    <div class="form-group">
                        <label for="new_email">New email address</label>
                        <input type="email" id="new_email" name="new_email" maxlength="150" required
                               value="<?php echo htmlspecialchars($pending_email, ENT_QUOTES, 'UTF-8'); ?>">
                    </div>

                    <div class="form-group">
                        <label for="current_password_email">Current password</label>
                        <div class="password-field">
                            <input type="password" id="current_password_email" name="current_password_email" required>
                            <button type="button" class="password-toggle" aria-label="Show password" aria-pressed="false" title="Show password">
                                <svg class="icon-eye" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                    <path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                </svg>
                                <svg class="icon-eye-off" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                    <path d="M3 3l18 18"></path>
                                    <path d="M10.7 6.1A11.5 11.5 0 0 1 12 6c6.5 0 10 6 10 6a16.9 16.9 0 0 1-3.8 4.4"></path>
                                    <path d="M9.5 9.6A3 3 0 0 0 12 15a3 3 0 0 0 2.2-1"></path>
                                    <path d="M6.2 6.3C2.8 8.2 2 12 2 12s3.5 6 10 6c1.8 0 3.4-.5 4.8-1.1"></path>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <div class="profile-form-actions">
                        <button type="submit" class="btn-primary">Update email</button>
                    </div>
                </form>
            </section>

            <section class="profile-card">
                <div class="profile-card-header">
                    <div>
                        <h2>Password</h2>
                        <p>Choose a new password. You will stay signed in on this device.</p>
                    </div>
                </div>

                <?php if ($errors['password'] !== ''): ?>
                    <div class="alert alert-error profile-alert"><?php echo htmlspecialchars($errors['password'], ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>

                <form method="POST" action="profile.php" class="profile-form">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="change_password">

                    <div class="form-group">
                        <label for="current_password">Current password</label>
                        <div class="password-field">
                            <input type="password" id="current_password" name="current_password" required>
                            <button type="button" class="password-toggle" aria-label="Show password" aria-pressed="false" title="Show password">
                                <svg class="icon-eye" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                    <path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                </svg>
                                <svg class="icon-eye-off" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                    <path d="M3 3l18 18"></path>
                                    <path d="M10.7 6.1A11.5 11.5 0 0 1 12 6c6.5 0 10 6 10 6a16.9 16.9 0 0 1-3.8 4.4"></path>
                                    <path d="M9.5 9.6A3 3 0 0 0 12 15a3 3 0 0 0 2.2-1"></path>
                                    <path d="M6.2 6.3C2.8 8.2 2 12 2 12s3.5 6 10 6c1.8 0 3.4-.5 4.8-1.1"></path>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="new_password">New password</label>
                        <div class="password-field">
                            <input type="password" id="new_password" name="new_password" minlength="6" required>
                            <button type="button" class="password-toggle" aria-label="Show password" aria-pressed="false" title="Show password">
                                <svg class="icon-eye" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                    <path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                </svg>
                                <svg class="icon-eye-off" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                    <path d="M3 3l18 18"></path>
                                    <path d="M10.7 6.1A11.5 11.5 0 0 1 12 6c6.5 0 10 6 10 6a16.9 16.9 0 0 1-3.8 4.4"></path>
                                    <path d="M9.5 9.6A3 3 0 0 0 12 15a3 3 0 0 0 2.2-1"></path>
                                    <path d="M6.2 6.3C2.8 8.2 2 12 2 12s3.5 6 10 6c1.8 0 3.4-.5 4.8-1.1"></path>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="confirm_password">Confirm new password</label>
                        <div class="password-field">
                            <input type="password" id="confirm_password" name="confirm_password" minlength="6" required>
                            <button type="button" class="password-toggle" aria-label="Show password" aria-pressed="false" title="Show password">
                                <svg class="icon-eye" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                    <path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                </svg>
                                <svg class="icon-eye-off" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                    <path d="M3 3l18 18"></path>
                                    <path d="M10.7 6.1A11.5 11.5 0 0 1 12 6c6.5 0 10 6 10 6a16.9 16.9 0 0 1-3.8 4.4"></path>
                                    <path d="M9.5 9.6A3 3 0 0 0 12 15a3 3 0 0 0 2.2-1"></path>
                                    <path d="M6.2 6.3C2.8 8.2 2 12 2 12s3.5 6 10 6c1.8 0 3.4-.5 4.8-1.1"></path>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <div class="profile-form-actions">
                        <button type="submit" class="btn-primary">Update password</button>
                    </div>
                </form>
            </section>
        </main>
    </div>

    <script src="js/auth.js"></script>
</body>
</html>
