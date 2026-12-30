<?php
// forgot_password.php

require_once 'includes/db_connect.php';
require_once 'includes/csrf_helpers.php';

const PASSWORD_RESET_TTL = 600;          // Verified identity is valid for 10 minutes
const PASSWORD_RESET_MAX_ATTEMPTS = 5;   // Failed verification attempts before a cool-down
const PASSWORD_RESET_LOCKOUT = 300;      // Cool-down duration in seconds

$error = "";
$success = "";

// "Start over" link on the reset step
if ($_SERVER["REQUEST_METHOD"] === "GET" && isset($_GET['restart'])) {
    unset($_SESSION['password_reset']);
    header("Location: forgot_password.php");
    exit();
}

// Load any in-progress verified reset, discarding it if it has expired
$reset = $_SESSION['password_reset'] ?? null;
if (!is_array($reset)
    || empty($reset['user_id'])
    || empty($reset['verified_at'])
    || (time() - (int)$reset['verified_at']) > PASSWORD_RESET_TTL) {
    unset($_SESSION['password_reset']);
    $reset = null;
}

// Clear an expired verification cool-down
$reset_attempts = (int)($_SESSION['password_reset_attempts'] ?? 0);
$reset_locked_until = (int)($_SESSION['password_reset_locked_until'] ?? 0);
if ($reset_locked_until > 0 && $reset_locked_until <= time()) {
    unset($_SESSION['password_reset_locked_until'], $_SESSION['password_reset_attempts']);
    $reset_attempts = 0;
    $reset_locked_until = 0;
}

$step = $reset !== null ? 'reset' : 'verify';

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = (string)($_POST['action'] ?? '');

    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        $error = "Invalid or expired request. Please try again.";
    } elseif ($action === 'verify') {
        // Step 1: verify ownership using details already on the account
        if ($reset_locked_until > time()) {
            $error = "Too many failed attempts. Please try again in a few minutes.";
        } else {
            $username = trim((string)($_POST['username'] ?? ''));
            $email = trim((string)($_POST['email'] ?? ''));
            $phone_number = trim((string)($_POST['phone_number'] ?? ''));

            if ($username === '' || $email === '' || $phone_number === '') {
                $error = "Please enter your username, email address, and phone number.";
            } else {
                // Suspended/Banned accounts cannot start a password reset.
                $stmt = $conn->prepare(
                    "SELECT user_id FROM user WHERE username = ? AND email = ? AND phone_number = ? AND account_status = 'Active' LIMIT 1"
                );
                $stmt->bind_param("sss", $username, $email, $phone_number);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if ($row) {
                    unset(
                        $_SESSION['password_reset_attempts'],
                        $_SESSION['password_reset_locked_until']
                    );
                    $reset = [
                        'user_id' => (int)$row['user_id'],
                        'verified_at' => time(),
                    ];
                    $_SESSION['password_reset'] = $reset;
                    $reset_attempts = 0;
                    $reset_locked_until = 0;
                    $step = 'reset';
                } else {
                    // Generic message prevents account enumeration
                    $error = "The details do not match any account.";
                    $reset_attempts++;
                    if ($reset_attempts >= PASSWORD_RESET_MAX_ATTEMPTS) {
                        $_SESSION['password_reset_attempts'] = 0;
                        $_SESSION['password_reset_locked_until'] = time() + PASSWORD_RESET_LOCKOUT;
                    } else {
                        $_SESSION['password_reset_attempts'] = $reset_attempts;
                    }
                }
            }
        }
    } elseif ($action === 'reset') {
        // Step 2: set the new password for the verified account
        if ($reset === null) {
            $step = 'verify';
            $error = "Your reset session has expired. Please verify your details again.";
        } else {
            $new_password = (string)($_POST['new_password'] ?? '');
            $confirm_password = (string)($_POST['confirm_password'] ?? '');

            if ($new_password === '' || $confirm_password === '') {
                $error = "Please enter and confirm your new password.";
            } elseif (strlen($new_password) < 6) {
                $error = "Password must be at least 6 characters long.";
            } elseif ($new_password !== $confirm_password) {
                $error = "Passwords do not match.";
            } else {
                $user_id = (int)$reset['user_id'];
                $stmt = $conn->prepare("SELECT password FROM user WHERE user_id = ? AND account_status = 'Active' LIMIT 1");
                $stmt->bind_param("i", $user_id);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $current_hash = $row['password'] ?? '';

                if ($current_hash === '') {
                    unset($_SESSION['password_reset']);
                    $reset = null;
                    $step = 'verify';
                    $error = "Your reset session is no longer valid. Please verify your details again.";
                } elseif (password_verify($new_password, $current_hash)) {
                    $error = "New password must be different from your current password.";
                } else {
                    $new_hash = password_hash($new_password, PASSWORD_DEFAULT);
                    $stmt = $conn->prepare("UPDATE user SET password = ? WHERE user_id = ?");
                    $stmt->bind_param("si", $new_hash, $user_id);

                    if ($stmt->execute()) {
                        $stmt->close();
                        unset(
                            $_SESSION['password_reset'],
                            $_SESSION['password_reset_attempts'],
                            $_SESSION['password_reset_locked_until']
                        );
                        $reset = null;
                        session_regenerate_id(true);
                        $step = 'done';
                        $success = "Your password has been reset. You can now log in with your new password.";
                    } else {
                        error_log('Password reset failed: ' . $stmt->error);
                        $stmt->close();
                        $error = "Could not update your password. Please try again.";
                    }
                }
            }
        }
    } else {
        $error = "Invalid request. Please try again.";
    }
}
$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password - e-Koperasi</title>
    <link rel="stylesheet" href="css/auth.css">
</head>
<body>

<div class="auth-container">
    <h2>Forgot Password</h2>

    <?php if (!empty($error)): ?>
        <div class="alert alert-error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <?php if ($step === 'done'): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
        <div class="auth-link">
            <a href="login.php">Back to Login</a>
        </div>
    <?php elseif ($step === 'verify'): ?>
        <p class="auth-hint">Enter the username, email address, and phone number on your account to verify it's you.</p>

        <form action="forgot_password.php" method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="verify">

            <div class="form-group">
                <label for="username">Username</label>
                <input type="text" id="username" name="username" maxlength="100" required
                       value="<?php echo isset($_POST['username']) ? htmlspecialchars($_POST['username']) : ''; ?>">
            </div>

            <div class="form-group">
                <label for="email">Email Address</label>
                <input type="email" id="email" name="email" maxlength="150" required
                       value="<?php echo isset($_POST['email']) ? htmlspecialchars($_POST['email']) : ''; ?>">
            </div>

            <div class="form-group">
                <label for="phone_number">Phone Number</label>
                <input type="tel" id="phone_number" name="phone_number" maxlength="20" required
                       placeholder="e.g., 0123456789"
                       value="<?php echo isset($_POST['phone_number']) ? htmlspecialchars($_POST['phone_number']) : ''; ?>">
            </div>

            <button type="submit">Verify Account</button>
        </form>

        <div class="auth-link">
            <a href="login.php">Back to Login</a>
        </div>
    <?php else: ?>
        <p class="auth-hint">Identity verified. Choose a new password (at least 6 characters).</p>

        <form action="forgot_password.php" method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="reset">

            <div class="form-group">
                <label for="new_password">New Password</label>
                <div class="password-field">
                    <input type="password" id="new_password" name="new_password" required>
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
                <label for="confirm_password">Confirm New Password</label>
                <div class="password-field">
                    <input type="password" id="confirm_password" name="confirm_password" required>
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

            <button type="submit">Reset Password</button>
        </form>

        <div class="auth-link">
            <a href="forgot_password.php?restart=1">Start over</a> &middot; <a href="login.php">Back to Login</a>
        </div>
    <?php endif; ?>
</div>

<script src="js/auth.js"></script>
</body>
</html>
