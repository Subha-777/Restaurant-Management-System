<?php
session_start();
require_once 'Configure.php';
include 'media_helper.php';

if (!isset($_SESSION['user_id']) && !isset($_SESSION['guest_id'])) {
    $_SESSION['guest_id'] = uniqid("guest_", true);
}

$user_id = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$guest_id = isset($_SESSION['guest_id']) ? (string)$_SESSION['guest_id'] : null;

function resolveDbAsset(?string $path, string $fallback = '../assets/images/Biryani.webp'): string {
    $clean = trim((string)$path);
    if ($clean === '') {
        return $fallback;
    }
    if (preg_match('#^(https?://|\.\./|/UG_PROJECT/)#i', $clean)) {
        return $clean;
    }
    $normalized = preg_replace('#^(?:\./|user/|assets/images/|food/|table/)#i', '', $clean);
    return '../assets/images/' . ltrim($normalized, '/');
}

// Allowed locations only
$allowedLocations = [
    'Tirunelveli',
    'Palayamkottai',
    'Junction',
    'Town',
    'Perumalpuram',
    'KTC Nagar',
    'NGO Colony',
    'Mukkudal'
];

$search = isset($_GET['q']) ? trim($_GET['q']) : '';
$cityFilter = isset($_GET['city']) ? trim($_GET['city']) : '';
if ($cityFilter !== '') {
    $matchedAllowed = '';
    foreach ($allowedLocations as $loc) {
        if (strcasecmp($cityFilter, $loc) === 0) {
            $matchedAllowed = $loc;
            break;
        }
    }
    $cityFilter = $matchedAllowed;
}

$modeFilter = isset($_GET['mode']) ? trim($_GET['mode']) : 'Delivery';
if (!in_array($modeFilter, ['Delivery', 'Dining Out', 'Nightlife'], true)) {
    $modeFilter = 'Delivery';
}

// Fetch all restaurants from database + aggregate real order counts from food_items
$restaurants = [];
$restSql = "
    SELECT r.*,
           COALESCE(SUM(COALESCE(f.order_count, 0)), 0) AS total_orders,
           COUNT(f.id) AS menu_count
    FROM restaurants r
    LEFT JOIN food_items f ON f.restaurant_id = r.id
    GROUP BY r.id
    ORDER BY total_orders DESC, r.is_featured DESC, r.is_new DESC, r.rating DESC, r.name ASC
";
$restRes = $conn->query($restSql);
if ($restRes) {
    $restaurants = $restRes->fetch_all(MYSQLI_ASSOC);
}

// Filter restaurants by selected allowed location, mode, and search query
$filteredRestaurants = array_values(array_filter($restaurants, function ($r) use ($cityFilter, $search, $modeFilter, $conn) {
    $loc = trim((string)($r['location'] ?? ''));

    if ($cityFilter !== '') {
        if (stripos($loc, $cityFilter) === false) {
            return false;
        }
    }

    if (!empty($r['service_mode'])) {
        if (stripos((string)$r['service_mode'], $modeFilter) === false) {
            return false;
        }
    } elseif ($modeFilter === 'Nightlife') {
        $hayMode = strtolower((string)($r['name'] ?? '') . ' ' . (string)($r['cuisine'] ?? '') . ' ' . (string)($r['description'] ?? ''));
        if (!preg_match('/night|lounge|grill|bbq|bar|late/', $hayMode)) {
            return false;
        }
    }

    if ($search !== '') {
        $hay = strtolower(
            (string)($r['name'] ?? '') . ' ' .
            (string)($r['cuisine'] ?? '') . ' ' .
            $loc . ' ' .
            (string)($r['description'] ?? '')
        );
        if (stripos($hay, $search) === false) {
            $rid = (int)$r['id'];
            $like = '%' . $search . '%';
            $mStmt = $conn->prepare("SELECT 1 FROM food_items WHERE restaurant_id = ? AND food_name LIKE ? LIMIT 1");
            if ($mStmt) {
                $mStmt->bind_param("is", $rid, $like);
                $mStmt->execute();
                $matchedDish = (bool)$mStmt->get_result()->fetch_row();
                $mStmt->close();
                if (!$matchedDish) {
                    return false;
                }
            } else {
                return false;
            }
        }
    }

    return true;
}));

// Fetch dishes from database ordered by actual order_count
$foods = [];
$popSql = "
    SELECT f.*, r.name AS restaurant_name, r.id AS rest_id, r.location
    FROM food_items f
    LEFT JOIN restaurants r ON f.restaurant_id = r.id
    ORDER BY COALESCE(f.order_count, 0) DESC, f.is_available DESC, f.id ASC
";
$popRes = $conn->query($popSql);
if ($popRes) {
    $foods = $popRes->fetch_all(MYSQLI_ASSOC);
}

if ($search !== '' || $cityFilter !== '') {
    $foods = array_values(array_filter($foods, function ($f) use ($search, $cityFilter) {
        $fLoc = (string)($f['location'] ?? '');
        if ($cityFilter !== '' && stripos($fLoc, $cityFilter) === false) {
            return false;
        }
        if ($search !== '') {
            $hay = strtolower(
                (string)($f['food_name'] ?? '') . ' ' .
                (string)($f['description'] ?? '') . ' ' .
                (string)($f['restaurant_name'] ?? '')
            );
            if (stripos($hay, $search) === false) {
                return false;
            }
        }
        return true;
    }));
}

// Inspiration categories (quick dish search)
$inspirationItems = [
    ['label' => 'Biryani', 'query' => 'Biryani', 'img' => '../assets/images/Biryani.webp'],
    ['label' => 'Pizza', 'query' => 'Pizza', 'img' => '../assets/images/pizza.jpg'],
    ['label' => 'Burger', 'query' => 'Burger', 'img' => '../assets/images/burger.jpeg'],
    ['label' => 'Dosa', 'query' => 'Dosa', 'img' => '../assets/images/dosa.webp'],
    ['label' => 'Shawarma', 'query' => 'Shawarma', 'img' => '../assets/images/chicken shawarma.jpeg'],
    ['label' => 'Cake & Pastry', 'query' => 'Cake', 'img' => '../assets/images/berrycake.jpg'],
    ['label' => 'Salad', 'query' => 'Salad', 'img' => '../assets/images/fruitsalad.jpg'],
    ['label' => 'Ice Cream', 'query' => 'Ice Cream', 'img' => '../assets/images/strawberry-ice-cream.jpg'],
];

// Live cart count & subtotal
$cartCount = 0;
$cartSubtotal = 0.0;
if ($user_id) {
    $cStmt = $conn->prepare("
        SELECT COALESCE(SUM(c.quantity), 0) AS cnt, COALESCE(SUM(c.quantity * f.price), 0) AS sub
        FROM cart c JOIN food_items f ON c.food_item_id = f.id
        WHERE c.user_id = ?
    ");
    if ($cStmt) {
        $cStmt->bind_param("i", $user_id);
        $cStmt->execute();
        $cSum = $cStmt->get_result()->fetch_assoc();
        $cStmt->close();
        $cartCount = (int)($cSum['cnt'] ?? 0);
        $cartSubtotal = (float)($cSum['sub'] ?? 0);
    }
} elseif ($guest_id) {
    $cStmt = $conn->prepare("
        SELECT COALESCE(SUM(c.quantity), 0) AS cnt, COALESCE(SUM(c.quantity * f.price), 0) AS sub
        FROM cart c JOIN food_items f ON c.food_item_id = f.id
        WHERE c.guest_id = ?
    ");
    if ($cStmt) {
        $cStmt->bind_param("s", $guest_id);
        $cStmt->execute();
        $cSum = $cStmt->get_result()->fetch_assoc();
        $cStmt->close();
        $cartCount = (int)($cSum['cnt'] ?? 0);
        $cartSubtotal = (float)($cSum['sub'] ?? 0);
    }
}

// Fetch feedback testimonials from DB
$testimonials = [];
$fbResult = $conn->query("SELECT username, feedback, rating FROM feedback ORDER BY id DESC LIMIT 6");
if ($fbResult) {
    $testimonials = $fbResult->fetch_all(MYSQLI_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Delicious Bites — Restaurants, Popular Dishes &amp; Table Booking</title>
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
            --danger: #ef4444;
            --border: rgba(255, 255, 255, 0.12);
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }
        html { scroll-behavior: smooth; }

        body {
            font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
            background:
                radial-gradient(circle at 85% 8%, rgba(245, 158, 11, 0.16), transparent 42%),
                radial-gradient(circle at 12% 35%, rgba(251, 191, 36, 0.08), transparent 45%),
                var(--bg);
            color: var(--text-soft);
            line-height: 1.55;
            min-height: 100vh;
            padding-bottom: <?= $cartCount > 0 ? '100px' : '32px' ?>;
        }

        .container { width: 100%; max-width: 1200px; margin: 0 auto; padding: 0 20px; }

        .hero-section { padding-top: 28px; }

        .hero-box {
            border-radius: 24px;
            overflow: hidden;
            border: 1px solid rgba(251, 191, 36, 0.24);
            background:
                linear-gradient(125deg, rgba(18, 16, 14, 0.92) 15%, rgba(27, 23, 20, 0.78) 60%, rgba(18, 16, 14, 0.94) 100%),
                url('../assets/images/Biryani.webp') center/cover no-repeat;
            padding: 48px 28px;
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.55);
            animation: heroReveal 0.65s cubic-bezier(0.22, 1, 0.36, 1) both;
        }

        @keyframes heroReveal {
            from { opacity: 0; transform: translateY(16px) scale(0.99); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }

        .hero-eyebrow {
            display: inline-flex;
            padding: 6px 14px;
            border-radius: 999px;
            background: rgba(245, 158, 11, 0.16);
            border: 1px solid rgba(251, 191, 36, 0.35);
            color: var(--accent-bright);
            font-size: 0.82rem;
            font-weight: 700;
            margin-bottom: 14px;
        }

        .hero-box h1 {
            font-size: clamp(1.9rem, 4vw, 3rem);
            color: #ffffff;
            line-height: 1.15;
            max-width: 780px;
            margin-bottom: 12px;
        }

        .hero-box h1 em { font-style: normal; color: var(--accent-bright); }
        .hero-box p { color: var(--muted); max-width: 680px; font-size: 1rem; margin-bottom: 24px; }
        .hero-cta-row { display: flex; flex-wrap: wrap; gap: 12px; }

        .discovery-bar {
            margin-top: 22px;
            background: rgba(27, 23, 20, 0.92);
            border: 1px solid var(--border);
            border-radius: 20px;
            padding: 16px;
            box-shadow: 0 14px 36px rgba(0, 0, 0, 0.35);
        }

        .mode-tabs { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; }

        .mode-tab {
            padding: 9px 18px;
            border-radius: 999px;
            background: var(--surface-2);
            border: 1px solid var(--border);
            color: var(--muted);
            text-decoration: none;
            font-weight: 700;
            font-size: 0.9rem;
            transition: all 0.22s ease;
        }

        .mode-tab.active, .mode-tab:hover {
            background: var(--accent-soft);
            border-color: var(--accent-bright);
            color: var(--accent-bright);
        }

        .search-row { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }

        .search-row select, .search-row input {
            background: var(--surface-2);
            border: 1px solid var(--border);
            color: #ffffff;
            padding: 11px 14px;
            border-radius: 12px;
            font-size: 0.94rem;
            outline: none;
        }

        .search-row input { flex: 1; min-width: 210px; }

        .location-status {
            margin-top: 10px;
            font-size: 0.85rem;
            color: var(--accent-bright);
            min-height: 18px;
        }

        .btn {
            background: linear-gradient(135deg, var(--accent-bright), var(--accent));
            color: #14100c;
            text-decoration: none;
            padding: 11px 18px;
            border-radius: 11px;
            font-weight: 700;
            font-size: 0.92rem;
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

        section { padding: 46px 0; }

        .section-top {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: baseline;
            gap: 10px;
            margin-bottom: 22px;
        }

        .section-top h2 { font-size: 1.55rem; color: #ffffff; }
        .section-top p { color: var(--muted); font-size: 0.93rem; }

        .circle-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(125px, 1fr));
            gap: 16px;
        }

        .circle-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 18px;
            padding: 16px 10px;
            text-align: center;
            text-decoration: none;
            color: #ffffff;
            transition: transform 0.25s ease, border-color 0.25s ease;
        }

        .circle-card:hover { transform: translateY(-5px); border-color: rgba(251, 191, 36, 0.55); }

        .circle-card img {
            width: 78px;
            height: 78px;
            border-radius: 50%;
            object-fit: cover;
            margin: 0 auto 10px;
            display: block;
            border: 2px solid rgba(251, 191, 36, 0.35);
        }

        .circle-card span { font-weight: 700; font-size: 0.9rem; display: block; }

        .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(275px, 1fr)); gap: 22px; }
        .grid-3 { display: grid; grid-template-columns: repeat(auto-fit, minmax(295px, 1fr)); gap: 22px; }

        .card {
            background: linear-gradient(175deg, rgba(37, 32, 28, 0.72), var(--surface) 45%);
            border: 1px solid var(--border);
            border-radius: 20px;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            transition: transform 0.26s ease, border-color 0.25s ease, box-shadow 0.26s ease;
        }

        .card:hover {
            transform: translateY(-6px);
            border-color: rgba(251, 191, 36, 0.55);
            box-shadow: 0 18px 36px rgba(0, 0, 0, 0.45);
        }

        .card img { width: 100%; height: 182px; object-fit: cover; display: block; }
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

        .badge.new { background: rgba(56, 189, 248, 0.16); color: #7dd3fc; }
        .badge.avail { background: rgba(34, 197, 94, 0.16); color: #4ade80; }
        .badge.soldout { background: rgba(239, 68, 68, 0.16); color: #f87171; }

        .card h3 { font-size: 1.14rem; color: #ffffff; margin-bottom: 6px; }
        .meta { color: var(--muted); font-size: 0.87rem; margin-bottom: 8px; }
        .desc { color: var(--text-soft); opacity: 0.92; font-size: 0.9rem; margin-bottom: 14px; flex: 1; }

        .rest-link { color: var(--accent-bright); text-decoration: none; font-weight: 600; }
        .rest-link:hover { text-decoration: underline; }

        .card-footer { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-top: auto; }
        .price { font-weight: 700; color: var(--accent-bright); font-size: 1.06rem; }

        .modern-panel {
            background: linear-gradient(150deg, var(--surface-2), var(--surface));
            border: 1px solid var(--border);
            border-radius: 20px;
            padding: 26px;
        }

        .modern-panel h3 { color: #ffffff; font-size: 1.18rem; margin-bottom: 8px; }
        .modern-panel p { color: var(--muted); font-size: 0.93rem; }

        .empty-note {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 24px;
            color: var(--muted);
        }

        .popup {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 100;
            background: rgba(0, 0, 0, 0.72);
            justify-content: center;
            align-items: center;
        }

        .popup-content {
            background: var(--surface);
            color: #ffffff;
            border: 1px solid var(--border);
            padding: 24px;
            border-radius: 16px;
            text-align: center;
            width: 320px;
        }

        .popup-content button {
            margin: 12px 6px 0;
            padding: 10px 18px;
            border: none;
            background: var(--danger);
            color: #ffffff;
            border-radius: 8px;
            font-weight: 700;
            cursor: pointer;
        }

        .popup-content button:nth-child(2) { background: var(--success); color: #0f172a; }

        footer {
            border-top: 1px solid var(--border);
            padding: 26px 0;
            text-align: center;
            color: var(--muted);
            font-size: 0.9rem;
            margin-top: 24px;
        }
    </style>
</head>
<body>
    <?php include 'sidenav.php'; ?>

    <div id="loginPopup" class="popup">
        <div class="popup-content">
            <p>You need to log in first.</p>
            <button type="button" onclick="redirectToLogin()">Login Here</button>
            <button type="button" onclick="closePopup()">Cancel</button>
        </div>
    </div>

    <section class="hero-section">
        <div class="container">
            <div class="hero-box">
                <div class="hero-eyebrow">✦ Tirunelveli • Palayamkottai • Junction • Town • Perumalpuram • KTC Nagar • NGO Colony • Mukkudal</div>
                <h1>Discover Local Restaurants &amp; Dishes Ordered by <em>Diners Like You</em></h1>
                <p>
                    Browse restaurants from your database across Tirunelveli, Palayamkottai, Junction, Town, Perumalpuram,
                    KTC Nagar, NGO Colony, and Mukkudal—with order-driven recommendations and day or night table booking.
                </p>
                <div class="hero-cta-row">
                    <a href="#restaurants" class="btn">Explore Restaurants</a>
                    <a href="#popular-menu" class="btn btn-outline">Popular Dishes</a>
                    <a href="reservation.php?slot=day" class="btn btn-outline">☀️ Day Table</a>
                    <a href="reservation.php?slot=night" class="btn btn-outline">🌙 Night Table</a>
                </div>
            </div>

            <div class="discovery-bar">
                <div class="mode-tabs">
                    <a href="index.php?mode=Delivery<?= $cityFilter !== '' ? '&city=' . urlencode($cityFilter) : '' ?>"
                       class="mode-tab <?= $modeFilter === 'Delivery' ? 'active' : '' ?>">🛵 Delivery</a>
                    <a href="reservation.php?slot=day" class="mode-tab">🍽️ Dining Out (Day)</a>
                    <a href="reservation.php?slot=night" class="mode-tab">🥂 Nightlife (Night)</a>
                </div>

                <form class="search-row" method="GET" action="index.php" id="discoveryForm">
                    <input type="hidden" name="mode" value="<?= htmlspecialchars($modeFilter) ?>">
                    <select name="city" id="citySelect" aria-label="Select location">
                        <option value="">All Locations</option>
                        <?php foreach ($allowedLocations as $loc): ?>
                            <option value="<?= htmlspecialchars($loc) ?>" <?= strcasecmp($cityFilter, $loc) === 0 ? 'selected' : '' ?>>
                                <?= htmlspecialchars($loc) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" class="btn btn-outline" onclick="detectNearbyLocation()">
                        📍 Use My Location
                    </button>
                    <input type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search restaurant, location, cuisine, or dish...">
                    <button type="submit" class="btn">Search</button>
                    <?php if ($search !== '' || $cityFilter !== ''): ?>
                        <a href="index.php" class="btn btn-outline">Reset</a>
                    <?php endif; ?>
                </form>
                <div class="location-status" id="locationStatus"></div>
            </div>
        </div>
    </section>

    <!-- Inspiration for Your First Order -->
    <section id="inspiration">
        <div class="container">
            <div class="section-top">
                <div>
                    <h2>Inspiration for Your First Order</h2>
                    <p>Tap a dish category to filter popular items and restaurants</p>
                </div>
            </div>
            <div class="circle-grid">
                <?php foreach ($inspirationItems as $insp): ?>
                    <a href="index.php?q=<?= urlencode($insp['query']) ?><?= $cityFilter !== '' ? '&city=' . urlencode($cityFilter) : '' ?>#popular-menu" class="circle-card">
                        <img src="<?= htmlspecialchars(resolveDbAsset($insp['img'])) ?>" alt="<?= htmlspecialchars($insp['label']) ?>">
                        <span><?= htmlspecialchars($insp['label']) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- Recommended & Most-Ordered Restaurants from DB -->
    <section id="restaurants">
        <div class="container">
            <div class="section-top">
                <div>
                    <h2>Recommended &amp; Popular Restaurants<?= $cityFilter !== '' ? ' in ' . htmlspecialchars($cityFilter) : '' ?></h2>
                    <p><?= count($filteredRestaurants) ?> restaurant(s) from database • Ranked by orders, featured status &amp; rating</p>
                </div>
                <a href="restaurant.php" class="rest-link">All Restaurants →</a>
            </div>

            <?php if (empty($filteredRestaurants)): ?>
                <div class="empty-note">
                    No restaurants in your database matched this filter. Check or add rows in your <code>restaurants</code> table with locations such as Tirunelveli, Palayamkottai, Junction, Town, Perumalpuram, KTC Nagar, NGO Colony, or Mukkudal.
                </div>
            <?php else: ?>
                <div class="grid">
                    <?php foreach ($filteredRestaurants as $rest): ?>
                        <?php $restOrders = (int)($rest['total_orders'] ?? 0); ?>
                        <div class="card">
                            <img src="<?= htmlspecialchars(resolveDbAsset($rest['banner_image'] ?? '', '../assets/images/first.webp')) ?>" alt="<?= htmlspecialchars($rest['name']) ?>">
                            <div class="card-body">
                                <div class="badges">
                                    <?php if ((int)($rest['is_featured'] ?? 0) === 1 || $restOrders >= 15): ?>
                                        <span class="badge">Recommended</span>
                                    <?php endif; ?>
                                    <?php if ((int)($rest['is_new'] ?? 0) === 1): ?>
                                        <span class="badge new">New Spot</span>
                                    <?php endif; ?>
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
                                    <a href="reservation.php?slot=<?= $modeFilter === 'Nightlife' ? 'night' : 'day' ?>" class="btn btn-outline">Book Table</a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Popular & Recommended Dishes from DB -->
    <section id="popular-menu">
        <div class="container">
            <div class="section-top">
                <div>
                    <h2>Popular &amp; Recommended Dishes</h2>
                    <p>Frequently ordered favorites across your restaurants</p>
                </div>
                <a href="menu.php" class="rest-link">View All Menu →</a>
            </div>

            <?php if (empty($foods)): ?>
                <div class="empty-note">No dishes found in <code>food_items</code> for this filter.</div>
            <?php else: ?>
                <div class="grid">
                    <?php foreach (array_slice($foods, 0, 8) as $food): ?>
                        <?php
                            $qty = isset($food['quantity']) ? (int)$food['quantity'] : 1;
                            $isAvail = ((int)($food['is_available'] ?? 1) === 1) && ($qty > 0);
                            $orders = (int)($food['order_count'] ?? 0);
                        ?>
                        <div class="card">
                            <img src="<?= htmlspecialchars(resolveDbAsset($food['food_image'] ?? '', '../assets/images/idlywithdosa.webp')) ?>" alt="<?= htmlspecialchars($food['food_name']) ?>">
                            <div class="card-body">
                                <div class="badges">
                                    <?php if ($orders >= 5): ?>
                                        <span class="badge">🔥 Popular (<?= $orders ?> orders)</span>
                                    <?php else: ?>
                                        <span class="badge">Recommended</span>
                                    <?php endif; ?>
                                    <span class="badge <?= $isAvail ? 'avail' : 'soldout' ?>">
                                        <?= $isAvail ? 'Available' : 'Sold Out' ?>
                                    </span>
                                </div>
                                <h3><?= htmlspecialchars($food['food_name']) ?></h3>
                                <?php if (!empty($food['restaurant_name'])): ?>
                                    <p class="meta">
                                        From <a class="rest-link" href="restaurant.php?id=<?= (int)$food['rest_id'] ?>">
                                            <?= htmlspecialchars($food['restaurant_name']) ?>
                                        </a>
                                        <?= !empty($food['location']) ? ' • ' . htmlspecialchars($food['location']) : '' ?>
                                    </p>
                                <?php endif; ?>
                                <p class="desc"><?= htmlspecialchars($food['description'] ?: 'Freshly prepared signature dish.') ?></p>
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
        </div>
    </section>

    <!-- Day & Night Dining Reservations + About & Contact -->
    <section id="dining-slots">
        <div class="container">
            <div class="section-top">
                <div>
                    <h2>Day Dining &amp; Nightlife Table Booking</h2>
                    <p>Book daytime tables or evening/nightlife slots</p>
                </div>
            </div>
            <div class="grid-3">
                <div class="modern-panel">
                    <div class="badges"><span class="badge avail">Daytime Slot</span></div>
                    <h3>Day Table Reservation</h3>
                    <p>Reserve tables for daytime dining, family meals, and lunch hours.</p>
                    <div style="margin-top: 18px;">
                        <a href="reservation.php?slot=day" class="btn">Reserve Day Table →</a>
                    </div>
                </div>

                <div class="modern-panel">
                    <div class="badges"><span class="badge">Nightlife Slot</span></div>
                    <h3>Night Table Reservation</h3>
                    <p>Reserve tables for evening and late-night dining experiences.</p>
                    <div style="margin-top: 18px;">
                        <a href="reservation.php?slot=night" class="btn">Reserve Night Table →</a>
                    </div>
                </div>

                <div id="about" class="modern-panel">
                    <div class="badges"><span class="badge new">About &amp; Contact</span></div>
                    <h3>Visit &amp; Reach Us</h3>
                    <p>Serving Tirunelveli, Palayamkottai, Junction, Town, Perumalpuram, KTC Nagar, NGO Colony &amp; Mukkudal.</p>
                    <p style="margin-top:8px;">Phone: +91 98765 43210 • Email: support@deliciousbites.in • Open Daily 8:00 AM – 11:30 PM</p>
                    <div style="margin-top: 16px; display:flex; gap:10px; flex-wrap:wrap;">
                        <a href="order.php" class="btn btn-outline">Past Orders</a>
                        <a href="#" onclick="checkLogin(event)" class="btn btn-outline">Feedback</a>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Feedback / Testimonials -->
    <?php if (!empty($testimonials)): ?>
    <section id="testimonials">
        <div class="container">
            <div class="section-top">
                <div>
                    <h2>Loved by Diners</h2>
                    <p>Reviews submitted by customers</p>
                </div>
                <a href="#" onclick="checkLogin(event)" class="rest-link">Share Your Feedback →</a>
            </div>
            <div class="grid">
                <?php foreach ($testimonials as $fb): ?>
                    <div class="card">
                        <div class="card-body">
                            <div class="badges">
                                <span class="badge">★ <?= (int)($fb['rating'] ?? 5) ?>/5</span>
                            </div>
                            <p class="desc">"<?= htmlspecialchars($fb['feedback']) ?>"</p>
                            <p class="meta">— <?= htmlspecialchars($fb['username'] ?: 'Diner') ?></p>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>


    <footer>
        <div class="container">
            <p>&copy; 2026 Delicious Bites. All rights reserved.</p>
        </div>
    </footer>
        <?php include 'selection_banner.php'; ?>
    <script>
        const allowedAreaCoords = [
            { name: 'Tirunelveli', lat: 8.7139, lng: 77.7567 },
            { name: 'Palayamkottai', lat: 8.7274, lng: 77.7499 },
            { name: 'Junction', lat: 8.7285, lng: 77.7098 },
            { name: 'Town', lat: 8.7186, lng: 77.7375 },
            { name: 'Perumalpuram', lat: 8.7128, lng: 77.7689 },
            { name: 'KTC Nagar', lat: 8.7042, lng: 77.7540 },
            { name: 'NGO Colony', lat: 8.7365, lng: 77.7620 },
            { name: 'Mukkudal', lat: 8.7897, lng: 77.5236 }
        ];

        function detectNearbyLocation() {
            const statusEl = document.getElementById('locationStatus');
            const selectEl = document.getElementById('citySelect');
            const formEl = document.getElementById('discoveryForm');

            if (!navigator.geolocation) {
                statusEl.textContent = 'Geolocation is not supported in this browser. Pick a location from the dropdown.';
                return;
            }

            statusEl.textContent = 'Checking your current location...';

            navigator.geolocation.getCurrentPosition(
                (pos) => {
                    const { latitude, longitude } = pos.coords;
                    let closest = allowedAreaCoords[0];
                    let minDist = Math.pow(latitude - closest.lat, 2) + Math.pow(longitude - closest.lng, 2);

                    for (let i = 1; i < allowedAreaCoords.length; i++) {
                        const area = allowedAreaCoords[i];
                        const d = Math.pow(latitude - area.lat, 2) + Math.pow(longitude - area.lng, 2);
                        if (d < minDist) {
                            minDist = d;
                            closest = area;
                        }
                    }

                    for (let i = 0; i < selectEl.options.length; i++) {
                        if (selectEl.options[i].value.toLowerCase() === closest.name.toLowerCase()) {
                            selectEl.selectedIndex = i;
                            break;
                        }
                    }

                    statusEl.textContent = `Nearest location matched: ${closest.name}`;
                    formEl.submit();
                },
                () => {
                    statusEl.textContent = 'Location permission was declined or unavailable. Choose a location from the dropdown.';
                },
                { timeout: 8000 }
            );
        }

        function checkLogin(event) {
            event.preventDefault();
            const isLoggedIn = <?= isset($_SESSION['user_id']) ? 'true' : 'false'; ?>;
            if (isLoggedIn) {
                window.location.href = "feedback.php";
            } else {
                document.getElementById("loginPopup").style.display = "flex";
            }
        }

        function closePopup() { document.getElementById("loginPopup").style.display = "none"; }
        function redirectToLogin() { window.location.href = "login.php"; }
    </script>
</body>
</html>