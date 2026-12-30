<?php

// login.php
require_once 'includes/db_connect.php';
require_once 'includes/otp_helpers.php';

/**
 * Only allow local storefront pages as post-login redirect targets.
 */
function safe_login_redirect(?string $url): ?string
{
    if ($url === null) {
        return null;
    }

    $url = trim($url);
    if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url)) {
        return null;
    }

    $parts = parse_url($url);
    if ($parts === false
        || isset($parts['scheme'])
        || isset($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['port'])) {
        return null;
    }

    $path = $parts['path'] ?? '';
    $allowed = ['index.php', 'checkout.php', 'payment.php', 'my_orders.php', 'profile.php'];
    if (!in_array($path, $allowed, true)) {
        return null;
    }

    $query = $parts['query'] ?? '';
    if ($query !== '' && preg_match('/[\x00-\x1F\x7F]/', $query)) {
        return null;
    }

    return $path . ($query !== '' ? '?' . $query : '');
}

$redirect = safe_login_redirect($_GET['redirect'] ?? $_POST['redirect'] ?? null);
$error = "";

// One-time message left by db_connect.php when a Suspended/Banned customer's
// active session was cleared.
if (!empty($_SESSION['login_error_flash'])) {
    $error = (string) $_SESSION['login_error_flash'];
    unset($_SESSION['login_error_flash']);
}

// 2. Handle Form Submission
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $login_id = trim($_POST['login_id']); // Accepts either email or username
    $password = $_POST['password'];

    if (empty($login_id) || empty($password)) {
        $error = "Please enter both your email/username and password.";
    } else {
        // 3. Query the `user` table using prepared statements
        $stmt = $conn->prepare("SELECT user_id, outlet_id, username, fullname, email, password, role, email_verified_at, account_status, status_reason FROM user WHERE email = ? OR username = CONVERT(? USING utf8mb4) COLLATE utf8mb4_bin LIMIT 1");
        $stmt->bind_param("ss", $login_id, $login_id);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($user = $result->fetch_assoc()) {
            // 4. Verify the hashed password
            if (password_verify($password, $user['password'])) {
                // Suspended/Banned customers cannot sign in. Only reveal the
                // status after the password was verified, so guessing logins
                // cannot probe account state.
                $block_message = account_block_message($user['account_status'] ?? ACCOUNT_STATUS_ACTIVE, $user['status_reason'] ?? null);
                if ($block_message !== null) {
                    $error = $block_message;
                } else {
                    // Regenerate session ID to prevent session fixation attacks
                    session_regenerate_id(true);

                    // Unverified self-registered accounts must complete the OTP step.
                    if (empty($user['email_verified_at'])) {
                        otp_begin_verification((int)$user['user_id']);
                        otp_set_flash('error', 'Please verify your email before signing in. Enter the 6-digit code we emailed you.');
                        header("Location: verify_otp.php");
                        exit();
                    }

                    otp_clear_pending_verification();

                    // Store user session variables
                    $_SESSION['user_id']   = $user['user_id'];
                    $_SESSION['outlet_id'] = $user['outlet_id'];
                    $_SESSION['username']  = $user['username'];
                    $_SESSION['fullname']  = $user['fullname'];
                    $_SESSION['role']      = $user['role'];

                    // 5. Role-based redirection. Honor a safe redirect for all roles
                    // (e.g. profile.php), otherwise fall back to role defaults.
                    if ($redirect !== null) {
                        header("Location: " . $redirect);
                    } elseif ($user['role'] === 'Admin') {
                        header("Location: admin_dashboard.php");
                    } elseif ($user['role'] === 'Staff') {
                        header("Location: outlet_dashboard.php");
                    } elseif ($user['role'] === 'Delivery') {
                        header("Location: delivery_dashboard.php");
                    } else {
                        header("Location: index.php"); // Customer default
                    }
                    exit();
                }
            } else {
                // Generic error message prevents user enumeration
                $error = "Invalid email/username or password.";
            }
        } else {
            $error = "Invalid email/username or password.";
        }
        $stmt->close();
    }
}
$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - e-Koperasi</title>
    <link rel="stylesheet" href="css/auth.css">
</head>
<body>

<div class="auth-container">
    <h2>Login to e-Koperasi</h2>

    <?php if (!empty($error)): ?>
        <div class="alert alert-error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <form action="login.php" method="POST">
        <?php if ($redirect !== null): ?>
            <input type="hidden" name="redirect" value="<?php echo htmlspecialchars($redirect, ENT_QUOTES, 'UTF-8'); ?>">
        <?php endif; ?>

        <div class="form-group">
            <label for="login_id">Email or Username</label>
            <input type="text" id="login_id" name="login_id" required 
                   value="<?php echo isset($_POST['login_id']) ? htmlspecialchars($_POST['login_id']) : ''; ?>">
        </div>

        <div class="form-group">
            <label for="password">Password</label>
            <div class="password-field">
                <input type="password" id="password" name="password" required>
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

        <button type="submit">Login</button>
    </form>

    <div class="auth-link">
        Don't have an account? <a href="register.php">Register here</a>
    </div>
    <div class="auth-link">
        <a href="forgot_password.php">Forgot password?</a>
    </div>
</div>

<script src="js/auth.js"></script>
</body>
</html>
