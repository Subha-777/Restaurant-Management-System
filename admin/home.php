<?php
session_start();
if (empty($_SESSION['admin_logged_in'])) {
    header('Location: alogin.php');
    exit;
}

require_once __DIR__ . '/Configure.php';
date_default_timezone_set('Asia/Kolkata');
if ($conn instanceof mysqli) {
    $conn->query("SET time_zone = '+05:30'");
}

$dashboardError = '';
$stats = [
    'orders' => 0, 'today_orders' => 0, 'active_orders' => 0, 'paid_sales' => 0.0,
    'customers' => 0, 'menu_items' => 0, 'low_stock' => 0,
    'reservations' => 0, 'today_reservations' => 0
];
$recentOrders = $upcomingReservations = $lowStockItems = [];
$weeklyRows = [];

function dashEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function dashMoney($value): string
{
    return '₹' . number_format((float)$value, 2);
}

try {
    $statsSql = "SELECT
        (SELECT COUNT(*) FROM orders) AS orders,
        (SELECT COUNT(*) FROM orders WHERE DATE(order_date) = CURDATE()) AS today_orders,
        (SELECT COUNT(*) FROM orders WHERE LOWER(TRIM(status)) IN ('ordered','pending','in progress','preparing','on the way','out for delivery')) AS active_orders,
        (SELECT COALESCE(SUM(total_price),0) FROM orders WHERE LOWER(TRIM(status)) <> 'cancelled' AND payment_method IN ('Card Payment','UPI Payment')) AS paid_sales,
        (SELECT COUNT(*) FROM users) AS customers,
        (SELECT COUNT(*) FROM food_items) AS menu_items,
        (SELECT COUNT(*) FROM food_items WHERE COALESCE(quantity,0) <= 5 OR is_available = 0) AS low_stock,
        (SELECT COUNT(*) FROM reservation WHERE LOWER(TRIM(status)) = 'reserved' AND date >= CURRENT_TIMESTAMP) AS reservations,
        (SELECT COUNT(*) FROM reservation WHERE LOWER(TRIM(status)) = 'reserved' AND DATE(date) = CURDATE()) AS today_reservations";
    $statsResult = $conn->query($statsSql);
    if (!$statsResult) throw new RuntimeException('Could not load the dashboard summary.');
    $stats = array_merge($stats, $statsResult->fetch_assoc() ?: []);

    $recentResult = $conn->query(
        "SELECT o.id, o.status, o.order_date, o.payment_method, o.quantity, o.total_price,
                f.food_name, COALESCE(NULLIF(u.username,''),'Customer') AS customer_name
         FROM orders o
         LEFT JOIN food_items f ON f.id = o.food_item_id
         LEFT JOIN users u ON u.id = o.user_id
         ORDER BY o.order_date DESC, o.id DESC LIMIT 7"
    );
    if (!$recentResult) throw new RuntimeException('Could not load recent orders.');
    $recentOrders = $recentResult->fetch_all(MYSQLI_ASSOC);

    $reservationResult = $conn->query(
        "SELECT id, name, table_name, date, time, num_guests, status
         FROM reservation
         WHERE LOWER(TRIM(status)) = 'reserved' AND date >= CURRENT_TIMESTAMP
         ORDER BY date ASC LIMIT 6"
    );
    if (!$reservationResult) throw new RuntimeException('Could not load upcoming reservations.');
    $upcomingReservations = $reservationResult->fetch_all(MYSQLI_ASSOC);

    $stockResult = $conn->query(
        "SELECT id, food_name, quantity, is_available
         FROM food_items
         WHERE COALESCE(quantity,0) <= 5 OR is_available = 0
         ORDER BY quantity ASC, food_name ASC LIMIT 7"
    );
    if (!$stockResult) throw new RuntimeException('Could not load food stock.');
    $lowStockItems = $stockResult->fetch_all(MYSQLI_ASSOC);

    $weeklyResult = $conn->query(
        "SELECT DATE(order_date) AS sales_day, COALESCE(SUM(total_price),0) AS sales_total
         FROM orders
         WHERE order_date >= CURDATE() - INTERVAL 6 DAY
           AND LOWER(TRIM(status)) <> 'cancelled'
           AND payment_method IN ('Card Payment','UPI Payment')
         GROUP BY DATE(order_date)"
    );
    if (!$weeklyResult) throw new RuntimeException('Could not load recent sales.');
    foreach ($weeklyResult->fetch_all(MYSQLI_ASSOC) as $row) {
        $weeklyRows[$row['sales_day']] = (float)$row['sales_total'];
    }
} catch (Throwable $e) {
    $dashboardError = $e->getMessage();
}

$week = [];
$maxSales = 0.0;
for ($offset = 6; $offset >= 0; $offset--) {
    $day = date('Y-m-d', strtotime('-' . $offset . ' days'));
    $sales = (float)($weeklyRows[$day] ?? 0);
    $week[] = ['key' => $day, 'label' => date('D', strtotime($day)), 'sales' => $sales];
    $maxSales = max($maxSales, $sales);
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Admin Dashboard | DineSphere</title>
<style>
:root{--bg:#12100e;--surface:#1b1714;--surface2:#25201c;--text:#f5f2ed;--muted:#c2b8ae;--accent:#f59e0b;--bright:#fbbf24;--soft:rgba(245,158,11,.13);--border:rgba(255,255,255,.1);--green:#74dfa2;--red:#ff8585;--shadow:0 18px 50px rgba(0,0,0,.24)}
*{box-sizing:border-box}body{margin:0;min-height:100vh;background:radial-gradient(ellipse at 78% 3%,rgba(245,158,11,.13),transparent 35%),var(--bg);color:var(--text);font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}a{color:inherit}.dashboard{width:min(1440px,calc(100% - 44px));margin:38px auto 64px}.page-heading{display:flex;justify-content:space-between;align-items:flex-end;gap:18px;margin:0 0 24px}.eyebrow{color:var(--bright);font-size:12px;font-weight:850;letter-spacing:2px;text-transform:uppercase}.page-heading h1{font-size:clamp(32px,4vw,44px);letter-spacing:-1.3px;line-height:1.08;margin:7px 0}.page-heading p{margin:0;color:var(--muted)}.date-chip{display:inline-flex;align-items:center;gap:8px;padding:10px 13px;border:1px solid var(--border);border-radius:12px;background:rgba(31,27,22,.85);color:var(--muted);white-space:nowrap}.date-chip b{color:var(--text)}.welcome{position:relative;overflow:hidden;display:flex;align-items:center;justify-content:space-between;gap:20px;padding:24px 26px;margin-bottom:18px;border:1px solid rgba(255,186,27,.2);border-radius:20px;background:radial-gradient(circle at 95% 0%,rgba(245,158,11,.2),transparent 34%),linear-gradient(115deg,#2a2117,#1b1714 63%);box-shadow:var(--shadow)}.welcome:after{content:"";position:absolute;width:190px;height:190px;right:15%;top:-142px;border:1px solid rgba(255,186,27,.17);border-radius:50%;box-shadow:0 0 0 22px rgba(255,186,27,.025),0 0 0 46px rgba(255,186,27,.02);pointer-events:none}.welcome h2{position:relative;z-index:1;margin:0 0 4px;font-size:20px}.welcome p{position:relative;z-index:1;margin:0;color:var(--muted)}.welcome-actions{position:relative;z-index:1;display:flex;gap:9px;flex-wrap:wrap}.quick-link{display:inline-flex;align-items:center;gap:8px;padding:10px 13px;border:1px solid rgba(255,186,27,.22);border-radius:11px;background:rgba(255,186,27,.08);color:var(--bright);text-decoration:none;font-size:13px;font-weight:750;transition:.2s}.quick-link:hover{background:rgba(255,186,27,.17);transform:translateY(-2px);border-color:rgba(255,186,27,.42)}.metrics{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin:0 0 18px}.metric{position:relative;overflow:hidden;padding:18px 19px;border:1px solid var(--border);border-radius:17px;background:linear-gradient(145deg,rgba(38,33,28,.97),rgba(26,23,20,.96));box-shadow:0 10px 26px rgba(0,0,0,.15);transition:transform .2s,border-color .2s}.metric:hover{transform:translateY(-3px);border-color:rgba(255,186,27,.34)}.metric-top{display:flex;align-items:center;justify-content:space-between;gap:10px;color:var(--muted);font-size:13px}.metric-icon{width:37px;height:37px;display:grid;place-items:center;border:1px solid rgba(255,186,27,.19);border-radius:12px;background:var(--soft);color:var(--bright);font-size:17px;font-weight:850}.metric-value{display:block;margin-top:10px;font-size:28px;letter-spacing:-.5px;font-weight:850}.metric-note{color:var(--muted);font-size:11px}.metric.highlight .metric-value{color:var(--bright)}.content-grid{display:grid;grid-template-columns:minmax(0,1.45fr) minmax(320px,.85fr);gap:16px;align-items:start}.column{display:grid;gap:16px}.panel{min-width:0;padding:20px;border:1px solid var(--border);border-radius:18px;background:linear-gradient(150deg,rgba(34,30,26,.97),rgba(24,21,19,.97));box-shadow:var(--shadow)}.panel-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin:0 0 16px}.panel-head h2{margin:0;font-size:18px}.panel-head p{margin:3px 0 0;color:var(--muted);font-size:12px}.panel-link{display:inline-flex;align-items:center;gap:6px;padding:7px 10px;border:1px solid rgba(255,186,27,.2);border-radius:9px;background:rgba(255,186,27,.06);color:var(--bright);font-size:12px;font-weight:750;text-decoration:none;white-space:nowrap;transition:.2s}.panel-link:hover{background:rgba(255,186,27,.16);transform:translateY(-1px)}.table-wrap{overflow-x:auto}.data-table{width:100%;border-collapse:collapse;min-width:570px}.data-table th{padding:10px 9px;border-bottom:1px solid var(--border);color:var(--muted);font-size:11px;font-weight:750;letter-spacing:.5px;text-align:left;text-transform:uppercase}.data-table td{padding:12px 9px;border-bottom:1px solid rgba(255,255,255,.055);font-size:13px;vertical-align:middle}.data-table tr:last-child td{border-bottom:0}.customer{font-weight:750}.subtext{display:block;color:var(--muted);font-size:11px;margin-top:2px}.money{color:var(--bright);font-weight:800;white-space:nowrap}.status{display:inline-flex;padding:4px 8px;border:1px solid var(--border);border-radius:99px;color:#ded6cb;font-size:10px;font-weight:750;text-transform:capitalize;white-space:nowrap}.status.pending,.status.ordered,.status.in-progress{border-color:rgba(255,186,27,.25);background:rgba(255,186,27,.07);color:var(--bright)}.status.cancelled{border-color:rgba(255,133,133,.22);background:rgba(255,133,133,.07);color:var(--red)}.status.delivered,.status.completed{border-color:rgba(116,223,162,.22);background:rgba(116,223,162,.07);color:var(--green)}.empty{padding:22px;text-align:center;color:var(--muted);border:1px dashed rgba(255,255,255,.14);border-radius:13px;font-size:13px}.empty strong{display:block;margin-bottom:4px;color:var(--text)}.bar-chart{height:182px;display:flex;align-items:flex-end;gap:9px;padding:14px 7px 0;border-bottom:1px solid var(--border)}.bar-slot{height:100%;min-width:0;flex:1;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;gap:7px}.bar-value{color:var(--muted);font-size:9px;white-space:nowrap}.bar{width:min(30px,75%);min-height:3px;border-radius:8px 8px 3px 3px;background:linear-gradient(180deg,#ffd04a,#e88905);box-shadow:0 0 20px rgba(245,158,11,.12);transition:height .35s}.bar-label{color:var(--muted);font-size:10px;margin-top:7px}.stock-list,.reservation-list{display:grid;gap:9px}.stock-row,.reservation-row{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:11px 12px;border:1px solid rgba(255,255,255,.075);border-radius:12px;background:rgba(255,255,255,.018)}.stock-name,.reservation-name{font-size:13px;font-weight:750}.stock-meta,.reservation-meta{display:block;color:var(--muted);font-size:11px;margin-top:2px}.stock-count{padding:5px 8px;border:1px solid rgba(255,133,133,.2);border-radius:9px;background:rgba(255,133,133,.07);color:var(--red);font-size:11px;font-weight:800;white-space:nowrap}.stock-count.available{border-color:rgba(255,186,27,.2);background:rgba(255,186,27,.07);color:var(--bright)}.reservation-time{text-align:right;color:var(--bright);font-size:12px;font-weight:750;white-space:nowrap}.reservation-list .reservation-row{align-items:flex-start}.alert{margin:0 0 16px;padding:12px 14px;border:1px solid rgba(255,133,133,.28);border-radius:12px;background:rgba(255,133,133,.08);color:#ffaaaa;font-size:13px}.section-label{margin:4px 0 10px;color:var(--bright);font-size:11px;font-weight:850;letter-spacing:1.4px;text-transform:uppercase}.footer{padding:20px 10px;text-align:center;color:#877d72;font-size:11px}@media(max-width:1050px){.metrics{grid-template-columns:repeat(2,minmax(0,1fr))}.content-grid{grid-template-columns:1fr}.column.side{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:700px){.dashboard{width:calc(100% - 24px);margin:26px auto 44px}.page-heading{align-items:flex-start;flex-direction:column}.date-chip{font-size:12px}.welcome{align-items:flex-start;flex-direction:column;padding:20px}.column.side{grid-template-columns:1fr}.panel{padding:15px}.data-table{min-width:520px}}@media(max-width:440px){.metrics{gap:9px}.metric{padding:13px}.metric-value{font-size:23px}.metric-top{align-items:flex-start;font-size:11px}.metric-icon{width:31px;height:31px}.bar-chart{gap:3px}.bar-label{font-size:9px}.welcome-actions{width:100%}.quick-link{flex:1;justify-content:center}}
</style>
</head>
<body>
<?php $adminPageHeading = 'DineSphere Admin'; include __DIR__ . '/sidenav.php'; ?>
<main class="dashboard">
    <header class="page-heading">
        <div><div class="eyebrow">Operations overview</div><h1>Dashboard</h1><p>Here’s what’s happening across your restaurant today.</p></div>
        <div class="date-chip"><span aria-hidden="true">◷</span><b><?= dashEscape(date('l, d M Y')) ?></b></div>
    </header>

    <?php if ($dashboardError !== ''): ?><div class="alert"><?= dashEscape($dashboardError) ?> Check that your database tables and connection are available.</div><?php endif; ?>

    <section class="welcome">
        <div><h2>Good day, Administrator</h2><p>Review orders, reservations and stock, then jump straight to the work that needs attention.</p></div>
        <div class="welcome-actions"><a class="quick-link" href="manage_orders.php">View orders <span>→</span></a><a class="quick-link" href="table_management.php">Reservations <span>→</span></a></div>
    </section>

    <section class="metrics" aria-label="Restaurant summary">
        <article class="metric highlight"><div class="metric-top"><span>Paid online sales</span><span class="metric-icon">₹</span></div><strong class="metric-value"><?= dashMoney($stats['paid_sales']) ?></strong><span class="metric-note">Card and UPI orders, excluding canceled orders</span></article>
        <article class="metric"><div class="metric-top"><span>Orders today</span><span class="metric-icon">▤</span></div><strong class="metric-value"><?= number_format((int)$stats['today_orders']) ?></strong><span class="metric-note"><?= number_format((int)$stats['active_orders']) ?> currently in progress</span></article>
        <article class="metric"><div class="metric-top"><span>All orders</span><span class="metric-icon">⌑</span></div><strong class="metric-value"><?= number_format((int)$stats['orders']) ?></strong><span class="metric-note">Including completed and canceled</span></article>
        <article class="metric"><div class="metric-top"><span>Upcoming reservations</span><span class="metric-icon">▦</span></div><strong class="metric-value"><?= number_format((int)$stats['reservations']) ?></strong><span class="metric-note"><?= number_format((int)$stats['today_reservations']) ?> scheduled today</span></article>
        <article class="metric"><div class="metric-top"><span>Customers</span><span class="metric-icon">♙</span></div><strong class="metric-value"><?= number_format((int)$stats['customers']) ?></strong><span class="metric-note">Registered customer accounts</span></article>
        <article class="metric"><div class="metric-top"><span>Menu items</span><span class="metric-icon">✦</span></div><strong class="metric-value"><?= number_format((int)$stats['menu_items']) ?></strong><span class="metric-note">Food items listed in the menu</span></article>
        <article class="metric"><div class="metric-top"><span>Needs stock attention</span><span class="metric-icon">!</span></div><strong class="metric-value"><?= number_format((int)$stats['low_stock']) ?></strong><span class="metric-note">Unavailable or 5 items left and below</span></article>
        <article class="metric"><div class="metric-top"><span>Service focus</span><span class="metric-icon">⌁</span></div><strong class="metric-value"><?= number_format((int)$stats['active_orders']) ?></strong><span class="metric-note">Orders to monitor and update</span></article>
    </section>

    <div class="content-grid">
        <div class="column">
            <section class="panel">
                <div class="panel-head"><div><h2>Recent orders</h2><p>Latest customer orders and their current status.</p></div><a class="panel-link" href="manage_orders.php">Manage orders <span>→</span></a></div>
                <?php if (!$recentOrders): ?><div class="empty"><strong>No orders yet</strong>New orders will appear here.</div><?php else: ?>
                <div class="table-wrap"><table class="data-table"><thead><tr><th>Order</th><th>Customer & item</th><th>Payment</th><th>Status</th><th>Total</th></tr></thead><tbody>
                <?php foreach ($recentOrders as $order): $status = trim((string)$order['status']); $statusClass = strtolower(str_replace(' ', '-', $status)); ?>
                    <tr><td>#<?= (int)$order['id'] ?><span class="subtext"><?= dashEscape(date('d M · h:i A', strtotime((string)$order['order_date']))) ?></span></td><td><span class="customer"><?= dashEscape($order['customer_name']) ?></span><span class="subtext"><?= dashEscape($order['food_name'] ?? 'Item unavailable') ?> · Qty <?= (int)$order['quantity'] ?></span></td><td><?= dashEscape($order['payment_method']) ?></td><td><span class="status <?= dashEscape($statusClass) ?>"><?= dashEscape($status ?: 'Ordered') ?></span></td><td class="money"><?= dashMoney($order['total_price']) ?></td></tr>
                <?php endforeach; ?></tbody></table></div><?php endif; ?>
            </section>

            <section class="panel">
                <div class="panel-head"><div><h2>Online sales · last 7 days</h2><p>Card and UPI sales by order date.</p></div><a class="panel-link" href="profit.php">View profit <span>→</span></a></div>
                <div class="bar-chart" role="img" aria-label="Daily online sales for the last seven days">
                    <?php foreach ($week as $day): $height = $maxSales > 0 ? max(4, (int)round(((float)$day['sales'] / $maxSales) * 100)) : 3; ?>
                    <div class="bar-slot" title="<?= dashEscape(date('d M', strtotime($day['key']))) ?>: <?= dashEscape(dashMoney($day['sales'])) ?>"><span class="bar-value"><?= $day['sales'] > 0 ? dashEscape(dashMoney($day['sales'])) : '—' ?></span><div class="bar" style="height:<?= $height ?>%"></div><span class="bar-label"><?= dashEscape($day['label']) ?></span></div>
                    <?php endforeach; ?>
                </div>
            </section>
        </div>

        <div class="column side">
            <section class="panel">
                <div class="panel-head"><div><h2>Upcoming reservations</h2><p>Next guests expected at your restaurant.</p></div><a class="panel-link" href="table_management.php">View all <span>→</span></a></div>
                <?php if (!$upcomingReservations): ?><div class="empty"><strong>No upcoming reservations</strong>New table bookings will appear here.</div><?php else: ?><div class="reservation-list">
                    <?php foreach ($upcomingReservations as $reservation): ?><div class="reservation-row"><div><span class="reservation-name"><?= dashEscape($reservation['name'] ?: 'Guest') ?></span><span class="reservation-meta"><?= dashEscape($reservation['table_name']) ?> · <?= (int)$reservation['num_guests'] ?> guests</span><span class="reservation-meta"><?= dashEscape(date('D, d M', strtotime((string)$reservation['date']))) ?></span></div><span class="reservation-time"><?= dashEscape(date('h:i A', strtotime((string)$reservation['time']))) ?></span></div><?php endforeach; ?>
                </div><?php endif; ?>
            </section>

            <section class="panel">
                <div class="panel-head"><div><h2>Stock attention</h2><p>Unavailable items and items with 5 or fewer remaining.</p></div><a class="panel-link" href="Manage_food.php">Manage menu <span>→</span></a></div>
                <?php if (!$lowStockItems): ?><div class="empty"><strong>Stock looks good</strong>No menu items currently need attention.</div><?php else: ?><div class="stock-list">
                    <?php foreach ($lowStockItems as $food): $unavailable = (int)$food['is_available'] !== 1; ?><div class="stock-row"><div><span class="stock-name"><?= dashEscape($food['food_name']) ?></span><span class="stock-meta"><?= $unavailable ? 'Currently unavailable' : 'Available for ordering' ?></span></div><span class="stock-count <?= !$unavailable && (int)$food['quantity'] > 0 ? 'available' : '' ?>"><?= $unavailable ? 'Unavailable' : number_format((int)$food['quantity']) . ' left' ?></span></div><?php endforeach; ?>
                </div><?php endif; ?>
            </section>
        </div>
    </div>
    <footer class="footer">DineSphere Admin · Restaurant operations</footer>
</main>
</body>
</html>
