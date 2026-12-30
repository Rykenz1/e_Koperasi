<?php
// customers.php — Admin-only customer directory with account status controls.
// Suspended/Banned customers are blocked from logging in (see login.php and
// the session guard in includes/db_connect.php).
require_once 'includes/db_connect.php';
require_once 'includes/csrf_helpers.php';
require_once 'includes/account_helpers.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'Admin') {
    header('Location: login.php');
    exit();
}

const CUSTOMERS_PER_PAGE = 30;
$customer_status_filters = [
    'all'       => 'All',
    'Active'    => 'Active',
    'Suspended' => 'Suspended',
    'Banned'    => 'Banned',
];

function customer_e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Build a customers.php URL from validated filter values. */
function customers_url(array $params): string
{
    global $customer_status_filters;

    $query = [];
    $q = trim((string) ($params['q'] ?? ''));
    if ($q !== '') {
        $query['q'] = function_exists('mb_substr') ? mb_substr($q, 0, 100) : substr($q, 0, 100);
    }
    $status = (string) ($params['status'] ?? 'all');
    if ($status !== 'all' && isset($customer_status_filters[$status])) {
        $query['status'] = $status;
    }
    $page = max(1, (int) ($params['page'] ?? 1));
    if ($page > 1) {
        $query['page'] = $page;
    }

    return 'customers.php' . ($query ? '?' . http_build_query($query) : '');
}

/** Bind a dynamic list of parameters to a prepared statement. */
function customers_bind_params(mysqli_stmt $stmt, string $types, array $params): void
{
    if ($types === '') {
        return;
    }
    $bind = [$types];
    foreach ($params as $index => $value) {
        $bind[] = &$params[$index];
    }
    call_user_func_array([$stmt, 'bind_param'], $bind);
}

/** Trim, collapse whitespace and cap the admin-supplied status reason. */
function customers_clean_reason(string $raw): string
{
    $reason = trim($raw);
    $collapsed = preg_replace('/\s+/u', ' ', $reason);
    if ($collapsed !== null) {
        $reason = $collapsed;
    }
    $reason = trim($reason);

    return function_exists('mb_substr') ? mb_substr($reason, 0, 255) : substr($reason, 0, 255);
}

function customers_badge_class(string $status): string
{
    if ($status === ACCOUNT_STATUS_ACTIVE) {
        return 'badge-active';
    }
    if ($status === ACCOUNT_STATUS_SUSPENDED) {
        return 'badge-suspended';
    }

    return 'badge-banned';
}

/** Trim and cap the search query used by GET filters and PRG return values. */
function customers_clean_filter_q($raw): string
{
    $q = trim((string) $raw);

    return function_exists('mb_substr') ? mb_substr($q, 0, 100) : substr($q, 0, 100);
}

// ---------------------------------------------------------------------------
// POST: change a customer's account status, then redirect back (PRG).
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $return_q = customers_clean_filter_q($_POST['return_q'] ?? '');
    $return_status = (string) ($_POST['return_status'] ?? 'all');
    if (!isset($customer_status_filters[$return_status])) {
        $return_status = 'all';
    }
    $return_page = max(1, (int) ($_POST['return_page'] ?? 1));
    $return_params = ['q' => $return_q, 'status' => $return_status, 'page' => $return_page];

    $action = (string) ($_POST['action'] ?? '');
    $customer_id = max(0, (int) ($_POST['user_id'] ?? 0));
    $reason = customers_clean_reason((string) ($_POST['reason'] ?? ''));

    $flash = null;

    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        $flash = ['error', 'Invalid or expired request. Please try again.'];
    } elseif (!in_array($action, ['suspend', 'ban', 'reactivate'], true)) {
        $flash = ['error', 'Unknown action.'];
    } elseif ($customer_id <= 0) {
        $flash = ['error', 'Customer not found.'];
    } else {
        // The target must be an existing Customer account.
        $lookup = $conn->prepare("SELECT user_id, username FROM user WHERE user_id = ? AND role = 'Customer' LIMIT 1");
        $lookup->bind_param('i', $customer_id);
        $lookup->execute();
        $target = $lookup->get_result()->fetch_assoc();
        $lookup->close();

        if (!$target) {
            $flash = ['error', 'Customer not found.'];
        } elseif ($action === 'reactivate') {
            $update = $conn->prepare(
                "UPDATE user
                 SET account_status = 'Active', status_reason = NULL, status_updated_at = NOW()
                 WHERE user_id = ? AND role = 'Customer'"
            );
            $update->bind_param('i', $customer_id);
            $ok = $update->execute();
            $update->close();

            $flash = $ok
                ? ['success', 'Customer "' . $target['username'] . '" has been reactivated.']
                : ['error', 'Could not update this customer. Please try again.'];
        } elseif ($reason === '') {
            $flash = ['error', 'Please enter a reason before suspending or banning a customer.'];
        } else {
            $new_status = account_status_for_action($action);
            $update = $conn->prepare(
                "UPDATE user
                 SET account_status = ?, status_reason = ?, status_updated_at = NOW()
                 WHERE user_id = ? AND role = 'Customer'"
            );
            $update->bind_param('ssi', $new_status, $reason, $customer_id);
            $ok = $update->execute();
            $update->close();

            if (!$ok) {
                $flash = ['error', 'Could not update this customer. Please try again.'];
            } elseif ($action === 'ban') {
                $flash = ['success', 'Customer "' . $target['username'] . '" has been banned.'];
            } else {
                $flash = ['success', 'Customer "' . $target['username'] . '" has been suspended.'];
            }
        }
    }

    $_SESSION['customers_flash'] = $flash;
    $conn->close();
    header('Location: ' . customers_url($return_params));
    exit();
}

// ---------------------------------------------------------------------------
// GET: filters, search, and pagination.
// ---------------------------------------------------------------------------
$flash = null;
if (!empty($_SESSION['customers_flash']) && is_array($_SESSION['customers_flash'])) {
    $flash = $_SESSION['customers_flash'];
    unset($_SESSION['customers_flash']);
}

$filter_q = customers_clean_filter_q($_GET['q'] ?? '');
$filter_status = (string) ($_GET['status'] ?? 'all');
if (!isset($customer_status_filters[$filter_status])) {
    $filter_status = 'all';
}
$page = max(1, (int) ($_GET['page'] ?? 1));

$where = ["role = 'Customer'"];
$params = [];
$types = '';

if ($filter_status !== 'all') {
    $where[] = 'account_status = ?';
    $params[] = $filter_status;
    $types .= 's';
}
if ($filter_q !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filter_q) . '%';
    $where[] = '(LOWER(username) LIKE LOWER(?) OR LOWER(fullname) LIKE LOWER(?) OR LOWER(email) LIKE LOWER(?))';
    array_push($params, $like, $like, $like);
    $types .= 'sss';
}
$where_sql = implode(' AND ', $where);

// Total matching rows for pagination.
$total_customers = 0;
$count_stmt = $conn->prepare("SELECT COUNT(*) AS total FROM user WHERE $where_sql");
customers_bind_params($count_stmt, $types, $params);
$count_stmt->execute();
$count_row = $count_stmt->get_result()->fetch_assoc();
$count_stmt->close();
$total_customers = (int) ($count_row['total'] ?? 0);

$total_pages = max(1, (int) ceil($total_customers / CUSTOMERS_PER_PAGE));
$page = min($page, $total_pages);
$offset = ($page - 1) * CUSTOMERS_PER_PAGE;

$customers = [];
$list_params = $params;
$list_types = $types . 'ii';
array_push($list_params, CUSTOMERS_PER_PAGE, $offset);
$list_sql = "SELECT user_id, username, fullname, email, email_verified_at, account_status, status_reason, status_updated_at
             FROM user
             WHERE $where_sql
             ORDER BY user_id DESC
             LIMIT ? OFFSET ?";
$list_stmt = $conn->prepare($list_sql);
customers_bind_params($list_stmt, $list_types, $list_params);
$list_stmt->execute();
$list_result = $list_stmt->get_result();
while ($row = $list_result->fetch_assoc()) {
    $customers[] = $row;
}
$list_stmt->close();

$has_filters = ($filter_q !== '' || $filter_status !== 'all');
$shown_from = $total_customers > 0 ? $offset + 1 : 0;
$shown_to = $offset + count($customers);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customers - e-Koperasi</title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/dashboard.css">
    <link rel="stylesheet" href="css/inventory.css">
    <link rel="stylesheet" href="css/customers.css">
</head>
<body>

    <header class="topbar">
        <div class="topbar-left">
            <button class="toggle-btn" id="sidebarToggle" title="Toggle Sidebar">&#9776;</button>
            <span class="brand-title">e-Koperasi Superadmin</span>
        </div>
        <div class="topbar-right">
            <span>Welcome, <?php echo customer_e($_SESSION['fullname'] ?? $_SESSION['username'] ?? ''); ?></span>
            <a href="profile.php" class="logout-btn">Profile</a>
            <button type="button" class="logout-btn" onclick="openModal('logoutModal')">Logout</button>
        </div>
    </header>

    <div class="layout-wrapper">
        <aside class="sidebar" id="sidebar">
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
            <a href="customers.php" class="nav-item active">
                <span class="nav-icon">&#128100;</span>
                <span class="nav-text">Customers</span>
            </a>
            <a href="reports.php" class="nav-item">
                <span class="nav-icon">&#128202;</span>
                <span class="nav-text">Reports</span>
            </a>
        </aside>

        <main class="main-content">
            <div class="customer-heading">
                <h1 class="page-title">Customers</h1>
                <p class="customer-subtitle">View customer accounts and manage who can sign in.</p>
            </div>

            <?php if ($flash !== null): ?>
                <div class="alert alert-<?php echo $flash[0] === 'success' ? 'success' : 'error'; ?>">
                    <?php echo customer_e($flash[1]); ?>
                </div>
            <?php endif; ?>

            <form method="GET" action="customers.php" class="log-filter-bar">
                <?php if ($filter_status !== 'all'): ?>
                    <input type="hidden" name="status" value="<?php echo customer_e($filter_status); ?>">
                <?php endif; ?>
                <label class="log-filter-field log-filter-search">
                    <span>Search</span>
                    <input type="search" name="q" maxlength="100"
                           value="<?php echo customer_e($filter_q); ?>"
                           placeholder="Username, name or email">
                </label>
                <div class="log-filter-actions">
                    <button type="submit" class="log-filter-apply">Search</button>
                    <?php if ($filter_q !== ''): ?>
                        <a class="log-filter-clear" href="<?php echo customer_e(customers_url(['status' => $filter_status])); ?>">Clear</a>
                    <?php endif; ?>
                </div>
            </form>

            <div class="filter-chips">
                <?php foreach ($customer_status_filters as $chip_key => $chip_label): ?>
                    <a class="filter-chip <?php echo $filter_status === $chip_key ? 'active' : ''; ?>"
                       href="<?php echo customer_e(customers_url(['q' => $filter_q, 'status' => $chip_key])); ?>">
                        <?php echo customer_e($chip_label); ?>
                    </a>
                <?php endforeach; ?>
            </div>

            <?php if (empty($customers)): ?>
                <div class="log-empty">
                    <p>No customers found.</p>
                    <?php if ($has_filters): ?>
                        <a href="customers.php">Clear filters</a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <p class="log-summary">
                    Showing <?php echo $shown_from; ?>&ndash;<?php echo $shown_to; ?> of <?php echo $total_customers; ?> customer<?php echo $total_customers === 1 ? '' : 's'; ?>
                </p>

                <div class="customer-table-wrap">
                    <table class="log-table customer-table">
                        <thead>
                            <tr>
                                <th>Username</th>
                                <th>Full name</th>
                                <th>Email</th>
                                <th>Verified</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($customers as $customer):
                                $customer_status = (string) $customer['account_status'];
                                $customer_reason = trim((string) ($customer['status_reason'] ?? ''));
                                $is_verified = !empty($customer['email_verified_at']);
                                ?>
                                <tr>
                                    <td><?php echo customer_e($customer['username']); ?></td>
                                    <td><?php echo customer_e($customer['fullname']); ?></td>
                                    <td class="customer-email"><?php echo customer_e($customer['email']); ?></td>
                                    <td>
                                        <span class="badge <?php echo $is_verified ? 'badge-active' : 'badge-muted'; ?>">
                                            <?php echo $is_verified ? 'Verified' : 'Unverified'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="badge <?php echo customers_badge_class($customer_status); ?>">
                                            <?php echo customer_e($customer_status); ?>
                                        </span>
                                        <?php if ($customer_status !== ACCOUNT_STATUS_ACTIVE && $customer_reason !== ''): ?>
                                            <div class="customer-reason">Reason: <?php echo customer_e($customer_reason); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="customer-actions">
                                            <?php if ($customer_status !== ACCOUNT_STATUS_SUSPENDED): ?>
                                                <button type="button"
                                                        class="cust-btn cust-btn-warn js-customer-status"
                                                        data-action="suspend"
                                                        data-user-id="<?php echo (int) $customer['user_id']; ?>"
                                                        data-username="<?php echo customer_e($customer['username']); ?>">
                                                    Suspend
                                                </button>
                                            <?php endif; ?>
                                            <?php if ($customer_status !== ACCOUNT_STATUS_BANNED): ?>
                                                <button type="button"
                                                        class="cust-btn cust-btn-danger js-customer-status"
                                                        data-action="ban"
                                                        data-user-id="<?php echo (int) $customer['user_id']; ?>"
                                                        data-username="<?php echo customer_e($customer['username']); ?>">
                                                    Ban
                                                </button>
                                            <?php endif; ?>
                                            <?php if ($customer_status !== ACCOUNT_STATUS_ACTIVE): ?>
                                                <form method="POST" action="customers.php"
                                                      onsubmit="return confirm('Reactivate this customer? They will be able to sign in again.');">
                                                    <?php echo csrf_field(); ?>
                                                    <input type="hidden" name="action" value="reactivate">
                                                    <input type="hidden" name="user_id" value="<?php echo (int) $customer['user_id']; ?>">
                                                    <input type="hidden" name="return_q" value="<?php echo customer_e($filter_q); ?>">
                                                    <input type="hidden" name="return_status" value="<?php echo customer_e($filter_status); ?>">
                                                    <input type="hidden" name="return_page" value="<?php echo $page; ?>">
                                                    <button type="submit" class="cust-btn cust-btn-reactivate">Reactivate</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($total_pages > 1): ?>
                    <nav class="log-pagination" aria-label="Customer pages">
                        <?php if ($page > 1): ?>
                            <a class="log-page-btn" href="<?php echo customer_e(customers_url(['q' => $filter_q, 'status' => $filter_status, 'page' => $page - 1])); ?>">&lsaquo; Prev</a>
                        <?php else: ?>
                            <span class="log-page-btn disabled">&lsaquo; Prev</span>
                        <?php endif; ?>
                        <span class="log-page-info">Page <?php echo $page; ?> of <?php echo $total_pages; ?></span>
                        <?php if ($page < $total_pages): ?>
                            <a class="log-page-btn" href="<?php echo customer_e(customers_url(['q' => $filter_q, 'status' => $filter_status, 'page' => $page + 1])); ?>">Next &rsaquo;</a>
                        <?php else: ?>
                            <span class="log-page-btn disabled">Next &rsaquo;</span>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </main>
    </div>

    <!-- MODAL: SUSPEND / BAN CUSTOMER -->
    <div class="modal-overlay" id="customerStatusModal">
        <div class="modal-box">
            <div class="modal-header">
                <h2 id="customerStatusTitle">Suspend Customer</h2>
                <button type="button" class="close-modal" onclick="closeModal('customerStatusModal')">&times;</button>
            </div>
            <form method="POST" action="customers.php" id="customerStatusForm">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" id="customerStatusAction" value="suspend">
                <input type="hidden" name="user_id" id="customerStatusUserId" value="">
                <input type="hidden" name="return_q" value="<?php echo customer_e($filter_q); ?>">
                <input type="hidden" name="return_status" value="<?php echo customer_e($filter_status); ?>">
                <input type="hidden" name="return_page" value="<?php echo $page; ?>">

                <p class="customer-modal-target">Customer: <strong id="customerStatusName"></strong></p>
                <div class="form-group">
                    <label for="customerStatusReason">Reason *</label>
                    <input type="text" id="customerStatusReason" name="reason" maxlength="255" required
                           placeholder="Shown to the customer when they try to log in">
                </div>
                <p class="customer-modal-hint" id="customerStatusHint"></p>
                <button type="submit" class="btn-submit" id="customerStatusSubmit">Suspend Customer</button>
            </form>
        </div>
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
    <script src="js/dashboard.js"></script>
    <script src="js/customers.js"></script>
</body>
</html>
