<?php
// includes/report_helpers.php
// Read-only reporting queries and formatting helpers for reports.php.
// The report period is based on orders.order_date; "paid" means the order's
// payment row has payment_status = 'Success' (payment is 1:1 with orders).

/** Escape a value for HTML output. */
function report_e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Format a money amount as RM with two decimals. */
function report_money($amount): string
{
    return 'RM ' . number_format((float) $amount, 2);
}

/** Round an axis maximum up to a clean value (e.g. 85.2 -> 100, 22.6 -> 25). */
function report_nice_ceiling(float $value): float
{
    if ($value <= 0) {
        return 1.0;
    }
    $exponent = (int) floor(log10($value));
    $base = 10 ** $exponent;
    $fraction = $value / $base;
    foreach ([1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10] as $step) {
        if ($fraction <= $step + 1e-9) {
            return $step * $base;
        }
    }
    return 10 * $base;
}

/** Compact money label for chart axis ticks ("RM 100", "RM 12.50", "RM 0"). */
function report_axis_money(float $amount): string
{
    if (abs($amount - round($amount)) < 0.005) {
        return 'RM ' . number_format(round($amount), 0);
    }
    return 'RM ' . number_format($amount, 2);
}

/** Select options for the report period dropdown. */
function report_range_labels(): array
{
    return [
        'today'  => 'Today',
        '7d'     => 'Last 7 days',
        '30d'    => 'Last 30 days',
        'month'  => 'This month',
        'year'   => 'This year',
        'custom' => 'Custom range',
    ];
}

/** True when a value is a real calendar date in YYYY-MM-DD form. */
function report_is_ymd($value): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $value, $m)) {
        return false;
    }
    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

/**
 * Resolve the report period from GET parameters.
 * Presets are relative to today; custom dates are validated, swapped when
 * reversed, and limited to 366 days (otherwise the last 30 days is used).
 */
function report_resolve_range(array $query): array
{
    $today = new DateTimeImmutable('today');
    $presets = report_range_labels();
    $requested = (string) ($query['range'] ?? '30d');
    if (!isset($presets[$requested])) {
        $requested = '30d';
    }

    $notice = '';
    $from = null;
    $to = null;

    if ($requested === 'today') {
        $from = $today;
        $to = $today;
    } elseif ($requested === '7d') {
        $from = $today->modify('-6 days');
        $to = $today;
    } elseif ($requested === 'month') {
        $from = $today->modify('first day of this month');
        $to = $today;
    } elseif ($requested === 'year') {
        $from = $today->modify('first day of January');
        $to = $today;
    } elseif ($requested === 'custom') {
        $raw_from = trim((string) ($query['date_from'] ?? ''));
        $raw_to = trim((string) ($query['date_to'] ?? ''));
        if (report_is_ymd($raw_from) && report_is_ymd($raw_to)) {
            $from = new DateTimeImmutable($raw_from);
            $to = new DateTimeImmutable($raw_to);
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }
            $days = (int) $from->diff($to)->days + 1;
            if ($days > 366) {
                $requested = '30d';
                $from = $today->modify('-29 days');
                $to = $today;
                $notice = 'Custom ranges can span at most 366 days. Showing the last 30 days instead.';
            }
        } else {
            $requested = '30d';
        }
    }

    if ($from === null || $to === null || $requested === '30d') {
        $requested = '30d';
        $from = $today->modify('-29 days');
        $to = $today;
    }

    return [
        'key'    => $requested,
        'from'   => $from->format('Y-m-d'),
        'to'     => $to->format('Y-m-d'),
        'start'  => $from->format('Y-m-d') . ' 00:00:00',
        'end'    => $to->modify('+1 day')->format('Y-m-d') . ' 00:00:00',
        'label'  => $presets[$requested],
        'days'   => (int) $from->diff($to)->days + 1,
        'notice' => $notice,
    ];
}

/** Human-readable period label (single date when from == to). */
function report_format_period(string $from, string $to): string
{
    $f = new DateTimeImmutable($from);
    $t = new DateTimeImmutable($to);
    if ($f->format('Y-m-d') === $t->format('Y-m-d')) {
        return $f->format('j M Y');
    }
    return $f->format('j M Y') . ' – ' . $t->format('j M Y');
}

/** Human label for a payment method enum value. */
function report_payment_method_label(?string $method): string
{
    if ($method === 'E_WALLET') {
        return 'E-Wallet';
    }
    if ($method === 'CARD') {
        return 'Card';
    }
    if ($method === 'FPX') {
        return 'FPX';
    }
    return (string) ($method ?? 'Unknown');
}

/** Format an average number of minutes as "45 min" or "1h 20m". */
function report_format_duration($minutes): string
{
    $mins = max(0, (int) round((float) $minutes));
    if ($mins < 60) {
        return $mins . ' min';
    }
    $hours = intdiv($mins, 60);
    $rest = $mins % 60;
    return $rest > 0 ? $hours . 'h ' . $rest . 'm' : $hours . 'h';
}

/** Run a prepared SELECT and return all rows as associative arrays. */
function report_query(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }
    if ($types !== '' && !empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = [];
    if ($result instanceof mysqli_result) {
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $result->free();
    }
    $stmt->close();
    return $rows;
}

/**
 * Shared WHERE clause for order-period queries.
 * Returns ['sql' => 'o.order_date >= ? AND o.order_date < ? ...', 'types' => 'ssi', 'params' => [...]]
 */
function report_period_filter(string $start, string $end, ?int $outlet_id): array
{
    $sql = 'o.order_date >= ? AND o.order_date < ?';
    $types = 'ss';
    $params = [$start, $end];
    if ($outlet_id !== null) {
        $sql .= ' AND o.outlet_id = ?';
        $types .= 'i';
        $params[] = $outlet_id;
    }
    return ['sql' => $sql, 'types' => $types, 'params' => $params];
}

/**
 * Headline KPIs for the period: revenue/paid orders from successful payments,
 * and order status counts for all orders placed in the period.
 */
function report_summary(mysqli $conn, string $start, string $end, ?int $outlet_id): array
{
    $filter = report_period_filter($start, $end, $outlet_id);

    $paid = report_query(
        $conn,
        "SELECT COUNT(*) AS paid_orders,
                COALESCE(SUM(p.amount), 0) AS revenue,
                COALESCE(SUM(o.delivery_fee), 0) AS delivery_fees
         FROM orders o
         JOIN payment p ON p.order_id = o.order_id AND p.payment_status = 'Success'
         WHERE {$filter['sql']}",
        $filter['types'],
        $filter['params']
    );
    $paid_row = $paid[0] ?? ['paid_orders' => 0, 'revenue' => 0, 'delivery_fees' => 0];

    $status_rows = report_query(
        $conn,
        "SELECT o.order_status, COUNT(*) AS total
         FROM orders o
         WHERE {$filter['sql']}
         GROUP BY o.order_status",
        $filter['types'],
        $filter['params']
    );
    $status_counts = ['Pending' => 0, 'Ready' => 0, 'Completed' => 0, 'Cancelled' => 0];
    $total_orders = 0;
    foreach ($status_rows as $row) {
        $count = (int) $row['total'];
        $total_orders += $count;
        if (isset($status_counts[$row['order_status']])) {
            $status_counts[$row['order_status']] = $count;
        }
    }

    $paid_orders = (int) $paid_row['paid_orders'];
    $revenue = (float) $paid_row['revenue'];

    return [
        'paid_orders'      => $paid_orders,
        'revenue'          => $revenue,
        'delivery_fees'    => (float) $paid_row['delivery_fees'],
        'avg_order'        => $paid_orders > 0 ? $revenue / $paid_orders : 0.0,
        'completed_orders' => $status_counts['Completed'],
        'cancelled_orders' => $status_counts['Cancelled'],
        'total_orders'     => $total_orders,
    ];
}

/**
 * Revenue trend buckets: daily for spans up to 62 days, monthly after that.
 * Every bucket in the range is present so the chart has no gaps.
 */
function report_revenue_series(mysqli $conn, string $from, string $to, string $start, string $end, ?int $outlet_id): array
{
    $from_date = new DateTimeImmutable($from);
    $to_date = new DateTimeImmutable($to);
    $days = (int) $from_date->diff($to_date)->days + 1;
    $mode = $days > 62 ? 'month' : 'day';

    $buckets = [];
    if ($mode === 'day') {
        $cursor = $from_date;
        while ($cursor <= $to_date) {
            $key = $cursor->format('Y-m-d');
            $buckets[$key] = [
                'key'         => $key,
                'label'       => $cursor->format('j M'),
                'short_label' => $cursor->format('j'),
                'title'       => $cursor->format('D, j M Y'),
                'revenue'     => 0.0,
                'orders'      => 0,
            ];
            $cursor = $cursor->modify('+1 day');
        }
    } else {
        $cursor = $from_date->modify('first day of this month');
        $last = $to_date->modify('first day of this month');
        while ($cursor <= $last) {
            $key = $cursor->format('Y-m');
            $buckets[$key] = [
                'key'         => $key,
                'label'       => $cursor->format('M y'),
                'short_label' => $cursor->format('M'),
                'title'       => $cursor->format('F Y'),
                'revenue'     => 0.0,
                'orders'      => 0,
            ];
            $cursor = $cursor->modify('+1 month');
        }
    }

    $filter = report_period_filter($start, $end, $outlet_id);
    if ($mode === 'day') {
        $bucket_expr = 'DATE(o.order_date)';
    } else {
        $bucket_expr = "DATE_FORMAT(o.order_date, '%Y-%m')";
    }
    $rows = report_query(
        $conn,
        "SELECT {$bucket_expr} AS bucket,
                COUNT(*) AS orders,
                COALESCE(SUM(p.amount), 0) AS revenue
         FROM orders o
         JOIN payment p ON p.order_id = o.order_id AND p.payment_status = 'Success'
         WHERE {$filter['sql']}
         GROUP BY {$bucket_expr}",
        $filter['types'],
        $filter['params']
    );
    foreach ($rows as $row) {
        $key = (string) $row['bucket'];
        if (isset($buckets[$key])) {
            $buckets[$key]['revenue'] = (float) $row['revenue'];
            $buckets[$key]['orders'] = (int) $row['orders'];
        }
    }

    $buckets = array_values($buckets);
    $max = 0.0;
    $peak = null;
    foreach ($buckets as $bucket) {
        if ($bucket['revenue'] > $max) {
            $max = $bucket['revenue'];
            $peak = $bucket;
        }
    }

    return [
        'mode'    => $mode,
        'buckets' => $buckets,
        'max'     => $max,
        'peak'    => $peak,
    ];
}

/** Best-selling products by quantity in the period. */
function report_top_products(mysqli $conn, string $start, string $end, ?int $outlet_id, int $limit = 10): array
{
    $limit = max(1, $limit);
    $filter = report_period_filter($start, $end, $outlet_id);
    $types = $filter['types'] . 'i';
    $params = array_merge($filter['params'], [$limit]);

    return report_query(
        $conn,
        "SELECT oi.product_id, p.product_name,
                SUM(oi.quantity) AS qty_sold,
                SUM(oi.subtotal) AS revenue
         FROM order_item oi
         JOIN orders o ON o.order_id = oi.order_id
         JOIN payment pay ON pay.order_id = o.order_id AND pay.payment_status = 'Success'
         JOIN product p ON p.product_id = oi.product_id
         WHERE {$filter['sql']}
         GROUP BY oi.product_id, p.product_name
         ORDER BY qty_sold DESC, revenue DESC, p.product_name ASC
         LIMIT ?",
        $types,
        $params
    );
}

/** Product revenue grouped by category. */
function report_category_sales(mysqli $conn, string $start, string $end, ?int $outlet_id): array
{
    $filter = report_period_filter($start, $end, $outlet_id);
    return report_query(
        $conn,
        "SELECT c.category_id, c.category_name,
                SUM(oi.quantity) AS qty_sold,
                SUM(oi.subtotal) AS revenue
         FROM order_item oi
         JOIN orders o ON o.order_id = oi.order_id
         JOIN payment pay ON pay.order_id = o.order_id AND pay.payment_status = 'Success'
         JOIN product p ON p.product_id = oi.product_id
         JOIN category c ON c.category_id = p.category_id
         WHERE {$filter['sql']}
         GROUP BY c.category_id, c.category_name
         ORDER BY revenue DESC, c.category_name ASC",
        $filter['types'],
        $filter['params']
    );
}

/** Paid order count and amount grouped by payment method. */
function report_payment_methods(mysqli $conn, string $start, string $end, ?int $outlet_id): array
{
    $filter = report_period_filter($start, $end, $outlet_id);
    $rows = report_query(
        $conn,
        "SELECT pay.payment_method,
                COUNT(*) AS orders,
                COALESCE(SUM(pay.amount), 0) AS amount
         FROM orders o
         JOIN payment pay ON pay.order_id = o.order_id AND pay.payment_status = 'Success'
         WHERE {$filter['sql']}
         GROUP BY pay.payment_method",
        $filter['types'],
        $filter['params']
    );
    $map = [];
    foreach ($rows as $row) {
        $map[$row['payment_method']] = [
            'orders' => (int) $row['orders'],
            'amount' => (float) $row['amount'],
        ];
    }
    return $map;
}

/** Paid orders split by fulfilment method, plus average delivery time. */
function report_fulfilment(mysqli $conn, string $start, string $end, ?int $outlet_id): array
{
    $filter = report_period_filter($start, $end, $outlet_id);
    $rows = report_query(
        $conn,
        "SELECT o.fulfilment_method,
                COUNT(*) AS orders,
                COALESCE(SUM(pay.amount), 0) AS amount
         FROM orders o
         JOIN payment pay ON pay.order_id = o.order_id AND pay.payment_status = 'Success'
         WHERE {$filter['sql']}
         GROUP BY o.fulfilment_method",
        $filter['types'],
        $filter['params']
    );
    $methods = [
        'Pickup'   => ['orders' => 0, 'revenue' => 0.0],
        'Delivery' => ['orders' => 0, 'revenue' => 0.0],
    ];
    foreach ($rows as $row) {
        if (isset($methods[$row['fulfilment_method']])) {
            $methods[$row['fulfilment_method']] = [
                'orders'  => (int) $row['orders'],
                'revenue' => (float) $row['amount'],
            ];
        }
    }

    $delivery_rows = report_query(
        $conn,
        "SELECT COUNT(*) AS delivered_count,
                AVG(TIMESTAMPDIFF(MINUTE, o.order_date, d.date_of_delivery)) AS avg_minutes
         FROM orders o
         JOIN payment pay ON pay.order_id = o.order_id AND pay.payment_status = 'Success'
         JOIN delivery d ON d.order_id = o.order_id
         WHERE d.delivery_status = 'Delivered'
           AND d.date_of_delivery IS NOT NULL
           AND {$filter['sql']}",
        $filter['types'],
        $filter['params']
    );
    $delivery_row = $delivery_rows[0] ?? ['delivered_count' => 0, 'avg_minutes' => null];

    return [
        'methods'         => $methods,
        'delivered_count' => (int) $delivery_row['delivered_count'],
        'avg_minutes'     => $delivery_row['avg_minutes'] !== null ? (float) $delivery_row['avg_minutes'] : null,
    ];
}

/** Per-outlet performance across all outlets for the period (Admin all-outlets view). */
function report_outlet_performance(mysqli $conn, string $start, string $end): array
{
    $rows = report_query(
        $conn,
        "SELECT ol.outlet_id, ol.outlet_name, ol.status,
                COUNT(CASE WHEN pay.payment_status = 'Success' THEN 1 END) AS paid_orders,
                COALESCE(SUM(CASE WHEN pay.payment_status = 'Success' THEN pay.amount ELSE 0 END), 0) AS revenue,
                COUNT(CASE WHEN ord.order_status = 'Completed' THEN 1 END) AS completed_orders,
                COUNT(CASE WHEN ord.order_status = 'Cancelled' THEN 1 END) AS cancelled_orders
         FROM outlet ol
         LEFT JOIN orders ord ON ord.outlet_id = ol.outlet_id
              AND ord.order_date >= ? AND ord.order_date < ?
         LEFT JOIN payment pay ON pay.order_id = ord.order_id
         GROUP BY ol.outlet_id, ol.outlet_name, ol.status
         ORDER BY revenue DESC, ol.outlet_name ASC",
        'ss',
        [$start, $end]
    );
    foreach ($rows as &$row) {
        $row['paid_orders'] = (int) $row['paid_orders'];
        $row['revenue'] = (float) $row['revenue'];
        $row['completed_orders'] = (int) $row['completed_orders'];
        $row['cancelled_orders'] = (int) $row['cancelled_orders'];
        $row['avg_order'] = $row['paid_orders'] > 0 ? $row['revenue'] / $row['paid_orders'] : 0.0;
    }
    unset($row);
    return $rows;
}
