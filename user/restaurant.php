<?php
session_start();
require_once 'Configure.php';

if (is_file(__DIR__ . '/media_helper.php')) {
    require_once 'media_helper.php';
}

if (!isset($_SESSION['user_id']) && !isset($_SESSION['guest_id'])) {
    $_SESSION['guest_id'] = uniqid("guest_", true);
}

function resolveRestPhoto(?string $path): string {
    if (function_exists('resolveRestaurantMedia')) {
        $resolved = resolveRestaurantMedia($path);
        if (!empty($resolved)) {
            return $resolved;
        }
    }
    $clean = trim((string)$path);
    if ($clean === '') {
        return '../assets/images/pizza.jpg';
    }
    if (preg_match('#^https?://#i', $clean)) {
        return $clean;
    }
    $file = basename(str_replace('\\', '/', $clean));
    return '../assets/images/' . rawurlencode($file);
}

function inferRestaurantCategory(array $r): string {
    $explicit = trim((string)($r['category'] ?? ''));
    if ($explicit !== '') {
        return $explicit;
    }
    $text = strtolower((string)($r['name'] ?? '') . ' ' . (string)($r['cuisine'] ?? '') . ' ' . (string)($r['description'] ?? ''));
    if (preg_match('/bakery|bake|cake|pastry|pancake|dessert|sweet/', $text)) {
        return 'Bakery & Desserts';
    }
    if (preg_match('/pure veg|tiffin|salad|bowl|meals/', $text) && !preg_match('/chicken|mutton|fish|non-veg|shawarma|tandoori|egg/', $text)) {
        return 'Pure Veg';
    }
    if (preg_match('/non-veg|biryani|shawarma|mutton|chicken|lounge|grill/', $text) && !preg_match('/tiffin|parotta|meals|veg/', $text)) {
        return 'Non-Veg';
    }
    return 'Veg & Non-Veg';
}

function inferDishTag(array $food, string $restCategory): string {
    $name = strtolower((string)($food['food_name'] ?? '') . ' ' . (string)($food['description'] ?? ''));
    if (preg_match('/cake|pastry|pancake|ice cream|brownie|sundae|cupcake|churros|sweet|dessert/', $name)) {
        return 'Dessert / Bakery';
    }
    if (preg_match('/chicken|mutton|fish|egg|shawarma|tandoori|lollipop|varuval|sukka|kothu/', $name)) {
        return 'Non-Veg';
    }
    if ($restCategory === 'Bakery & Desserts') {
        return 'Veg / Bakery';
    }
    return 'Pure Veg';
}

$search = isset($_GET['q']) ? trim($_GET['q']) : '';
$locationFilter = isset($_GET['location']) ? trim($_GET['location']) : '';
$categoryFilter = isset($_GET['category']) ? trim($_GET['category']) : 'All';
$restaurantId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$categories = ['All', 'Pure Veg', 'Non-Veg', 'Bakery & Desserts', 'Veg & Non-Veg'];

$restaurants = [];
$restSql = "
    SELECT r.*,
           COALESCE(SUM(COALESCE(f.order_count, 0)), 0) AS total_orders,
           COUNT(f.id) AS dish_count
    FROM restaurants r
    LEFT JOIN food_items f ON f.restaurant_id = r.id
    GROUP BY r.id
    ORDER BY total_orders DESC, r.is_featured DESC, r.rating DESC, r.name ASC
";
$restRes = $conn->query($restSql);
if ($restRes) {
    foreach ($restRes->fetch_all(MYSQLI_ASSOC) as $row) {
        $row['resolved_category'] = inferRestaurantCategory($row);
        $restaurants[] = $row;
    }
}

$locations = [];
foreach ($restaurants as $r) {
    $loc = trim((string)($r['location'] ?? ''));
    if ($loc !== '' && !in_array($loc, $locations, true)) {
        $locations[] = $loc;
    }
}
sort($locations);

$selectedRestaurant = null;
if ($restaurantId > 0) {
    foreach ($restaurants as $r) {
        if ((int)$r['id'] === $restaurantId) {
            $selectedRestaurant = $r;
            break;
        }
    }
}

$filteredRestaurants = array_values(array_filter($restaurants, function ($r) use ($locationFilter, $categoryFilter, $search, $conn) {
    if ($locationFilter !== '' && stripos((string)($r['location'] ?? ''), $locationFilter) === false) {
        return false;
    }
    if ($categoryFilter !== '' && strcasecmp($categoryFilter, 'All') !== 0) {
        if (strcasecmp((string)$r['resolved_category'], $categoryFilter) !== 0) {
            return false;
        }
    }
    if ($search !== '') {
        $hay = strtolower(
            (string)($r['name'] ?? '') . ' ' .
            (string)($r['cuisine'] ?? '') . ' ' .
            (string)($r['location'] ?? '') . ' ' .
            (string)($r['resolved_category'] ?? '') . ' ' .
            (string)($r['description'] ?? '')
        );
        if (stripos($hay, $search) === false) {
            $rid = (int)$r['id'];
            $like = '%' . $search . '%';
            $mStmt = $conn->prepare("SELECT 1 FROM food_items WHERE restaurant_id = ? AND food_name LIKE ? LIMIT 1");
            if ($mStmt) {
                $mStmt->bind_param("is", $rid, $like);
                $mStmt->execute();
                $found = (bool)$mStmt->get_result()->fetch_row();
                $mStmt->close();
                if (!$found) {
                    return false;
                }
            } else {
                return false;
            }
        }
    }
    return true;
}));

$menuItems = [];
if ($selectedRestaurant) {
    $rid = (int)$selectedRestaurant['id'];
    if ($search !== '') {
        $like = '%' . $search . '%';
        $mStmt = $conn->prepare("
            SELECT * FROM food_items
            WHERE restaurant_id = ? AND (food_name LIKE ? OR description LIKE ?)
            ORDER BY COALESCE(order_count, 0) DESC, id ASC
        ");
        $mStmt->bind_param("iss", $rid, $like, $like);
    } else {
        $mStmt = $conn->prepare("
            SELECT * FROM food_items
            WHERE restaurant_id = ?
            ORDER BY COALESCE(order_count, 0) DESC, id ASC
        ");
        $mStmt->bind_param("i", $rid);
    }
    if ($mStmt) {
        $mStmt->execute();
        $menuItems = $mStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $mStmt->close();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $selectedRestaurant ? htmlspecialchars($selectedRestaurant['name']) . ' — Menu' : 'Restaurants & Menus' ?> — Delicious Bites</title>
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
            --border: rgba(255, 255, 255, 0.12);
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
            background: radial-gradient(circle at 85% 8%, rgba(245, 158, 11, 0.16), transparent 42%), var(--bg);
            color: var(--text-soft);
            line-height: 1.55;
            min-height: 100vh;
            padding-bottom: 105px;
        }

        .container { width: 100%; max-width: 1200px; margin: 0 auto; padding: 0 20px; }

        .page-head {
            margin: 28px 0 20px;
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
        }

        .page-head h1 { font-size: 1.75rem; color: #ffffff; }
        .page-head p { color: var(--muted); font-size: 0.94rem; }

        .cat-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 14px;
        }

        .cat-tab {
            padding: 8px 15px;
            border-radius: 999px;
            background: var(--surface);
            border: 1px solid var(--border);
            color: var(--muted);
            text-decoration: none;
            font-size: 0.88rem;
            font-weight: 700;
            transition: all 0.2s ease;
        }

        .cat-tab.active, .cat-tab:hover {
            background: var(--accent-soft);
            border-color: var(--accent-bright);
            color: var(--accent-bright);
        }

        .filter-bar {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 14px;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 26px;
        }

        .filter-bar select, .filter-bar input {
            background: var(--surface-2);
            border: 1px solid var(--border);
            color: #ffffff;
            padding: 10px 14px;
            border-radius: 10px;
            font-size: 0.93rem;
            outline: none;
        }

        .filter-bar input { flex: 1; min-width: 200px; }

        .btn {
            background: linear-gradient(135deg, var(--accent-bright), var(--accent));
            color: #14100c;
            text-decoration: none;
            padding: 10px 16px;
            border-radius: 10px;
            font-weight: 700;
            font-size: 0.9rem;
            border: none;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            transition: transform 0.2s ease, filter 0.2s ease;
        }

        .btn:hover:not(:disabled) { transform: translateY(-2px); filter: brightness(1.06); }
        .btn:disabled { opacity: 0.45; cursor: not-allowed; }
        .btn-outline { background: var(--surface-2); color: #ffffff; border: 1px solid var(--border); }

        .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(275px, 1fr)); gap: 22px; }

        .card {
            background: linear-gradient(175deg, rgba(37, 32, 28, 0.72), var(--surface) 45%);
            border: 1px solid var(--border);
            border-radius: 20px;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            transition: transform 0.25s ease, border-color 0.25s ease, box-shadow 0.25s ease;
        }

        .card:hover {
            transform: translateY(-6px);
            border-color: rgba(251, 191, 36, 0.55);
            box-shadow: 0 18px 34px rgba(0, 0, 0, 0.45);
        }

        .card img { width: 100%; height: 185px; object-fit: cover; display: block; background: var(--surface-2); }
        .card-body { padding: 18px; display: flex; flex-direction: column; flex: 1; }

        .badges { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 10px; }

        .badge {
            font-size: 0.74rem;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 999px;
            background: var(--accent-soft);
            color: var(--accent-bright);
        }

        .badge.veg { background: rgba(34, 197, 94, 0.16); color: #4ade80; }
        .badge.nonveg { background: rgba(239, 68, 68, 0.16); color: #f87171; }
        .badge.bakery { background: rgba(244, 114, 182, 0.16); color: #f9a8d4; }
        .badge.both { background: rgba(56, 189, 248, 0.16); color: #7dd3fc; }

        .card h3 { font-size: 1.15rem; color: #ffffff; margin-bottom: 6px; }
        .meta { color: var(--muted); font-size: 0.87rem; margin-bottom: 8px; }
        .desc { color: var(--text-soft); font-size: 0.9rem; margin-bottom: 14px; flex: 1; }

        .card-footer { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-top: auto; }
        .price { font-weight: 700; color: var(--accent-bright); font-size: 1.06rem; }

        .rest-banner {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 20px;
            overflow: hidden;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            margin-bottom: 28px;
        }

        .rest-banner img { width: 100%; height: 240px; object-fit: cover; display: block; }
        .rest-banner-body { padding: 24px; }
        .rest-banner-body h2 { font-size: 1.6rem; color: #ffffff; margin-bottom: 8px; }

        .section-title { font-size: 1.35rem; color: #ffffff; margin: 26px 0 16px; }

        .empty-box {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 28px;
            text-align: center;
            color: var(--muted);
        }
    </style>
</head>
<body>
    <?php include 'sidenav.php'; ?>

    <div class="container">
        <?php if ($selectedRestaurant): ?>
            <?php
                $bannerImg = resolveRestPhoto($selectedRestaurant['banner_image'] ?? '');
                $restOrders = (int)($selectedRestaurant['total_orders'] ?? 0);
                $restCat = (string)$selectedRestaurant['resolved_category'];
                $popularDishes = array_slice($menuItems, 0, 4);
            ?>
            <div class="page-head">
                <div>
                    <h1><?= htmlspecialchars($selectedRestaurant['name']) ?></h1>
                    <p><?= htmlspecialchars($restCat) ?> • <?= htmlspecialchars($selectedRestaurant['cuisine'] ?? '') ?> • <?= htmlspecialchars($selectedRestaurant['location'] ?? '') ?></p>
                </div>
                <a href="restaurant.php" class="btn btn-outline">← All Restaurants</a>
            </div>

            <div class="rest-banner">
                <img src="<?= htmlspecialchars($bannerImg) ?>" alt="<?= htmlspecialchars($selectedRestaurant['name']) ?>">
                <div class="rest-banner-body">
                    <div class="badges">
                        <span class="badge"><?= htmlspecialchars($restCat) ?></span>
                        <span class="badge"><?= count($menuItems) ?> Menu Items</span>
                        <span class="badge">★ <?= htmlspecialchars($selectedRestaurant['rating'] ?? '4.5') ?></span>
                        <?php if ($restOrders > 0): ?>
                            <span class="badge">🔥 <?= $restOrders ?> total orders</span>
                        <?php endif; ?>
                    </div>
                    <h2><?= htmlspecialchars($selectedRestaurant['name']) ?></h2>
                    <p class="desc"><?= htmlspecialchars($selectedRestaurant['description'] ?: 'Freshly prepared dishes and warm hospitality.') ?></p>
                    <div style="display:flex; gap:10px; flex-wrap:wrap;">
                        <a href="reservation.php?slot=day" class="btn">☀️ Day Table</a>
                        <a href="reservation.php?slot=night" class="btn btn-outline">🌙 Night Table</a>
                    </div>
                </div>
            </div>

            <form class="filter-bar" method="GET" action="restaurant.php">
                <input type="hidden" name="id" value="<?= (int)$selectedRestaurant['id'] ?>">
                <input type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search dishes in <?= htmlspecialchars($selectedRestaurant['name']) ?>...">
                <button type="submit" class="btn">Filter Menu</button>
                <?php if ($search !== ''): ?>
                    <a href="restaurant.php?id=<?= (int)$selectedRestaurant['id'] ?>" class="btn btn-outline">Reset</a>
                <?php endif; ?>
            </form>

            <?php if (empty($menuItems)): ?>
                <div class="empty-box">No dishes found for this restaurant yet.</div>
            <?php else: ?>
                <?php if ($search === '' && !empty($popularDishes)): ?>
                    <h2 class="section-title">Popular &amp; Recommended in <?= htmlspecialchars($selectedRestaurant['name']) ?></h2>
                    <div class="grid">
                        <?php foreach ($popularDishes as $food): ?>
                            <?php
                                $qty = isset($food['quantity']) ? (int)$food['quantity'] : 1;
                                $isAvail = ((int)($food['is_available'] ?? 1) === 1) && ($qty > 0);
                                $orders = (int)($food['order_count'] ?? 0);
                                $foodImg = resolveRestPhoto($food['food_image'] ?? '');
                                $dishTag = inferDishTag($food, $restCat);
                                $tagClass = $dishTag === 'Non-Veg' ? 'nonveg' : ($dishTag === 'Dessert / Bakery' ? 'bakery' : 'veg');
                            ?>
                            <div class="card">
                                <img src="<?= htmlspecialchars($foodImg) ?>" alt="<?= htmlspecialchars($food['food_name']) ?>">
                                <div class="card-body">
                                    <div class="badges">
                                        <span class="badge <?= $tagClass ?>"><?= htmlspecialchars($dishTag) ?></span>
                                        <span class="badge">🔥 Popular<?= $orders > 0 ? " ({$orders} ordered)" : '' ?></span>
                                    </div>
                                    <h3><?= htmlspecialchars($food['food_name']) ?></h3>
                                    <p class="desc"><?= htmlspecialchars($food['description'] ?: 'Freshly prepared dish.') ?></p>
                                    <div class="card-footer">
                                        <span class="price">₹<?= number_format((float)$food['price'], 2) ?></span>
                                        <?php if ($isAvail): ?>
                                            <form method="POST" action="mycart.php" style="display:inline;">
                                                <input type="hidden" name="food_id" value="<?= (int)$food['id'] ?>">
                                                <input type="hidden" name="quantity" value="1">
                                                <button type="submit" name="add_to_cart" class="btn">+ Add</button>
                                            </form>
                                        <?php else: ?>
                                            <button type="button" class="btn" disabled>Unavailable</button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <h2 class="section-title">Full Menu (<?= count($menuItems) ?> Items)</h2>
                <div class="grid">
                    <?php foreach ($menuItems as $food): ?>
                        <?php
                            $qty = isset($food['quantity']) ? (int)$food['quantity'] : 1;
                            $isAvail = ((int)($food['is_available'] ?? 1) === 1) && ($qty > 0);
                            $orders = (int)($food['order_count'] ?? 0);
                            $foodImg = resolveRestPhoto($food['food_image'] ?? '');
                            $dishTag = inferDishTag($food, $restCat);
                            $tagClass = $dishTag === 'Non-Veg' ? 'nonveg' : ($dishTag === 'Dessert / Bakery' ? 'bakery' : 'veg');
                        ?>
                        <div class="card">
                            <img src="<?= htmlspecialchars($foodImg) ?>" alt="<?= htmlspecialchars($food['food_name']) ?>">
                            <div class="card-body">
                                <div class="badges">
                                    <span class="badge <?= $tagClass ?>"><?= htmlspecialchars($dishTag) ?></span>
                                    <?php if ($orders >= 5): ?>
                                        <span class="badge">🔥 <?= $orders ?> ordered</span>
                                    <?php endif; ?>
                                </div>
                                <h3><?= htmlspecialchars($food['food_name']) ?></h3>
                                <p class="desc"><?= htmlspecialchars($food['description'] ?: 'Freshly prepared dish.') ?></p>
                                <div class="card-footer">
                                    <span class="price">₹<?= number_format((float)$food['price'], 2) ?></span>
                                    <?php if ($isAvail): ?>
                                        <form method="POST" action="mycart.php" style="display:inline;">
                                            <input type="hidden" name="food_id" value="<?= (int)$food['id'] ?>">
                                            <input type="hidden" name="quantity" value="1">
                                            <button type="submit" name="add_to_cart" class="btn">+ Add</button>
                                        </form>
                                    <?php else: ?>
                                        <button type="button" class="btn" disabled>Unavailable</button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

        <?php else: ?>
            <div class="page-head">
                <div>
                    <h1>Restaurants &amp; Menus</h1>
                    <p><?= count($filteredRestaurants) ?> restaurant(s) found</p>
                </div>
                <a href="index.php" class="btn btn-outline">← Back to Home</a>
            </div>

            <div class="cat-tabs">
                <?php foreach ($categories as $cat): ?>
                    <?php
                        $qs = ['category' => $cat];
                        if ($locationFilter !== '') { $qs['location'] = $locationFilter; }
                        if ($search !== '') { $qs['q'] = $search; }
                    ?>
                    <a href="restaurant.php?<?= htmlspecialchars(http_build_query($qs)) ?>"
                       class="cat-tab <?= strcasecmp($categoryFilter, $cat) === 0 ? 'active' : '' ?>">
                        <?= htmlspecialchars($cat) ?>
                    </a>
                <?php endforeach; ?>
            </div>

            <form class="filter-bar" method="GET" action="restaurant.php">
                <input type="hidden" name="category" value="<?= htmlspecialchars($categoryFilter) ?>">
                <select name="location" aria-label="Filter by location">
                    <option value="">All Locations</option>
                    <?php foreach ($locations as $loc): ?>
                        <option value="<?= htmlspecialchars($loc) ?>" <?= strcasecmp($locationFilter, $loc) === 0 ? 'selected' : '' ?>>
                            <?= htmlspecialchars($loc) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <input type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search restaurant, category, location, or dish...">
                <button type="submit" class="btn">Search</button>
                <?php if ($search !== '' || $locationFilter !== '' || strcasecmp($categoryFilter, 'All') !== 0): ?>
                    <a href="restaurant.php" class="btn btn-outline">Reset</a>
                <?php endif; ?>
            </form>

            <?php if (empty($filteredRestaurants)): ?>
                <div class="empty-box">No restaurants matched your selected category, location, or search.</div>
            <?php else: ?>
                <div class="grid">
                    <?php foreach ($filteredRestaurants as $rest): ?>
                        <?php
                            $restImg = resolveRestPhoto($rest['banner_image'] ?? '');
                            $restOrders = (int)($rest['total_orders'] ?? 0);
                            $dishCount = (int)($rest['dish_count'] ?? 0);
                            $catName = (string)$rest['resolved_category'];
                            $catBadgeClass = $catName === 'Pure Veg' ? 'veg' : ($catName === 'Non-Veg' ? 'nonveg' : ($catName === 'Bakery & Desserts' ? 'bakery' : 'both'));
                        ?>
                        <div class="card">
                            <img src="<?= htmlspecialchars($restImg) ?>" alt="<?= htmlspecialchars($rest['name']) ?>">
                            <div class="card-body">
                                <div class="badges">
                                    <span class="badge <?= $catBadgeClass ?>"><?= htmlspecialchars($catName) ?></span>
                                    <span class="badge"><?= $dishCount ?> items</span>
                                    <span class="badge">★ <?= htmlspecialchars($rest['rating'] ?? '4.5') ?></span>
                                    <?php if ($restOrders > 0): ?>
                                        <span class="badge">🔥 <?= $restOrders ?> orders</span>
                                    <?php endif; ?>
                                </div>
                                <h3><?= htmlspecialchars($rest['name']) ?></h3>
                                <p class="meta">
                                    <?= htmlspecialchars($rest['cuisine'] ?? '') ?>
                                    <?= !empty($rest['location']) ? ' • <strong>' . htmlspecialchars($rest['location']) . '</strong>' : '' ?>
                                </p>
                                <p class="desc"><?= htmlspecialchars($rest['description'] ?: 'Freshly prepared dishes.') ?></p>
                                <div class="card-footer">
                                    <a href="restaurant.php?id=<?= (int)$rest['id'] ?>" class="btn">View Menu</a>
                                    <a href="reservation.php?slot=day" class="btn btn-outline">Book Table</a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <?php if (is_file(__DIR__ . '/selection_banner.php')) { include 'selection_banner.php'; } ?>
</body>
</html>