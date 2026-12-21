<?php
// includes/order_token_helpers.php
// Per-outlet, per-day pickup tokens. Tokens are display-only; order_id stays
// the internal key for links, POST handlers, and audit records.

const ORDER_TOKEN_MAX = 999;

/**
 * Format a stored token as a zero-padded 3-digit pickup number.
 */
function format_order_token($token): string
{
    $token = intval($token);
    if ($token < 1 || $token > ORDER_TOKEN_MAX) {
        return '---';
    }

    return str_pad((string) $token, 3, '0', STR_PAD_LEFT);
}

/**
 * Reserve the next token for one outlet on $token_date (Y-m-d).
 *
 * Must be called inside the caller's transaction. The counter row stays locked
 * until commit/rollback, so concurrent checkouts at the same outlet cannot get
 * the same token while other outlets proceed independently.
 *
 * @throws RuntimeException when the daily limit of 999 tokens is reached.
 */
function allocate_order_token($conn, int $outlet_id, string $token_date): int
{
    $stmt = $conn->prepare("
        INSERT INTO order_token_counter (outlet_id, token_date, last_token)
        VALUES (?, ?, 1)
        ON DUPLICATE KEY UPDATE last_token = last_token + 1
    ");
    if (!$stmt) {
        throw new RuntimeException('Could not allocate an order token.');
    }
    $stmt->bind_param('is', $outlet_id, $token_date);
    $stmt->execute();
    $stmt->close();

    $read = $conn->prepare("
        SELECT last_token
        FROM order_token_counter
        WHERE outlet_id = ? AND token_date = ?
        LIMIT 1
    ");
    if (!$read) {
        throw new RuntimeException('Could not read the allocated order token.');
    }
    $read->bind_param('is', $outlet_id, $token_date);
    $read->execute();
    $row = $read->get_result()->fetch_assoc();
    $read->close();

    $token = intval($row['last_token'] ?? 0);
    if ($token > ORDER_TOKEN_MAX) {
        throw new RuntimeException(
            "This outlet has reached today's limit of 999 orders. Please try again tomorrow."
        );
    }
    if ($token < 1) {
        throw new RuntimeException('Could not allocate an order token.');
    }

    return $token;
}
