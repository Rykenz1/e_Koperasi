<?php
// includes/account_helpers.php
// Shared helpers for customer account status (Active / Suspended / Banned).
// Used by customers.php, login.php, forgot_password.php, and db_connect.php.

define('ACCOUNT_STATUS_ACTIVE', 'Active');
define('ACCOUNT_STATUS_SUSPENDED', 'Suspended');
define('ACCOUNT_STATUS_BANNED', 'Banned');

/**
 * Return the login-block message for a Suspended/Banned account, or null
 * when the account is allowed to log in. The stored reason is included
 * verbatim (escaped by the caller at render time).
 */
function account_block_message(?string $status, ?string $reason): ?string
{
    $status = (string) $status;
    $label = null;

    if ($status === ACCOUNT_STATUS_SUSPENDED) {
        $label = 'suspended';
    } elseif ($status === ACCOUNT_STATUS_BANNED) {
        $label = 'banned';
    } else {
        return null;
    }

    $reason = trim((string) $reason);
    if ($reason !== '') {
        return 'Your account has been ' . $label . '. Reason: ' . $reason;
    }

    return 'Your account has been ' . $label . '. Please contact support.';
}

/**
 * Normalise a submitted status action to the account_status value it sets,
 * or null for an unknown action. Reactivate is handled separately because
 * it also clears the reason.
 */
function account_status_for_action(string $action): ?string
{
    if ($action === 'suspend') {
        return ACCOUNT_STATUS_SUSPENDED;
    }
    if ($action === 'ban') {
        return ACCOUNT_STATUS_BANNED;
    }

    return null;
}
