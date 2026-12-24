<?php
// includes/mailer.php
// Sends the email-verification OTP through one of two env-selected transports:
//   APP_ENV=local MAIL_MODE=log  -> writes the email to the PHP error log only
//   APP_ENV=production MAIL_MODE=lambda (default) -> POSTs to API Gateway,
//                                                    which invokes the OTP Lambda.
// Local log mode must never be used outside APP_ENV=local.

require_once __DIR__ . '/otp_helpers.php';

/**
 * Send the 6-digit verification code to the user's email address.
 */
function send_otp_email(string $to_email, string $fullname, string $otp_code): bool
{
    $app_env = strtolower(trim((string)(getenv('APP_ENV') ?: 'production')));
    $mode = strtolower(trim((string)(getenv('MAIL_MODE') ?: ($app_env === 'local' ? 'log' : 'lambda'))));

    if ($mode === 'log') {
        if ($app_env !== 'local') {
            error_log('OTP mail: MAIL_MODE=log is refused unless APP_ENV=local.');
            return false;
        }
        if (!preg_match('/^\d{6}$/', $otp_code)) {
            return false;
        }
        $name = trim($fullname) !== '' ? trim($fullname) : 'Customer';
        error_log(sprintf(
            '[e-Koperasi local OTP] to=%s name=%s code=%s expires_in=%d seconds',
            $to_email,
            $name,
            $otp_code,
            EMAIL_OTP_TTL
        ));
        return true;
    }

    if ($mode !== 'lambda') {
        error_log("OTP mail: unknown MAIL_MODE '$mode'.");
        return false;
    }

    $api_url = trim((string)(getenv('OTP_API_URL') ?: ''));
    $api_secret = (string)(getenv('OTP_API_SECRET') ?: '');
    if ($api_url === '' || $api_secret === '') {
        error_log('OTP mail: OTP_API_URL and OTP_API_SECRET must be configured for lambda mode.');
        return false;
    }
    if (!filter_var($to_email, FILTER_VALIDATE_EMAIL)) {
        error_log('OTP mail: invalid recipient email address.');
        return false;
    }
    if (!function_exists('curl_init')) {
        error_log('OTP mail: PHP cURL extension is unavailable.');
        return false;
    }

    $payload = json_encode([
        'email'    => $to_email,
        'fullname' => $fullname,
        'otp'      => $otp_code,
    ]);

    $ch = curl_init($api_url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-OTP-Secret: ' . $api_secret,
        ],
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT        => 8,
    ]);
    $response = curl_exec($ch);
    $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_err = curl_error($ch);
    curl_close($ch);

    if ($response === false || $http_code < 200 || $http_code >= 300) {
        error_log('OTP mail: API request failed with HTTP ' . $http_code . ($curl_err ? ' (' . $curl_err . ')' : ''));
        return false;
    }

    return true;
}
