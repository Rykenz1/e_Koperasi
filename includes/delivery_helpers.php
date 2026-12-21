<?php
// includes/delivery_helpers.php
// Delivery fee, status labels, staff lookup, and delivery job queries.

require_once __DIR__ . '/storefront_helpers.php';
require_once __DIR__ . '/order_token_helpers.php';

const DELIVERY_FEE = 1.50;

function delivery_fee_for_method(string $method): float
{
    return $method === 'Delivery' ? DELIVERY_FEE : 0.0;
}

function delivery_status_label(?string $status): string
{
    switch ($status) {
        case 'Pending':
            return 'Awaiting assignment';
        case 'Assigned':
            return 'Assigned';
        case 'Out_Of_Delivery':
            return 'Out for delivery';
        case 'Delivered':
            return 'Delivered';
        default:
            return 'Not recorded';
    }
}

function delivery_status_badge_class(?string $status): string
{
    switch ($status) {
        case 'Delivered':
            return 'badge-active';
        case 'Out_Of_Delivery':
            return 'badge-low';
        case 'Assigned':
            return 'badge-low';
        case 'Pending':
        default:
            return 'badge-muted';
    }
}

/**
 * Delivery accounts assigned to one outlet.
 */
function fetch_outlet_delivery_staff($conn, int $outlet_id): array
{
    $staff = [];
    $stmt = $conn->prepare("
        SELECT user_id, username, fullname
        FROM user
        WHERE role = 'Delivery' AND outlet_id = ?
        ORDER BY fullname ASC, user_id ASC
    ");
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $outlet_id);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $staff[] = [
            'user_id'  => intval($row['user_id']),
            'username' => $row['username'],
            'fullname' => $row['fullname'],
        ];
    }
    $stmt->close();

    return $staff;
}

/**
 * Jobs for one Delivery staff member's outlet, split into:
 *  - mine: assigned/out-for-delivery jobs owned by this staff member
 *  - available: Ready, paid, unassigned deliveries open to claim
 *  - history: this staff member's delivered jobs, newest first
 */
function fetch_delivery_dashboard_jobs($conn, int $outlet_id, int $staff_id): array
{
    $jobs = [
        'mine'      => [],
        'available' => [],
        'history'   => [],
    ];

    $stmt = $conn->prepare("
        SELECT o.order_id, o.outlet_id, o.order_token, o.order_date,
               o.fulfilment_method, o.order_status, o.total_amount, o.delivery_fee,
               u.fullname AS customer_name, u.phone_number AS customer_phone,
               p.payment_method, p.payment_status,
               d.delivery_id, d.hostel_block, d.room_number,
               d.staff_delivery_id, d.delivery_status, d.date_of_delivery,
               ds.fullname AS delivery_staff_name,
               oi.order_item_id, oi.quantity, oi.unit_price, oi.subtotal,
               pr.product_id, pr.product_name, pr.variant_name, g.group_name
        FROM delivery d
        JOIN orders o ON o.order_id = d.order_id
        JOIN user u ON u.user_id = o.user_id
        JOIN payment p ON p.order_id = o.order_id
        LEFT JOIN user ds ON ds.user_id = d.staff_delivery_id
        LEFT JOIN order_item oi ON oi.order_id = o.order_id
        LEFT JOIN product pr ON pr.product_id = oi.product_id
        LEFT JOIN product_group g ON g.group_id = pr.group_id
        WHERE o.outlet_id = ?
          AND p.payment_status = 'Success'
          AND (
                (d.staff_delivery_id = ? AND d.delivery_status IN ('Assigned', 'Out_Of_Delivery') AND o.order_status = 'Ready')
             OR (d.staff_delivery_id IS NULL AND d.delivery_status = 'Pending' AND o.order_status = 'Ready')
             OR (d.staff_delivery_id = ? AND d.delivery_status = 'Delivered' AND o.order_status = 'Completed')
          )
        ORDER BY o.order_date ASC, o.order_id ASC, oi.order_item_id ASC
    ");
    if (!$stmt) {
        return $jobs;
    }

    $stmt->bind_param('iii', $outlet_id, $staff_id, $staff_id);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $order_id = intval($row['order_id']);
        $bucket   = 'mine';
        if ($row['delivery_status'] === 'Delivered') {
            $bucket = 'history';
        } elseif ($row['staff_delivery_id'] === null) {
            $bucket = 'available';
        }

        if (!isset($jobs[$bucket][$order_id])) {
            $jobs[$bucket][$order_id] = [
                'order_id'            => $order_id,
                'outlet_id'           => intval($row['outlet_id']),
                'order_token'         => intval($row['order_token']),
                'order_token_label'   => format_order_token($row['order_token']),
                'order_date'          => $row['order_date'],
                'fulfilment_method'   => $row['fulfilment_method'],
                'order_status'        => $row['order_status'],
                'total_amount'        => (float)$row['total_amount'],
                'delivery_fee'        => (float)$row['delivery_fee'],
                'customer_name'       => $row['customer_name'],
                'customer_phone'      => $row['customer_phone'],
                'payment_method'      => $row['payment_method'] ?? null,
                'payment_status'      => $row['payment_status'] ?? null,
                'delivery_id'         => intval($row['delivery_id']),
                'delivery_status'     => $row['delivery_status'],
                'delivery_status_label' => delivery_status_label($row['delivery_status']),
                'staff_delivery_id'   => $row['staff_delivery_id'] !== null ? intval($row['staff_delivery_id']) : null,
                'delivery_staff_name' => $row['delivery_staff_name'] ?? null,
                'hostel_block'        => $row['hostel_block'],
                'room_number'         => $row['room_number'],
                'date_of_delivery'    => $row['date_of_delivery'] ?? null,
                'items'               => [],
            ];
        }

        if ($row['product_id'] !== null) {
            $jobs[$bucket][$order_id]['items'][] = [
                'product_name' => storefront_display_name($row),
                'quantity'     => intval($row['quantity']),
                'unit_price'   => (float)$row['unit_price'],
                'subtotal'     => (float)$row['subtotal'],
            ];
        }
    }
    $stmt->close();

    $jobs['mine']      = array_values($jobs['mine']);
    $jobs['available'] = array_values($jobs['available']);
    $jobs['history']   = array_values($jobs['history']);

    usort($jobs['history'], static function (array $a, array $b): int {
        $by_date = strcmp((string)$b['order_date'], (string)$a['order_date']);
        return $by_date !== 0 ? $by_date : $b['order_id'] <=> $a['order_id'];
    });
    $jobs['history'] = array_slice($jobs['history'], 0, 50);

    return $jobs;
}
