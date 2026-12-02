<?php
session_start();
require_once 'Configure.php';

if (is_file(__DIR__ . '/media_helper.php')) {
    require_once 'media_helper.php';
}

function resolveOrderImage(?string $path): string {
    if (function_exists('resolveRestaurantMedia')) {
        return resolveRestaurantMedia($path, '../assets/images/idly.jpg');
    }
    $clean = trim((string)$path);
    if ($clean === '') {
        return '../assets/images/idly.jpg';
    }
    if (preg_match('#^(https?://|\.\./|/UG_PROJECT/)#i', $clean)) {
        return $clean;
    }
    $normalized = preg_replace('#^(?:\./|user/|assets/images/|food/)#i', '', $clean);
    return '../assets/images/' . ltrim($normalized, '/');
}

$is_logged_in = isset($_SESSION['user_id']);
$user_id = $is_logged_in ? (int)$_SESSION['user_id'] : null;

$pastOrders = [];
$dbError = '';

if ($is_logged_in) {
    $tableCheck = $conn->query("SHOW TABLES LIKE 'orders'");
    if ($tableCheck && $tableCheck->num_rows > 0) {
        $itemsTableCheck = $conn->query("SHOW TABLES LIKE 'order_items'");
        if ($itemsTableCheck && $itemsTableCheck->num_rows > 0) {
            $stmt = $conn->prepare("
                SELECT o.id AS order_id,
                       COALESCE(o.total_amount, o.total_price, 0) AS order_total,
                       o.payment_method,
                       o.status,
                       COALESCE(o.created_at, o.order_date, '') AS order_time,
                       oi.quantity,
                       oi.price AS unit_price,
                       f.food_name,
                       f.food_image,
                       r.name AS restaurant_name
                FROM orders o
                LEFT JOIN order_items oi ON oi.order_id = o.id
                LEFT JOIN food_items f ON oi.food_item_id = f.id
                LEFT JOIN restaurants r ON f.restaurant_id = r.id
                WHERE o.user_id = ?
                ORDER BY o.id DESC
            ");
            $stmt->bind_param("i", $user_id);
            if ($stmt->execute()) {
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $oid = (int)$row['order_id'];
                    if (!isset($pastOrders[$oid])) {
                        $pastOrders[$oid] = [
                            'order_id' => $oid,
                            'total_amount' => (float)($row['order_total'] ?? 0),
                            'payment_method' => $row['payment_method'] ?? 'Standard Checkout',
                            'status' => $row['status'] ?? 'Placed',
                            'created_at' => $row['order_time'] ?? '',
                            'items' => []
                        ];
                    }
                    if (!empty($row['food_name'])) {
                        $pastOrders[$oid]['items'][] = [
                            'food_name' => $row['food_name'],
                            'food_image' => $row['food_image'] ?? '',
                            'restaurant_name' => $row['restaurant_name'] ?? '',
                            'quantity' => (int)($row['quantity'] ?? 1),
                            'unit_price' => (float)($row['unit_price'] ?? 0)
                        ];
                    }
                }
            } else {
                $dbError = htmlspecialchars($stmt->error);
            }
            $stmt->close();
        } else {
            $stmt = $conn->prepare("
                SELECT o.*, f.food_name, f.food_image, r.name AS restaurant_name
                FROM orders o
                LEFT JOIN food_items f ON o.food_item_id = f.id
                LEFT JOIN restaurants r ON f.restaurant_id = r.id
                WHERE o.user_id = ?
                ORDER BY o.id DESC
            ");
            $stmt->bind_param("i", $user_id);
            if ($stmt->execute()) {
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $oid = (int)$row['id'];
                    $qty = (int)($row['quantity'] ?? 1);
                    $lineTotal = (float)($row['total_amount'] ?? $row['total_price'] ?? $row['price'] ?? 0);
                    $unitPrice = $qty > 0 ? ($lineTotal / $qty) : $lineTotal;
                    $pastOrders[$oid] = [
                        'order_id' => $oid,
                        'total_amount' => $lineTotal,
                        'payment_method' => $row['payment_method'] ?? 'Order Placed',
                        'status' => $row['status'] ?? 'Completed',
                        'created_at' => $row['created_at'] ?? $row['order_date'] ?? '',
                        'items' => !empty($row['food_name']) ? [[
                            'food_name' => $row['food_name'],
                            'food_image' => $row['food_image'] ?? '',
                            'restaurant_name' => $row['restaurant_name'] ?? '',
                            'quantity' => $qty,
                            'unit_price' => $unitPrice
                        ]] : []
                    ];
                }
            } else {
                $dbError = htmlspecialchars($stmt->error);
            }
            $stmt->close();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Orders — Delicious Bites</title>
    <style>
        :root {
            --bg: #12100e;
            --surface: #1b1714;
            --surface-2: #25201c;
            --text: #ffffff;
            --text-soft: #f5f2ed;
            --muted: #c2b8ae;
            --accent: #f59e0b;
            --accent-bright: #fbbf24;
            --accent-soft: rgba(245, 158, 11, 0.16);
            --success: #22c55e;
            --border: rgba(255, 255, 255, 0.11);
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
            background: radial-gradient(circle at top right, #2a1d12, var(--bg) 55%);
            color: var(--text-soft);
            line-height: 1.55;
            min-height: 100vh;
            padding-bottom: 105px;
        }

        .container {
            width: 100%;
            max-width: 1180px;
            margin: 0 auto;
            padding: 0 20px;
        }

        .page-header {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 14px;
            margin: 32px 0 24px;
        }

        .page-header h1 { font-size: 1.75rem; color: #ffffff; }
        .page-header p { color: var(--muted); font-size: 0.94rem; }

        .btn {
            background: var(--accent);
            color: #14100c;
            text-decoration: none;
            padding: 10px 18px;
            border-radius: 10px;
            font-weight: 700;
            font-size: 0.92rem;
            border: none;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: transform 0.2s ease, background-color 0.2s ease;
        }

        .btn:hover { background: var(--accent-bright); transform: translateY(-2px); }

        .btn-outline {
            background: var(--surface-2);
            color: #ffffff;
            border: 1px solid var(--border);
        }

        .order-list {
            display: grid;
            gap: 18px;
        }

        .order-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 18px;
            padding: 20px;
            transition: border-color 0.22s ease, transform 0.22s ease;
        }

        .order-card:hover {
            border-color: rgba(251, 191, 36, 0.45);
            transform: translateY(-2px);
        }

        .order-top {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding-bottom: 14px;
            margin-bottom: 14px;
            border-bottom: 1px solid var(--border);
        }

        .order-id { font-size: 1.1rem; font-weight: 700; color: #ffffff; }
        .order-date { font-size: 0.86rem; color: var(--muted); }

        .badges { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }

        .badge {
            font-size: 0.76rem;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 999px;
            background: var(--accent-soft);
            color: var(--accent-bright);
        }

        .badge.done {
            background: rgba(34, 197, 94, 0.16);
            color: #4ade80;
        }

        .order-items {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
            gap: 12px;
            margin-bottom: 14px;
        }

        .order-item-row {
            display: flex;
            align-items: center;
            gap: 12px;
            background: var(--surface-2);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 10px;
        }

        .order-item-row img {
            width: 58px;
            height: 58px;
            border-radius: 10px;
            object-fit: cover;
            flex-shrink: 0;
        }

        .order-item-row h4 { font-size: 0.96rem; color: #ffffff; margin-bottom: 2px; }
        .order-item-row small { display: block; color: var(--muted); font-size: 0.82rem; }
        .order-item-row .rest { color: var(--accent-bright); font-weight: 600; }

        .order-footer {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            padding-top: 10px;
        }

        .order-total {
            font-size: 1.12rem;
            font-weight: 700;
            color: var(--accent-bright);
        }

        .empty-box {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 18px;
            padding: 36px 24px;
            text-align: center;
        }

        .empty-box h2 { color: #ffffff; font-size: 1.35rem; margin-bottom: 8px; }
        .empty-box p { color: var(--muted); margin-bottom: 18px; }
    </style>
</head>
<body>
    <?php include 'sidenav.php'; ?>

    <div class="container">
        <div class="page-header">
            <div>
                <h1>Previous Orders</h1>
                <p>View food orders you have already placed</p>
            </div>
            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <a href="index.php" class="btn btn-outline">Home Menu</a>
                <a href="restaurant.php" class="btn">Browse Restaurants</a>
            </div>
        </div>

        <?php if ($dbError !== ''): ?>
            <div class="empty-box">
                <h2>Unable to Load Orders</h2>
                <p><?= $dbError ?></p>
            </div>
        <?php elseif (!$is_logged_in): ?>
            <div class="empty-box">
                <h2>Sign in to View Your Past Orders</h2>
                <p>Your previously placed orders are tied to your user account.</p>
                <a href="login.php" class="btn">Login Now</a>
            </div>
        <?php elseif (empty($pastOrders)): ?>
            <div class="empty-box">
                <h2>No Previous Orders Yet</h2>
                <p>Once you check out from your cart, your placed orders will appear here.</p>
                <a href="restaurant.php" class="btn">Explore Restaurants</a>
            </div>
        <?php else: ?>
            <div class="order-list">
                <?php foreach ($pastOrders as $ord): ?>
                    <div class="order-card">
                        <div class="order-top">
                            <div>
                                <div class="order-id">Order #<?= (int)$ord['order_id'] ?></div>
                                <?php if (!empty($ord['created_at'])): ?>
                                    <div class="order-date">Placed on <?= htmlspecialchars($ord['created_at']) ?></div>
                                <?php endif; ?>
                            </div>
                            <div class="badges">
                                <span class="badge"><?= htmlspecialchars($ord['payment_method']) ?></span>
                                <span class="badge done"><?= htmlspecialchars($ord['status']) ?></span>
                            </div>
                        </div>

                        <?php if (!empty($ord['items'])): ?>
                            <div class="order-items">
                                <?php foreach ($ord['items'] as $it): ?>
                                    <div class="order-item-row">
                                        <img src="<?= htmlspecialchars(resolveOrderImage($it['food_image'])) ?>" alt="<?= htmlspecialchars($it['food_name']) ?>">
                                        <div>
                                            <h4><?= htmlspecialchars($it['food_name']) ?> &times; <?= (int)$it['quantity'] ?></h4>
                                            <?php if (!empty($it['restaurant_name'])): ?>
                                                <small class="rest"><?= htmlspecialchars($it['restaurant_name']) ?></small>
                                            <?php endif; ?>
                                            <?php if ((float)$it['unit_price'] > 0): ?>
                                                <small>₹<?= number_format((float)$it['unit_price'], 2) ?> each</small>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <div class="order-footer">
                            <span class="order-date">Previously placed order</span>
                            <span class="order-total">Total Paid: ₹<?= number_format((float)$ord['total_amount'], 2) ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if (is_file(__DIR__ . '/selection_banner.php')) { include 'selection_banner.php'; } ?>
</body>
</html>