<?php
// reports.php — Sales & operations reports (Admin: all outlets / optional outlet filter; Staff: own outlet).
require_once 'includes/db_connect.php';
require_once 'includes/report_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$role = $_SESSION['role'] ?? '';
if (!isset($_SESSION['user_id']) || !in_array($role, ['Admin', 'Staff'], true)) {
    header('Location: login.php');
    exit();
}
if ($role === 'Staff' && empty($_SESSION['outlet_id'])) {
    header('Location: login.php');
    exit();
}

$is_admin = ($role === 'Admin');

// All outlets are loaded for the Admin filter/table and for outlet names.
$outlets = [];
$res_outlets = $conn->query("SELECT outlet_id, outlet_name, status FROM outlet ORDER BY outlet_name ASC");
if ($res_outlets) {
    while ($row = $res_outlets->fetch_assoc()) {
        $outlets[(int) $row['outlet_id']] = $row;
    }
    $res_outlets->free();
}

// Scope: Admin may view all outlets or one; Staff is locked to their own outlet.
if ($is_admin) {
    $requested_outlet = max(0, intval($_GET['outlet_id'] ?? 0));
    $scope_outlet_id = isset($outlets[$requested_outlet]) ? $requested_outlet : 0;
} else {
    $scope_outlet_id = (int) $_SESSION['outlet_id'];
}
$filter_outlet = $scope_outlet_id > 0 ? $scope_outlet_id : null;

$scope_name = $scope_outlet_id > 0
    ? ($outlets[$scope_outlet_id]['outlet_name'] ?? ('Outlet #' . $scope_outlet_id))
    : 'All outlets';

$range_labels = report_range_labels();
$report_range = report_resolve_range($_GET);

$summary = report_summary($conn, $report_range['start'], $report_range['end'], $filter_outlet);
$series = report_revenue_series(
    $conn,
    $report_range['from'],
    $report_range['to'],
    $report_range['start'],
    $report_range['end'],
    $filter_outlet
);
$top_products = report_top_products($conn, $report_range['start'], $report_range['end'], $filter_outlet);
$category_sales = report_category_sales($conn, $report_range['start'], $report_range['end'], $filter_outlet);
$payment_methods = report_payment_methods($conn, $report_range['start'], $report_range['end'], $filter_outlet);
$fulfilment = report_fulfilment($conn, $report_range['start'], $report_range['end'], $filter_outlet);

$show_outlet_comparison = $is_admin && $scope_outlet_id === 0;
$outlet_performance = $show_outlet_comparison
    ? report_outlet_performance($conn, $report_range['start'], $report_range['end'])
    : [];

$stored_outlet_name = '';
if (!$is_admin) {
    $stored_outlet_name = $outlets[$scope_outlet_id]['outlet_name'] ?? ('Outlet #' . $scope_outlet_id);
}

// Chart layout values.
$buckets = $series['buckets'];
$bucket_count = count($buckets);
$is_dense = $bucket_count > 14;
$label_step = $is_dense ? (int) ceil($bucket_count / 8) : 1;
$chart_max = (float) $series['max'];
$axis_max = $chart_max > 0 ? report_nice_ceiling($chart_max) : 0.0;
$axis_half = $axis_max / 2;
$bucket_noun = $series['mode'] === 'month' ? 'month' : 'day';
$bucket_noun_plural = $bucket_noun . 's';
$show_chart_values = $bucket_count <= 7;
$active_buckets = 0;
foreach ($buckets as $bucket) {
    if ((float) $bucket['revenue'] > 0) {
        $active_buckets++;
    }
}
$avg_per_bucket = $bucket_count > 0 ? (float) $summary['revenue'] / $bucket_count : 0.0;

// Category / payment / fulfilment share totals.
$category_total = 0.0;
foreach ($category_sales as $cat) {
    $category_total += (float) $cat['revenue'];
}
$payment_rows = [];
foreach (['FPX', 'E_WALLET', 'CARD'] as $method_key) {
    $payment_rows[$method_key] = $payment_methods[$method_key] ?? ['orders' => 0, 'amount' => 0.0];
}
$payment_total = 0.0;
foreach ($payment_rows as $row) {
    $payment_total += (float) $row['amount'];
}
$fulfilment_total = 0.0;
foreach ($fulfilment['methods'] as $row) {
    $fulfilment_total += (float) $row['revenue'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports - e-Koperasi</title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/dashboard.css">
    <link rel="stylesheet" href="css/inventory.css">
    <link rel="stylesheet" href="css/reports.css">
</head>
<body>

    <header class="topbar">
        <div class="topbar-left">
            <button class="toggle-btn" id="sidebarToggle" title="Toggle Sidebar">&#9776;</button>
            <span class="brand-title"><?php echo $is_admin ? 'e-Koperasi Superadmin' : 'e-Koperasi Outlet Terminal'; ?></span>
            <?php if (!$is_admin): ?>
                <span class="outlet-pill"><?php echo report_e($stored_outlet_name); ?></span>
            <?php endif; ?>
        </div>
        <div class="topbar-right">
            <span>
                <?php echo $is_admin ? 'Welcome, ' : 'Staff: '; ?><?php echo report_e($_SESSION['fullname'] ?? $_SESSION['username'] ?? ''); ?>
            </span>
            <a href="profile.php" class="logout-btn">Profile</a>
            <button type="button" class="logout-btn" onclick="openModal('logoutModal')">Logout</button>
        </div>
    </header>

    <div class="layout-wrapper">
        <aside class="sidebar" id="sidebar">
            <?php if ($is_admin): ?>
                <a href="admin_dashboard.php?tab=outlets" class="nav-item">
                    <span class="nav-icon">&#127978;</span>
                    <span class="nav-text">Outlets</span>
                </a>
                <a href="admin_dashboard.php?tab=inventories" class="nav-item">
                    <span class="nav-icon">&#128230;</span>
                    <span class="nav-text">Inventories</span>
                </a>
                <a href="admin_dashboard.php?tab=staffs" class="nav-item">
                    <span class="nav-icon">&#128101;</span>
                    <span class="nav-text">Staffs</span>
                </a>
                <a href="customers.php" class="nav-item">
                    <span class="nav-icon">&#128100;</span>
                    <span class="nav-text">Customers</span>
                </a>
                <a href="reports.php" class="nav-item active">
                    <span class="nav-icon">&#128202;</span>
                    <span class="nav-text">Reports</span>
                </a>
            <?php else: ?>
                <a href="outlet_dashboard.php?tab=inventory" class="nav-item">
                    <span class="nav-icon">&#128230;</span>
                    <span class="nav-text">Inventory</span>
                </a>
                <details class="nav-group">
                    <summary class="nav-item nav-parent">
                        <span class="nav-icon">&#128203;</span>
                        <span class="nav-text">Orders</span>
                        <span class="nav-caret" aria-hidden="true">&#9656;</span>
                    </summary>
                    <div class="nav-submenu">
                        <a href="outlet_dashboard.php?tab=orders" class="nav-subitem">
                            <span class="nav-icon">&#128203;</span>
                            <span class="nav-text">Orders</span>
                        </a>
                        <a href="outlet_dashboard.php?tab=order_history" class="nav-subitem">
                            <span class="nav-icon">&#128214;</span>
                            <span class="nav-text">Order History</span>
                        </a>
                    </div>
                </details>
                <a href="outlet_dashboard.php?tab=logs" class="nav-item">
                    <span class="nav-icon">&#128221;</span>
                    <span class="nav-text">Stock Logs</span>
                </a>
                <a href="reports.php" class="nav-item active">
                    <span class="nav-icon">&#128202;</span>
                    <span class="nav-text">Reports</span>
                </a>
            <?php endif; ?>
        </aside>

        <main class="main-content">
            <div class="report-heading">
                <h1 class="page-title">Reports</h1>
                <p class="report-subtitle">
                    <strong><?php echo report_e($scope_name); ?></strong>
                    &middot; <?php echo report_e($report_range['label']); ?>
                    (<?php echo report_e(report_format_period($report_range['from'], $report_range['to'])); ?>)
                </p>
            </div>

            <form method="GET" action="reports.php" class="log-filter-bar report-filters">
                <label class="log-filter-field">
                    <span>Period</span>
                    <select name="range">
                        <?php foreach ($range_labels as $range_key => $range_label): ?>
                            <option value="<?php echo report_e($range_key); ?>" <?php echo $report_range['key'] === $range_key ? 'selected' : ''; ?>>
                                <?php echo report_e($range_label); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="log-filter-field">
                    <span>From (custom)</span>
                    <input type="date" name="date_from" value="<?php echo report_e($report_range['from']); ?>">
                </label>
                <label class="log-filter-field">
                    <span>To (custom)</span>
                    <input type="date" name="date_to" value="<?php echo report_e($report_range['to']); ?>">
                </label>
                <?php if ($is_admin): ?>
                    <label class="log-filter-field">
                        <span>Outlet</span>
                        <select name="outlet_id">
                            <option value="0" <?php echo $scope_outlet_id === 0 ? 'selected' : ''; ?>>All outlets</option>
                            <?php foreach ($outlets as $o): ?>
                                <option value="<?php echo (int) $o['outlet_id']; ?>" <?php echo $scope_outlet_id === (int) $o['outlet_id'] ? 'selected' : ''; ?>>
                                    <?php echo report_e($o['outlet_name']); ?><?php echo ($o['status'] ?? 'Active') === 'Inactive' ? ' (Inactive)' : ''; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>
                <div class="log-filter-actions">
                    <button type="submit" class="log-filter-apply">Apply</button>
                    <a class="log-filter-clear" href="reports.php">Reset</a>
                </div>
                <p class="report-filter-hint">The From and To dates are used when Period is set to Custom range.</p>
            </form>

            <?php if (!empty($report_range['notice'])): ?>
                <p class="report-notice"><?php echo report_e($report_range['notice']); ?></p>
            <?php endif; ?>

            <div class="report-stats">
                <div class="report-stat report-stat-primary">
                    <span class="report-stat-label">Revenue</span>
                    <strong class="report-stat-value"><?php echo report_e(report_money($summary['revenue'])); ?></strong>
                    <span class="report-stat-note">Includes <?php echo report_e(report_money($summary['delivery_fees'])); ?> delivery fees</span>
                </div>
                <div class="report-stat">
                    <span class="report-stat-label">Paid orders</span>
                    <strong class="report-stat-value"><?php echo (int) $summary['paid_orders']; ?></strong>
                    <span class="report-stat-note">Successful payments</span>
                </div>
                <div class="report-stat">
                    <span class="report-stat-label">Avg. order value</span>
                    <strong class="report-stat-value"><?php echo report_e(report_money($summary['avg_order'])); ?></strong>
                    <span class="report-stat-note">Per paid order</span>
                </div>
                <div class="report-stat">
                    <span class="report-stat-label">Completed</span>
                    <strong class="report-stat-value"><?php echo (int) $summary['completed_orders']; ?></strong>
                    <span class="report-stat-note">Fulfilled orders</span>
                </div>
                <div class="report-stat report-stat-alert">
                    <span class="report-stat-label">Cancelled</span>
                    <strong class="report-stat-value"><?php echo (int) $summary['cancelled_orders']; ?></strong>
                    <span class="report-stat-note">Cancelled orders</span>
                </div>
            </div>

            <section class="report-panel">
                <div class="report-panel-head">
                    <div>
                        <h2>Revenue trend</h2>
                        <p class="report-panel-desc">
                            Paid revenue per <?php echo $bucket_noun; ?> across the selected period.
                            Each bar is one <?php echo $bucket_noun; ?>; hover a bar for its exact figures.
                        </p>
                    </div>
                    <span class="report-panel-meta"><?php echo $series['mode'] === 'month' ? 'Monthly totals' : 'Daily totals'; ?></span>
                </div>
                <?php if ($chart_max <= 0): ?>
                    <div class="report-empty">No paid orders in this period.</div>
                <?php else: ?>
                    <?php
                    $peak = $series['peak'];
                    $peak_orders_word = $peak !== null && $peak['orders'] === 1 ? 'order' : 'orders';
                    $chart_aria = 'Revenue trend bar chart showing paid revenue per ' . $bucket_noun
                        . '. Best ' . $bucket_noun . ': ' . ($peak !== null
                            ? $peak['title'] . ', ' . report_money($peak['revenue'])
                            : 'none')
                        . '. Active ' . $bucket_noun_plural . ': ' . $active_buckets . ' of ' . $bucket_count . '.';
                    ?>
                    <div class="report-chart-highlights">
                        <div class="report-chart-highlight">
                            <span class="report-chart-highlight-label">Best <?php echo $bucket_noun; ?></span>
                            <strong><?php echo $peak !== null ? report_e($peak['title']) : '—'; ?></strong>
                            <?php if ($peak !== null): ?>
                                <span class="report-chart-highlight-meta">
                                    <?php echo report_e(report_money($peak['revenue'])); ?>
                                    &middot; <?php echo (int) $peak['orders']; ?> paid <?php echo $peak_orders_word; ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <div class="report-chart-highlight">
                            <span class="report-chart-highlight-label">Active <?php echo $bucket_noun_plural; ?></span>
                            <strong><?php echo $active_buckets; ?> of <?php echo $bucket_count; ?></strong>
                            <span class="report-chart-highlight-meta">
                                <?php echo $bucket_noun_plural; ?> with at least one paid order
                            </span>
                        </div>
                        <div class="report-chart-highlight">
                            <span class="report-chart-highlight-label">Average per <?php echo $bucket_noun; ?></span>
                            <strong><?php echo report_e(report_money($avg_per_bucket)); ?></strong>
                            <span class="report-chart-highlight-meta">
                                <?php echo report_e(report_money($summary['revenue'])); ?> over <?php echo $bucket_count; ?> <?php echo $bucket_noun_plural; ?>
                            </span>
                        </div>
                    </div>

                    <div class="report-chart-scroll">
                        <div class="report-chart <?php echo $is_dense ? 'is-dense' : ''; ?>"
                             role="img"
                             aria-label="<?php echo report_e($chart_aria); ?>">
                            <div class="report-chart-axis" aria-hidden="true">
                                <span><?php echo report_e(report_axis_money($axis_max)); ?></span>
                                <span><?php echo report_e(report_axis_money($axis_half)); ?></span>
                                <span>RM 0</span>
                            </div>
                            <div class="report-chart-body">
                                <div class="report-chart-area">
                                    <div class="report-chart-grid" aria-hidden="true">
                                        <span></span><span></span><span></span>
                                    </div>
                                    <div class="report-chart-cols">
                                        <?php foreach ($buckets as $bucket): ?>
                                            <?php
                                            $revenue = (float) $bucket['revenue'];
                                            $pct = $axis_max > 0 ? (int) round(($revenue / $axis_max) * 100) : 0;
                                            if ($revenue > 0 && $pct < 3) {
                                                $pct = 3;
                                            }
                                            $order_word = $bucket['orders'] === 1 ? 'order' : 'orders';
                                            $tip = $bucket['title'] . ': ' . report_money($revenue)
                                                . ' (' . $bucket['orders'] . ' paid ' . $order_word . ')';
                                            ?>
                                            <div class="report-chart-col" title="<?php echo report_e($tip); ?>"
                                                <?php echo $revenue > 0 ? 'style="--bar-h: ' . $pct . '%;"' : ''; ?>>
                                                <div class="report-chart-bar <?php echo $revenue > 0 ? '' : 'is-zero'; ?>"></div>
                                                <?php if ($show_chart_values && $revenue > 0): ?>
                                                    <span class="report-chart-value"><?php echo report_e(report_money($revenue)); ?></span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <div class="report-chart-xlabels" aria-hidden="true">
                                    <?php foreach ($buckets as $i => $bucket): ?>
                                        <?php $show_label = ($i % $label_step === 0) || ($i === $bucket_count - 1); ?>
                                        <span class="report-chart-xlabel">
                                            <?php echo $show_label ? report_e($is_dense ? $bucket['short_label'] : $bucket['label']) : '&nbsp;'; ?>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </section>

            <div class="report-grid">
                <section class="report-panel">
                    <div class="report-panel-head">
                        <h2>Top products</h2>
                        <span class="report-panel-meta">By quantity sold</span>
                    </div>
                    <?php if (empty($top_products)): ?>
                        <div class="report-empty">No product sales in this period.</div>
                    <?php else: ?>
                        <div class="report-table-wrap">
                            <table class="log-table report-table report-table-products">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>Product</th>
                                        <th class="report-num">Qty</th>
                                        <th class="report-num">Revenue</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($top_products as $i => $product): ?>
                                        <tr>
                                            <td><?php echo $i + 1; ?></td>
                                            <td><strong><?php echo report_e($product['product_name']); ?></strong></td>
                                            <td class="report-num"><?php echo (int) $product['qty_sold']; ?></td>
                                            <td class="report-num"><?php echo report_e(report_money($product['revenue'])); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="report-footnote">Revenue is the item subtotal and excludes delivery fees.</p>
                    <?php endif; ?>
                </section>

                <section class="report-panel">
                    <div class="report-panel-head">
                        <h2>Category sales</h2>
                        <span class="report-panel-meta">Share of item revenue</span>
                    </div>
                    <?php if (empty($category_sales)): ?>
                        <div class="report-empty">No category sales in this period.</div>
                    <?php else: ?>
                        <ul class="report-share-list">
                            <?php foreach ($category_sales as $category): ?>
                                <?php
                                $share = $category_total > 0 ? (int) round(((float) $category['revenue'] / $category_total) * 100) : 0;
                                if ((float) $category['revenue'] > 0 && $share < 2) {
                                    $share = 2;
                                }
                                ?>
                                <li class="report-share-item">
                                    <div class="report-share-top">
                                        <span class="report-share-name">
                                            <?php echo report_e($category['category_name']); ?>
                                            <span class="report-share-meta"><?php echo (int) $category['qty_sold']; ?> sold</span>
                                        </span>
                                        <span class="report-share-amount"><?php echo report_e(report_money($category['revenue'])); ?></span>
                                    </div>
                                    <div class="report-share-track">
                                        <span class="report-share-fill" style="width: <?php echo $share; ?>%;"></span>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>

                <section class="report-panel">
                    <div class="report-panel-head">
                        <h2>Payment methods</h2>
                        <span class="report-panel-meta">Share of paid amount</span>
                    </div>
                    <?php if ((int) $summary['paid_orders'] === 0): ?>
                        <div class="report-empty">No paid orders in this period.</div>
                    <?php else: ?>
                        <ul class="report-share-list">
                            <?php foreach ($payment_rows as $method_key => $row): ?>
                                <?php
                                $share = $payment_total > 0 ? (int) round(((float) $row['amount'] / $payment_total) * 100) : 0;
                                if ((float) $row['amount'] > 0 && $share < 2) {
                                    $share = 2;
                                }
                                ?>
                                <li class="report-share-item">
                                    <div class="report-share-top">
                                        <span class="report-share-name">
                                            <?php echo report_e(report_payment_method_label($method_key)); ?>
                                            <span class="report-share-meta"><?php echo (int) $row['orders']; ?> <?php echo ((int) $row['orders'] === 1 ? 'order' : 'orders'); ?></span>
                                        </span>
                                        <span class="report-share-amount"><?php echo report_e(report_money($row['amount'])); ?></span>
                                    </div>
                                    <div class="report-share-track">
                                        <span class="report-share-fill" style="width: <?php echo $share; ?>%;"></span>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>

                <section class="report-panel">
                    <div class="report-panel-head">
                        <h2>Fulfilment</h2>
                        <span class="report-panel-meta">Pickup vs Delivery</span>
                    </div>
                    <?php if ((int) $summary['paid_orders'] === 0): ?>
                        <div class="report-empty">No paid orders in this period.</div>
                    <?php else: ?>
                        <ul class="report-share-list">
                            <?php foreach ($fulfilment['methods'] as $method_name => $row): ?>
                                <?php
                                $share = $fulfilment_total > 0 ? (int) round(((float) $row['revenue'] / $fulfilment_total) * 100) : 0;
                                if ((float) $row['revenue'] > 0 && $share < 2) {
                                    $share = 2;
                                }
                                ?>
                                <li class="report-share-item">
                                    <div class="report-share-top">
                                        <span class="report-share-name">
                                            <?php echo report_e($method_name); ?>
                                            <span class="report-share-meta"><?php echo (int) $row['orders']; ?> <?php echo ((int) $row['orders'] === 1 ? 'order' : 'orders'); ?></span>
                                        </span>
                                        <span class="report-share-amount"><?php echo report_e(report_money($row['revenue'])); ?></span>
                                    </div>
                                    <div class="report-share-track">
                                        <span class="report-share-fill" style="width: <?php echo $share; ?>%;"></span>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                        <p class="report-inline-note">
                            <?php if ($fulfilment['delivered_count'] > 0 && $fulfilment['avg_minutes'] !== null): ?>
                                Average delivery time: <strong><?php echo report_e(report_format_duration($fulfilment['avg_minutes'])); ?></strong>
                                (<?php echo (int) $fulfilment['delivered_count']; ?> delivered)
                            <?php else: ?>
                                No delivered orders in this period.
                            <?php endif; ?>
                        </p>
                    <?php endif; ?>
                </section>

                <?php if ($show_outlet_comparison): ?>
                    <section class="report-panel report-panel-wide">
                        <div class="report-panel-head">
                            <h2>Outlet performance</h2>
                            <span class="report-panel-meta">All outlets &middot; selected period</span>
                        </div>
                        <?php if (empty($outlet_performance)): ?>
                            <div class="report-empty">No outlets found.</div>
                        <?php else: ?>
                            <?php
                            $perf_paid = 0;
                            $perf_revenue = 0.0;
                            $perf_completed = 0;
                            $perf_cancelled = 0;
                            foreach ($outlet_performance as $perf) {
                                $perf_paid += (int) $perf['paid_orders'];
                                $perf_revenue += (float) $perf['revenue'];
                                $perf_completed += (int) $perf['completed_orders'];
                                $perf_cancelled += (int) $perf['cancelled_orders'];
                            }
                            $perf_avg = $perf_paid > 0 ? $perf_revenue / $perf_paid : 0.0;
                            ?>
                            <div class="report-table-wrap">
                                <table class="log-table report-table report-table-performance">
                                    <thead>
                                        <tr>
                                            <th>Outlet</th>
                                            <th class="report-num">Paid orders</th>
                                            <th class="report-num">Revenue</th>
                                            <th class="report-num">Avg. order</th>
                                            <th class="report-num">Completed</th>
                                            <th class="report-num">Cancelled</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($outlet_performance as $perf): ?>
                                            <tr>
                                                <td>
                                                    <strong><?php echo report_e($perf['outlet_name']); ?></strong>
                                                    <?php if (($perf['status'] ?? 'Active') === 'Inactive'): ?>
                                                        <span class="badge badge-inactive">Inactive</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="report-num"><?php echo (int) $perf['paid_orders']; ?></td>
                                                <td class="report-num"><?php echo report_e(report_money($perf['revenue'])); ?></td>
                                                <td class="report-num"><?php echo report_e(report_money($perf['avg_order'])); ?></td>
                                                <td class="report-num"><?php echo (int) $perf['completed_orders']; ?></td>
                                                <td class="report-num"><?php echo (int) $perf['cancelled_orders']; ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <tr class="report-total-row">
                                            <td>Total</td>
                                            <td class="report-num"><?php echo $perf_paid; ?></td>
                                            <td class="report-num"><?php echo report_e(report_money($perf_revenue)); ?></td>
                                            <td class="report-num"><?php echo report_e(report_money($perf_avg)); ?></td>
                                            <td class="report-num"><?php echo $perf_completed; ?></td>
                                            <td class="report-num"><?php echo $perf_cancelled; ?></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
            </div>

            <p class="report-footnote report-footnote-page">
                Figures use the order date within the selected period. Revenue counts orders with a successful payment and uses the paid amount (including delivery fees); product and category revenue use item subtotals. Refunded or cancelled payments are excluded from revenue.
            </p>
        </main>
    </div>

    <!-- LOGOUT CONFIRMATION -->
    <div class="modal-overlay" id="logoutModal">
        <div class="modal-box logout-modal-box">
            <p>Confirm logout?</p>
            <div class="logout-actions">
                <button type="button" class="btn-cancel-link" onclick="closeModal('logoutModal')">Cancel</button>
                <a href="logout.php" class="btn-confirm-logout">Logout</a>
            </div>
        </div>
    </div>

    <script src="js/main.js"></script>
    <script src="js/dashboard.js"></script>
</body>
</html>
