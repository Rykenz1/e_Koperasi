<?php
// checkout.php - Customer checkout
require_once 'includes/db_connect.php';
require_once 'includes/storefront_helpers.php';
require_once 'includes/order_token_helpers.php';
require_once 'includes/delivery_helpers.php';

$user_id = isset($_SESSION['user_id']) ? intval($_SESSION['user_id']) : 0;
$role    = $_SESSION['role'] ?? '';

$requested_outlet_id = isset($_GET['outlet_id']) ? intval($_GET['outlet_id']) : 0;
$outlets             = storefront_active_outlets($conn);
$selected_outlet     = storefront_pick_outlet($outlets, $requested_outlet_id);
$outlet_id           = $selected_outlet ? intval($selected_outlet['outlet_id']) : 0;

$fulfilment_available = [
    'Pickup'   => intval($selected_outlet['pickup_enabled'] ?? 1) === 1,
    'Delivery' => intval($selected_outlet['delivery_enabled'] ?? 1) === 1,
];
$default_fulfilment = $fulfilment_available['Pickup']
    ? 'Pickup'
    : ($fulfilment_available['Delivery'] ? 'Delivery' : 'Pickup');

if (!$user_id) {
    $redirect = 'checkout.php' . ($outlet_id ? '?outlet_id=' . $outlet_id : '');
    header('Location: login.php?redirect=' . rawurlencode($redirect));
    exit();
}

if ($role !== 'Customer') {
    if ($role === 'Admin') {
        header('Location: admin_dashboard.php');
    } elseif ($role === 'Delivery') {
        header('Location: delivery_dashboard.php');
    } else {
        header('Location: outlet_dashboard.php');
    }
    exit();
}

if (!$selected_outlet) {
    header('Location: index.php');
    exit();
}

$catalog    = storefront_catalog($conn, $outlet_id);
$stock_map  = storefront_catalog_stock_map($catalog);
$csrf_token = storefront_csrf_token();
$errors     = [];
$selected_payment = $_POST['payment_method'] ?? 'FPX';
if (!in_array($selected_payment, ['FPX', 'E_WALLET', 'CARD'], true)) {
    $selected_payment = 'FPX';
}
$selected_fulfilment = $_POST['fulfilment_method'] ?? $default_fulfilment;
if (!in_array($selected_fulfilment, ['Pickup', 'Delivery'], true)
    || !$fulfilment_available[$selected_fulfilment]) {
    $selected_fulfilment = $default_fulfilment;
}
$hostel_block = trim((string)($_POST['hostel_block'] ?? ''));
$room_number  = trim((string)($_POST['room_number'] ?? ''));
$pickup_date  = trim((string)($_POST['pickup_date'] ?? ''));
$pickup_time  = trim((string)($_POST['pickup_time'] ?? ''));

// Optional pickup schedule. Validate against the database clock so the window
// matches orders.order_date (PHP and MariaDB may use different timezones).
$db_now_result = $conn->query("SELECT NOW() AS db_now");
$db_now_row    = $db_now_result ? $db_now_result->fetch_assoc() : null;
$db_now        = $db_now_row['db_now'] ?? date('Y-m-d H:i:s');
$pickup_today  = substr($db_now, 0, 10);
$pickup_last   = date('Y-m-d', strtotime($pickup_today . ' +7 days'));
$pickup_datetime = null;

$customer = [
    'fullname'     => $_SESSION['fullname'] ?? $_SESSION['username'] ?? 'Customer',
    'email'        => '',
    'phone_number' => '',
];

$stmt_customer = $conn->prepare("SELECT fullname, email, phone_number FROM user WHERE user_id = ? LIMIT 1");
if ($stmt_customer) {
    $stmt_customer->bind_param('i', $user_id);
    $stmt_customer->execute();
    $row_customer = $stmt_customer->get_result()->fetch_assoc();
    $stmt_customer->close();
    if ($row_customer) {
        $customer['fullname']     = $row_customer['fullname'] ?: $customer['fullname'];
        $customer['email']        = $row_customer['email'] ?? '';
        $customer['phone_number'] = $row_customer['phone_number'] ?? '';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!storefront_csrf_valid($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Your session expired. Please refresh the page and try again.';
    }

    $fulfilment_method = $_POST['fulfilment_method'] ?? $default_fulfilment;
    if (!in_array($fulfilment_method, ['Pickup', 'Delivery'], true)) {
        $errors[] = 'Please choose Pickup or Delivery.';
        $fulfilment_method = $default_fulfilment;
    } elseif (!$fulfilment_available[$fulfilment_method]) {
        $errors[] = $fulfilment_method . ' is not available at this outlet. Please choose another fulfillment method.';
        $fulfilment_method = $default_fulfilment;
    }
    $selected_fulfilment = $fulfilment_method;

    if ($fulfilment_method === 'Delivery') {
        $pickup_datetime = null;
        if ($hostel_block === '' || $room_number === '') {
            $errors[] = 'Hostel block and room number are required for delivery.';
        } elseif (strlen($hostel_block) > 100 || strlen($room_number) > 10) {
            $errors[] = 'The delivery address is too long.';
        }
    } else {
        $hostel_block = '';
        $room_number  = '';

        // Pickup schedule is optional, but when given both date and time are
        // required and must fall between now and 7 days from now.
        if ($pickup_date === '' && $pickup_time === '') {
            $pickup_datetime = null;
        } elseif ($pickup_date === '' || $pickup_time === '') {
            $errors[] = 'Please provide both a pickup date and a pickup time.';
        } else {
            $date_obj = DateTimeImmutable::createFromFormat('!Y-m-d', $pickup_date);
            $date_ok  = $date_obj && $date_obj->format('Y-m-d') === $pickup_date;
            $time_obj = DateTimeImmutable::createFromFormat('!H:i', $pickup_time)
                ?: DateTimeImmutable::createFromFormat('!H:i:s', $pickup_time);
            $time_ok  = $time_obj
                && ($pickup_time === $time_obj->format('H:i') || $pickup_time === $time_obj->format('H:i:s'));

            if (!$date_ok || !$time_ok) {
                $errors[] = 'Please enter a valid pickup date and time.';
            } else {
                $pickup_datetime = $pickup_date . ' ' . $time_obj->format('H:i') . ':00';
                if ($pickup_date < $pickup_today || $pickup_date > $pickup_last) {
                    $errors[] = 'Pickup must be scheduled between today and 7 days from now.';
                    $pickup_datetime = null;
                } elseif ($pickup_datetime < $db_now) {
                    $errors[] = 'That pickup time has already passed. Choose a later time.';
                    $pickup_datetime = null;
                }
            }
        }
    }

    if (!in_array($selected_payment, ['FPX', 'E_WALLET', 'CARD'], true)) {
        $errors[] = 'Please choose a valid payment method.';
    }

    $requested = [];
    $raw_items = json_decode($_POST['cart_json'] ?? '', true);

    if (!is_array($raw_items)) {
        $errors[] = 'Your cart could not be read. Please return to the storefront and try again.';
    } else {
        foreach ($raw_items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $product_id = intval($item['product_id'] ?? 0);
            $quantity   = intval($item['quantity'] ?? 0);

            if ($product_id <= 0 || $quantity <= 0) {
                $errors[] = 'Your cart contains an invalid item.';
                break;
            }

            $requested[$product_id] = ($requested[$product_id] ?? 0) + $quantity;
            if ($requested[$product_id] > 99) {
                $errors[] = 'You can order at most 99 units of a single product.';
                break;
            }
        }

        if (empty($requested)) {
            $errors[] = 'Your cart is empty.';
        } elseif (count($requested) > 50) {
            $errors[] = 'Your cart contains too many different products.';
        }
    }

    if (empty($errors)) {
        $conn->begin_transaction();

        try {
            $line_items = [];
            $total      = 0.0;

            $stock_check = $conn->prepare("
                SELECT p.product_id, p.product_name, p.price,
                       oi.stock_quantity, oi.status
                FROM outlet_inventory oi
                JOIN product p ON p.product_id = oi.product_id
                WHERE oi.outlet_id = ? AND oi.product_id = ?
                FOR UPDATE
            ");

            foreach ($requested as $product_id => $quantity) {
                $stock_check->bind_param('ii', $outlet_id, $product_id);
                $stock_check->execute();
                $product = $stock_check->get_result()->fetch_assoc();

                if (!$product) {
                    throw new RuntimeException('An item in your cart is no longer sold at this outlet.');
                }
                if ($product['status'] !== 'Active') {
                    throw new RuntimeException($product['product_name'] . ' is currently unavailable.');
                }

                $stock = intval($product['stock_quantity']);
                if ($stock < $quantity) {
                    throw new RuntimeException($product['product_name'] . ' only has ' . $stock . ' left in stock.');
                }

                $price    = (float)$product['price'];
                $subtotal = $price * $quantity;
                $total   += $subtotal;

                $line_items[] = [
                    'product_id'   => intval($product['product_id']),
                    'product_name' => $product['product_name'],
                    'price'        => $price,
                    'quantity'     => $quantity,
                    'subtotal'     => $subtotal,
                ];
            }
            $stock_check->close();

            if (empty($line_items)) {
                throw new RuntimeException('Your cart is empty.');
            }

            $delivery_fee = delivery_fee_for_method($fulfilment_method);
            $total       += $delivery_fee;

            $audit_user_id = storefront_audit_user_id($conn, $outlet_id, $user_id);

            // Capture the database timestamp once so the order date and the
            // per-day token counter always use the same calendar day.
            $now_result = $conn->query("SELECT NOW() AS order_now");
            $now_row    = $now_result ? $now_result->fetch_assoc() : null;
            if (!$now_row || empty($now_row['order_now'])) {
                throw new RuntimeException('We could not place your order. Please try again.');
            }
            $order_now   = $now_row['order_now'];
            $order_token = allocate_order_token($conn, $outlet_id, substr($order_now, 0, 10));

            $order_stmt = $conn->prepare(
                "INSERT INTO orders (user_id, outlet_id, order_token, order_date, fulfilment_method, pickup_datetime, order_status, total_amount, delivery_fee)
                 VALUES (?, ?, ?, ?, ?, ?, 'Pending', ?, ?)"
            );
            $order_stmt->bind_param('iiisssdd', $user_id, $outlet_id, $order_token, $order_now, $fulfilment_method, $pickup_datetime, $total, $delivery_fee);
            $order_stmt->execute();
            $order_id = intval($conn->insert_id);
            $order_stmt->close();

            if ($fulfilment_method === 'Delivery') {
                $delivery_stmt = $conn->prepare(
                    "INSERT INTO delivery (order_id, hostel_block, room_number, staff_delivery_id, delivery_status)
                     VALUES (?, ?, ?, NULL, 'Pending')"
                );
                $delivery_stmt->bind_param('iss', $order_id, $hostel_block, $room_number);
                $delivery_stmt->execute();
                $delivery_stmt->close();
            }

            $item_stmt = $conn->prepare(
                "INSERT INTO order_item (order_id, product_id, quantity, unit_price, subtotal)
                 VALUES (?, ?, ?, ?, ?)"
            );
            $stock_update = $conn->prepare(
                "UPDATE outlet_inventory
                 SET stock_quantity = stock_quantity - ?
                 WHERE outlet_id = ? AND product_id = ? AND stock_quantity >= ?"
            );
            $log_stmt = $conn->prepare(
                "INSERT INTO inventory_transaction
                 (outlet_id, product_id, staff_user_id, transaction_type, quantity_changed, remarks)
                 VALUES (?, ?, ?, 'Stock_Out', ?, ?)"
            );

            foreach ($line_items as $line) {
                $item_stmt->bind_param(
                    'iiidd',
                    $order_id,
                    $line['product_id'],
                    $line['quantity'],
                    $line['price'],
                    $line['subtotal']
                );
                $item_stmt->execute();

                $stock_update->bind_param('iiii', $line['quantity'], $outlet_id, $line['product_id'], $line['quantity']);
                $stock_update->execute();
                if ($stock_update->affected_rows !== 1) {
                    throw new RuntimeException('Stock changed while placing your order. Please review your cart.');
                }

                $negative_quantity = -1 * intval($line['quantity']);
                $remark            = 'Checkout order #' . $order_id;
                $log_stmt->bind_param('iiiis', $outlet_id, $line['product_id'], $audit_user_id, $negative_quantity, $remark);
                $log_stmt->execute();
            }

            $item_stmt->close();
            $stock_update->close();
            $log_stmt->close();

            $reference = 'TXN-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $payment_stmt = $conn->prepare(
                "INSERT INTO payment (order_id, amount, payment_method, payment_status, transaction_reference)
                 VALUES (?, ?, ?, 'Pending', ?)"
            );
            $payment_stmt->bind_param('idss', $order_id, $total, $selected_payment, $reference);
            $payment_stmt->execute();
            $payment_stmt->close();

            $conn->commit();

            header('Location: payment.php?order_id=' . $order_id);
            exit();
        } catch (Throwable $exception) {
            try {
                $conn->rollback();
            } catch (Throwable $ignored) {
                // No active transaction to roll back.
            }
            error_log('Checkout error: ' . $exception->getMessage());
            $errors[] = $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'We could not place your order. Please try again.';
        }
    }
}

$store_url    = 'index.php?outlet_id=' . $outlet_id;
$storefront_config = [
    'outletId'     => $outlet_id,
    'outletName'   => $selected_outlet['outlet_name'],
    'isLoggedIn'   => true,
    'userId'       => $user_id,
    'role'         => $role,
    'cartKey'      => STOREFRONT_CART_KEY,
    'defaultImage' => PRODUCT_IMAGE_DEFAULT,
    'catalog'      => $stock_map,
    'deliveryFee'  => DELIVERY_FEE,
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Checkout - e-Koperasi</title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/storefront.css">
    <link rel="stylesheet" href="css/checkout.css">
</head>
<body class="storefront-body">

<header class="store-header">
    <div class="store-header-inner">
        <a class="store-brand" href="<?php echo htmlspecialchars($store_url, ENT_QUOTES, 'UTF-8'); ?>">
            <span class="store-brand-mark">e</span>
            <span>e-Koperasi</span>
        </a>
        <nav class="store-nav" aria-label="Checkout navigation">
            <span class="store-user">Hi, <?php echo htmlspecialchars($customer['fullname']); ?></span>
            <a class="store-nav-link" href="my_orders.php">My Orders</a>
            <a class="store-nav-link" href="profile.php">Profile</a>
            <a class="store-nav-link" href="logout.php" data-storefront-logout>Logout</a>
        </nav>
    </div>
</header>

<main class="store-main checkout-main">
    <div class="checkout-heading">
        <a class="back-link" href="<?php echo htmlspecialchars($store_url, ENT_QUOTES, 'UTF-8'); ?>">&larr; Back to storefront</a>
        <h1>Checkout</h1>
        <p>Order from <strong><?php echo htmlspecialchars($selected_outlet['outlet_name']); ?></strong> &middot; <?php echo htmlspecialchars($selected_outlet['location'] ?: 'On campus'); ?></p>
    </div>

    <noscript>
        <div class="store-alert">Checkout needs JavaScript enabled so the cart can be loaded.</div>
    </noscript>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-error">
            <?php echo htmlspecialchars(implode(' ', $errors)); ?>
        </div>
    <?php endif; ?>

    <div class="store-alert" id="checkoutNotice" hidden></div>

    <form id="checkoutForm" method="post" action="checkout.php?outlet_id=<?php echo $outlet_id; ?>">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="outlet_id" value="<?php echo $outlet_id; ?>">
        <input type="hidden" name="cart_json" id="cartJson" value="">

        <div class="checkout-layout">
            <div class="checkout-main-column">
                <section class="checkout-panel">
                    <h2>Fulfilment details</h2>
                    <div class="option-grid">
                        <label class="option-card<?php echo $fulfilment_available['Pickup'] ? '' : ' is-disabled'; ?>">
                            <input type="radio" name="fulfilment_method" value="Pickup"
                                   <?php echo $fulfilment_available['Pickup'] && $selected_fulfilment === 'Pickup' ? 'checked' : ''; ?>
                                   <?php echo $fulfilment_available['Pickup'] ? '' : 'disabled'; ?>>
                            <span>
                                <span class="option-title">Pickup</span>
                                <span class="option-desc">
                                    <?php echo $fulfilment_available['Pickup']
                                        ? 'Collect your order at the counter.'
                                        : 'Not available at this outlet.'; ?>
                                </span>
                            </span>
                        </label>
                        <label class="option-card<?php echo $fulfilment_available['Delivery'] ? '' : ' is-disabled'; ?>">
                            <input type="radio" name="fulfilment_method" value="Delivery"
                                   <?php echo $fulfilment_available['Delivery'] && $selected_fulfilment === 'Delivery' ? 'checked' : ''; ?>
                                   <?php echo $fulfilment_available['Delivery'] ? '' : 'disabled'; ?>>
                            <span>
                                <span class="option-title">Delivery</span>
                                <span class="option-desc">
                                    <?php echo $fulfilment_available['Delivery']
                                        ? 'Sent to your hostel for ' . storefront_money(DELIVERY_FEE) . '.'
                                        : 'Not available at this outlet.'; ?>
                                </span>
                            </span>
                        </label>
                    </div>

                    <div class="pickup-fields" id="pickupFields" <?php echo $selected_fulfilment === 'Pickup' ? '' : 'hidden'; ?>>
                        <div class="form-group">
                            <label for="pickupDate">Pickup date</label>
                            <input type="date" id="pickupDate" name="pickup_date"
                                   value="<?php echo htmlspecialchars($pickup_date, ENT_QUOTES, 'UTF-8'); ?>"
                                   min="<?php echo htmlspecialchars($pickup_today, ENT_QUOTES, 'UTF-8'); ?>"
                                   max="<?php echo htmlspecialchars($pickup_last, ENT_QUOTES, 'UTF-8'); ?>"
                                   <?php echo $selected_fulfilment === 'Pickup' ? '' : 'disabled'; ?>>
                        </div>
                        <div class="form-group">
                            <label for="pickupTime">Pickup time</label>
                            <input type="time" id="pickupTime" name="pickup_time" step="900"
                                   value="<?php echo htmlspecialchars($pickup_time, ENT_QUOTES, 'UTF-8'); ?>"
                                   <?php echo $selected_fulfilment === 'Pickup' ? '' : 'disabled'; ?>>
                        </div>
                        <p class="form-hint pickup-hint">
                            Optional. Leave both blank to collect any time during opening hours<?php echo !empty($selected_outlet['operating_hours']) ? ' (' . htmlspecialchars($selected_outlet['operating_hours'], ENT_QUOTES, 'UTF-8') . ')' : ''; ?>.
                        </p>
                    </div>

                    <div class="delivery-fields" id="deliveryFields" <?php echo $selected_fulfilment === 'Delivery' ? '' : 'hidden'; ?>>
                        <div class="form-group">
                            <label for="hostelBlock">Hostel Block *</label>
                            <input type="text" id="hostelBlock" name="hostel_block" maxlength="100"
                                   value="<?php echo htmlspecialchars($hostel_block, ENT_QUOTES, 'UTF-8'); ?>"
                                   placeholder="e.g., Block C"
                                   <?php echo $selected_fulfilment === 'Delivery' ? 'required' : 'disabled'; ?>>
                        </div>
                        <div class="form-group">
                            <label for="roomNumber">Room Number *</label>
                            <input type="text" id="roomNumber" name="room_number" maxlength="10"
                                   value="<?php echo htmlspecialchars($room_number, ENT_QUOTES, 'UTF-8'); ?>"
                                   placeholder="e.g., C-12-03"
                                   <?php echo $selected_fulfilment === 'Delivery' ? 'required' : 'disabled'; ?>>
                        </div>
                    </div>

                    <div class="contact-summary">
                        <p><span>Name:</span> <?php echo htmlspecialchars($customer['fullname']); ?></p>
                        <?php if (!empty($customer['email'])): ?>
                            <p><span>Email:</span> <?php echo htmlspecialchars($customer['email']); ?></p>
                        <?php endif; ?>
                        <?php if (!empty($customer['phone_number'])): ?>
                            <p><span>Phone:</span> <?php echo htmlspecialchars($customer['phone_number']); ?></p>
                        <?php endif; ?>
                    </div>
                </section>

                <section class="checkout-panel">
                    <h2>Payment method</h2>
                    <div class="option-grid">
                        <label class="option-card">
                            <input type="radio" name="payment_method" value="FPX" <?php echo $selected_payment === 'FPX' ? 'checked' : ''; ?>>
                            <span>
                                <span class="option-title">FPX Online Banking</span>
                                <span class="option-desc">Simulated bank transfer.</span>
                            </span>
                        </label>
                        <label class="option-card">
                            <input type="radio" name="payment_method" value="E_WALLET" <?php echo $selected_payment === 'E_WALLET' ? 'checked' : ''; ?>>
                            <span>
                                <span class="option-title">E-Wallet</span>
                                <span class="option-desc">Simulated wallet payment.</span>
                            </span>
                        </label>
                        <label class="option-card">
                            <input type="radio" name="payment_method" value="CARD" <?php echo $selected_payment === 'CARD' ? 'checked' : ''; ?>>
                            <span>
                                <span class="option-title">Card</span>
                                <span class="option-desc">Simulated card payment.</span>
                            </span>
                        </label>
                    </div>
                    <span class="form-hint">This is a demo. Your payment starts as Pending and you choose the outcome on the next step.</span>
                </section>
            </div>

            <aside class="checkout-summary" aria-labelledby="summaryTitle">
                <h2 id="summaryTitle">Order summary</h2>
                <div class="checkout-items" id="checkoutItems"></div>
                <div class="checkout-empty" id="checkoutEmpty" hidden>
                    Your cart is empty. <a href="<?php echo htmlspecialchars($store_url, ENT_QUOTES, 'UTF-8'); ?>">Return to the storefront</a>.
                </div>
                <div class="checkout-fee-row" id="checkoutFeeRow" <?php echo $selected_fulfilment === 'Delivery' ? '' : 'hidden'; ?>>
                    <span>Delivery fee</span>
                    <span id="checkoutFee"><?php echo storefront_money(DELIVERY_FEE); ?></span>
                </div>
                <div class="checkout-total">
                    <span>Total</span>
                    <strong id="checkoutTotal">RM 0.00</strong>
                </div>
                <button type="submit" class="btn-checkout btn-place-order" id="placeOrderBtn" disabled>Place order</button>
                <div class="checkout-note">
                    Stock is reserved when the order is placed. You can retry or cancel a failed payment before pickup or delivery.
                </div>
            </aside>
        </div>
    </form>
</main>

<footer class="store-footer">
    <p>e-Koperasi &middot; Campus convenience store</p>
</footer>

<script>
window.STOREFRONT = <?php echo json_encode($storefront_config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>
<script src="js/main.js"></script>
<script src="js/storefront.js"></script>
<script src="js/checkout.js"></script>
</body>
</html>
