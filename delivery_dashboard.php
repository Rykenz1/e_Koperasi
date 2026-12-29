<?php
// delivery_dashboard.php - Delivery staff dashboard (My Deliveries, Available pool, History)
require_once 'includes/db_connect.php';
require_once 'includes/csrf_helpers.php';
require_once 'includes/delivery_helpers.php';
require_once 'includes/notification_helpers.php';

$staff_id = isset($_SESSION['user_id']) ? intval($_SESSION['user_id']) : 0;
$role     = $_SESSION['role'] ?? '';

if (!$staff_id) {
    header('Location: login.php');
    exit();
}

if ($role !== 'Delivery') {
    if ($role === 'Admin') {
        header('Location: admin_dashboard.php');
    } elseif ($role === 'Staff') {
        header('Location: outlet_dashboard.php');
    } elseif ($role === 'Customer') {
        header('Location: index.php');
    } else {
        header('Location: login.php');
    }
    exit();
}

$outlet_id = intval($_SESSION['outlet_id'] ?? 0);
if ($outlet_id <= 0) {
    header('Location: login.php');
    exit();
}

$outlet_name = "Outlet #$outlet_id";
$stmt_out = $conn->prepare("SELECT outlet_name FROM outlet WHERE outlet_id = ? LIMIT 1");
if ($stmt_out) {
    $stmt_out->bind_param('i', $outlet_id);
    $stmt_out->execute();
    $res_out = $stmt_out->get_result()->fetch_assoc();
    if ($res_out) {
        $outlet_name = $res_out['outlet_name'];
    }
    $stmt_out->close();
}

$active_tab = $_GET['tab'] ?? 'active';
if (!in_array($active_tab, ['active', 'available', 'history'], true)) {
    $active_tab = 'active';
}

$message  = '';
$msg_type = '';

// 2. Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!csrf_valid($_POST['csrf_token'] ?? '')) {
        $action   = '';
        $message  = 'Your session expired. Please refresh the page and try again.';
        $msg_type = 'error';
    }

    try {
        // --- CLAIM AN UNASSIGNED READY DELIVERY (ATOMIC) ---
        if ($action === 'claim_delivery') {
            $delivery_id = intval($_POST['delivery_id'] ?? 0);

            $conn->begin_transaction();

            $claim = $conn->prepare(
                "UPDATE delivery d
                 JOIN orders o ON o.order_id = d.order_id
                 JOIN payment p ON p.order_id = o.order_id
                 SET d.staff_delivery_id = ?, d.delivery_status = 'Assigned'
                 WHERE d.delivery_id = ?
                   AND d.staff_delivery_id IS NULL
                   AND d.delivery_status = 'Pending'
                   AND o.outlet_id = ?
                   AND o.order_status = 'Ready'
                   AND p.payment_status = 'Success'"
            );
            $claim->bind_param('iii', $staff_id, $delivery_id, $outlet_id);
            $claim->execute();
            $claimed = $claim->affected_rows;
            $claim->close();

            if ($claimed !== 1) {
                throw new RuntimeException('This delivery was already taken or is no longer available.');
            }

            $token_stmt = $conn->prepare(
                "SELECT o.order_token FROM delivery d
                 JOIN orders o ON o.order_id = d.order_id
                 WHERE d.delivery_id = ? LIMIT 1"
            );
            $token_stmt->bind_param('i', $delivery_id);
            $token_stmt->execute();
            $token_row = $token_stmt->get_result()->fetch_assoc();
            $token_stmt->close();

            $conn->commit();

            $token_label = $token_row ? format_order_token($token_row['order_token']) : '';
            $message  = $token_label !== ''
                ? "Order #$token_label accepted. Check My Deliveries."
                : 'Delivery accepted. Check My Deliveries.';
            $msg_type = 'success';
        }

        // --- START DELIVERY: Assigned -> Out_Of_Delivery ---
        elseif ($action === 'start_delivery') {
            $delivery_id = intval($_POST['delivery_id'] ?? 0);

            $conn->begin_transaction();

            $lock = $conn->prepare(
                "SELECT d.delivery_id, d.delivery_status, d.staff_delivery_id,
                        o.order_id, o.order_status, o.order_token, o.outlet_id,
                        p.payment_status
                 FROM delivery d
                 JOIN orders o ON o.order_id = d.order_id
                 JOIN payment p ON p.order_id = o.order_id
                 WHERE d.delivery_id = ? AND o.outlet_id = ?
                 FOR UPDATE"
            );
            $lock->bind_param('ii', $delivery_id, $outlet_id);
            $lock->execute();
            $locked = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$locked) {
                throw new RuntimeException("That delivery was not found for $outlet_name.");
            }

            $token_label = format_order_token($locked['order_token']);
            if (intval($locked['staff_delivery_id']) !== $staff_id) {
                throw new RuntimeException("Order #$token_label is no longer assigned to you.");
            }
            if ($locked['payment_status'] !== 'Success') {
                throw new RuntimeException("Order #$token_label is not paid.");
            }
            if ($locked['order_status'] !== 'Ready') {
                throw new RuntimeException("Order #$token_label is not ready for delivery.");
            }
            if ($locked['delivery_status'] !== 'Assigned') {
                throw new RuntimeException("Order #$token_label cannot start delivery from {$locked['delivery_status']}.");
            }

            $update = $conn->prepare(
                "UPDATE delivery
                 SET delivery_status = 'Out_Of_Delivery'
                 WHERE delivery_id = ? AND staff_delivery_id = ? AND delivery_status = 'Assigned'"
            );
            $update->bind_param('ii', $delivery_id, $staff_id);
            $update->execute();
            if ($update->affected_rows !== 1) {
                throw new RuntimeException("Order #$token_label changed while you were updating it. Please refresh.");
            }
            $update->close();

            $conn->commit();

            notify_order_event(intval($locked['order_id']), 'out_for_delivery');

            $message  = "Order #$token_label is now out for delivery.";
            $msg_type = 'success';
        }

        // --- MARK DELIVERED: Out_Of_Delivery -> Delivered + order Completed ---
        elseif ($action === 'mark_delivered') {
            $delivery_id = intval($_POST['delivery_id'] ?? 0);

            $conn->begin_transaction();

            $lock = $conn->prepare(
                "SELECT d.delivery_id, d.delivery_status, d.staff_delivery_id,
                        o.order_id, o.order_status, o.order_token, o.outlet_id,
                        p.payment_status
                 FROM delivery d
                 JOIN orders o ON o.order_id = d.order_id
                 JOIN payment p ON p.order_id = o.order_id
                 WHERE d.delivery_id = ? AND o.outlet_id = ?
                 FOR UPDATE"
            );
            $lock->bind_param('ii', $delivery_id, $outlet_id);
            $lock->execute();
            $locked = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$locked) {
                throw new RuntimeException("That delivery was not found for $outlet_name.");
            }

            $token_label = format_order_token($locked['order_token']);
            if (intval($locked['staff_delivery_id']) !== $staff_id) {
                throw new RuntimeException("Order #$token_label is no longer assigned to you.");
            }
            if ($locked['payment_status'] !== 'Success') {
                throw new RuntimeException("Order #$token_label is not paid.");
            }
            if ($locked['order_status'] !== 'Ready') {
                throw new RuntimeException("Order #$token_label is no longer ready for delivery.");
            }
            if ($locked['delivery_status'] !== 'Out_Of_Delivery') {
                throw new RuntimeException("Order #$token_label is not out for delivery yet.");
            }

            $update_delivery = $conn->prepare(
                "UPDATE delivery
                 SET delivery_status = 'Delivered', date_of_delivery = NOW()
                 WHERE delivery_id = ? AND staff_delivery_id = ? AND delivery_status = 'Out_Of_Delivery'"
            );
            $update_delivery->bind_param('ii', $delivery_id, $staff_id);
            $update_delivery->execute();
            if ($update_delivery->affected_rows !== 1) {
                throw new RuntimeException("Order #$token_label changed while you were updating it. Please refresh.");
            }
            $update_delivery->close();

            $update_order = $conn->prepare(
                "UPDATE orders SET order_status = 'Completed'
                 WHERE order_id = ? AND outlet_id = ? AND order_status = 'Ready'"
            );
            $update_order->bind_param('ii', $locked['order_id'], $outlet_id);
            $update_order->execute();
            if ($update_order->affected_rows !== 1) {
                throw new RuntimeException("Order #$token_label could not be completed. Please refresh.");
            }
            $update_order->close();

            $conn->commit();

            notify_order_event(intval($locked['order_id']), 'delivered');

            $message  = "Order #$token_label marked as Delivered.";
            $msg_type = 'success';
        }
    } catch (Throwable $exception) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
            // No active transaction to roll back.
        }
        error_log('Delivery dashboard error: ' . $exception->getMessage());
        $message  = $exception instanceof RuntimeException
            ? $exception->getMessage()
            : 'We could not complete that action. Please try again.';
        $msg_type = 'error';
    }
}

$jobs = fetch_delivery_dashboard_jobs($conn, $outlet_id, $staff_id);
$counts = [
    'active'    => count($jobs['mine']),
    'available' => count($jobs['available']),
    'history'   => count($jobs['history']),
];
$driver_name = trim((string)($_SESSION['fullname'] ?? $_SESSION['username'] ?? 'Delivery Staff'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
    <title>Delivery Dashboard - <?php echo htmlspecialchars($outlet_name); ?></title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/dashboard.css">
    <link rel="stylesheet" href="css/delivery.css">
</head>
<body>

    <header class="topbar">
        <div class="topbar-left">
            <span class="brand-title">e-Koperasi Delivery</span>
            <span class="outlet-pill"><?php echo htmlspecialchars($outlet_name); ?></span>
        </div>
        <div class="topbar-right">
            <span>Courier: <?php echo htmlspecialchars($driver_name); ?></span>
            <a href="profile.php" class="logout-btn">Profile</a>
            <button type="button" class="logout-btn" onclick="openModal('logoutModal')">Logout</button>
        </div>
    </header>

    <div class="layout-wrapper">
        <main class="main-content delivery-main">
            <?php if (!empty($message)): ?>
                <div class="alert alert-<?php echo $msg_type; ?>">
                    <?php echo htmlspecialchars($message); ?>
                </div>
            <?php endif; ?>

            <div class="header-row">
                <h1 class="page-title">Delivery Dashboard</h1>
            </div>

            <nav class="delivery-tabs" aria-label="Delivery views">
                <a href="?tab=active" class="delivery-tab <?php echo $active_tab === 'active' ? 'active' : ''; ?>">
                    My Deliveries <span class="delivery-count" id="myDeliveryCount"><?php echo $counts['active']; ?></span>
                </a>
                <a href="?tab=available" class="delivery-tab <?php echo $active_tab === 'available' ? 'active' : ''; ?>">
                    Available for Delivery <span class="delivery-count" id="availableDeliveryCount"><?php echo $counts['available']; ?></span>
                </a>
                <a href="?tab=history" class="delivery-tab <?php echo $active_tab === 'history' ? 'active' : ''; ?>">
                    History <span class="delivery-count" id="historyDeliveryCount"><?php echo $counts['history']; ?></span>
                </a>
            </nav>

            <div class="card-list delivery-list" id="deliveryList"
                 data-view="<?php echo htmlspecialchars($active_tab, ENT_QUOTES, 'UTF-8'); ?>"
                 data-outlet-name="<?php echo htmlspecialchars($outlet_name, ENT_QUOTES, 'UTF-8'); ?>">
                <?php if ($active_tab === 'active'): ?>
                    <?php if (empty($jobs['mine'])): ?>
                        <p class="delivery-empty">No deliveries assigned to you right now. Check Available for Delivery for ready jobs.</p>
                    <?php else: ?>
                        <?php foreach ($jobs['mine'] as $job): ?>
                            <div class="item-card delivery-card" data-delivery-id="<?php echo intval($job['delivery_id']); ?>">
                                <div class="item-info">
                                    <h3>
                                        Order #<?php echo htmlspecialchars($job['order_token_label'], ENT_QUOTES, 'UTF-8'); ?> &mdash; <?php echo htmlspecialchars($job['customer_name']); ?>
                                        <span class="badge <?php echo delivery_status_badge_class($job['delivery_status']); ?>">
                                            <?php echo htmlspecialchars($job['delivery_status_label']); ?>
                                        </span>
                                    </h3>
                                    <p class="delivery-line">
                                        Phone: <strong><?php echo htmlspecialchars($job['customer_phone'] ?: '-'); ?></strong>
                                    </p>
                                    <p class="delivery-line">
                                        Deliver to: <strong><?php echo htmlspecialchars($job['hostel_block']); ?>, Room <?php echo htmlspecialchars($job['room_number']); ?></strong>
                                        &bull; Total: <strong>RM <?php echo number_format($job['total_amount'], 2); ?></strong>
                                        &bull; Placed: <?php echo htmlspecialchars($job['order_date']); ?>
                                    </p>
                                    <ul class="delivery-items">
                                        <?php if (empty($job['items'])): ?>
                                            <li class="delivery-items-empty">No item details available.</li>
                                        <?php else: ?>
                                            <?php foreach ($job['items'] as $item): ?>
                                                <li>
                                                    <span class="delivery-item-name"><?php echo htmlspecialchars($item['product_name']); ?></span>
                                                    <span class="delivery-item-qty">&times;<?php echo intval($item['quantity']); ?></span>
                                                    <span class="delivery-item-price">RM <?php echo number_format($item['subtotal'], 2); ?></span>
                                                </li>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </ul>
                                </div>
                                <div class="card-actions">
                                    <?php if ($job['delivery_status'] === 'Assigned'): ?>
                                        <form method="POST">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="start_delivery">
                                            <input type="hidden" name="delivery_id" value="<?php echo intval($job['delivery_id']); ?>">
                                            <button type="submit" class="btn-quick">Start Delivery</button>
                                        </form>
                                    <?php elseif ($job['delivery_status'] === 'Out_Of_Delivery'): ?>
                                        <form method="POST"
                                              onsubmit="return confirm('Mark order #<?php echo htmlspecialchars($job['order_token_label'], ENT_QUOTES, 'UTF-8'); ?> as delivered?');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="mark_delivered">
                                            <input type="hidden" name="delivery_id" value="<?php echo intval($job['delivery_id']); ?>">
                                            <button type="submit" class="btn-quick">Mark Delivered</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php elseif ($active_tab === 'available'): ?>
                    <?php if (empty($jobs['available'])): ?>
                        <p class="delivery-empty">No ready deliveries waiting to be claimed at <?php echo htmlspecialchars($outlet_name); ?>.</p>
                    <?php else: ?>
                        <?php foreach ($jobs['available'] as $job): ?>
                            <div class="item-card delivery-card" data-delivery-id="<?php echo intval($job['delivery_id']); ?>">
                                <div class="item-info">
                                    <h3>
                                        Order #<?php echo htmlspecialchars($job['order_token_label'], ENT_QUOTES, 'UTF-8'); ?>
                                        <span class="badge badge-muted">Awaiting assignment</span>
                                    </h3>
                                    <p class="delivery-line">
                                        Hostel block: <strong><?php echo htmlspecialchars($job['hostel_block']); ?></strong>
                                        &bull; Items: <strong><?php echo count($job['items']); ?></strong>
                                        &bull; Total: <strong>RM <?php echo number_format($job['total_amount'], 2); ?></strong>
                                        &bull; Placed: <?php echo htmlspecialchars($job['order_date']); ?>
                                    </p>
                                    <p class="delivery-privacy-note">
                                        Room number, customer details, and item list are shown after you accept this delivery.
                                    </p>
                                </div>
                                <div class="card-actions">
                                    <form method="POST">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="action" value="claim_delivery">
                                        <input type="hidden" name="delivery_id" value="<?php echo intval($job['delivery_id']); ?>">
                                        <button type="submit" class="btn-quick">Accept Delivery</button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if (empty($jobs['history'])): ?>
                        <p class="delivery-empty">No completed deliveries yet.</p>
                    <?php else: ?>
                        <?php foreach ($jobs['history'] as $job): ?>
                            <div class="item-card delivery-card" data-delivery-id="<?php echo intval($job['delivery_id']); ?>">
                                <div class="item-info">
                                    <h3>
                                        Order #<?php echo htmlspecialchars($job['order_token_label'], ENT_QUOTES, 'UTF-8'); ?> &mdash; <?php echo htmlspecialchars($job['customer_name']); ?>
                                        <span class="badge badge-active">Delivered</span>
                                    </h3>
                                    <p class="delivery-line">
                                        Deliver to: <strong><?php echo htmlspecialchars($job['hostel_block']); ?>, Room <?php echo htmlspecialchars($job['room_number']); ?></strong>
                                        &bull; Total: <strong>RM <?php echo number_format($job['total_amount'], 2); ?></strong>
                                        <?php if (!empty($job['date_of_delivery'])): ?>
                                            &bull; Delivered: <?php echo htmlspecialchars($job['date_of_delivery']); ?>
                                        <?php endif; ?>
                                    </p>
                                    <ul class="delivery-items">
                                        <?php if (empty($job['items'])): ?>
                                            <li class="delivery-items-empty">No item details available.</li>
                                        <?php else: ?>
                                            <?php foreach ($job['items'] as $item): ?>
                                                <li>
                                                    <span class="delivery-item-name"><?php echo htmlspecialchars($item['product_name']); ?></span>
                                                    <span class="delivery-item-qty">&times;<?php echo intval($item['quantity']); ?></span>
                                                    <span class="delivery-item-price">RM <?php echo number_format($item['subtotal'], 2); ?></span>
                                                </li>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </ul>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </main>
    </div>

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
    <script src="js/delivery.js"></script>
</body>
</html>
