<?php
// outlet_dashboard.php
require_once 'includes/db_connect.php';
require_once 'includes/upload_image.php';
require_once 'includes/order_queue_helpers.php';
require_once 'includes/csrf_helpers.php';
require_once 'includes/notification_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 1. Strict RBAC & Outlet Assignment Guard
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['Staff', 'Admin']) || empty($_SESSION['outlet_id'])) {
    header("Location: login.php");
    exit();
}

$staff_id  = intval($_SESSION['user_id']);
$outlet_id = intval($_SESSION['outlet_id']);
$message   = "";
$msg_type  = "";

// Fetch Assigned Outlet Info
$outlet_name = "Outlet #$outlet_id";
$stmt_out = $conn->prepare("SELECT outlet_name FROM outlet WHERE outlet_id = ?");
if ($stmt_out) {
    $stmt_out->bind_param("i", $outlet_id);
    $stmt_out->execute();
    $res_out = $stmt_out->get_result()->fetch_assoc();
    if ($res_out) {
        $outlet_name = $res_out['outlet_name'];
    }
    $stmt_out->close();
}

$active_tab = $_GET['tab'] ?? 'inventory';
if (!in_array($active_tab, ['inventory', 'orders', 'order_history', 'logs'])) {
    $active_tab = 'inventory';
}

// Delivery accounts assigned to this outlet (for the order assignment picker).
$delivery_staff = fetch_outlet_delivery_staff($conn, $outlet_id);

// 1b. Stock-log filter + pagination state (read-only GET params).
// Invalid values are ignored so a stale or hand-edited URL cannot break the page.
$log_is_ymd = static function ($value) {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $value, $m)) {
        return false;
    }
    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
};

$log_filters = [
    'date_from' => '',
    'date_to'   => '',
    'product'   => 0,
    'type'      => '',
    'staff'     => 0,
    'q'         => '',
    'sort'      => 'desc',
    'page'      => 1,
];

$raw_from = trim((string) ($_GET['log_date_from'] ?? ''));
$raw_to   = trim((string) ($_GET['log_date_to'] ?? ''));
if ($log_is_ymd($raw_from)) {
    $log_filters['date_from'] = $raw_from;
}
if ($log_is_ymd($raw_to)) {
    $log_filters['date_to'] = $raw_to;
}
// Swap a reversed range so the filter still returns useful rows.
if ($log_filters['date_from'] !== '' && $log_filters['date_to'] !== ''
    && $log_filters['date_from'] > $log_filters['date_to']) {
    [$log_filters['date_from'], $log_filters['date_to']] = [$log_filters['date_to'], $log_filters['date_from']];
}

$log_filters['product'] = max(0, intval($_GET['log_product'] ?? 0));
$raw_type = (string) ($_GET['log_type'] ?? '');
$log_filters['type'] = in_array($raw_type, ['Stock_In', 'Stock_Out', 'Adjustment'], true) ? $raw_type : '';
$log_filters['staff'] = max(0, intval($_GET['log_staff'] ?? 0));
$log_q_raw = trim((string) ($_GET['log_q'] ?? ''));
$log_filters['q'] = function_exists('mb_substr') ? mb_substr($log_q_raw, 0, 100) : substr($log_q_raw, 0, 100);
$log_filters['sort'] = ((string) ($_GET['log_sort'] ?? '')) === 'asc' ? 'asc' : 'desc';
$log_filters['page'] = max(1, intval($_GET['log_page'] ?? 1));

$log_has_filters = ($log_filters['date_from'] !== '' || $log_filters['date_to'] !== ''
    || $log_filters['product'] > 0 || $log_filters['type'] !== ''
    || $log_filters['staff'] > 0 || $log_filters['q'] !== '');

// Builds a tab-preserving URL for the filter form's pagination links.
$log_url = static function (int $page) use ($log_filters) {
    $params = ['tab' => 'logs'];
    if ($log_filters['date_from'] !== '') $params['log_date_from'] = $log_filters['date_from'];
    if ($log_filters['date_to'] !== '') $params['log_date_to'] = $log_filters['date_to'];
    if ($log_filters['product'] > 0) $params['log_product'] = $log_filters['product'];
    if ($log_filters['type'] !== '') $params['log_type'] = $log_filters['type'];
    if ($log_filters['staff'] > 0) $params['log_staff'] = $log_filters['staff'];
    if ($log_filters['q'] !== '') $params['log_q'] = $log_filters['q'];
    $params['log_sort'] = $log_filters['sort'];
    $params['log_page'] = $page;
    return 'outlet_dashboard.php?' . http_build_query($params);
};

// 2. Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Every dashboard POST must carry a valid CSRF token. Clearing $action
    // means no branch below matches, so nothing is written.
    if (!csrf_valid($_POST['csrf_token'] ?? '')) {
        $action   = '';
        $message  = 'Your session expired. Please refresh the page and try again.';
        $msg_type = 'error';
    }

    // Tracks a newly uploaded file so it can be removed if the DB write fails.
    $uploaded_image_to_cleanup = null;

    try {
        // --- ADD NEW PRODUCT & LINK TO OUTLET_INVENTORY ---
        if ($action === 'add_product') {
            $product_name   = trim($_POST['product_name'] ?? '');
            $category_id    = intval($_POST['category_id'] ?? 0);
            $price_raw      = trim((string)($_POST['price'] ?? ''));
            $price          = is_numeric($price_raw) ? (float)$price_raw : 0.0;
            $price_valid    = is_numeric($price_raw) && is_finite($price) && $price >= 0;
            $stock_quantity = max(0, intval($_POST['stock_quantity'] ?? 0));
            $reorder_level  = max(0, intval($_POST['reorder_level'] ?? 0));
            $status         = (($_POST['status'] ?? '') === 'Inactive') ? 'Inactive' : 'Active';

            $upload = save_product_image($_FILES['product_image'] ?? []);

            if (!$upload['ok']) {
                $message  = $upload['error'];
                $msg_type = "error";
            } elseif (!empty($product_name) && $price_valid) {
                $uploaded_image_to_cleanup = $upload['path'];
                $image_url = $upload['path'] ?? PRODUCT_IMAGE_DEFAULT;

                $conn->begin_transaction();

                // 1. Insert into master `product` catalog
                $stmt = $conn->prepare("INSERT INTO product (category_id, product_name, price, image_url) VALUES (?, ?, ?, ?)");
                $stmt->bind_param("isds", $category_id, $product_name, $price, $image_url);
                $stmt->execute();
                $new_product_id = $conn->insert_id;
                $stmt->close();

                // 2. Insert branch stock into `outlet_inventory`
                $inv = $conn->prepare("INSERT INTO outlet_inventory (outlet_id, product_id, stock_quantity, reorder_level, status) VALUES (?, ?, ?, ?, ?)");
                $inv->bind_param("iiiis", $outlet_id, $new_product_id, $stock_quantity, $reorder_level, $status);
                $inv->execute();
                $inv->close();

                // 3. Log initial stock in `inventory_transaction`
                if ($stock_quantity > 0) {
                    $log = $conn->prepare("INSERT INTO inventory_transaction (outlet_id, product_id, staff_user_id, transaction_type, quantity_changed, remarks) VALUES (?, ?, ?, 'Stock_In', ?, ?)");
                    $remark = "Initial stock added at $outlet_name";
                    $log->bind_param("iiiis", $outlet_id, $new_product_id, $staff_id, $stock_quantity, $remark);
                    $log->execute();
                    $log->close();
                }

                $conn->commit();
                $message = "Product '$product_name' added to $outlet_name inventory.";
                $msg_type = "success";
            } else {
                if ($upload['path'] !== null) {
                    delete_product_image($upload['path']);
                }
                $message  = $price_valid ? "Product name is required." : "Price must be a number of 0 or more.";
                $msg_type = "error";
            }
            $active_tab = 'inventory';
        }

        // --- ADD ONE OR MORE MASTER CATALOG PRODUCTS TO THIS OUTLET ---
        elseif ($action === 'assign_catalog_products') {
            $product_values = $_POST['product_id'] ?? [];
            $stock_values   = $_POST['stock_quantity'] ?? [];
            $reorder_values = $_POST['reorder_level'] ?? [];
            $status_values  = $_POST['status'] ?? [];

            foreach (['product_values', 'stock_values', 'reorder_values', 'status_values'] as $posted_key) {
                if (!is_array($$posted_key)) $$posted_key = [];
            }

            $row_count = max(
                count($product_values),
                count($stock_values),
                count($reorder_values),
                count($status_values)
            );

            try {
                $rows = [];
                $seen_products = [];

                for ($i = 0; $i < $row_count; $i++) {
                    $product_raw = $product_values[$i] ?? '';
                    $stock_raw   = is_scalar($stock_values[$i] ?? '') ? trim((string) $stock_values[$i]) : '';
                    $reorder_raw = is_scalar($reorder_values[$i] ?? '') ? trim((string) $reorder_values[$i]) : '';
                    $status_raw  = is_scalar($status_values[$i] ?? '') ? (string) $status_values[$i] : '';
                    $product_id  = is_scalar($product_raw) ? intval($product_raw) : 0;
                    $status      = ($status_raw === 'Inactive') ? 'Inactive' : 'Active';
                    $row_number  = $i + 1;

                    // Ignore untouched rows, using the form's default values. A row
                    // with only stock settings changed still needs a product so the
                    // mistake is reported instead of silently dropped.
                    if ($product_id <= 0 && $stock_raw === '10' && $reorder_raw === '5' && $status === 'Active') {
                        continue;
                    }

                    if ($product_id <= 0) {
                        throw new RuntimeException("Row $row_number: choose a master catalog product.");
                    }
                    if (!preg_match('/^\d+$/', $stock_raw)) {
                        throw new RuntimeException("Row $row_number: initial stock must be a whole number of 0 or more.");
                    }
                    if (!preg_match('/^\d+$/', $reorder_raw)) {
                        throw new RuntimeException("Row $row_number: low-stock alert level must be a whole number of 0 or more.");
                    }
                    if (isset($seen_products[$product_id])) {
                        $first_row = $seen_products[$product_id];
                        throw new RuntimeException("Row $row_number: this product is already selected in row $first_row.");
                    }
                    $seen_products[$product_id] = $row_number;

                    $rows[] = [
                        'row_number' => $row_number,
                        'product_id' => $product_id,
                        'stock'      => intval($stock_raw),
                        'reorder'    => intval($reorder_raw),
                        'status'     => $status,
                    ];
                }

                if (empty($rows)) {
                    throw new RuntimeException('Choose at least one catalog product to add.');
                }

                $conn->begin_transaction();

                $added = 0;
                foreach ($rows as $row) {
                    $row_number = $row['row_number'];
                    $product_id = $row['product_id'];

                    $chk_product = $conn->prepare("SELECT product_id FROM product WHERE product_id = ? FOR UPDATE");
                    $chk_product->bind_param("i", $product_id);
                    $chk_product->execute();
                    $product_exists = $chk_product->get_result()->fetch_assoc();
                    $chk_product->close();
                    if (!$product_exists) {
                        throw new RuntimeException("Row $row_number: the selected catalog product no longer exists.");
                    }

                    $chk_inv = $conn->prepare("SELECT product_id FROM outlet_inventory WHERE outlet_id = ? AND product_id = ? FOR UPDATE");
                    $chk_inv->bind_param("ii", $outlet_id, $product_id);
                    $chk_inv->execute();
                    $already_added = $chk_inv->get_result()->fetch_assoc();
                    $chk_inv->close();
                    if ($already_added) {
                        throw new RuntimeException("Row $row_number: that product is already in this outlet's inventory.");
                    }

                    $inv = $conn->prepare("INSERT INTO outlet_inventory (outlet_id, product_id, stock_quantity, reorder_level, status) VALUES (?, ?, ?, ?, ?)");
                    $inv->bind_param("iiiis", $outlet_id, $product_id, $row['stock'], $row['reorder'], $row['status']);
                    $inv->execute();
                    $inv->close();

                    if ($row['stock'] > 0) {
                        $log = $conn->prepare("INSERT INTO inventory_transaction (outlet_id, product_id, staff_user_id, transaction_type, quantity_changed, remarks) VALUES (?, ?, ?, 'Stock_In', ?, ?)");
                        $remark = "Added catalog item to $outlet_name";
                        $log->bind_param("iiiis", $outlet_id, $product_id, $staff_id, $row['stock'], $remark);
                        $log->execute();
                        $log->close();
                    }

                    $added++;
                }

                $conn->commit();
                $message = $added === 1
                    ? "1 catalog product added to $outlet_name inventory."
                    : "$added catalog products added to $outlet_name inventory.";
                $msg_type = "success";
            } catch (Throwable $exception) {
                try {
                    $conn->rollback();
                } catch (Throwable $ignored) {
                    // No active transaction to roll back.
                }
                if ($exception instanceof mysqli_sql_exception) {
                    if (intval($exception->getCode()) === 1062) {
                        $message = "One of the selected products was just added to this outlet. Refresh the page and check the list.";
                    } else {
                        error_log('Catalog bulk add error: ' . $exception->getMessage());
                        $message = "We could not add those catalog products. Please try again.";
                    }
                } elseif ($exception instanceof RuntimeException) {
                    $message = $exception->getMessage();
                } else {
                    error_log('Catalog bulk add error: ' . $exception->getMessage());
                    $message = "We could not add those catalog products. Please try again.";
                }
                $msg_type = "error";
            }
            $active_tab = 'inventory';
        }

        // --- EDIT PRODUCT & OUTLET INVENTORY SETTINGS ---
        elseif ($action === 'edit_product') {
            $product_id    = intval($_POST['product_id'] ?? 0);
            $product_name  = trim($_POST['product_name'] ?? '');
            $category_id   = intval($_POST['category_id'] ?? 0);
            $price_raw     = trim((string)($_POST['price'] ?? ''));
            $price         = is_numeric($price_raw) ? (float)$price_raw : 0.0;
            $price_valid   = is_numeric($price_raw) && is_finite($price) && $price >= 0;
            $reorder_level = max(0, intval($_POST['reorder_level'] ?? 0));
            $status        = (($_POST['status'] ?? '') === 'Inactive') ? 'Inactive' : 'Active';

            $upload = save_product_image($_FILES['product_image'] ?? []);

            if (!$upload['ok']) {
                $message  = $upload['error'];
                $msg_type = "error";
            } else {
                // Outlet staff can only edit products carried by their own outlet.
                $get = $conn->prepare(
                    "SELECT p.image_url, p.group_id, p.product_name
                     FROM outlet_inventory oi
                     JOIN product p ON p.product_id = oi.product_id
                     WHERE oi.outlet_id = ? AND oi.product_id = ?
                     LIMIT 1"
                );
                $get->bind_param("ii", $outlet_id, $product_id);
                $get->execute();
                $row = $get->get_result()->fetch_assoc();
                $get->close();

                // Grouped variants have admin-managed master fields (name,
                // category, price, image). Outlet staff only control branch stock
                // settings, so the master row is left untouched for those items.
                $is_grouped = $row && intval($row['group_id'] ?? 0) > 0;

                if (!$row) {
                    if ($upload['path'] !== null) {
                        delete_product_image($upload['path']);
                    }
                    $message  = "That product is not carried by $outlet_name.";
                    $msg_type = "error";
                } elseif (!$is_grouped && !$price_valid) {
                    if ($upload['path'] !== null) {
                        delete_product_image($upload['path']);
                    }
                    $message  = "Price must be a number of 0 or more.";
                    $msg_type = "error";
                } else {
                    $display_name   = $is_grouped ? ($row['product_name'] ?? '') : $product_name;
                    $current_image  = $row['image_url'] ?? null;
                    $image_url      = $upload['path'] ?? $current_image ?? PRODUCT_IMAGE_DEFAULT;

                    $conn->begin_transaction();

                    if (!$is_grouped) {
                        // Update master product details for standalone products.
                        $stmt = $conn->prepare("UPDATE product SET category_id = ?, product_name = ?, price = ?, image_url = ? WHERE product_id = ?");
                        $stmt->bind_param("isdsi", $category_id, $product_name, $price, $image_url, $product_id);
                        $stmt->execute();
                        $stmt->close();
                    }

                    // Update outlet-specific reorder level & availability
                    $inv = $conn->prepare("UPDATE outlet_inventory SET reorder_level = ?, status = ? WHERE outlet_id = ? AND product_id = ?");
                    $inv->bind_param("isii", $reorder_level, $status, $outlet_id, $product_id);
                    $inv->execute();
                    $inv->close();

                    $conn->commit();

                    if ($is_grouped) {
                        // No master image was changed - discard any file uploaded.
                        if ($upload['path'] !== null) {
                            delete_product_image($upload['path']);
                        }
                        $message = "Branch settings for '$display_name' updated. Name, price and image are managed by the admin.";
                    } else {
                        // Only drop the old file once the new path is safely committed.
                        if ($upload['path'] !== null) {
                            delete_product_image($current_image);
                        }
                        $message = "Item '$product_name' updated successfully.";
                    }
                    $msg_type = "success";
                }
            }
            $active_tab = 'inventory';
        }

        // --- ADJUST / RESTOCK QUANTITY IN OUTLET_INVENTORY ---
        elseif ($action === 'adjust_stock') {
            $product_id = intval($_POST['product_id']);
            $adj_type   = $_POST['adj_type'] ?? 'Stock_In';
            $qty_change = intval($_POST['qty_change']);
            $remarks    = trim($_POST['remarks']) ?: ($adj_type === 'Stock_In' ? "Restock at $outlet_name" : "Manual adjustment at $outlet_name");

            if ($qty_change !== 0) {
                $conn->begin_transaction();

                $chk = $conn->prepare("
                    SELECT p.product_name, oi.stock_quantity 
                    FROM outlet_inventory oi
                    JOIN product p ON oi.product_id = p.product_id
                    WHERE oi.outlet_id = ? AND oi.product_id = ? 
                    FOR UPDATE
                ");
                $chk->bind_param("ii", $outlet_id, $product_id);
                $chk->execute();
                $prod = $chk->get_result()->fetch_assoc();
                $chk->close();

                if ($prod) {
                    $delta = ($adj_type === 'Stock_In') ? abs($qty_change) : $qty_change;
                    $new_qty = max(0, intval($prod['stock_quantity']) + $delta);
                    $actual_diff = $new_qty - intval($prod['stock_quantity']);

                    $upd = $conn->prepare("UPDATE outlet_inventory SET stock_quantity = ? WHERE outlet_id = ? AND product_id = ?");
                    $upd->bind_param("iii", $new_qty, $outlet_id, $product_id);
                    $upd->execute();
                    $upd->close();

                    $log = $conn->prepare("INSERT INTO inventory_transaction (outlet_id, product_id, staff_user_id, transaction_type, quantity_changed, remarks) VALUES (?, ?, ?, ?, ?, ?)");
                    $log->bind_param("iiisis", $outlet_id, $product_id, $staff_id, $adj_type, $actual_diff, $remarks);
                    $log->execute();
                    $log->close();

                    $conn->commit();
                    $message = "Stock updated for '{$prod['product_name']}' (New stock: $new_qty).";
                    $msg_type = "success";
                } else {
                    $conn->rollback();
                }
            }
            $active_tab = 'inventory';
        }

        // --- TOGGLE OUTLET AVAILABILITY IN OUTLET_INVENTORY ---
        elseif ($action === 'toggle_availability') {
            $product_id = intval($_POST['product_id']);
            $new_status = ($_POST['new_status'] === 'Active') ? 'Active' : 'Inactive';

            $stmt = $conn->prepare("UPDATE outlet_inventory SET status = ? WHERE outlet_id = ? AND product_id = ?");
            $stmt->bind_param("sii", $new_status, $outlet_id, $product_id);
            $stmt->execute();
            $stmt->close();

            $message = "Item availability for $outlet_name set to '$new_status'.";
            $msg_type = "success";
            $active_tab = 'inventory';
        }

        // --- REMOVE PRODUCT FROM THIS OUTLET'S INVENTORY ---
        elseif ($action === 'remove_from_outlet') {
            $product_id = intval($_POST['product_id']);
            $stmt = $conn->prepare("DELETE FROM outlet_inventory WHERE outlet_id = ? AND product_id = ?");
            $stmt->bind_param("ii", $outlet_id, $product_id);
            $stmt->execute();
            $stmt->close();

            $message = "Item removed from $outlet_name inventory.";
            $msg_type = "success";
            $active_tab = 'inventory';
        }

        // --- UPDATE ORDER STATUS (HANDOVER FLOW ONLY) ---
        elseif ($action === 'update_order_status') {
            $order_id   = intval($_POST['order_id']);
            $next_state = $_POST['order_status'] ?? 'Ready';

            // Cancelling restores stock and writes audit rows, so it must never
            // happen through this endpoint. Delivery orders become Completed
            // only when the courier marks them Delivered.
            $current_stmt = $conn->prepare(
                "SELECT o.order_status, o.order_token, o.fulfilment_method, p.payment_status
                 FROM orders o
                 LEFT JOIN payment p ON p.order_id = o.order_id
                 WHERE o.order_id = ? AND o.outlet_id = ? LIMIT 1"
            );
            $current_stmt->bind_param("ii", $order_id, $outlet_id);
            $current_stmt->execute();
            $current = $current_stmt->get_result()->fetch_assoc();
            $current_stmt->close();
            $token_label = $current ? format_order_token($current['order_token']) : '';

            $allowed_transitions = [
                'Pending' => ['Ready'],
                'Ready'   => ['Completed'],
            ];
            $is_delivery = $current && $current['fulfilment_method'] === 'Delivery';

            if (!$current) {
                $message  = "That order was not found for $outlet_name.";
                $msg_type = "error";
            } elseif ($current['payment_status'] !== 'Success') {
                $message  = "Order #$token_label is not paid yet.";
                $msg_type = "error";
            } elseif ($is_delivery && $current['order_status'] === 'Ready' && $next_state === 'Completed') {
                $message  = "Delivery order #$token_label is completed by the delivery staff after handover.";
                $msg_type = "error";
            } elseif (!in_array($next_state, $allowed_transitions[$current['order_status']] ?? [], true)) {
                $message  = "Order #$token_label cannot move from {$current['order_status']} to $next_state.";
                $msg_type = "error";
            } else {
                // The extra status predicate makes a double-submit a no-op.
                $stmt = $conn->prepare(
                    "UPDATE orders SET order_status = ?
                     WHERE order_id = ? AND outlet_id = ? AND order_status = ?"
                );
                $stmt->bind_param("siis", $next_state, $order_id, $outlet_id, $current['order_status']);
                $stmt->execute();

                if ($stmt->affected_rows !== 1) {
                    $message  = "Order #$token_label changed while you were updating it. Please refresh.";
                    $msg_type = "error";
                } else {
                    // Notify the pickup customer that the order is ready.
                    // Non-fatal: the status change must never depend on this call.
                    if ($next_state === 'Ready' && !$is_delivery) {
                        notify_order_event($order_id, 'ready');
                    }

                    $message  = "Order #$token_label marked as $next_state.";
                    $msg_type = "success";
                }
                $stmt->close();
            }
            $active_tab = 'orders';
        }

        // --- ASSIGN / REASSIGN A DELIVERY ORDER TO OUTLET DELIVERY STAFF ---
        elseif ($action === 'assign_delivery') {
            $delivery_id       = intval($_POST['delivery_id'] ?? 0);
            $staff_delivery_id = intval($_POST['staff_delivery_id'] ?? 0);

            try {
                $conn->begin_transaction();

                $lock = $conn->prepare(
                    "SELECT d.delivery_id, d.delivery_status, d.staff_delivery_id,
                            o.order_id, o.order_status, o.order_token, o.outlet_id,
                            p.payment_status
                     FROM delivery d
                     JOIN orders o ON o.order_id = d.order_id
                     LEFT JOIN payment p ON p.order_id = o.order_id
                     WHERE d.delivery_id = ? AND o.outlet_id = ?
                     FOR UPDATE"
                );
                $lock->bind_param("ii", $delivery_id, $outlet_id);
                $lock->execute();
                $locked = $lock->get_result()->fetch_assoc();
                $lock->close();

                if (!$locked) {
                    throw new RuntimeException("That delivery was not found for $outlet_name.");
                }

                $token_label = format_order_token($locked['order_token']);
                if ($locked['payment_status'] !== 'Success') {
                    throw new RuntimeException("Order #$token_label is not paid yet.");
                }
                if ($locked['order_status'] !== 'Ready') {
                    throw new RuntimeException("Order #$token_label must be marked Ready before assigning a courier.");
                }
                if (!in_array($locked['delivery_status'], ['Pending', 'Assigned'], true)) {
                    throw new RuntimeException(
                        "Order #$token_label is already {$locked['delivery_status']} and cannot be reassigned."
                    );
                }

                $staff_check = $conn->prepare(
                    "SELECT user_id, fullname FROM user
                     WHERE user_id = ? AND role = 'Delivery' AND outlet_id = ? LIMIT 1"
                );
                $staff_check->bind_param("ii", $staff_delivery_id, $outlet_id);
                $staff_check->execute();
                $delivery_user = $staff_check->get_result()->fetch_assoc();
                $staff_check->close();

                if (!$delivery_user) {
                    throw new RuntimeException('Choose a valid delivery staff member for this outlet.');
                }

                $update = $conn->prepare(
                    "UPDATE delivery
                     SET staff_delivery_id = ?, delivery_status = 'Assigned'
                     WHERE delivery_id = ? AND delivery_status IN ('Pending', 'Assigned')"
                );
                $update->bind_param("ii", $staff_delivery_id, $delivery_id);
                $update->execute();
                if ($update->affected_rows !== 1) {
                    throw new RuntimeException("Order #$token_label changed while you were assigning it. Please refresh.");
                }
                $update->close();

                $conn->commit();

                $message  = "Order #$token_label assigned to " . $delivery_user['fullname'] . '.';
                $msg_type = "success";
            } catch (Throwable $exception) {
                try {
                    $conn->rollback();
                } catch (Throwable $ignored) {
                    // No active transaction to roll back.
                }
                error_log('Delivery assignment error: ' . $exception->getMessage());
                $message  = $exception instanceof RuntimeException
                    ? $exception->getMessage()
                    : 'We could not assign that delivery. Please try again.';
                $msg_type = "error";
            }

            $active_tab = 'orders';
        }

        // --- CANCEL AN ORDER AND RESTORE ITS STOCK ---
        elseif ($action === 'cancel_order') {
            $order_id = intval($_POST['order_id'] ?? 0);

            try {
                $conn->begin_transaction();

                $lock = $conn->prepare(
                    "SELECT order_status, order_token FROM orders
                     WHERE order_id = ? AND outlet_id = ? FOR UPDATE"
                );
                $lock->bind_param("ii", $order_id, $outlet_id);
                $lock->execute();
                $locked = $lock->get_result()->fetch_assoc();
                $lock->close();

                if (!$locked) {
                    throw new RuntimeException("That order was not found for $outlet_name.");
                }
                $token_label = format_order_token($locked['order_token']);
                if (!in_array($locked['order_status'], ['Pending', 'Ready'], true)) {
                    throw new RuntimeException(
                        "Order #$token_label is {$locked['order_status']} and can no longer be cancelled."
                    );
                }

                $lock_delivery = $conn->prepare(
                    "SELECT delivery_status FROM delivery WHERE order_id = ? FOR UPDATE"
                );
                $lock_delivery->bind_param("i", $order_id);
                $lock_delivery->execute();
                $locked_delivery = $lock_delivery->get_result()->fetch_assoc();
                $lock_delivery->close();

                if ($locked_delivery && in_array($locked_delivery['delivery_status'], ['Out_Of_Delivery', 'Delivered'], true)) {
                    throw new RuntimeException(
                        "Order #$token_label is already out for delivery and can no longer be cancelled."
                    );
                }

                $items_stmt = $conn->prepare(
                    "SELECT product_id, quantity FROM order_item WHERE order_id = ?"
                );
                $items_stmt->bind_param("i", $order_id);
                $items_stmt->execute();
                $items_res = $items_stmt->get_result();
                $items     = [];
                while ($item = $items_res->fetch_assoc()) {
                    $items[] = $item;
                }
                $items_stmt->close();

                if (empty($items)) {
                    throw new RuntimeException("Order #$token_label has no items to restore.");
                }

                $restore = $conn->prepare(
                    "UPDATE outlet_inventory
                     SET stock_quantity = stock_quantity + ?
                     WHERE outlet_id = ? AND product_id = ?"
                );
                $log = $conn->prepare(
                    "INSERT INTO inventory_transaction
                     (outlet_id, product_id, staff_user_id, transaction_type, quantity_changed, remarks)
                     VALUES (?, ?, ?, 'Stock_In', ?, ?)"
                );

                foreach ($items as $item) {
                    $quantity   = intval($item['quantity']);
                    $product_id = intval($item['product_id']);

                    $restore->bind_param("iii", $quantity, $outlet_id, $product_id);
                    $restore->execute();
                    if ($restore->affected_rows !== 1) {
                        throw new RuntimeException(
                            'Stock could not be restored because a product is no longer in this outlet. '
                            . 'Add it back to the outlet, then cancel again.'
                        );
                    }

                    $remark = 'Order #' . $order_id . ' cancelled by staff';
                    $log->bind_param("iiiis", $outlet_id, $product_id, $staff_id, $quantity, $remark);
                    $log->execute();
                }

                $restore->close();
                $log->close();

                $cancel = $conn->prepare(
                    "UPDATE orders SET order_status = 'Cancelled'
                     WHERE order_id = ? AND outlet_id = ?"
                );
                $cancel->bind_param("ii", $order_id, $outlet_id);
                $cancel->execute();
                $cancel->close();

                // A paid order becomes a refund; unpaid orders keep their state.
                $refund = $conn->prepare(
                    "UPDATE payment SET payment_status = 'Refunded'
                     WHERE order_id = ? AND payment_status = 'Success'"
                );
                $refund->bind_param("i", $order_id);
                $refund->execute();
                $refund->close();

                $clear_delivery = $conn->prepare("DELETE FROM delivery WHERE order_id = ?");
                $clear_delivery->bind_param("i", $order_id);
                $clear_delivery->execute();
                $clear_delivery->close();

                $conn->commit();

                $message  = "Order #$token_label cancelled and its stock restored.";
                $msg_type = "success";
            } catch (Throwable $exception) {
                try {
                    $conn->rollback();
                } catch (Throwable $ignored) {
                    // No active transaction to roll back.
                }
                error_log('Order cancellation error: ' . $exception->getMessage());
                $message  = $exception instanceof RuntimeException
                    ? $exception->getMessage()
                    : 'We could not cancel that order. Please try again.';
                $msg_type = "error";
            }

            $active_tab = 'orders';
        }

    } catch (mysqli_sql_exception $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
            // No active transaction to roll back.
        }
        // If the DB write failed, don't leave the new image behind as an orphan.
        if ($uploaded_image_to_cleanup !== null) {
            delete_product_image($uploaded_image_to_cleanup);
        }
        error_log('Outlet dashboard error: ' . $e->getMessage());
        $message  = "We could not complete that action. Please try again.";
        $msg_type = "error";
    }
}

// 3. Fetch Categories
$categories = [];
$res_cat = $conn->query("SELECT category_id, category_name FROM category ORDER BY category_name ASC");
if ($res_cat) {
    while ($row = $res_cat->fetch_assoc()) {
        $categories[] = $row;
    }
}

// 4. Fetch THIS Outlet's Inventory via JOIN (`outlet_inventory` + `product` + `category`)
$products = [];
$stmt_prod = $conn->prepare("
    SELECT p.product_id, p.category_id, p.group_id, p.variant_name,
           p.product_name, p.price, p.image_url,
           c.category_name, g.group_name,
           oi.stock_quantity, oi.reorder_level, oi.status
    FROM outlet_inventory oi
    JOIN product p ON oi.product_id = p.product_id
    LEFT JOIN category c ON p.category_id = c.category_id
    LEFT JOIN product_group g ON g.group_id = p.group_id
    WHERE oi.outlet_id = ?
    ORDER BY oi.status ASC, oi.stock_quantity ASC, p.product_name ASC
");
$stmt_prod->bind_param("i", $outlet_id);
$stmt_prod->execute();
$res_prod = $stmt_prod->get_result();

$low_stock_count = 0;
$out_of_stock_count = 0;
while ($row = $res_prod->fetch_assoc()) {
    if (intval($row['stock_quantity']) === 0) {
        $out_of_stock_count++;
    } elseif (intval($row['stock_quantity']) <= intval($row['reorder_level'])) {
        $low_stock_count++;
    }
    if (!empty($row['image_url'])) {
        $row['image_url'] = product_image_url($row['image_url']);
    }
    $products[] = $row;
}
$stmt_prod->close();

// 4b. Fetch Master Catalog Products NOT YET in THIS Outlet (for quick assignment)
$unassigned_products = [];
$stmt_unassigned = $conn->prepare("
    SELECT p.product_id, p.product_name, p.price, p.group_id, p.variant_name,
           g.group_name, c.category_name
    FROM product p
    LEFT JOIN product_group g ON g.group_id = p.group_id
    LEFT JOIN category c ON c.category_id = p.category_id
    WHERE p.product_id NOT IN (
        SELECT product_id FROM outlet_inventory WHERE outlet_id = ?
    )
    ORDER BY (g.group_name IS NULL) ASC, g.group_name ASC, p.product_name ASC
");
if ($stmt_unassigned) {
    $stmt_unassigned->bind_param("i", $outlet_id);
    $stmt_unassigned->execute();
    $res_un = $stmt_unassigned->get_result();
    while ($row = $res_un->fetch_assoc()) {
        $unassigned_products[] = $row;
    }
    $stmt_unassigned->close();
}

// Catalog picker payload for the "From Catalog" tab. The list is small enough
// to embed as JSON, so the searchable combobox filters it client-side.
$catalog_products = [];
foreach ($unassigned_products as $up) {
    $catalog_products[] = [
        'id'       => intval($up['product_id']),
        'name'     => $up['product_name'],
        'group'    => $up['group_name'] ?? '',
        'category' => $up['category_name'] ?? '',
        'price'    => number_format((float) $up['price'], 2),
    ];
}

// 5. Fetch Active Orders for THIS Outlet (with their item lines)
$orders = fetch_outlet_order_queue($conn, $outlet_id);

// 5b. Fetch Completed / Cancelled orders for the read-only history tab.
$order_history = [];
if ($active_tab === 'order_history') {
    $order_history = fetch_outlet_order_history($conn, $outlet_id);
}

// 6. Fetch Inventory Audit Logs for THIS Outlet (filtered + paginated)
$logs         = [];
$log_total    = 0;
$log_per_page = 30;
$log_pages    = 1;

$log_where_parts  = ['t.outlet_id = ?'];
$log_where_types  = 'i';
$log_where_params = [$outlet_id];

if ($log_filters['product'] > 0) {
    $log_where_parts[]  = 't.product_id = ?';
    $log_where_types   .= 'i';
    $log_where_params[] = $log_filters['product'];
}
if ($log_filters['type'] !== '') {
    $log_where_parts[]  = 't.transaction_type = ?';
    $log_where_types   .= 's';
    $log_where_params[] = $log_filters['type'];
}
if ($log_filters['staff'] > 0) {
    $log_where_parts[]  = 't.staff_user_id = ?';
    $log_where_types   .= 'i';
    $log_where_params[] = $log_filters['staff'];
}
if ($log_filters['date_from'] !== '') {
    $log_where_parts[]  = 't.transaction_date >= ?';
    $log_where_types   .= 's';
    $log_where_params[] = $log_filters['date_from'] . ' 00:00:00';
}
if ($log_filters['date_to'] !== '') {
    $log_where_parts[]  = 't.transaction_date <= ?';
    $log_where_types   .= 's';
    $log_where_params[] = $log_filters['date_to'] . ' 23:59:59';
}
if ($log_filters['q'] !== '') {
    $log_like           = '%' . $log_filters['q'] . '%';
    $log_where_parts[]  = '(p.product_name LIKE ? OR t.remarks LIKE ?)';
    $log_where_types   .= 'ss';
    $log_where_params[] = $log_like;
    $log_where_params[] = $log_like;
}
$log_where_sql = implode(' AND ', $log_where_parts);

// Total is computed with the same filters so pagination reflects the result set.
$stmt_count = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM inventory_transaction t
    JOIN product p ON t.product_id = p.product_id
    JOIN user u ON t.staff_user_id = u.user_id
    WHERE $log_where_sql
");
if ($stmt_count) {
    $stmt_count->bind_param($log_where_types, ...$log_where_params);
    $stmt_count->execute();
    $row_count = $stmt_count->get_result()->fetch_assoc();
    $log_total = (int) ($row_count['total'] ?? 0);
    $stmt_count->close();
}

$log_pages = max(1, (int) ceil($log_total / $log_per_page));
$log_filters['page'] = min($log_filters['page'], $log_pages);
$log_offset    = ($log_filters['page'] - 1) * $log_per_page;
$log_order_sql = ($log_filters['sort'] === 'asc') ? 'ASC' : 'DESC';

$stmt_log = $conn->prepare("
    SELECT t.transaction_id, t.transaction_type, t.quantity_changed, t.transaction_date, t.remarks,
           p.product_name, COALESCE(NULLIF(u.fullname, ''), u.username) AS staff_name
    FROM inventory_transaction t
    JOIN product p ON t.product_id = p.product_id
    JOIN user u ON t.staff_user_id = u.user_id
    WHERE $log_where_sql
    ORDER BY t.transaction_date $log_order_sql, t.transaction_id $log_order_sql
    LIMIT ? OFFSET ?
");
if ($stmt_log) {
    $log_data_types  = $log_where_types . 'ii';
    $log_data_params = $log_where_params;
    $log_data_params[] = $log_per_page;
    $log_data_params[] = $log_offset;
    $stmt_log->bind_param($log_data_types, ...$log_data_params);
    $stmt_log->execute();
    $res_log = $stmt_log->get_result();
    while ($row = $res_log->fetch_assoc()) {
        $logs[] = $row;
    }
    $stmt_log->close();
}

// Dropdown options are scoped to values that actually appear in this outlet's logs.
$log_products = [];
$log_staff    = [];
if ($active_tab === 'logs') {
    $stmt_lp = $conn->prepare("
        SELECT DISTINCT p.product_id, p.product_name
        FROM inventory_transaction t
        JOIN product p ON t.product_id = p.product_id
        WHERE t.outlet_id = ?
        ORDER BY p.product_name ASC
    ");
    if ($stmt_lp) {
        $stmt_lp->bind_param('i', $outlet_id);
        $stmt_lp->execute();
        $res_lp = $stmt_lp->get_result();
        while ($row_lp = $res_lp->fetch_assoc()) {
            $log_products[] = $row_lp;
        }
        $stmt_lp->close();
    }

    $stmt_ls = $conn->prepare("
        SELECT DISTINCT u.user_id, COALESCE(NULLIF(u.fullname, ''), u.username) AS staff_name
        FROM inventory_transaction t
        JOIN user u ON t.staff_user_id = u.user_id
        WHERE t.outlet_id = ?
        ORDER BY staff_name ASC
    ");
    if ($stmt_ls) {
        $stmt_ls->bind_param('i', $outlet_id);
        $stmt_ls->execute();
        $res_ls = $stmt_ls->get_result();
        while ($row_ls = $res_ls->fetch_assoc()) {
            $log_staff[] = $row_ls;
        }
        $stmt_ls->close();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
    <title>Outlet Dashboard - <?php echo htmlspecialchars($outlet_name); ?></title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/dashboard.css">
    <link rel="stylesheet" href="css/inventory.css">
    <link rel="stylesheet" href="css/outlet.css">
</head>
<body>

    <header class="topbar">
        <div class="topbar-left">
            <button class="toggle-btn" id="sidebarToggle" title="Toggle Sidebar">&#9776;</button>
            <span class="brand-title">e-Koperasi Outlet Terminal</span>
            <span class="outlet-pill"><?php echo htmlspecialchars($outlet_name); ?></span>
        </div>
        <div class="topbar-right">
            <span>Staff: <?php echo htmlspecialchars($_SESSION['fullname'] ?? $_SESSION['username']); ?></span>
            <a href="profile.php" class="logout-btn">Profile</a>
            <button type="button" class="logout-btn" onclick="openModal('logoutModal')">Logout</button>
        </div>
    </header>

    <div class="layout-wrapper">
        <aside class="sidebar" id="sidebar">
            <a href="?tab=inventory" class="nav-item <?php echo $active_tab === 'inventory' ? 'active' : ''; ?>">
                <span class="nav-icon">&#128230;</span>
                <span class="nav-text">Inventory</span>
            </a>
            <details class="nav-group" <?php echo in_array($active_tab, ['orders', 'order_history'], true) ? 'open' : ''; ?>>
                <summary class="nav-item nav-parent">
                    <span class="nav-icon">&#128203;</span>
                    <span class="nav-text">Orders (<span id="orderQueueCount"><?php echo count($orders); ?></span>)</span>
                    <span class="nav-caret" aria-hidden="true">&#9656;</span>
                </summary>
                <div class="nav-submenu">
                    <a href="?tab=orders" class="nav-subitem <?php echo $active_tab === 'orders' ? 'active' : ''; ?>">
                        <span class="nav-icon">&#128203;</span>
                        <span class="nav-text">Orders</span>
                    </a>
                    <a href="?tab=order_history" class="nav-subitem <?php echo $active_tab === 'order_history' ? 'active' : ''; ?>">
                        <span class="nav-icon">&#128214;</span>
                        <span class="nav-text">Order History</span>
                    </a>
                </div>
            </details>
            <a href="?tab=logs" class="nav-item <?php echo $active_tab === 'logs' ? 'active' : ''; ?>">
                <span class="nav-icon">&#128221;</span>
                <span class="nav-text">Stock Logs</span>
            </a>
            <a href="reports.php" class="nav-item">
                <span class="nav-icon">&#128202;</span>
                <span class="nav-text">Reports</span>
            </a>
        </aside>

        <main class="main-content">
            <?php if (!empty($message)): ?>
                <div class="alert alert-<?php echo $msg_type; ?>">
                    <?php echo htmlspecialchars($message); ?>
                </div>
            <?php endif; ?>

            <?php if ($active_tab === 'inventory'): ?>
                <div class="header-row">
                    <h1 class="page-title">Outlet Inventory</h1>
                </div>

                <div class="stats-bar">
                    <div class="stat-chip">Listed Items: <?php echo count($products); ?></div>
                    <div class="stat-chip warn">Low Stock: <?php echo $low_stock_count; ?></div>
                    <div class="stat-chip danger">Out of Stock: <?php echo $out_of_stock_count; ?></div>
                </div>

                <div class="toolbar">
                    <input type="text" id="inventorySearch" class="search-input" placeholder="Search product name or category..." onkeyup="filterInventory()">
                    <button type="button" class="filter-btn active" onclick="setStockFilter('all', this)">All</button>
                    <button type="button" class="filter-btn" onclick="setStockFilter('low', this)">Low Stock</button>
                    <button type="button" class="filter-btn" onclick="setStockFilter('out', this)">Out of Stock</button>
                    <button type="button" class="filter-btn" onclick="setStockFilter('inactive', this)">Unavailable</button>
                </div>

                <div class="card-list inventory-list" id="inventoryList">
                    <?php if (empty($products)): ?>
                        <p style="color: var(--text-muted);">No items assigned to <?php echo htmlspecialchars($outlet_name); ?> yet. Click <strong>+</strong> to add stock.</p>
                    <?php else: ?>
                        <?php foreach ($products as $p): 
                            $qty = intval($p['stock_quantity']);
                            $reorder = intval($p['reorder_level']);
                            $is_active = ($p['status'] === 'Active');
                            $stock_state = ($qty === 0) ? 'out' : (($qty <= $reorder) ? 'low' : 'ok');
                        ?>
                            <div class="item-card <?php echo !$is_active ? 'inactive-card' : ''; ?>"
                                 data-name="<?php echo strtolower(htmlspecialchars($p['product_name'] . ' ' . ($p['category_name'] ?? ''))); ?>"
                                 data-stock="<?php echo $stock_state; ?>"
                                 data-status="<?php echo strtolower($p['status']); ?>">
                                <div class="item-main">
                                    <img class="item-thumb"
                                         src="<?php echo htmlspecialchars($p['image_url'] ?: PRODUCT_IMAGE_DEFAULT); ?>"
                                         alt="<?php echo htmlspecialchars($p['product_name']); ?>"
                                         onerror="this.onerror=null;this.src='<?php echo PRODUCT_IMAGE_DEFAULT; ?>';">
                                    <div class="item-info">
                                        <h3>
                                            <?php echo htmlspecialchars($p['product_name']); ?>
                                            <?php if (!empty($p['group_name'])): ?>
                                                <span class="badge badge-group"><?php echo htmlspecialchars($p['group_name']); ?></span>
                                            <?php endif; ?>
                                            <?php if (!empty($p['category_name'])): ?>
                                                <span class="badge badge-cat"><?php echo htmlspecialchars($p['category_name']); ?></span>
                                            <?php endif; ?>
                                            <span class="badge <?php echo $is_active ? 'badge-active' : 'badge-inactive'; ?>">
                                                <?php echo $is_active ? 'Available' : 'Unavailable'; ?>
                                            </span>
                                            <?php if ($qty === 0): ?>
                                                <span class="badge badge-out">Out of Stock</span>
                                            <?php elseif ($qty <= $reorder): ?>
                                                <span class="badge badge-low">Low Stock (&le;<?php echo $reorder; ?>)</span>
                                            <?php endif; ?>
                                        </h3>
                                        <p>
                                            Price: <strong>RM <?php echo number_format($p['price'], 2); ?></strong> &bull;
                                            Branch Stock: <strong><?php echo $qty; ?> units</strong>
                                        </p>
                                    </div>
                                </div>

                                <div class="card-actions">
                                    <button type="button" class="btn-quick" onclick='openStockModal(<?php echo json_encode($p, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>
                                        &plusmn; Stock
                                    </button>

                                    <form method="POST" style="display:inline;">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="action" value="toggle_availability">
                                        <input type="hidden" name="product_id" value="<?php echo $p['product_id']; ?>">
                                        <input type="hidden" name="new_status" value="<?php echo $is_active ? 'Inactive' : 'Active'; ?>">
                                        <button type="submit" class="btn-outline">
                                            <?php echo $is_active ? 'Set Unavailable' : 'Set Available'; ?>
                                        </button>
                                    </form>

                                    <div class="menu-wrapper">
                                        <button type="button" class="dots-btn" onclick="toggleMenu(event, 'menu-prod-<?php echo $p['product_id']; ?>')">
                                            <span class="dot"></span>
                                            <span class="dot"></span>
                                            <span class="dot"></span>
                                        </button>
                                        <div class="dropdown-menu" id="menu-prod-<?php echo $p['product_id']; ?>">
                                            <button type="button" class="dropdown-item" onclick='openEditProductModal(<?php echo json_encode($p, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>
                                                Edit Item
                                            </button>
                                            <form method="POST" onsubmit="return confirm('Remove <?php echo htmlspecialchars(addslashes($p['product_name'])); ?> from <?php echo htmlspecialchars(addslashes($outlet_name)); ?>?');">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="action" value="remove_from_outlet">
                                                <input type="hidden" name="product_id" value="<?php echo $p['product_id']; ?>">
                                                <button type="submit" class="dropdown-item delete">Remove from Outlet</button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <button type="button" class="fab-add" onclick="openModal('addProductModal')" title="Add Item to Outlet">+</button>

            <?php elseif ($active_tab === 'orders'): ?>
                <h1 class="page-title" style="margin-bottom: 22px;">Active Order Queue</h1>

                <div class="order-search">
                    <input type="search" id="orderSearch" class="search-input order-search-input"
                           placeholder="Search active order by token (e.g. 005)"
                           aria-label="Search active orders by order token"
                           aria-controls="orderQueueList"
                           autocomplete="off">
                    <p class="order-search-status" id="orderSearchStatus" role="status" aria-live="polite" hidden></p>
                </div>

                <div class="card-list" id="orderQueueList"
                     data-outlet-name="<?php echo htmlspecialchars($outlet_name, ENT_QUOTES, 'UTF-8'); ?>"
                     data-delivery-staff="<?php echo htmlspecialchars(json_encode($delivery_staff, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>">
                    <?php if (empty($orders)): ?>
                        <p class="queue-empty">No pending or ready orders for <?php echo htmlspecialchars($outlet_name); ?> right now.</p>
                    <?php else: ?>
                        <?php foreach ($orders as $ord): ?>
                            <?php
                            $is_delivery_order = $ord['fulfilment_method'] === 'Delivery';
                            $delivery_status   = $ord['delivery_status'] ?? null;
                            $can_assign        = $is_delivery_order
                                && $ord['order_status'] === 'Ready'
                                && in_array($delivery_status, ['Pending', 'Assigned'], true);
                            $can_cancel        = !($is_delivery_order
                                && in_array($delivery_status, ['Out_Of_Delivery', 'Delivered'], true));
                            ?>
                            <div class="item-card order-card" data-order-id="<?php echo $ord['order_id']; ?>"
                                 data-order-token="<?php echo htmlspecialchars($ord['order_token_label'], ENT_QUOTES, 'UTF-8'); ?>">
                                <div class="item-info">
                                    <h3>
                                        Order #<?php echo htmlspecialchars($ord['order_token_label'], ENT_QUOTES, 'UTF-8'); ?> &mdash; <?php echo htmlspecialchars($ord['customer_name']); ?>
                                        <span class="badge <?php echo $ord['order_status'] === 'Ready' ? 'badge-active' : 'badge-low'; ?>">
                                            <?php echo htmlspecialchars($ord['order_status'] === 'Pending' ? 'Pending prepare' : $ord['order_status']); ?>
                                        </span>
                                        <?php if ($is_delivery_order && $delivery_status): ?>
                                            <span class="badge <?php echo delivery_status_badge_class($delivery_status); ?>">
                                                Delivery: <?php echo htmlspecialchars(delivery_status_label($delivery_status)); ?>
                                            </span>
                                        <?php endif; ?>
                                    </h3>
                                    <p>
                                        Method: <strong><?php echo htmlspecialchars($ord['fulfilment_method']); ?></strong> &bull;
                                        Total: <strong>RM <?php echo number_format($ord['total_amount'], 2); ?></strong> &bull;
                                        Placed: <?php echo htmlspecialchars($ord['order_date']); ?>
                                    </p>
                                    <?php if ($is_delivery_order && !empty($ord['hostel_block'])): ?>
                                        <p class="order-delivery-line">
                                            Deliver to: <strong><?php echo htmlspecialchars($ord['hostel_block']); ?>, Room <?php echo htmlspecialchars($ord['room_number']); ?></strong>
                                            <?php if (!empty($ord['customer_phone'])): ?>
                                                &bull; Phone: <strong><?php echo htmlspecialchars($ord['customer_phone']); ?></strong>
                                            <?php endif; ?>
                                            &bull; Courier: <strong><?php echo !empty($ord['delivery_staff_name']) ? htmlspecialchars($ord['delivery_staff_name']) : 'Not assigned'; ?></strong>
                                        </p>
                                    <?php endif; ?>
                                    <?php if ($ord['fulfilment_method'] === 'Pickup' && !empty($ord['pickup_datetime'])): ?>
                                        <p class="order-delivery-line">
                                            Pickup: <strong><?php echo htmlspecialchars(storefront_pickup_label($ord['pickup_datetime'])); ?></strong>
                                        </p>
                                    <?php endif; ?>
                                    <ul class="order-items" id="order-items-<?php echo $ord['order_id']; ?>">
                                        <?php if (empty($ord['items'])): ?>
                                            <li class="order-items-empty">No item details available.</li>
                                        <?php else: ?>
                                            <?php foreach ($ord['items'] as $item): ?>
                                                <li>
                                                    <span class="order-item-name"><?php echo htmlspecialchars($item['product_name']); ?></span>
                                                    <span class="order-item-qty">&times;<?php echo $item['quantity']; ?></span>
                                                    <span class="order-item-price">RM <?php echo number_format($item['subtotal'], 2); ?></span>
                                                </li>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </ul>
                                </div>
                                <div class="card-actions">
                                    <button type="button" class="btn-outline order-toggle"
                                            data-order-id="<?php echo $ord['order_id']; ?>"
                                            data-item-count="<?php echo count($ord['items']); ?>"
                                            aria-expanded="true"
                                            aria-controls="order-items-<?php echo $ord['order_id']; ?>">
                                        Hide Items (<?php echo count($ord['items']); ?>)
                                    </button>
                                    <?php if ($ord['order_status'] === 'Pending'): ?>
                                        <form method="POST">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="update_order_status">
                                            <input type="hidden" name="order_id" value="<?php echo $ord['order_id']; ?>">
                                            <input type="hidden" name="order_status" value="Ready">
                                            <button type="submit" class="btn-quick">Mark Ready</button>
                                        </form>
                                    <?php elseif ($ord['order_status'] === 'Ready' && $can_assign): ?>
                                        <form method="POST" class="assign-form">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="assign_delivery">
                                            <input type="hidden" name="delivery_id" value="<?php echo intval($ord['delivery_id']); ?>">
                                            <select name="staff_delivery_id" class="assign-select" required>
                                                <option value="" disabled <?php echo empty($ord['delivery_staff_id']) ? 'selected' : ''; ?>>
                                                    <?php echo empty($delivery_staff) ? 'No delivery staff' : 'Choose courier'; ?>
                                                </option>
                                                <?php foreach ($delivery_staff as $ds): ?>
                                                    <option value="<?php echo intval($ds['user_id']); ?>"
                                                        <?php echo intval($ord['delivery_staff_id'] ?? 0) === intval($ds['user_id']) ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($ds['fullname']); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn-quick" <?php echo empty($delivery_staff) ? 'disabled' : ''; ?>>
                                                <?php echo !empty($ord['delivery_staff_id']) ? 'Reassign' : 'Assign Courier'; ?>
                                            </button>
                                        </form>
                                    <?php elseif ($ord['order_status'] === 'Ready' && !$is_delivery_order): ?>
                                        <form method="POST">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="update_order_status">
                                            <input type="hidden" name="order_id" value="<?php echo $ord['order_id']; ?>">
                                            <input type="hidden" name="order_status" value="Completed">
                                            <button type="submit" class="btn-quick">Complete Handover</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($can_cancel): ?>
                                        <form method="POST"
                                              onsubmit="return confirm('Cancel order #<?php echo htmlspecialchars($ord['order_token_label'], ENT_QUOTES, 'UTF-8'); ?> and restore its stock?');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="cancel_order">
                                            <input type="hidden" name="order_id" value="<?php echo intval($ord['order_id']); ?>">
                                            <button type="submit" class="btn-quick btn-cancel">Cancel Order</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <p class="queue-empty order-search-empty" id="orderSearchEmpty" role="status" aria-live="polite" hidden></p>

            <?php elseif ($active_tab === 'order_history'): ?>
                <h1 class="page-title" style="margin-bottom: 22px;">Order History</h1>

                <div class="card-list" id="orderHistoryList">
                    <?php if (empty($order_history)): ?>
                        <p class="queue-empty">No completed or cancelled orders for <?php echo htmlspecialchars($outlet_name); ?> yet.</p>
                    <?php else: ?>
                        <?php foreach ($order_history as $ord): ?>
                            <div class="item-card order-card" data-order-id="<?php echo intval($ord['order_id']); ?>">
                                <div class="item-info">
                                    <h3>
                                        Order #<?php echo htmlspecialchars($ord['order_token_label'], ENT_QUOTES, 'UTF-8'); ?> &mdash; <?php echo htmlspecialchars($ord['customer_name']); ?>
                                        <span class="badge <?php echo $ord['order_status'] === 'Completed' ? 'badge-active' : 'badge-inactive'; ?>">
                                            <?php echo htmlspecialchars($ord['order_status']); ?>
                                        </span>
                                        <?php if (!empty($ord['payment_status'])): ?>
                                            <span class="badge <?php echo $ord['payment_status'] === 'Success' ? 'badge-active' : ($ord['payment_status'] === 'Refunded' ? 'badge-inactive' : 'badge-low'); ?>">
                                                Payment: <?php echo htmlspecialchars($ord['payment_status']); ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($ord['fulfilment_method'] === 'Delivery' && !empty($ord['delivery_status'])): ?>
                                            <span class="badge <?php echo delivery_status_badge_class($ord['delivery_status']); ?>">
                                                Delivery: <?php echo htmlspecialchars(delivery_status_label($ord['delivery_status'])); ?>
                                            </span>
                                        <?php endif; ?>
                                    </h3>
                                    <p>
                                        Method: <strong><?php echo htmlspecialchars($ord['fulfilment_method']); ?></strong> &bull;
                                        Total: <strong>RM <?php echo number_format($ord['total_amount'], 2); ?></strong> &bull;
                                        Placed: <?php echo htmlspecialchars($ord['order_date']); ?>
                                    </p>
                                    <?php if ($ord['fulfilment_method'] === 'Delivery' && !empty($ord['hostel_block'])): ?>
                                        <p class="order-delivery-line">
                                            Deliver to: <strong><?php echo htmlspecialchars($ord['hostel_block']); ?>, Room <?php echo htmlspecialchars($ord['room_number']); ?></strong>
                                            <?php if (!empty($ord['delivery_staff_name'])): ?>
                                                &bull; Courier: <strong><?php echo htmlspecialchars($ord['delivery_staff_name']); ?></strong>
                                            <?php endif; ?>
                                            <?php if (!empty($ord['date_of_delivery'])): ?>
                                                &bull; Delivered: <?php echo htmlspecialchars($ord['date_of_delivery']); ?>
                                            <?php endif; ?>
                                        </p>
                                    <?php endif; ?>
                                    <?php if ($ord['fulfilment_method'] === 'Pickup' && !empty($ord['pickup_datetime'])): ?>
                                        <p class="order-delivery-line">
                                            Pickup: <strong><?php echo htmlspecialchars(storefront_pickup_label($ord['pickup_datetime'])); ?></strong>
                                        </p>
                                    <?php endif; ?>
                                    <ul class="order-items">
                                        <?php if (empty($ord['items'])): ?>
                                            <li class="order-items-empty">No item details available.</li>
                                        <?php else: ?>
                                            <?php foreach ($ord['items'] as $item): ?>
                                                <li>
                                                    <span class="order-item-name"><?php echo htmlspecialchars($item['product_name']); ?></span>
                                                    <span class="order-item-qty">&times;<?php echo intval($item['quantity']); ?></span>
                                                    <span class="order-item-price">RM <?php echo number_format($item['subtotal'], 2); ?></span>
                                                </li>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </ul>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

            <?php else: ?>
                <div class="header-row">
                    <h1 class="page-title">Inventory Audit Logs</h1>
                </div>

                <form method="GET" action="outlet_dashboard.php" class="log-filter-bar" id="logFilterForm">
                    <input type="hidden" name="tab" value="logs">
                    <label class="log-filter-field">
                        <span>Date from</span>
                        <input type="date" name="log_date_from" value="<?php echo htmlspecialchars($log_filters['date_from'], ENT_QUOTES, 'UTF-8'); ?>">
                    </label>
                    <label class="log-filter-field">
                        <span>Date to</span>
                        <input type="date" name="log_date_to" value="<?php echo htmlspecialchars($log_filters['date_to'], ENT_QUOTES, 'UTF-8'); ?>">
                    </label>
                    <label class="log-filter-field">
                        <span>Product</span>
                        <select name="log_product">
                            <option value="0">All products</option>
                            <?php foreach ($log_products as $lp): ?>
                                <option value="<?php echo intval($lp['product_id']); ?>" <?php echo $log_filters['product'] === (int) $lp['product_id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($lp['product_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="log-filter-field">
                        <span>Type</span>
                        <select name="log_type">
                            <option value="">All types</option>
                            <?php foreach (['Stock_In', 'Stock_Out', 'Adjustment'] as $log_type_option): ?>
                                <option value="<?php echo $log_type_option; ?>" <?php echo $log_filters['type'] === $log_type_option ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($log_type_option); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="log-filter-field">
                        <span>Staff</span>
                        <select name="log_staff">
                            <option value="0">All staff</option>
                            <?php foreach ($log_staff as $ls): ?>
                                <option value="<?php echo intval($ls['user_id']); ?>" <?php echo $log_filters['staff'] === (int) $ls['user_id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($ls['staff_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="log-filter-field log-filter-search">
                        <span>Search</span>
                        <input type="search" name="log_q" value="<?php echo htmlspecialchars($log_filters['q'], ENT_QUOTES, 'UTF-8'); ?>" placeholder="Product or remarks">
                    </label>
                    <label class="log-filter-field">
                        <span>Sort</span>
                        <select name="log_sort">
                            <option value="desc" <?php echo $log_filters['sort'] === 'desc' ? 'selected' : ''; ?>>Newest first</option>
                            <option value="asc" <?php echo $log_filters['sort'] === 'asc' ? 'selected' : ''; ?>>Oldest first</option>
                        </select>
                    </label>
                    <div class="log-filter-actions">
                        <button type="submit" class="log-filter-apply">Apply</button>
                        <a class="log-filter-clear" href="outlet_dashboard.php?tab=logs">Clear</a>
                    </div>
                </form>

                <?php if ($log_total > 0 || $log_has_filters): ?>
                    <p class="log-summary">
                        <?php if ($log_total > 0): ?>
                            Showing <?php echo (($log_filters['page'] - 1) * $log_per_page + 1); ?>–<?php echo min($log_filters['page'] * $log_per_page, $log_total); ?>
                            of <?php echo $log_total; ?> <?php echo $log_has_filters ? 'matching logs' : 'stock adjustments'; ?>.
                        <?php else: ?>
                            0 logs match these filters.
                        <?php endif; ?>
                    </p>
                <?php endif; ?>

                <?php if (empty($logs)): ?>
                    <div class="log-empty">
                        <p><?php echo $log_has_filters ? 'No stock adjustments match these filters.' : 'No stock adjustments recorded yet.'; ?></p>
                        <?php if ($log_has_filters): ?>
                            <a href="outlet_dashboard.php?tab=logs">Clear filters</a>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <table class="log-table">
                        <thead>
                            <tr>
                                <th>Date & Time</th>
                                <th>Product</th>
                                <th>Type</th>
                                <th>Change</th>
                                <th>Staff</th>
                                <th>Remarks</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($logs as $log): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($log['transaction_date']); ?></td>
                                    <td><strong><?php echo htmlspecialchars($log['product_name']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($log['transaction_type']); ?></td>
                                    <td style="font-weight:600; color: <?php echo $log['quantity_changed'] >= 0 ? '#065F46' : '#991B1B'; ?>;">
                                        <?php echo ($log['quantity_changed'] > 0 ? '+' : '') . $log['quantity_changed']; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($log['staff_name']); ?></td>
                                    <td><?php echo htmlspecialchars($log['remarks'] ?? '-'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>

                    <?php if ($log_pages > 1): ?>
                        <nav class="log-pagination" aria-label="Stock log pages">
                            <?php if ($log_filters['page'] > 1): ?>
                                <a class="log-page-btn" href="<?php echo htmlspecialchars($log_url($log_filters['page'] - 1), ENT_QUOTES, 'UTF-8'); ?>">&lsaquo; Prev</a>
                            <?php else: ?>
                                <span class="log-page-btn disabled">&lsaquo; Prev</span>
                            <?php endif; ?>
                            <span class="log-page-info">Page <?php echo $log_filters['page']; ?> of <?php echo $log_pages; ?></span>
                            <?php if ($log_filters['page'] < $log_pages): ?>
                                <a class="log-page-btn" href="<?php echo htmlspecialchars($log_url($log_filters['page'] + 1), ENT_QUOTES, 'UTF-8'); ?>">Next &rsaquo;</a>
                            <?php else: ?>
                                <span class="log-page-btn disabled">Next &rsaquo;</span>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
        </main>
    </div>

    <!-- MODAL 1: ADD ITEM TO OUTLET (CREATE NEW OR PICK FROM MASTER CATALOG) -->
    <div class="modal-overlay" id="addProductModal">
        <div class="modal-box">
            <div class="modal-header">
                <h2>Add Item to <?php echo htmlspecialchars($outlet_name); ?></h2>
                <button class="close-modal" onclick="closeModal('addProductModal')">&times;</button>
            </div>

            <?php if (!empty($unassigned_products)): ?>
                <div class="modal-tabs">
                    <button type="button" class="modal-tab-btn active" id="tabNewBtn" onclick="switchAddMode('new')">New Product</button>
                    <button type="button" class="modal-tab-btn" id="tabExistingBtn" onclick="switchAddMode('existing')">From Catalog (<?php echo count($unassigned_products); ?>)</button>
                </div>
            <?php endif; ?>

            <!-- Form A: Create New Master Product + Link to Outlet -->
            <form method="POST" id="newProductForm" enctype="multipart/form-data">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="add_product">
                <div class="form-group">
                    <label>Product Name *</label>
                    <input type="text" name="product_name" placeholder="e.g., Mineral Water 500ml" required>
                </div>
                <div class="form-group">
                    <label>Product Image</label>
                    <div class="dropzone" id="addProductDropzone" data-dropzone tabindex="0" role="button"
                         aria-label="Upload product image">
                        <input type="file" name="product_image" accept="image/jpeg,image/png,image/webp" hidden>
                        <div class="dropzone-preview">
                            <img alt="Product image preview">
                            <span class="dropzone-hint">Drag &amp; drop an image here, or click to browse</span>
                        </div>
                    </div>
                    <small class="form-hint">JPG, PNG or WEBP &middot; max 5 MB</small>
                </div>
                <div class="form-group">
                    <label>Category *</label>
                    <select name="category_id" required>
                        <?php if (empty($categories)): ?>
                            <option value="1">General</option>
                        <?php else: ?>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?php echo $cat['category_id']; ?>">
                                    <?php echo htmlspecialchars($cat['category_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </select>
                </div>
                <div style="display: flex; gap: 12px;">
                    <div class="form-group" style="flex:1;">
                        <label>Price (RM) *</label>
                        <input type="number" name="price" step="0.01" min="0" placeholder="1.50" required>
                    </div>
                    <div class="form-group" style="flex:1;">
                        <label>Initial Stock *</label>
                        <input type="number" name="stock_quantity" min="0" value="10" required>
                    </div>
                </div>
                <div style="display: flex; gap: 12px;">
                    <div class="form-group" style="flex:1;">
                        <label>Low-Stock Alert Level</label>
                        <input type="number" name="reorder_level" min="0" value="5">
                    </div>
                    <div class="form-group" style="flex:1;">
                        <label>Availability</label>
                        <select name="status">
                            <option value="Active">Available (Active)</option>
                            <option value="Inactive">Unavailable (Inactive)</option>
                        </select>
                    </div>
                </div>
                <button type="submit" class="btn-submit">Create & Add to Outlet</button>
            </form>

            <!-- Form B: Add One or More Master Catalog Products to Outlet -->
            <?php if (!empty($unassigned_products)): ?>
                <form method="POST" id="existingProductForm" style="display:none;" novalidate>
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="assign_catalog_products">

                    <div id="catalogBulkError" class="alert alert-error bulk-error" hidden role="alert"></div>

                    <div class="bulk-hint">
                        Pick products from the master catalog and set their branch stock settings.
                        Product names, prices and images stay managed by the admin.
                    </div>

                    <div class="catalog-bulk-rows" id="catalogBulkRows"></div>

                    <button type="button" class="bulk-add-link" id="addCatalogRowBtn">Add product +</button>

                    <div class="bulk-footer">
                        <small class="form-hint">
                            Untouched blank rows are skipped. Every completed row is added together, or none are.
                        </small>
                        <div class="bulk-actions">
                            <button type="button" class="bulk-cancel" onclick="closeModal('addProductModal')">Cancel</button>
                            <button type="submit" class="btn-submit">Add to Outlet Inventory</button>
                        </div>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($unassigned_products)): ?>
        <template id="catalogRowTemplate">
            <div class="catalog-bulk-row">
                <button type="button" class="bulk-delete" title="Remove this row" aria-label="Remove this row">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor"
                         stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M3 6h18"></path>
                        <path d="M8 6V4h8v2"></path>
                        <path d="M6 6l1 14h10l1-14"></path>
                        <path d="M10 10v6M14 10v6"></path>
                    </svg>
                </button>

                <div class="catalog-bulk-field catalog-bulk-product">
                    <span class="catalog-bulk-label">Select Master Catalog Product *</span>
                    <div class="combobox catalog-combobox">
                        <div class="combobox-field">
                            <input type="text" class="bulk-input combobox-input"
                                   placeholder="Search by product, group or category"
                                   autocomplete="off" role="combobox" aria-expanded="false"
                                   aria-autocomplete="list" aria-label="Select master catalog product">
                            <input type="hidden" name="product_id[]" class="catalog-product-value" value="">
                            <span class="combobox-chevron" aria-hidden="true">&#9662;</span>
                        </div>
                        <div class="combobox-panel" hidden>
                            <div class="combobox-options" role="listbox" aria-label="Catalog products"></div>
                        </div>
                    </div>
                    <small class="catalog-row-hint">Search by product, group or category.</small>
                </div>

                <div class="catalog-bulk-field catalog-bulk-stock">
                    <span class="catalog-bulk-label">Initial Stock *</span>
                    <input type="number" name="stock_quantity[]" class="bulk-input catalog-bulk-input"
                           min="0" step="1" value="10" aria-label="Initial stock">
                </div>

                <div class="catalog-bulk-field catalog-bulk-reorder">
                    <span class="catalog-bulk-label">Low-Stock Alert</span>
                    <input type="number" name="reorder_level[]" class="bulk-input catalog-bulk-input"
                           min="0" step="1" value="5" aria-label="Low-stock alert level">
                </div>

                <div class="catalog-bulk-field catalog-bulk-status">
                    <span class="catalog-bulk-label">Availability</span>
                    <select name="status[]" class="bulk-input catalog-bulk-input" aria-label="Availability">
                        <option value="Active">Available</option>
                        <option value="Inactive">Unavailable</option>
                    </select>
                </div>
            </div>
        </template>
    <?php endif; ?>

    <!-- MODAL 2: EDIT PRODUCT & OUTLET INVENTORY -->
    <div class="modal-overlay" id="editProductModal">
        <div class="modal-box">
            <div class="modal-header">
                <h2>Edit Inventory Item</h2>
                <button class="close-modal" onclick="closeModal('editProductModal')">&times;</button>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="edit_product">
                <input type="hidden" name="product_id" id="edit_product_id">
                <div class="form-hint" id="edit_grouped_notice" style="display:none; margin-bottom:14px;">
                    This is an admin-managed variant. Name, category, price and image are read-only here;
                    you can still change reorder level and branch availability.
                </div>
                <div class="form-group">
                    <label>Product Name *</label>
                    <input type="text" name="product_name" id="edit_product_name" required>
                </div>
                <div class="form-group">
                    <label>Product Image</label>
                    <div class="dropzone" id="editProductDropzone" data-dropzone tabindex="0" role="button"
                         aria-label="Replace product image">
                        <input type="file" name="product_image" accept="image/jpeg,image/png,image/webp" hidden>
                        <div class="dropzone-preview">
                            <img alt="Product image preview">
                            <span class="dropzone-hint">Drag &amp; drop a new image to replace the current one</span>
                        </div>
                    </div>
                    <small class="form-hint">JPG, PNG or WEBP &middot; max 5 MB &middot; leave empty to keep the current photo</small>
                </div>
                <div class="form-group">
                    <label>Category *</label>
                    <select name="category_id" id="edit_category_id" required>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?php echo $cat['category_id']; ?>">
                                <?php echo htmlspecialchars($cat['category_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="display: flex; gap: 12px;">
                    <div class="form-group" style="flex:1;">
                        <label>Price (RM) *</label>
                        <input type="number" name="price" id="edit_price" step="0.01" min="0" required>
                    </div>
                    <div class="form-group" style="flex:1;">
                        <label>Low-Stock Alert Level</label>
                        <input type="number" name="reorder_level" id="edit_reorder_level" min="0">
                    </div>
                </div>
                <div class="form-group">
                    <label>Branch Availability</label>
                    <select name="status" id="edit_status">
                        <option value="Active">Available (Active)</option>
                        <option value="Inactive">Unavailable (Inactive)</option>
                    </select>
                </div>
                <button type="submit" class="btn-submit">Save Changes</button>
            </form>
        </div>
    </div>

    <!-- MODAL 3: RESTOCK / ADJUST QUANTITY -->
    <div class="modal-overlay" id="stockModal">
        <div class="modal-box">
            <div class="modal-header">
                <h2>Restock / Adjust Stock</h2>
                <button class="close-modal" onclick="closeModal('stockModal')">&times;</button>
            </div>
            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="adjust_stock">
                <input type="hidden" name="product_id" id="stock_product_id">
                <p style="font-size: 14px; color: var(--text-muted); margin-bottom: 14px;">
                    Item: <strong id="stock_product_label" style="color: var(--text-dark);"></strong><br>
                    Current Branch Stock: <strong id="stock_current_qty" style="color: var(--primary-blue);"></strong> units
                </p>
                <div class="form-group">
                    <label>Transaction Type</label>
                    <select name="adj_type">
                        <option value="Stock_In">Restock Shipment (+ Add Units)</option>
                        <option value="Adjustment">Manual Adjustment (+/- Units)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Quantity Change (use negative e.g. -2 for damaged/expired)</label>
                    <input type="number" name="qty_change" value="10" required>
                </div>
                <div class="form-group">
                    <label>Remarks</label>
                    <input type="text" name="remarks" placeholder="e.g., Morning supplier restock">
                </div>
                <button type="submit" class="btn-submit">Update Stock</button>
            </form>
        </div>
    </div>

    <!-- MODAL 4: LOGOUT CONFIRMATION -->
    <div class="modal-overlay" id="logoutModal">
        <div class="modal-box logout-modal-box">
            <p>Confirm logout?</p>
            <div class="logout-actions">
                <button type="button" class="btn-cancel-link" onclick="closeModal('logoutModal')">Cancel</button>
                <a href="logout.php" class="btn-confirm-logout">Logout</a>
            </div>
        </div>
    </div>

    <script>
        window.CATALOG_PRODUCTS = <?php echo json_encode($catalog_products, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    </script>
    <script src="js/main.js"></script>
    <script src="js/upload.js"></script>
    <script src="js/dashboard.js"></script>
    <script src="js/outlet.js"></script>
</body>
</html>