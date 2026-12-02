<?php
session_start();
if (empty($_SESSION['admin_logged_in'])) {
    header('Location: alogin.php');
    exit;
}
require_once __DIR__ . '/Configure.php';
date_default_timezone_set('Asia/Kolkata');
if ($conn instanceof mysqli) $conn->query("SET time_zone = '+05:30'");

if (empty($_SESSION['admin_orders_csrf'])) {
    $_SESSION['admin_orders_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string)$_SESSION['admin_orders_csrf'];
$flash = (string)($_SESSION['admin_orders_flash'] ?? '');
$flashType = (string)($_SESSION['admin_orders_flash_type'] ?? 'success');
unset($_SESSION['admin_orders_flash'], $_SESSION['admin_orders_flash_type']);

function ordersEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function ordersFlash(string $message, string $type = 'success'): void
{
    $_SESSION['admin_orders_flash'] = $message;
    $_SESSION['admin_orders_flash_type'] = $type;
    header('Location: manage_orders.php');
    exit;
}

$hasRefundColumns = false;
$columnResult = $conn->query("SHOW COLUMNS FROM orders LIKE 'refund_amount'");
if ($columnResult && $columnResult->num_rows > 0) $hasRefundColumns = true;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf, $token)) ordersFlash('Your session expired. Reload the page and try again.', 'error');

    $action = (string)($_POST['action'] ?? '');
    $orderId = (int)($_POST['order_id'] ?? 0);
    if ($orderId < 1) ordersFlash('Choose a valid order.', 'error');

    if ($action === 'update_status') {
        $allowedStatuses = ['Ordered', 'Pending', 'In Progress', 'On the Way', 'Delivered', 'Cancelled'];
        $newStatus = trim((string)($_POST['status'] ?? ''));
        if (!in_array($newStatus, $allowedStatuses, true)) ordersFlash('Choose a valid order status.', 'error');

        if ($newStatus === 'Cancelled') {
            try {
                $conn->begin_transaction();
                $read = $conn->prepare(
                    "SELECT food_item_id, quantity, total_price, payment_method, status
                     FROM orders WHERE id = ? FOR UPDATE"
                );
                if (!$read) throw new RuntimeException('Could not check this order.');
                $read->bind_param('i', $orderId);
                $read->execute();
                $orderToCancel = $read->get_result()->fetch_assoc();
                $read->close();
                if (!$orderToCancel) throw new RuntimeException('Order not found.');
                $currentStatus = strtolower(trim((string)$orderToCancel['status']));
                if (in_array($currentStatus, ['cancelled','delivered','delivered successfully','completed','complete'], true)) {
                    throw new RuntimeException('Canceled or delivered orders cannot be canceled again.');
                }
                $paidOnline = in_array(strtolower(trim((string)$orderToCancel['payment_method'])), ['card payment','upi payment'], true);
                if ($paidOnline && !$hasRefundColumns) {
                    throw new RuntimeException('Apply the profile database update before canceling a paid order.');
                }
                $refundAmount = $paidOnline ? round((float)$orderToCancel['total_price'] * 0.85, 2) : 0.0;
                $refundStatus = $paidOnline ? 'Pending' : 'Not applicable';
                if ($hasRefundColumns) {
                    $cancel = $conn->prepare("UPDATE orders SET status = 'Cancelled', refund_amount = ?, refund_status = ? WHERE id = ?");
                    if (!$cancel) throw new RuntimeException('Could not save the cancellation.');
                    $cancel->bind_param('dsi', $refundAmount, $refundStatus, $orderId);
                } else {
                    $cancel = $conn->prepare("UPDATE orders SET status = 'Cancelled' WHERE id = ?");
                    if (!$cancel) throw new RuntimeException('Could not save the cancellation.');
                    $cancel->bind_param('i', $orderId);
                }
                if (!$cancel->execute()) throw new RuntimeException('Could not save the cancellation.');
                $cancel->close();
                $stock = $conn->prepare('UPDATE food_items SET quantity = quantity + ?, order_count = GREATEST(COALESCE(order_count, 0) - ?, 0), is_available = 1 WHERE id = ?');
                if (!$stock) throw new RuntimeException('Could not return the canceled items to stock.');
                $qty = (int)$orderToCancel['quantity'];
                $foodId = (int)$orderToCancel['food_item_id'];
                $stock->bind_param('iii', $qty, $qty, $foodId);
                if (!$stock->execute()) throw new RuntimeException('Could not return the canceled items to stock.');
                $stock->close();
                $conn->commit();
                ordersFlash($paidOnline
                    ? 'Order canceled. ₹' . number_format($refundAmount, 2) . ' refund recorded as pending (85%; 15% retained).'
                    : 'Order canceled. No refund is due for cash on delivery.');
            } catch (Throwable $e) {
                $conn->rollback();
                ordersFlash($e->getMessage(), 'error');
            }
        }

        $stmt = $conn->prepare(
            "UPDATE orders SET status = ?
             WHERE id = ? AND LOWER(TRIM(status)) <> 'cancelled'"
        );
        if (!$stmt) ordersFlash('Could not prepare the order update.', 'error');
        $stmt->bind_param('si', $newStatus, $orderId);
        $ok = $stmt->execute();
        $changed = $stmt->affected_rows;
        $stmt->close();
        if (!$ok) ordersFlash('The order status could not be updated.', 'error');
        if ($changed < 1) {
            $check = $conn->prepare('SELECT status FROM orders WHERE id = ? LIMIT 1');
            if ($check) {
                $check->bind_param('i', $orderId);
                $check->execute();
                $existingStatus = $check->get_result()->fetch_assoc()['status'] ?? '';
                $check->close();
                if (strtolower(trim((string)$existingStatus)) === strtolower($newStatus)) {
                    ordersFlash('This order already has that status.');
                }
            }
            ordersFlash('This order is canceled or could not be found.', 'error');
        }
        ordersFlash('Order status updated. The customer profile will show the new status.');
    }

    if ($action === 'update_refund') {
        if (!$hasRefundColumns) {
            ordersFlash('Refund tracking columns are missing. Apply the profile database update first.', 'error');
        }
        $refundStatus = trim((string)($_POST['refund_status'] ?? ''));
        if (!in_array($refundStatus, ['Pending', 'Refunded', 'Failed'], true)) {
            ordersFlash('Choose a valid refund status.', 'error');
        }
        $stmt = $conn->prepare(
            "UPDATE orders SET refund_status = ?
             WHERE id = ? AND refund_amount > 0 AND LOWER(TRIM(status)) = 'cancelled'"
        );
        if (!$stmt) ordersFlash('Could not prepare the refund update.', 'error');
        $stmt->bind_param('si', $refundStatus, $orderId);
        $ok = $stmt->execute();
        $changed = $stmt->affected_rows;
        $stmt->close();
        if (!$ok) ordersFlash('The refund status could not be updated.', 'error');
        if ($changed < 1) {
            $check = $conn->prepare("SELECT refund_status FROM orders WHERE id = ? AND refund_amount > 0 AND LOWER(TRIM(status)) = 'cancelled' LIMIT 1");
            if ($check) {
                $check->bind_param('i', $orderId);
                $check->execute();
                $existingRefundStatus = $check->get_result()->fetch_assoc()['refund_status'] ?? '';
                $check->close();
                if (strtolower(trim((string)$existingRefundStatus)) === strtolower($refundStatus)) {
                    ordersFlash('This refund already has that status.');
                }
            }
            ordersFlash('No refund request was found for this order.', 'error');
        }
        ordersFlash('Refund status saved. Update it to Refunded after completing the payment provider transfer.');
    }

    ordersFlash('Unknown order action.', 'error');
}

$refundSelect = $hasRefundColumns
    ? 'o.refund_amount, o.refund_status'
    : "0 AS refund_amount, 'Not tracked' AS refund_status";
$orders = [];
$pageError = '';
try {
    $summaryResult = $conn->query(
        "SELECT COUNT(*) AS total_orders,
                SUM(DATE(order_date) = CURDATE()) AS today_orders,
                SUM(LOWER(TRIM(status)) IN ('ordered','pending','in progress','preparing','on the way','out for delivery')) AS active_orders,
                SUM(LOWER(TRIM(status)) = 'cancelled') AS canceled_orders" .
                ($hasRefundColumns ? ", SUM(refund_status = 'Pending' AND refund_amount > 0) AS pending_refunds" : ", 0 AS pending_refunds") .
        " FROM orders"
    );
    if (!$summaryResult) throw new RuntimeException('Could not load order totals.');
    $summary = $summaryResult->fetch_assoc() ?: [];

    $query = "SELECT o.id, o.user_id, o.food_item_id, o.quantity, o.total_price, o.status,
                     o.payment_method, o.order_date, o.transaction_id,
                     {$refundSelect}, f.food_name,
                     COALESCE(NULLIF(u.username,''), 'Customer') AS customer_name,
                     COALESCE(u.phone,'') AS customer_phone
              FROM orders o
              LEFT JOIN food_items f ON f.id = o.food_item_id
              LEFT JOIN users u ON u.id = o.user_id
              ORDER BY o.order_date DESC, o.id DESC";
    $result = $conn->query($query);
    if (!$result) throw new RuntimeException('Could not load the order list.');
    $orders = $result->fetch_all(MYSQLI_ASSOC);
} catch (Throwable $e) {
    $pageError = $e->getMessage();
    $summary = $summary ?? ['total_orders'=>0,'today_orders'=>0,'active_orders'=>0,'canceled_orders'=>0,'pending_refunds'=>0];
}

$adminPageHeading = 'Manage Orders';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Manage Orders | DineSphere Admin</title>
<style>
:root{--bg:#12100e;--surface:#1b1714;--surface2:#25201c;--text:#f5f2ed;--muted:#c2b8ae;--accent:#f59e0b;--bright:#fbbf24;--border:rgba(255,255,255,.1);--green:#74dfa2;--red:#ff8585;--shadow:0 18px 50px rgba(0,0,0,.24)}
*{box-sizing:border-box}body{margin:0;min-height:100vh;background:radial-gradient(ellipse at 82% 0%,rgba(245,158,11,.12),transparent 35%),var(--bg);color:var(--text);font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}.page{width:min(1500px,calc(100% - 44px));margin:38px auto 60px}.heading{display:flex;justify-content:space-between;align-items:flex-end;gap:16px;margin-bottom:22px}.eyebrow{color:var(--bright);font-size:12px;font-weight:850;letter-spacing:2px;text-transform:uppercase}.heading h1{margin:7px 0;font-size:clamp(31px,4vw,43px);letter-spacing:-1.2px}.heading p{margin:0;color:var(--muted)}.heading h1 span{color:var(--bright)}.summary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:13px;margin-bottom:18px}.summary-card{padding:17px 19px;border:1px solid var(--border);border-radius:16px;background:linear-gradient(145deg,#27221d,#1b1815);box-shadow:0 10px 27px rgba(0,0,0,.15)}.summary-label{color:var(--muted);font-size:12px}.summary-value{display:block;margin-top:5px;font-size:27px;font-weight:850}.summary-card.accent .summary-value{color:var(--bright)}.alert{margin:0 0 16px;padding:12px 14px;border:1px solid rgba(255,133,133,.25);border-radius:12px;background:rgba(255,133,133,.08);color:#ffaaaa;font-size:13px}.alert.success{border-color:rgba(116,223,162,.24);background:rgba(116,223,162,.07);color:var(--green)}.toolbar{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:13px;flex-wrap:wrap}.filters{display:flex;gap:9px;flex:1;flex-wrap:wrap}.control{min-height:42px;padding:10px 12px;border:1px solid var(--border);border-radius:11px;background:#211d19;color:var(--text);font:inherit;outline:none}.control:focus{border-color:rgba(255,186,27,.55);box-shadow:0 0 0 3px rgba(255,186,27,.09)}.search{width:min(100%,330px)}.count{color:var(--muted);font-size:12px;white-space:nowrap}.panel{padding:17px;border:1px solid var(--border);border-radius:18px;background:linear-gradient(150deg,rgba(35,30,26,.96),rgba(24,21,19,.98));box-shadow:var(--shadow)}.table-wrap{overflow:auto;border-radius:12px}.orders{width:100%;min-width:1240px;border-collapse:collapse}.orders th{padding:11px 10px;border-bottom:1px solid var(--border);color:var(--muted);font-size:10px;letter-spacing:.8px;text-align:left;text-transform:uppercase;white-space:nowrap}.orders td{padding:12px 10px;border-bottom:1px solid rgba(255,255,255,.055);vertical-align:top;font-size:12px}.orders tr:last-child td{border-bottom:0}.orders tbody tr:hover{background:rgba(255,186,27,.025)}.order-id{color:var(--bright);font-weight:850}.cell-main{font-size:12px;font-weight:750}.muted{display:block;margin-top:3px;color:var(--muted);font-size:10px}.amount{color:var(--bright);font-weight:850;white-space:nowrap}.status-pill{display:inline-flex;padding:4px 8px;border:1px solid var(--border);border-radius:99px;color:#ded6cb;background:rgba(255,255,255,.025);font-size:10px;font-weight:800;text-transform:capitalize;white-space:nowrap}.status-pill.active{border-color:rgba(255,186,27,.23);background:rgba(255,186,27,.07);color:var(--bright)}.status-pill.delivered{border-color:rgba(116,223,162,.22);background:rgba(116,223,162,.07);color:var(--green)}.status-pill.canceled{border-color:rgba(255,133,133,.22);background:rgba(255,133,133,.07);color:var(--red)}.status-form,.refund-form{display:grid;gap:6px;min-width:145px}.status-form select,.refund-form select{width:100%;padding:8px 9px;border:1px solid var(--border);border-radius:9px;background:#211d19;color:var(--text);font:inherit;font-size:11px}.status-form select:focus,.refund-form select:focus{outline:1px solid var(--bright)}.button{display:inline-flex;align-items:center;justify-content:center;min-height:32px;padding:7px 10px;border:1px solid rgba(255,186,27,.24);border-radius:9px;background:rgba(255,186,27,.09);color:var(--bright);font:inherit;font-size:11px;font-weight:800;cursor:pointer;transition:.18s}.button:hover{background:rgba(255,186,27,.17);transform:translateY(-1px)}.button:disabled{opacity:.45;cursor:not-allowed;transform:none}.refund-box{display:grid;gap:7px;min-width:150px;padding:9px;border:1px solid rgba(116,223,162,.2);border-radius:10px;background:rgba(116,223,162,.045)}.refund-box b{color:var(--green);font-size:12px}.refund-box small{color:var(--muted);font-size:10px}.refund-none{color:var(--muted);font-size:11px}.empty{padding:36px 20px;text-align:center;color:var(--muted);border:1px dashed var(--border);border-radius:14px}.empty strong{display:block;margin-bottom:4px;color:var(--text);font-size:16px}.footer-note{margin-top:13px;color:var(--muted);font-size:11px;line-height:1.55}.pagination-note{padding:12px;color:var(--muted);font-size:11px;text-align:right}@media(max-width:760px){.page{width:calc(100% - 24px);margin:26px auto 42px}.summary{grid-template-columns:repeat(2,minmax(0,1fr))}.heading{align-items:flex-start;flex-direction:column}.search{width:100%}.filters{width:100%}.control{flex:1}.toolbar{align-items:stretch}.count{text-align:right}}@media(max-width:420px){.summary{gap:8px}.summary-card{padding:13px}.summary-value{font-size:23px}}
.side-link[href="Manage_Orders.php"]{background:var(--accent-soft);color:var(--accent-bright);padding-left:18px}
</style>
</head>
<body>
<?php include __DIR__ . '/sidenav.php'; ?>
<main class="page">
    <header class="heading"><div><div class="eyebrow">Restaurant operations</div><h1>Manage <span>orders</span></h1><p>Review each order, move it through service, and track refund requests.</p></div></header>

    <?php if ($flash !== ''): ?><div class="alert <?= $flashType === 'success' ? 'success' : '' ?>" role="status"><?= ordersEscape($flash) ?></div><?php endif; ?>
    <?php if ($pageError !== ''): ?><div class="alert"><?= ordersEscape($pageError) ?></div><?php endif; ?>
    <?php if (!$hasRefundColumns): ?><div class="alert">Refund columns are not set up yet. Run the profile database update before using refund tracking.</div><?php endif; ?>

    <section class="summary" aria-label="Order summary">
        <article class="summary-card accent"><span class="summary-label">All order lines</span><strong class="summary-value"><?= number_format((int)$summary['total_orders']) ?></strong></article>
        <article class="summary-card"><span class="summary-label">Placed today</span><strong class="summary-value"><?= number_format((int)$summary['today_orders']) ?></strong></article>
        <article class="summary-card"><span class="summary-label">In service</span><strong class="summary-value"><?= number_format((int)$summary['active_orders']) ?></strong></article>
        <article class="summary-card"><span class="summary-label">Refunds pending</span><strong class="summary-value"><?= number_format((int)$summary['pending_refunds']) ?></strong></article>
    </section>

    <div class="toolbar">
        <div class="filters"><input class="control search" id="orderSearch" type="search" placeholder="Search order, customer, or food…" aria-label="Search orders"><select class="control" id="statusFilter" aria-label="Filter by status"><option value="all">All statuses</option><option value="active">Active</option><option value="ordered">Ordered</option><option value="pending">Pending</option><option value="in progress">In progress</option><option value="on the way">On the way</option><option value="delivered">Delivered</option><option value="cancelled">Cancelled</option></select><select class="control" id="paymentFilter" aria-label="Filter by payment"><option value="all">All payments</option><option value="card payment">Card</option><option value="upi payment">UPI</option><option value="cash on delivery">Cash on delivery</option></select></div>
        <span class="count" id="visibleCount"><?= count($orders) ?> orders shown · newest first</span>
    </div>

    <section class="panel">
        <?php if (!$orders): ?><div class="empty"><strong>No orders yet</strong>Customer orders will appear here when they are placed.</div><?php else: ?>
        <div class="table-wrap"><table class="orders"><thead><tr><th>Order</th><th>Customer</th><th>Food item</th><th>Qty</th><th>Total</th><th>Payment</th><th>Status</th><th>Update status</th><th>Refund tracking</th></tr></thead><tbody id="orderRows">
        <?php foreach ($orders as $order):
            $status = trim((string)$order['status']);
            $normalizedStatus = strtolower($status);
            $isCanceled = $normalizedStatus === 'cancelled';
            $isDelivered = in_array($normalizedStatus, ['delivered','delivered successfully','complete','completed'], true);
            $paidOnline = in_array(strtolower(trim((string)$order['payment_method'])), ['card payment','upi payment'], true);
            $refundAmount = (float)($order['refund_amount'] ?? 0);
            $refundStatus = (string)($order['refund_status'] ?? 'Not tracked');
            $searchText = strtolower('#' . $order['id'] . ' ' . $order['customer_name'] . ' ' . ($order['food_name'] ?? '') . ' ' . $order['payment_method'] . ' ' . $status);
            $statusClass = $isCanceled ? 'canceled' : ($isDelivered ? 'delivered' : (in_array($normalizedStatus,['ordered','pending','in progress','on the way','preparing'],true) ? 'active' : ''));
            $statusOptions = ['Ordered','Pending','In Progress','On the Way','Delivered','Cancelled'];
            if ($status !== '' && !in_array(strtolower($status), array_map('strtolower', $statusOptions), true) && !$isCanceled) {
                $statusOptions[] = $status;
            }
        ?>
            <tr data-search="<?= ordersEscape($searchText) ?>" data-status="<?= ordersEscape($isDelivered ? 'delivered' : $normalizedStatus) ?>" data-payment="<?= ordersEscape(strtolower(trim((string)$order['payment_method']))) ?>">
                <td><span class="order-id">#<?= (int)$order['id'] ?></span><span class="muted"><?= ordersEscape(date('d M Y · h:i A', strtotime((string)$order['order_date']))) ?></span></td>
                <td><span class="cell-main"><?= ordersEscape($order['customer_name']) ?></span><span class="muted"><?= ordersEscape($order['customer_phone']) ?></span></td>
                <td><span class="cell-main"><?= ordersEscape($order['food_name'] ?? 'Item unavailable') ?></span><span class="muted">User #<?= (int)($order['user_id'] ?? 0) ?></span></td>
                <td><?= number_format((int)$order['quantity']) ?></td>
                <td class="amount"><?= ordersEscape('₹' . number_format((float)$order['total_price'], 2)) ?></td>
                <td><?= ordersEscape($order['payment_method']) ?></td>
                <td><span class="status-pill <?= $statusClass ?>"><?= ordersEscape($status ?: 'Ordered') ?></span></td>
                <td>
                    <?php if ($isCanceled): ?><span class="muted">Canceled orders are locked.</span><?php else: ?>
                    <form class="status-form" method="post" action="manage_orders.php" data-payment="<?= ordersEscape(strtolower(trim((string)$order['payment_method']))) ?>" data-total="<?= ordersEscape((float)$order['total_price']) ?>">
                        <input type="hidden" name="csrf_token" value="<?= ordersEscape($csrf) ?>"><input type="hidden" name="action" value="update_status"><input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
                        <select name="status" aria-label="Update status for order <?= (int)$order['id'] ?>">
                            <?php foreach ($statusOptions as $option): ?><option value="<?= ordersEscape($option) ?>" <?= strtolower($option) === $normalizedStatus ? 'selected' : '' ?>><?= ordersEscape($option) ?></option><?php endforeach; ?>
                        </select>
                        <button class="button" type="submit">Save status</button>
                    </form>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($refundAmount > 0 && $isCanceled && $paidOnline): ?>
                        <div class="refund-box"><b>Refund: ₹<?= number_format($refundAmount, 2) ?></b><small><?= ordersEscape($refundStatus) ?> · 85% refund</small>
                            <?php if ($hasRefundColumns): ?><form class="refund-form" method="post" action="manage_orders.php"><input type="hidden" name="csrf_token" value="<?= ordersEscape($csrf) ?>"><input type="hidden" name="action" value="update_refund"><input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>"><select name="refund_status" aria-label="Refund status for order <?= (int)$order['id'] ?>"><option value="Pending" <?= strtolower($refundStatus)==='pending'?'selected':'' ?>>Pending</option><option value="Refunded" <?= strtolower($refundStatus)==='refunded'?'selected':'' ?>>Refunded</option><option value="Failed" <?= strtolower($refundStatus)==='failed'?'selected':'' ?>>Failed</option></select><button class="button" type="submit">Save refund status</button></form><?php endif; ?>
                        </div>
                    <?php elseif ($isCanceled && !$paidOnline): ?><span class="refund-none">Canceled · no online refund</span>
                    <?php else: ?><span class="refund-none">—</span><?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </section>
    <p class="footer-note">Mark an order as Delivered when service is complete. That status appears on the customer profile and removes its cancellation option. Mark a refund as Refunded only after completing the transfer through your payment provider.</p>
</main>
<script>
const searchInput = document.getElementById('orderSearch');
const statusFilter = document.getElementById('statusFilter');
const paymentFilter = document.getElementById('paymentFilter');
const orderRows = Array.from(document.querySelectorAll('#orderRows tr'));
function filterOrders() {
    const query = (searchInput.value || '').trim().toLowerCase();
    const status = statusFilter.value;
    const payment = paymentFilter.value;
    let visible = 0;
    orderRows.forEach(row => {
        const statusValue = row.dataset.status;
        const matchesStatus = status === 'all' || (status === 'active'
            ? ['ordered','pending','in progress','preparing','on the way','out for delivery'].includes(statusValue)
            : statusValue === status);
        const matches = row.dataset.search.includes(query) && matchesStatus && (payment === 'all' || row.dataset.payment === payment);
        row.hidden = !matches;
        if (matches) visible++;
    });
    document.getElementById('visibleCount').textContent = `${visible} order${visible === 1 ? '' : 's'} shown · newest first`;
}
searchInput?.addEventListener('input', filterOrders);
statusFilter?.addEventListener('change', filterOrders);
paymentFilter?.addEventListener('change', filterOrders);
document.querySelectorAll('.status-form').forEach(form => {
    form.addEventListener('submit', event => {
        const select = form.querySelector('select[name="status"]');
        if (select.value !== 'Cancelled') return;
        const paidOnline = ['card payment','upi payment'].includes(form.dataset.payment);
        const refund = (Number(form.dataset.total) * 0.85).toFixed(2);
        const message = paidOnline
            ? `Cancel this paid order? A refund of ₹${refund} (85%) will be recorded as pending; 15% is retained.`
            : 'Cancel this cash-on-delivery order? No refund will be due.';
        if (!window.confirm(message)) event.preventDefault();
    });
});
</script>
</body>
</html>
