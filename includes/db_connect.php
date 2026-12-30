<?php
// db_connect.php

// Start the session here so you don't have to repeat session_start() on every page either
if (session_status() === PHP_SESSION_NONE) {
    // Detect HTTPS directly, or behind an ALB / reverse proxy.
    $is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $is_https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

// Read from environment variables (for AWS EC2/RDS), fallback to local XAMPP defaults
$servername  = getenv('DB_HOST') ?: "127.0.0.1";
$db_username = getenv('DB_USER') ?: "root";
$db_password = getenv('DB_PASS') ?: "";
$dbname      = getenv('DB_NAME') ?: "e_koperasi_db";

$conn = new mysqli($servername, $db_username, $db_password, $dbname);

if ($conn->connect_error) {
    // Log the technical error internally instead of exposing DB details to users
    error_log("Database connection failed: " . $conn->connect_error);
    die("Database connection error. Please try again later.");
}

// Ensure proper UTF-8 character encoding
$conn->set_charset("utf8mb4");

require_once __DIR__ . '/account_helpers.php';

// Block existing sessions of Suspended/Banned customers. Their session is
// cleared and they are sent to login.php with a one-time message explaining why.
if (!empty($_SESSION['user_id']) && ($_SESSION['role'] ?? '') === 'Customer') {
    $guard_user_id = (int) $_SESSION['user_id'];
    $guard_stmt = $conn->prepare(
        "SELECT account_status, status_reason FROM user WHERE user_id = ? AND role = 'Customer' LIMIT 1"
    );
    $guard_stmt->bind_param('i', $guard_user_id);
    $guard_stmt->execute();
    $guard_row = $guard_stmt->get_result()->fetch_assoc();
    $guard_stmt->close();

    if (!$guard_row || $guard_row['account_status'] !== ACCOUNT_STATUS_ACTIVE) {
        $guard_message = $guard_row
            ? account_block_message($guard_row['account_status'], $guard_row['status_reason'])
            : null;

        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        if ($guard_message !== null) {
            $_SESSION['login_error_flash'] = $guard_message;
        }
        header('Location: login.php');
        exit();
    }
}
?>