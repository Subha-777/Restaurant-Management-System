<?php
session_start();
require_once 'Configure.php';

if (is_file(__DIR__ . '/media_helper.php')) {
    require_once 'media_helper.php';
}

function resolveMenuImage(?string $path): string {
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

$search = trim((string)($_GET['q'] ?? ''));
$category = trim((string)($_GET['category'] ?? 'All'));
$restaurantId = (int)($_GET['restaurant_id'] ?? 0);

// Fetch restaurants for filter dropdown
$restaurants = [];
$rRes = $conn->query("SELECT id, name, category FROM restaurants ORDER BY name ASC");
if ($rRes) {
    while ($rRow = $rRes->fetch_assoc()) {
        $restaurants[] = $rRow;
    }
}

$sql = "
    SELECT f.id, f.restaurant_id, f.food_name, f.description, f.quantity,
           f.is_available, f.order_count, f.price, f.food_image,
           r.name AS restaurant_name, r.category AS restaurant_category, r.location
    FROM food_items f
    LEFT JOIN restaurants r ON f.restaurant_id = r.id
    WHERE 1=1
";
$params = [];
$types = '';

if ($search !== '') {
    $sql .= " AND (f.food_name LIKE ? OR f.description LIKE ? OR r.name LIKE ?)";
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $types .= 'sss';
}

if ($category !== '' && $category !== 'All') {
    $sql .= " AND r.category = ?";
    $params[] = $category;
    $types .= 's';
}

if ($restaurantId > 0) {
    $sql .= " AND f.restaurant_id = ?";
    $params[] = $restaurantId;
    $types .= 'i';
}

$sql .= " ORDER BY COALESCE(f.order_count, 0) DESC, f.id ASC";

$stmt = $conn->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$dishes = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Full Menu — Delicious Bites</title>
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
            --success-bg: rgba(34, 197, 94, 0.16);
            --success-text: #4ade80;
            --border: rgba(255, 255, 255, 0.11);
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
            background: radial-gradient(circle at top right, #2a1d12, var(--bg) 55%);
            color: var(--text-soft);
            min-height: 100vh;
            padding-bottom: 105px;
        }

        .container {
            max-width: 1220px;
            margin: 0 auto;
            padding: 0 20px;
        }

        .page-header {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 14px;
            margin: 32px 0 20px;
        }

        .page-header h1 { font-size: 1.8rem; color: var(--text); }
        .page-header p { color: var(--muted); font-size: 0.94rem; }

        .filters {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 12px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 16px;
            margin-bottom: 24px;
        }

        .filters input,
        .filters select {
            width: 100%;
            padding: 10px 12px;
            border-radius: 10px;
            border: 1px solid var(--border);
            background: var(--surface-2);
            color: var(--text);
            font-size: 0.92rem;
        }

        .btn-filter {
            background: var(--accent);
            color: #14100c;
            border: none;
            border-radius: 10px;
            padding: 10px 16px;
            font-weight: 700;
            cursor: pointer;
        }

        .dish-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(275px, 1fr));
            gap: 20px;
        }

        .dish-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 18px;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            transition: transform 0.22s ease, border-color 0.22s ease;
        }

        .dish-card:hover {
            transform: translateY(-3px);
            border-color: rgba(251, 191, 36, 0.45);
        }

        .dish-card img {
            width: 100%;
            height: 175px;
            object-fit: cover;
        }

        .dish-body {
            padding: 16px;
            display: flex;
            flex-direction: column;
            flex: 1;
        }

        .pills {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 10px;
        }

        .pill {
            font-size: 0.75rem;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 999px;
            background: var(--accent-soft);
            color: var(--accent-bright);
        }

        .pill.avail {
            background: var(--success-bg);
            color: var(--success-text);
        }

        .dish-body h3 { font-size: 1.1rem; color: var(--text); margin-bottom: 4px; }
        .rest-line { font-size: 0.84rem; color: var(--accent-bright); margin-bottom: 8px; }
        .desc { font-size: 0.88rem; color: var(--muted); margin-bottom: 14px; flex: 1; }

        .dish-foot {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .price { font-size: 1.05rem; font-weight: 700; color: var(--text); }

        .btn-add {
            background: var(--accent);
            color: #14100c;
            border: none;
            padding: 9px 15px;
            border-radius: 10px;
            font-weight: 700;
            cursor: pointer;
        }

        .btn-add:hover { background: var(--accent-bright); }
    </style>
</head>
<body>
    <?php if (is_file(__DIR__ . '/sidenav.php')) { include 'sidenav.php'; } ?>

    <div class="container">
        <div class="page-header">
            <div>
                <h1>Complete Menu</h1>
                <p>Showing <?= count($dishes) ?> dish(es) across all restaurants</p>
            </div>
            <a href="index.php" style="color: var(--accent-bright); text-decoration: none; font-weight: 600;">← Back to Home</a>
        </div>

        <form method="GET" class="filters">
            <input type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search biryani, dosa, sushi, noodles...">

            <select name="category">
                <?php
                $cats = ['All', 'Pure Veg', 'Non-Veg', 'Veg & Non-Veg', 'Bakery & Desserts'];
                foreach ($cats as $catOption):
                ?>
                    <option value="<?= htmlspecialchars($catOption) ?>" <?= $category === $catOption ? 'selected' : '' ?>>
                        <?= htmlspecialchars($catOption === 'All' ? 'All Categories' : $catOption) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="restaurant_id">
                <option value="0">All Restaurants</option>
                <?php foreach ($restaurants as $r): ?>
                    <option value="<?= (int)$r['id'] ?>" <?= $restaurantId === (int)$r['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($r['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <button type="submit" class="btn-filter">Apply Filters</button>
        </form>

        <div class="dish-grid">
            <?php foreach ($dishes as $dish): ?>
                <?php
                    $isAvail = (int)($dish['is_available'] ?? 1) === 1 && (int)($dish['quantity'] ?? 0) > 0;
                    $orders = (int)($dish['order_count'] ?? 0);
                ?>
                <div class="dish-card">
                    <img src="<?= htmlspecialchars(resolveMenuImage($dish['food_image'] ?? '')) ?>" alt="<?= htmlspecialchars($dish['food_name']) ?>">
                    <div class="dish-body">
                        <div class="pills">
                            <span class="pill"><?= $orders ?> orders</span>
                            <span class="pill <?= $isAvail ? 'avail' : '' ?>"><?= $isAvail ? 'Available' : 'Sold Out' ?></span>
                        </div>
                        <h3><?= htmlspecialchars($dish['food_name']) ?></h3>
                        <?php if (!empty($dish['restaurant_name'])): ?>
                            <div class="rest-line">
                                From <?= htmlspecialchars($dish['restaurant_name']) ?>
                                <?= !empty($dish['location']) ? ' • ' . htmlspecialchars($dish['location']) : '' ?>
                            </div>
                        <?php endif; ?>
                        <p class="desc"><?= htmlspecialchars($dish['description'] ?? '') ?></p>
                        <div class="dish-foot">
                            <span class="price">₹<?= number_format((float)$dish['price'], 2) ?></span>
                            <form method="POST" action="mycart.php">
                                <input type="hidden" name="food_id" value="<?= (int)$dish['id'] ?>">
                                <input type="hidden" name="quantity" value="1">
                                <button type="submit" name="add_to_cart" value="1" class="btn-add" <?= !$isAvail ? 'disabled' : '' ?>>
                                    + Add
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if (is_file(__DIR__ . '/selection_banner.php')) { include 'selection_banner.php'; } ?>
</body>
</html>