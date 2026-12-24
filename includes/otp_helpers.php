<?php
// includes/otp_helpers.php
// Database-backed 6-digit email OTPs used to verify registration / new emails.
// State lives in MariaDB (not the PHP session) so verification works on
// multi-instance AWS deployments where sessions are not shared.

const EMAIL_OTP_PURPOSE = 'email_verify';
const EMAIL_OTP_TTL = 600;               // Code lifetime in seconds
const EMAIL_OTP_RESEND_COOLDOWN = 60;    // Minimum seconds between sends
const EMAIL_OTP_MAX_ATTEMPTS = 5;        // Wrong guesses before the code is dead
const EMAIL_OTP_MAX_SENDS_PER_HOUR = 5;  // Hard cap on codes issued per account

/**
 * Store a one-shot flash message for the verification page.
 */
function otp_set_flash(string $type, string $message): void
{
    $_SESSION['email_otp_flash'] = [
        'type'    => $type === 'success' ? 'success' : 'error',
        'message' => $message,
    ];
}

/**
 * Read and clear the verification page flash message.
 */
function otp_take_flash(): ?array
{
    $flash = $_SESSION['email_otp_flash'] ?? null;
    unset($_SESSION['email_otp_flash']);
    return is_array($flash) ? $flash : null;
}

/**
 * Start the pending-verification session state. Any existing login session is
 * cleared so the account must finish verification before using the app.
 */
function otp_begin_verification(int $user_id): void
{
    unset(
        $_SESSION['user_id'],
        $_SESSION['outlet_id'],
        $_SESSION['username'],
        $_SESSION['fullname'],
        $_SESSION['role']
    );
    $_SESSION['pending_verify_user_id'] = $user_id;
}

/**
 * Forget the pending-verification state.
 */
function otp_clear_pending_verification(): void
{
    unset($_SESSION['pending_verify_user_id']);
}

/**
 * Cryptographically secure zero-padded 6-digit code.
 */
function otp_generate_code(): string
{
    return str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

/**
 * Seconds the caller still has to wait before another code can be sent.
 */
function otp_resend_wait_seconds(mysqli $conn, int $user_id, string $purpose = EMAIL_OTP_PURPOSE): int
{
    $cooldown = EMAIL_OTP_RESEND_COOLDOWN;
    $stmt = $conn->prepare(
        "SELECT GREATEST(0, ? - TIMESTAMPDIFF(SECOND, created_at, NOW())) AS wait_seconds
         FROM email_otp
         WHERE user_id = ? AND purpose = ? AND consumed_at IS NULL
         ORDER BY otp_id DESC
         LIMIT 1"
    );
    $stmt->bind_param("iis", $cooldown, $user_id, $purpose);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || $row['wait_seconds'] === null) {
        return 0;
    }

    return max(0, (int)$row['wait_seconds']);
}

/**
 * Create a fresh OTP for the user, enforcing resend cooldown and hourly cap.
 * Previous unconsumed codes are invalidated inside the same transaction.
 *
 * Returns:
 *   ['ok' => true, 'otp_id' => int, 'code' => '123456']
 *   ['ok' => false, 'error' => 'cooldown'|'rate_limit'|'server', 'message' => string, 'wait_seconds' => int]
 */
function otp_issue(mysqli $conn, int $user_id, string $email, string $purpose = EMAIL_OTP_PURPOSE): array
{
    $code = otp_generate_code();
    $hash = password_hash($code, PASSWORD_DEFAULT);
    $ttl = EMAIL_OTP_TTL;
    $cooldown = EMAIL_OTP_RESEND_COOLDOWN;
    $max_sends = EMAIL_OTP_MAX_SENDS_PER_HOUR;

    try {
        $conn->begin_transaction();

        // Serialize concurrent resend requests for the same account.
        $lock = $conn->prepare("SELECT user_id FROM user WHERE user_id = ? FOR UPDATE");
        $lock->bind_param("i", $user_id);
        $lock->execute();
        $locked = $lock->get_result()->fetch_assoc();
        $lock->close();
        if (!$locked) {
            $conn->rollback();
            return [
                'ok'          => false,
                'error'       => 'server',
                'message'     => 'We could not find that account. Please try again.',
                'wait_seconds' => 0,
            ];
        }

        $wait = otp_resend_wait_seconds($conn, $user_id, $purpose);
        if ($wait > 0) {
            $conn->rollback();
            return [
                'ok'           => false,
                'error'        => 'cooldown',
                'message'      => "Please wait $wait second" . ($wait === 1 ? '' : 's') . " before requesting another code.",
                'wait_seconds' => $wait,
            ];
        }

        $count_stmt = $conn->prepare(
            "SELECT COUNT(*) AS total
             FROM email_otp
             WHERE user_id = ? AND purpose = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)"
        );
        $count_stmt->bind_param("is", $user_id, $purpose);
        $count_stmt->execute();
        $sent_last_hour = (int)($count_stmt->get_result()->fetch_assoc()['total'] ?? 0);
        $count_stmt->close();

        if ($sent_last_hour >= $max_sends) {
            $conn->rollback();
            return [
                'ok'           => false,
                'error'        => 'rate_limit',
                'message'      => 'Too many verification codes requested. Please try again later.',
                'wait_seconds' => 0,
            ];
        }

        // Invalidate any older unused code before creating the new one.
        $invalidate = $conn->prepare(
            "UPDATE email_otp
             SET consumed_at = NOW()
             WHERE user_id = ? AND purpose = ? AND consumed_at IS NULL"
        );
        $invalidate->bind_param("is", $user_id, $purpose);
        $invalidate->execute();
        $invalidate->close();

        $insert = $conn->prepare(
            "INSERT INTO email_otp (user_id, purpose, email, otp_hash, expires_at)
             VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))"
        );
        $insert->bind_param("isssi", $user_id, $purpose, $email, $hash, $ttl);
        $insert->execute();
        $otp_id = (int)$conn->insert_id;
        $insert->close();

        $conn->commit();

        return [
            'ok'     => true,
            'otp_id' => $otp_id,
            'code'   => $code,
        ];
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
        error_log('OTP issue failed: ' . $e->getMessage());
        return [
            'ok'           => false,
            'error'        => 'server',
            'message'      => 'We could not create a verification code. Please try again.',
            'wait_seconds' => 0,
        ];
    }
}

/**
 * Verify a 6-digit code and mark the user's current email as verified.
 * The OTP row is locked and consumed atomically so a code cannot be replayed.
 *
 * Returns ['ok' => true] or ['ok' => false, 'message' => string].
 */
function otp_verify_email(mysqli $conn, int $user_id, string $code, string $purpose = EMAIL_OTP_PURPOSE): array
{
    $code = trim($code);
    if (!preg_match('/^\d{6}$/', $code)) {
        return [
            'ok'      => false,
            'message' => 'Enter the 6-digit code from your email.',
        ];
    }

    $max_attempts = EMAIL_OTP_MAX_ATTEMPTS;

    try {
        $conn->begin_transaction();

        $stmt = $conn->prepare(
            "SELECT otp_id, email, otp_hash, attempts, (expires_at > NOW()) AS is_live
             FROM email_otp
             WHERE user_id = ? AND purpose = ? AND consumed_at IS NULL
             ORDER BY otp_id DESC
             LIMIT 1
             FOR UPDATE"
        );
        $stmt->bind_param("is", $user_id, $purpose);
        $stmt->execute();
        $otp = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$otp) {
            $conn->rollback();
            return [
                'ok'      => false,
                'message' => 'Your code has expired or was already used. Request a new code.',
            ];
        }

        $otp_id = (int)$otp['otp_id'];
        $attempts = (int)$otp['attempts'];

        if ((int)$otp['is_live'] !== 1) {
            $consume = $conn->prepare("UPDATE email_otp SET consumed_at = NOW() WHERE otp_id = ?");
            $consume->bind_param("i", $otp_id);
            $consume->execute();
            $consume->close();
            $conn->commit();
            return [
                'ok'      => false,
                'message' => 'That code has expired. Request a new code.',
            ];
        }

        if ($attempts >= $max_attempts) {
            $consume = $conn->prepare("UPDATE email_otp SET consumed_at = NOW() WHERE otp_id = ?");
            $consume->bind_param("i", $otp_id);
            $consume->execute();
            $consume->close();
            $conn->commit();
            return [
                'ok'      => false,
                'message' => 'Too many incorrect attempts. Request a new code.',
            ];
        }

        if (!password_verify($code, (string)$otp['otp_hash'])) {
            $next_attempts = $attempts + 1;
            $lock_now = $next_attempts >= $max_attempts ? 1 : 0;
            $update = $conn->prepare(
                "UPDATE email_otp
                 SET attempts = ?, consumed_at = IF(?, NOW(), consumed_at)
                 WHERE otp_id = ?"
            );
            $update->bind_param("iii", $next_attempts, $lock_now, $otp_id);
            $update->execute();
            $update->close();
            $conn->commit();

            if ($lock_now === 1) {
                return [
                    'ok'      => false,
                    'message' => 'Too many incorrect attempts. Request a new code.',
                ];
            }

            $remaining = $max_attempts - $next_attempts;
            return [
                'ok'      => false,
                'message' => "Incorrect code. $remaining attempt" . ($remaining === 1 ? '' : 's') . " remaining.",
            ];
        }

        // The destination email must still match the address the code was sent to.
        $user_stmt = $conn->prepare("SELECT email FROM user WHERE user_id = ? FOR UPDATE");
        $user_stmt->bind_param("i", $user_id);
        $user_stmt->execute();
        $user = $user_stmt->get_result()->fetch_assoc();
        $user_stmt->close();
        $otp_email = (string)$otp['email'];

        if (!$user || strcasecmp((string)$user['email'], $otp_email) !== 0) {
            $consume = $conn->prepare("UPDATE email_otp SET consumed_at = NOW() WHERE otp_id = ?");
            $consume->bind_param("i", $otp_id);
            $consume->execute();
            $consume->close();
            $conn->commit();
            return [
                'ok'      => false,
                'message' => 'This code is no longer valid for your account. Request a new code.',
            ];
        }

        $verify_user = $conn->prepare("UPDATE user SET email_verified_at = NOW() WHERE user_id = ?");
        $verify_user->bind_param("i", $user_id);
        $verify_user->execute();
        $verify_user->close();

        $consume = $conn->prepare("UPDATE email_otp SET consumed_at = NOW() WHERE otp_id = ?");
        $consume->bind_param("i", $otp_id);
        $consume->execute();
        $consume->close();

        $conn->commit();

        return ['ok' => true];
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
        error_log('OTP verification failed: ' . $e->getMessage());
        return [
            'ok'      => false,
            'message' => 'Could not verify the code right now. Please try again.',
        ];
    }
}
