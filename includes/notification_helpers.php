<?php
// includes/notification_helpers.php
// Sends customer order-status notifications to NOTIFY_API_URL (AWS Lambda/API Gateway).
// Non-fatal: failures are logged and never block or revert the status change.

/**
 * Notify the customer about an order status event.
 *
 * Events: ready (pickup ready), out_for_delivery, delivered.
 */
function notify_order_event(int $order_id, string $event): bool
{
    $api_url = trim((string)(getenv('NOTIFY_API_URL') ?: ''));
    if ($api_url === '' || !function_exists('curl_init')) {
        return false;
    }

    $payload = json_encode([
        'order_id' => $order_id,
        'event'    => $event,
    ]);

    try {
        $ch = curl_init($api_url);
        if ($ch === false) {
            throw new RuntimeException('could not initialize cURL');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 5,
        ]);
        $response  = curl_exec($ch);
        $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err  = curl_error($ch);
        curl_close($ch);
    } catch (Throwable $exception) {
        error_log("Order notification ($event) failed for order $order_id: " . $exception->getMessage());
        return false;
    }

    if ($response === false || $http_code < 200 || $http_code >= 300) {
        error_log("Order notification ($event) failed for order $order_id: HTTP $http_code " . ($curl_err ?: ''));
        return false;
    }

    return true;
}
