<?php
// includes/order_queue_helpers.php
// Shared read for the outlet order queue and its polling API. Keeping the
// query in one place means the initial page markup and the polled cards
// always describe the same orders.

require_once __DIR__ . '/storefront_helpers.php';
require_once __DIR__ . '/order_token_helpers.php';
require_once __DIR__ . '/delivery_helpers.php';

/**
 * Delivery fields shared by the queue/history queries.
 */
function order_queue_delivery_fields(array $row): array
{
    $status = $row['delivery_status'] ?? null;

    return [
        'delivery_fee'          => (float)($row['delivery_fee'] ?? 0),
        'customer_phone'        => $row['customer_phone'] ?? '',
        'delivery_id'           => isset($row['delivery_id']) && $row['delivery_id'] !== null
            ? intval($row['delivery_id'])
            : null,
        'delivery_status'       => $status,
        'delivery_status_label' => $status ? delivery_status_label($status) : null,
        'delivery_staff_id'     => isset($row['staff_delivery_id']) && $row['staff_delivery_id'] !== null
            ? intval($row['staff_delivery_id'])
            : null,
        'delivery_staff_name'   => $row['delivery_staff_name'] ?? null,
        'hostel_block'          => $row['hostel_block'] ?? null,
        'room_number'           => $row['room_number'] ?? null,
        'date_of_delivery'      => $row['date_of_delivery'] ?? null,
    ];
}

/**
 * Active (Pending/Ready) orders for one outlet, each with its item lines.
 * Only orders with a successful payment are shown; unpaid/failed orders stay
 * hidden until the customer completes payment.
 */
function fetch_outlet_order_queue($conn, int $outlet_id): array
{
    $stmt = $conn->prepare("
        SELECT o.order_id, o.outlet_id, o.order_token, o.order_date, o.fulfilment_method, o.pickup_datetime, o.order_status,
               o.total_amount, o.delivery_fee,
               u.fullname AS customer_name, u.phone_number AS customer_phone,
               d.delivery_id, d.hostel_block, d.room_number,
               d.staff_delivery_id, d.delivery_status, d.date_of_delivery,
               ds.fullname AS delivery_staff_name,
               oi.order_item_id, oi.quantity, oi.unit_price, oi.subtotal,
               pr.product_id, pr.product_name, pr.variant_name, g.group_name
        FROM orders o
        JOIN user u ON o.user_id = u.user_id
        JOIN payment p ON p.order_id = o.order_id
        LEFT JOIN delivery d ON d.order_id = o.order_id
        LEFT JOIN user ds ON ds.user_id = d.staff_delivery_id
        LEFT JOIN order_item oi ON oi.order_id = o.order_id
        LEFT JOIN product pr ON pr.product_id = oi.product_id
        LEFT JOIN product_group g ON g.group_id = pr.group_id
        WHERE o.outlet_id = ?
          AND o.order_status IN ('Pending', 'Ready')
          AND p.payment_status = 'Success'
        ORDER BY o.order_date ASC, o.order_id ASC, oi.order_item_id ASC
    ");

    if (!$stmt) {
        return [];
    }

    $stmt->bind_param('i', $outlet_id);
    $stmt->execute();
    $result = $stmt->get_result();

    $orders = [];
    while ($row = $result->fetch_assoc()) {
        $order_id = intval($row['order_id']);

        if (!isset($orders[$order_id])) {
            $orders[$order_id] = [
                'order_id'          => $order_id,
                'outlet_id'         => intval($row['outlet_id']),
                'order_token'       => intval($row['order_token']),
                'order_token_label' => format_order_token($row['order_token']),
                'order_date'        => $row['order_date'],
                'fulfilment_method' => $row['fulfilment_method'],
                'pickup_datetime'   => $row['pickup_datetime'] ?? null,
                'order_status'      => $row['order_status'],
                'total_amount'      => (float)$row['total_amount'],
                'customer_name'     => $row['customer_name'],
                'items'             => [],
            ] + order_queue_delivery_fields($row);
        }

        if ($row['product_id'] !== null) {
            $orders[$order_id]['items'][] = [
                'product_name' => storefront_display_name($row),
                'quantity'     => intval($row['quantity']),
                'unit_price'   => (float)$row['unit_price'],
                'subtotal'     => (float)$row['subtotal'],
            ];
        }
    }
    $stmt->close();

    return array_values($orders);
}

/**
 * Completed / cancelled orders for one outlet, each with its item lines.
 * Read-only history for the outlet dashboard's "Order History" tab.
 */
function fetch_outlet_order_history($conn, int $outlet_id): array
{
    $stmt = $conn->prepare("
        SELECT o.order_id, o.outlet_id, o.order_token, o.order_date, o.fulfilment_method, o.pickup_datetime, o.order_status,
               o.total_amount, o.delivery_fee,
               u.fullname AS customer_name, u.phone_number AS customer_phone,
               p.payment_method, p.payment_status,
               d.delivery_id, d.hostel_block, d.room_number,
               d.staff_delivery_id, d.delivery_status, d.date_of_delivery,
               ds.fullname AS delivery_staff_name,
               oi.order_item_id, oi.quantity, oi.unit_price, oi.subtotal,
               pr.product_id, pr.product_name, pr.variant_name, g.group_name
        FROM orders o
        JOIN user u ON o.user_id = u.user_id
        LEFT JOIN payment p ON p.order_id = o.order_id
        LEFT JOIN delivery d ON d.order_id = o.order_id
        LEFT JOIN user ds ON ds.user_id = d.staff_delivery_id
        LEFT JOIN order_item oi ON oi.order_id = o.order_id
        LEFT JOIN product pr ON pr.product_id = oi.product_id
        LEFT JOIN product_group g ON g.group_id = pr.group_id
        WHERE o.outlet_id = ? AND o.order_status IN ('Completed', 'Cancelled')
        ORDER BY o.order_date DESC, o.order_id DESC, oi.order_item_id ASC
    ");

    if (!$stmt) {
        return [];
    }

    $stmt->bind_param('i', $outlet_id);
    $stmt->execute();
    $result = $stmt->get_result();

    $orders = [];
    while ($row = $result->fetch_assoc()) {
        $order_id = intval($row['order_id']);

        if (!isset($orders[$order_id])) {
            $orders[$order_id] = [
                'order_id'          => $order_id,
                'outlet_id'         => intval($row['outlet_id']),
                'order_token'       => intval($row['order_token']),
                'order_token_label' => format_order_token($row['order_token']),
                'order_date'        => $row['order_date'],
                'fulfilment_method' => $row['fulfilment_method'],
                'pickup_datetime'   => $row['pickup_datetime'] ?? null,
                'order_status'      => $row['order_status'],
                'total_amount'      => (float)$row['total_amount'],
                'customer_name'     => $row['customer_name'],
                'payment_method'    => $row['payment_method'] ?? null,
                'payment_status'    => $row['payment_status'] ?? null,
                'items'             => [],
            ] + order_queue_delivery_fields($row);
        }

        if ($row['product_id'] !== null) {
            $orders[$order_id]['items'][] = [
                'product_name' => storefront_display_name($row),
                'quantity'     => intval($row['quantity']),
                'unit_price'   => (float)$row['unit_price'],
                'subtotal'     => (float)$row['subtotal'],
            ];
        }
    }
    $stmt->close();

    return array_values($orders);
}
