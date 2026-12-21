<?php
// api/fetch_deliveries.php - Live delivery jobs feed for the Delivery dashboard.
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/delivery_helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (empty($_SESSION['user_id'])
    || empty($_SESSION['role'])
    || $_SESSION['role'] !== 'Delivery'
    || empty($_SESSION['outlet_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit();
}

$outlet_id = intval($_SESSION['outlet_id']);
$staff_id  = intval($_SESSION['user_id']);
$jobs      = fetch_delivery_dashboard_jobs($conn, $outlet_id, $staff_id);

$format_items = static function (array $items): array {
    $payload = [];
    foreach ($items as $item) {
        $payload[] = [
            'product_name' => $item['product_name'],
            'quantity'     => intval($item['quantity']),
            'unit_price'   => number_format($item['unit_price'], 2, '.', ''),
            'subtotal'     => number_format($item['subtotal'], 2, '.', ''),
        ];
    }
    return $payload;
};

$format_full = static function (array $job) use ($format_items): array {
    return [
        'order_id'              => intval($job['order_id']),
        'order_token'           => intval($job['order_token']),
        'order_token_label'     => $job['order_token_label'],
        'order_date'            => $job['order_date'],
        'order_status'          => $job['order_status'],
        'total_amount'          => number_format($job['total_amount'], 2, '.', ''),
        'delivery_fee'          => number_format($job['delivery_fee'], 2, '.', ''),
        'customer_name'         => $job['customer_name'],
        'customer_phone'        => $job['customer_phone'],
        'delivery_id'           => intval($job['delivery_id']),
        'delivery_status'       => $job['delivery_status'],
        'delivery_status_label' => $job['delivery_status_label'],
        'hostel_block'          => $job['hostel_block'],
        'room_number'           => $job['room_number'],
        'date_of_delivery'      => $job['date_of_delivery'],
        'items'                 => $format_items($job['items']),
    ];
};

$mine = [];
foreach ($jobs['mine'] as $job) {
    $mine[] = $format_full($job);
}

$available = [];
foreach ($jobs['available'] as $job) {
    // Keep customer name, phone, room number, and item list private until claimed.
    $available[] = [
        'order_id'              => intval($job['order_id']),
        'order_token'           => intval($job['order_token']),
        'order_token_label'     => $job['order_token_label'],
        'order_date'            => $job['order_date'],
        'delivery_id'           => intval($job['delivery_id']),
        'delivery_status'       => $job['delivery_status'],
        'delivery_status_label' => $job['delivery_status_label'],
        'hostel_block'          => $job['hostel_block'],
        'total_amount'          => number_format($job['total_amount'], 2, '.', ''),
        'item_count'            => count($job['items']),
    ];
}

$history = [];
foreach ($jobs['history'] as $job) {
    $history[] = $format_full($job);
}

echo json_encode(
    [
        'mine'      => $mine,
        'available' => $available,
        'history'   => $history,
        'counts'    => [
            'mine'      => count($mine),
            'available' => count($available),
            'history'   => count($history),
        ],
    ],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);
