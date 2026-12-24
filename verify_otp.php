<?php
// verify_otp.php
// Email verification step: enter the 6-digit code sent at registration or
// after changing the account email address.

require_once 'includes/db_connect.php';
require_once 'includes/csrf_helpers.php';
require_once 'includes/otp_helpers.php';
require_once 'includes/mailer.php';

$pending_user_id = (int)($_SESSION['pending_verify_user_id'] ?? 0);
if ($pending_user_id <= 0) {
    header('Location: login.php');
    exit();
}

$stmt = $conn->prepare(
    "SELECT user_id, fullname, email, email_verified_at
     FROM user
     WHERE user_id = ?
     LIMIT 1"
);
$stmt->bind_param("i", $pending_user_id);
$stmt->execute();
$pending_user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$pending_user) {
    otp_clear_pending_verification();
    $conn->close();
    header('Location: register.php');
    exit();
}

$error = '';
$success = '';
$flash = otp_take_flash();
$already_verified = !empty($pending_user['email_verified_at']);
if ($already_verified) {
    otp_clear_pending_verification();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        $error = 'Invalid or expired request. Please try again.';
    } elseif ($already_verified) {
        $error = 'This email address is already verified. Please log in.';
    } elseif ($action === 'verify') {
        $code_input = $_POST['code'] ?? '';
        if (is_array($code_input)) {
            $code_parts = [];
            foreach ($code_input as $part) {
                $code_parts[] = trim((string)$part);
            }
            $code = trim(implode('', $code_parts));
        } else {
            $code = trim((string)$code_input);
        }
        $result = otp_verify_email($conn, $pending_user_id, $code);

        if ($result['ok']) {
            otp_clear_pending_verification();
            session_regenerate_id(true);
            $already_verified = true;
            $flash = null;
            $success = 'Email verified successfully! You can now log in.';
        } else {
            $error = $result['message'];
        }
    } elseif ($action === 'resend') {
        $issue = otp_issue($conn, $pending_user_id, (string)$pending_user['email']);
        if (!$issue['ok']) {
            otp_set_flash('error', $issue['message']);
        } else {
            $sent = send_otp_email(
                (string)$pending_user['email'],
                (string)$pending_user['fullname'],
                $issue['code']
            );
            if ($sent) {
                otp_set_flash('success', 'A new 6-digit code was sent to ' . $pending_user['email'] . '.');
            } else {
                otp_set_flash('error', 'We could not send the verification code right now. Please try again shortly.');
            }
        }
        $conn->close();
        header('Location: verify_otp.php');
        exit();
    } else {
        $error = 'Invalid request. Please try again.';
    }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verify Email - e-Koperasi</title>
    <link rel="stylesheet" href="css/auth.css">
</head>
<body>

<div class="auth-container">
    <h2>Verify Your Email</h2>

    <?php if (!empty($error)): ?>
        <div class="alert alert-error"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <?php if ($flash !== null): ?>
        <div class="alert alert-<?php echo $flash['type'] === 'success' ? 'success' : 'error'; ?>">
            <?php echo htmlspecialchars((string)$flash['message'], ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <?php if ($already_verified): ?>
        <?php if ($success !== ''): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php else: ?>
            <div class="alert alert-success">This email address is already verified.</div>
        <?php endif; ?>
        <div class="auth-link">
            <a href="login.php">Go to Login</a>
        </div>
    <?php else: ?>
        <p class="auth-hint">
            Enter the 6-digit code sent to
            <strong><?php echo htmlspecialchars((string)$pending_user['email'], ENT_QUOTES, 'UTF-8'); ?></strong>.
            The code expires in 10 minutes.
        </p>

        <form action="verify_otp.php" method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="verify">

            <div class="form-group">
                <label for="code_1">Verification Code</label>
                <div class="otp-inputs">
                    <?php for ($i = 1; $i <= 6; $i++): ?>
                        <input type="text" id="code_<?php echo $i; ?>" name="code[]"
                               class="otp-digit" inputmode="numeric" pattern="[0-9]"
                               maxlength="1" autocapitalize="off" spellcheck="false"
                               <?php echo $i === 1 ? 'autocomplete="one-time-code"' : 'autocomplete="off"'; ?>
                               aria-label="Digit <?php echo $i; ?> of 6"
                               data-otp-digit required>
                    <?php endfor; ?>
                </div>
            </div>

            <button type="submit">Verify Email</button>
        </form>

        <form action="verify_otp.php" method="POST" class="auth-resend">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="resend">
            <button type="submit" class="auth-button-secondary">Resend Code</button>
        </form>

        <div class="auth-link">
            <a href="login.php">Back to Login</a>
        </div>
    <?php endif; ?>
</div>

<script src="js/otp.js"></script>
</body>
</html>
