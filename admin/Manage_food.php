<?php
session_start();
if (empty($_SESSION['admin_logged_in'])) {
    header('Location: alogin.php');
    exit;
}
require_once __DIR__ . '/Configure.php';
if (is_file(__DIR__ . '/../user/media_helper.php')) {
    require_once __DIR__ . '/../user/media_helper.php';
}

if (empty($_SESSION['manage_food_csrf'])) {
    $_SESSION['manage_food_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string)$_SESSION['manage_food_csrf'];
$flash = (string)($_SESSION['manage_food_flash'] ?? '');
$flashType = (string)($_SESSION['manage_food_flash_type'] ?? 'success');
unset($_SESSION['manage_food_flash'], $_SESSION['manage_food_flash_type']);

function foodEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function foodFlash(string $message, string $type = 'success'): void
{
    $_SESSION['manage_food_flash'] = $message;
    $_SESSION['manage_food_flash_type'] = $type;
    header('Location: ' . basename((string)($_SERVER['PHP_SELF'] ?? 'Manage_food.php')));
    exit;
}

function saveFoodImage(array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('Choose an image file to upload.');
    if ((int)$file['size'] > 5 * 1024 * 1024) throw new RuntimeException('Food images must be 5 MB or smaller.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $extensions = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'];
    if (!isset($extensions[$mime])) throw new RuntimeException('Use a JPG, PNG or WebP image.');
    $directory = __DIR__ . '/../assets/images';
    if (!is_dir($directory) || !is_writable($directory)) throw new RuntimeException('The restaurant image folder is not writable.');
    $filename = 'food-' . bin2hex(random_bytes(12)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($file['tmp_name'], $directory . DIRECTORY_SEPARATOR . $filename)) throw new RuntimeException('The food image could not be saved.');
    return $filename;
}

function foodImageUrl(?string $path): string
{
    $path = trim((string)$path);
    if (function_exists('resolveRestaurantMedia')) {
        $resolved = resolveRestaurantMedia($path, '../assets/images/idly.jpg');
        if (preg_match('#^(images|assets/images)/#i', $resolved)) {
            return '../user/' . $resolved;
        }
        return $resolved;
    }
    if ($path === '') return '../assets/images/idly.jpg';
    if (preg_match('#^(https?://|/|\.\./)#i', $path)) return $path;
    return '../assets/images/' . rawurlencode(basename(str_replace('\\', '/', $path)));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf, $token)) foodFlash('Your session expired. Refresh and try again.', 'error');
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add_food' || $action === 'update_food') {
        $itemId = (int)($_POST['food_id'] ?? 0);
        $restaurantId = !empty($_POST['restaurant_id']) ? (int)$_POST['restaurant_id'] : null;
        $name = trim((string)($_POST['food_name'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $price = filter_var($_POST['price'] ?? null, FILTER_VALIDATE_FLOAT);
        $buyingPrice = filter_var($_POST['buying_price'] ?? null, FILTER_VALIDATE_FLOAT);
        $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
        $available = isset($_POST['is_available']) ? 1 : 0;
        $imagePath = trim((string)($_POST['food_image'] ?? ''));
        if ($name === '' || $description === '' || $price === false || $price < 0 || $buyingPrice === false || $buyingPrice < 0 || $quantity === false || $quantity < 0) foodFlash('Fill in the food details with valid prices and stock.', 'error');
        if ($action === 'update_food' && $itemId < 1) foodFlash('Choose a valid food item to edit.', 'error');
        if ($action === 'update_food' && $imagePath === '') {
            $previous = $conn->prepare('SELECT food_image FROM food_items WHERE id = ? LIMIT 1');
            if (!$previous) foodFlash('Could not load the current food image.', 'error');
            $previous->bind_param('i', $itemId); $previous->execute(); $oldFood = $previous->get_result()->fetch_assoc(); $previous->close();
            if (!$oldFood) foodFlash('Food item not found.', 'error');
            $imagePath = (string)$oldFood['food_image'];
        }
        if (isset($_FILES['food_image_file']) && ($_FILES['food_image_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try { $imagePath = saveFoodImage($_FILES['food_image_file']); }
            catch (Throwable $e) { foodFlash($e->getMessage(), 'error'); }
        }
        if ($action === 'add_food') {
            $stmt = $conn->prepare('INSERT INTO food_items (restaurant_id, food_name, description, price, buying_price, quantity, is_available, food_image) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            if (!$stmt) foodFlash('Could not prepare the new food item.', 'error');
            $stmt->bind_param('issddiis', $restaurantId, $name, $description, $price, $buyingPrice, $quantity, $available, $imagePath);
        } else {
            $stmt = $conn->prepare('UPDATE food_items SET restaurant_id = ?, food_name = ?, description = ?, price = ?, buying_price = ?, quantity = ?, is_available = ?, food_image = ? WHERE id = ?');
            if (!$stmt) foodFlash('Could not prepare the food item update.', 'error');
            $stmt->bind_param('issddiisi', $restaurantId, $name, $description, $price, $buyingPrice, $quantity, $available, $imagePath, $itemId);
        }
        $saved = $stmt->execute(); $stmt->close();
        if (!$saved) foodFlash('The food item could not be saved.', 'error');
        foodFlash($action === 'add_food' ? 'Food item added.' : 'Food item updated.');
    }

    $itemId = (int)($_POST['food_id'] ?? 0);
    if ($itemId < 1) foodFlash('Choose a valid food item.', 'error');

    if ($action === 'toggle_availability') {
        $newValue = isset($_POST['is_available']) ? (int)$_POST['is_available'] : -1;
        if (!in_array($newValue, [0, 1], true)) foodFlash('Invalid availability option.', 'error');
        if ($newValue === 1) {
            $check = $conn->prepare('SELECT quantity FROM food_items WHERE id = ? LIMIT 1');
            if (!$check) foodFlash('Could not check this item.', 'error');
            $check->bind_param('i', $itemId);
            $check->execute();
            $existing = $check->get_result()->fetch_assoc();
            $check->close();
            if (!$existing) foodFlash('Food item not found.', 'error');
            if ((int)$existing['quantity'] < 1) foodFlash('Add stock before making this item available.', 'error');
        }
        $stmt = $conn->prepare('UPDATE food_items SET is_available = ? WHERE id = ?');
        if (!$stmt) foodFlash('Could not update availability.', 'error');
        $stmt->bind_param('ii', $newValue, $itemId);
        $ok = $stmt->execute();
        $stmt->close();
        foodFlash($ok ? ($newValue ? 'Food item is available on the menu.' : 'Food item is hidden from the menu.') : 'Could not update availability.', $ok ? 'success' : 'error');
    }

    if ($action === 'hide_item') {
        $stmt = $conn->prepare('UPDATE food_items SET is_available = 0 WHERE id = ?');
        if (!$stmt) foodFlash('Could not hide this food item.', 'error');
        $stmt->bind_param('i', $itemId);
        $ok = $stmt->execute();
        $stmt->close();
        foodFlash($ok ? 'Food item hidden from the customer menu. Order history is preserved.' : 'Could not hide this item.', $ok ? 'success' : 'error');
    }

    foodFlash('Unknown food item action.', 'error');
}

$restaurantOptions = [];
$restaurantResult = $conn->query('SELECT id, name, cuisine FROM restaurants ORDER BY name ASC');
if ($restaurantResult) $restaurantOptions = $restaurantResult->fetch_all(MYSQLI_ASSOC);

$foods = [];
$pageError = '';
try {
    $result = $conn->query(
        "SELECT f.id, f.restaurant_id, f.food_name, f.description, f.quantity, f.is_available,
                f.order_count, f.buying_price, f.price, f.food_image,
                r.name AS restaurant_name, r.cuisine, r.category
         FROM food_items f
         LEFT JOIN restaurants r ON r.id = f.restaurant_id
         ORDER BY f.id DESC"
    );
    if (!$result) throw new RuntimeException('Could not load food items.');
    $foods = $result->fetch_all(MYSQLI_ASSOC);
} catch (Throwable $e) {
    $pageError = $e->getMessage();
}

$totalItems = count($foods);
$availableItems = $lowStockItems = $unavailableItems = 0;
foreach ($foods as $food) {
    $qty = (int)$food['quantity'];
    if ((int)$food['is_available'] === 1 && $qty > 0) $availableItems++;
    else $unavailableItems++;
    if ($qty <= 5 || (int)$food['is_available'] !== 1) $lowStockItems++;
}
$adminPageHeading = 'Manage Food Items';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Manage Food | DineSphere Admin</title>
<style>
:root{--bg:#12100e;--surface:#1b1714;--surface2:#25201c;--text:#f5f2ed;--muted:#c2b8ae;--accent:#f59e0b;--bright:#fbbf24;--soft:rgba(245,158,11,.13);--border:rgba(255,255,255,.1);--green:#74dfa2;--red:#ff8585;--shadow:0 18px 50px rgba(0,0,0,.24)}*{box-sizing:border-box}body{margin:0;min-height:100vh;background:radial-gradient(ellipse at 83% 0%,rgba(245,158,11,.13),transparent 35%),var(--bg);color:var(--text);font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}.page{width:min(1460px,calc(100% - 44px));margin:38px auto 64px}.heading{display:flex;justify-content:space-between;align-items:flex-end;gap:18px;margin-bottom:22px}.eyebrow{color:var(--bright);font-size:12px;font-weight:850;letter-spacing:2px;text-transform:uppercase}.heading h1{margin:7px 0;font-size:clamp(31px,4vw,43px);letter-spacing:-1.2px}.heading h1 span{color:var(--bright)}.heading p{margin:0;color:var(--muted)}.btn-add{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:43px;padding:10px 15px;border:1px solid rgba(255,186,27,.28);border-radius:11px;background:linear-gradient(135deg,#ffc52f,#f59e0b);color:#18120a;text-decoration:none;font-size:13px;font-weight:850;transition:.2s}.btn-add:hover{filter:brightness(1.08);transform:translateY(-2px);box-shadow:0 10px 24px rgba(245,158,11,.2)}.notice{margin:0 0 17px;padding:12px 14px;border:1px solid rgba(116,223,162,.25);border-radius:12px;background:rgba(116,223,162,.07);color:var(--green)}.notice.error{border-color:rgba(255,133,133,.27);background:rgba(255,133,133,.07);color:#ffaaaa}.metrics{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:13px;margin-bottom:18px}.metric{padding:16px 18px;border:1px solid var(--border);border-radius:16px;background:linear-gradient(145deg,#27221d,#1b1815);box-shadow:0 10px 27px rgba(0,0,0,.14)}.metric span{color:var(--muted);font-size:12px}.metric strong{display:block;margin-top:4px;font-size:25px}.metric.gold strong{color:var(--bright)}.toolbar{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin:0 0 15px}.filters{display:flex;gap:9px;flex:1;flex-wrap:wrap}.control{min-height:42px;padding:10px 12px;border:1px solid var(--border);border-radius:11px;background:#211d19;color:var(--text);font:inherit;outline:none}.control:focus{border-color:rgba(255,186,27,.55);box-shadow:0 0 0 3px rgba(255,186,27,.09)}.search{width:min(100%,360px)}.results-count{color:var(--muted);font-size:12px;white-space:nowrap}.food-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:15px}.food-card{overflow:hidden;display:flex;flex-direction:column;min-width:0;border:1px solid var(--border);border-radius:18px;background:linear-gradient(150deg,#25201c,#191614);box-shadow:var(--shadow);transition:transform .2s,border-color .2s}.food-card:hover{transform:translateY(-3px);border-color:rgba(255,186,27,.32)}.food-photo{height:175px;position:relative;overflow:hidden;background:#28221c}.food-photo img{width:100%;height:100%;object-fit:cover;display:block;transition:transform .35s}.food-card:hover .food-photo img{transform:scale(1.035)}.food-id{position:absolute;left:11px;top:11px;padding:5px 8px;border:1px solid rgba(255,255,255,.15);border-radius:9px;background:rgba(15,13,11,.75);color:#fff;font-size:10px;font-weight:750;backdrop-filter:blur(8px)}.food-body{display:flex;flex:1;flex-direction:column;padding:15px}.badges{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:9px}.badge{display:inline-flex;padding:4px 8px;border:1px solid var(--border);border-radius:99px;color:var(--muted);font-size:10px;font-weight:800}.badge.available{border-color:rgba(116,223,162,.2);background:rgba(116,223,162,.07);color:var(--green)}.badge.unavailable{border-color:rgba(255,133,133,.23);background:rgba(255,133,133,.07);color:var(--red)}.badge.low{border-color:rgba(255,186,27,.22);background:rgba(255,186,27,.07);color:var(--bright)}.food-name{margin:0;font-size:17px;line-height:1.25}.restaurant{margin:4px 0 0;color:var(--bright);font-size:11px;font-weight:750}.description{display:-webkit-box;overflow:hidden;min-height:39px;margin:9px 0 12px;color:var(--muted);font-size:11px;line-height:1.5;-webkit-line-clamp:2;-webkit-box-orient:vertical}.food-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin:0 0 14px}.fact{padding:8px 9px;border:1px solid rgba(255,255,255,.065);border-radius:10px;background:rgba(255,255,255,.018)}.fact span{display:block;color:var(--muted);font-size:9px;text-transform:uppercase;letter-spacing:.5px}.fact strong{display:block;margin-top:2px;font-size:12px}.fact strong.price{color:var(--bright)}.card-actions{display:flex;gap:8px;margin-top:auto}.action-link,.action-button{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:36px;padding:8px 11px;border:1px solid transparent;border-radius:9px;text-decoration:none;font:inherit;font-size:11px;font-weight:850;cursor:pointer;transition:.18s}.action-link{flex:1;border-color:rgba(255,186,27,.2);background:rgba(255,186,27,.08);color:var(--bright)}.action-link:hover{background:rgba(255,186,27,.16)}.action-button{background:transparent}.action-button.hide{border-color:rgba(255,133,133,.19);color:#ffa0a0}.action-button.show{border-color:rgba(116,223,162,.2);color:var(--green)}.action-button:hover{filter:brightness(1.15);transform:translateY(-1px)}.empty{grid-column:1/-1;padding:42px 20px;border:1px dashed var(--border);border-radius:16px;text-align:center;color:var(--muted)}.empty strong{display:block;margin-bottom:5px;color:var(--text);font-size:17px}.empty a{display:inline-flex;margin-top:13px;padding:9px 12px;border:1px solid rgba(255,186,27,.23);border-radius:9px;background:var(--soft);color:var(--bright);text-decoration:none;font-weight:800;font-size:12px}.side-link[href="Manage_food.php"]{background:var(--accent-soft);color:var(--accent-bright);padding-left:18px}@media(max-width:850px){.metrics{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:620px){.page{width:calc(100% - 24px);margin:25px auto 44px}.heading{align-items:flex-start;flex-direction:column}.btn-add{width:100%}.search{width:100%}.filters{width:100%}.control{flex:1}.results-count{text-align:right;width:100%}.food-grid{grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:10px}}@media(max-width:420px){.metrics{gap:8px}.metric{padding:13px}.metric strong{font-size:21px}.food-grid{grid-template-columns:1fr}}
.food-modal[hidden]{display:none!important}.food-modal{position:fixed;inset:0;z-index:3000;display:flex;align-items:center;justify-content:center;padding:18px;background:rgba(8,7,6,.78);backdrop-filter:blur(7px)}.food-modal-card{width:min(760px,100%);max-height:calc(100vh - 36px);max-height:calc(100dvh - 36px);overflow:auto;padding:24px;border:1px solid rgba(255,255,255,.13);border-radius:20px;background:linear-gradient(145deg,#27221d,#191614);box-shadow:0 28px 90px rgba(0,0,0,.65)}body.food-modal-open{overflow:hidden}.food-modal-head{display:flex;align-items:flex-start;justify-content:space-between;gap:15px;margin-bottom:17px}.food-modal-head h2{margin:3px 0;font-size:24px}.food-modal-head p{margin:0;color:var(--muted);font-size:12px}.modal-close{display:grid;place-items:center;flex:0 0 38px;width:38px;height:38px;border:1px solid var(--border);border-radius:10px;background:#29231e;color:#fff;font-size:22px;cursor:pointer}.modal-close:hover{border-color:rgba(255,186,27,.45);color:var(--bright)}.food-form-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}.food-field{display:grid;gap:6px;min-width:0}.food-field.wide{grid-column:1/-1}.food-field label{font-size:11px;font-weight:800;color:#eee5dc}.food-field input,.food-field select,.food-field textarea{width:100%;min-height:42px;padding:10px 12px;border:1px solid var(--border);border-radius:10px;background:#211d19;color:var(--text);font:inherit;font-size:13px;outline:none}.food-field textarea{min-height:78px;resize:vertical}.food-field input:focus,.food-field select:focus,.food-field textarea:focus{border-color:rgba(255,186,27,.55);box-shadow:0 0 0 3px rgba(255,186,27,.08)}.food-check{display:flex;align-items:center;gap:9px;min-height:42px;color:#eee5dc;font-size:12px;font-weight:750}.food-check input{width:17px;height:17px;accent-color:var(--accent)}.food-modal-actions{display:flex;justify-content:flex-end;gap:9px;margin-top:16px}.food-modal-actions button{min-height:42px;padding:10px 16px;border:1px solid var(--border);border-radius:10px;background:#29231e;color:var(--text);font:inherit;font-size:12px;font-weight:850;cursor:pointer}.food-modal-actions .save-food{border:0;background:linear-gradient(135deg,#ffc52f,#f59e0b);color:#18120a}.modal-trigger{border:0;cursor:pointer;font:inherit}.edit-trigger{flex:1}@media(max-width:620px){.food-modal-card{padding:18px}.food-form-grid{grid-template-columns:1fr}.food-field.wide{grid-column:auto}.food-modal-actions{display:grid;grid-template-columns:1fr 1fr}}
.empty .modal-trigger{display:inline-flex;align-items:center;justify-content:center;margin-top:13px;padding:9px 12px;border:1px solid rgba(255,186,27,.23);border-radius:9px;background:var(--soft);color:var(--bright);font-size:12px;font-weight:800}.modal-trigger:focus-visible,.btn-add:focus-visible,.modal-close:focus-visible{outline:2px solid var(--bright);outline-offset:3px}
</style>
</head>
<body>
<?php $adminPageHeading = 'Manage Food Items'; include __DIR__ . '/sidenav.php'; ?>
<main class="page">
    <header class="heading"><div><div class="eyebrow">Menu management</div><h1>Manage <span>food</span></h1><p>Keep your dishes, prices, stock and availability up to date.</p></div><button class="btn-add modal-trigger" id="openAddFood" type="button"><span aria-hidden="true">＋</span> Add food item</button></header>
    <?php if ($flash !== ''): ?><div class="notice <?= $flashType === 'error' ? 'error' : '' ?>" role="status"><?= foodEscape($flash) ?></div><?php endif; ?>
    <?php if ($pageError !== ''): ?><div class="notice error"><?= foodEscape($pageError) ?></div><?php endif; ?>

    <section class="metrics" aria-label="Menu summary">
        <article class="metric gold"><span>Total menu items</span><strong><?= number_format($totalItems) ?></strong></article>
        <article class="metric"><span>Available to order</span><strong><?= number_format($availableItems) ?></strong></article>
        <article class="metric"><span>Unavailable or low stock</span><strong><?= number_format($lowStockItems) ?></strong></article>
        <article class="metric"><span>Hidden / out of stock</span><strong><?= number_format($unavailableItems) ?></strong></article>
    </section>

    <div class="toolbar"><div class="filters"><input class="control search" type="search" id="foodSearch" placeholder="Search dish or restaurant…" aria-label="Search food"><select class="control" id="availabilityFilter" aria-label="Filter by availability"><option value="all">All food</option><option value="available">Available</option><option value="unavailable">Unavailable</option><option value="low">Low stock</option></select></div><span class="results-count" id="resultsCount"><?= count($foods) ?> items shown</span></div>

    <section class="food-grid" id="foodGrid">
        <?php if (!$foods): ?><div class="empty"><strong>Your food catalog is empty</strong>Add your first dish to start building the menu.<br><button class="modal-trigger" type="button" onclick="document.getElementById('openAddFood').click()">Add food item</button></div><?php else: ?>
            <?php foreach ($foods as $food):
                $quantity = (int)$food['quantity'];
                $flagAvailable = (int)$food['is_available'] === 1;
                $available = $flagAvailable && $quantity > 0;
                $isLow = $quantity <= 5 || !$flagAvailable;
                $searchText = strtolower((string)$food['food_name'] . ' ' . (string)$food['restaurant_name'] . ' ' . (string)$food['cuisine']);
                $margin = (float)$food['price'] - (float)$food['buying_price'];
            ?>
            <article class="food-card" data-search="<?= foodEscape($searchText) ?>" data-availability="<?= $available ? 'available' : 'unavailable' ?>" data-low="<?= $isLow ? '1' : '0' ?>">
                <div class="food-photo"><img src="<?= foodEscape(foodImageUrl($food['food_image'] ?? '')) ?>" alt="<?= foodEscape($food['food_name']) ?>" loading="lazy"><span class="food-id">ITEM #<?= (int)$food['id'] ?></span></div>
                <div class="food-body">
                    <div class="badges"><span class="badge <?= $available ? 'available' : 'unavailable' ?>"><?= $available ? 'Available' : 'Unavailable' ?></span><?php if ($isLow): ?><span class="badge low"><?= $quantity < 1 ? 'Out of stock' : $quantity . ' left' ?></span><?php endif; ?><?php if ((int)$food['order_count'] > 0): ?><span class="badge"><?= number_format((int)$food['order_count']) ?> ordered</span><?php endif; ?></div>
                    <h2 class="food-name"><?= foodEscape($food['food_name']) ?></h2>
                    <p class="restaurant"><?= foodEscape($food['restaurant_name'] ?: 'Unassigned restaurant') ?><?= !empty($food['cuisine']) ? ' · ' . foodEscape($food['cuisine']) : '' ?></p>
                    <p class="description"><?= foodEscape($food['description'] ?? '') ?></p>
                    <div class="food-facts"><div class="fact"><span>Selling price</span><strong class="price">₹<?= number_format((float)$food['price'], 2) ?></strong></div><div class="fact"><span>Buying price</span><strong>₹<?= number_format((float)$food['buying_price'], 2) ?></strong></div><div class="fact"><span>Stock</span><strong><?= number_format($quantity) ?> units</strong></div><div class="fact"><span>Unit margin</span><strong><?= $margin >= 0 ? '₹' . number_format($margin, 2) : '−₹' . number_format(abs($margin), 2) ?></strong></div></div>
                    <div class="card-actions"><button class="action-link edit-trigger modal-trigger" type="button" data-edit-food data-id="<?= (int)$food['id'] ?>" data-restaurant="<?= (int)($food['restaurant_id'] ?? 0) ?>" data-name="<?= foodEscape($food['food_name']) ?>" data-description="<?= foodEscape($food['description'] ?? '') ?>" data-price="<?= foodEscape($food['price']) ?>" data-buying-price="<?= foodEscape($food['buying_price']) ?>" data-quantity="<?= (int)$food['quantity'] ?>" data-available="<?= (int)$food['is_available'] ?>" data-image="<?= foodEscape($food['food_image'] ?? '') ?>">Edit details <span>✎</span></button>
                        <?php if ($available): ?><form method="post" action="Manage_food.php" onsubmit="return confirm('Hide this item from the customer menu? Existing orders will be preserved.');"><input type="hidden" name="csrf_token" value="<?= foodEscape($csrf) ?>"><input type="hidden" name="action" value="hide_item"><input type="hidden" name="food_id" value="<?= (int)$food['id'] ?>"><button class="action-button hide" type="submit">Hide</button></form>
                        <?php elseif ($quantity > 0): ?><form method="post" action="Manage_food.php"><input type="hidden" name="csrf_token" value="<?= foodEscape($csrf) ?>"><input type="hidden" name="action" value="toggle_availability"><input type="hidden" name="is_available" value="1"><input type="hidden" name="food_id" value="<?= (int)$food['id'] ?>"><button class="action-button show" type="submit">Show</button></form>
                        <?php else: ?><button class="action-button show" type="button" disabled title="Edit this item and add stock first">Add stock</button><?php endif; ?>
                    </div>
                </div>
            </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
    <p class="results-count" style="margin-top:14px">Hiding an item keeps its order history. Use Edit details to change the price, stock, image, or restaurant.</p>
</main>
<section class="food-modal" id="addFoodModal" role="dialog" aria-modal="true" aria-labelledby="addFoodTitle" hidden>
    <div class="food-modal-card"><div class="food-modal-head"><div><div class="eyebrow">Menu management</div><h2 id="addFoodTitle">Add a food item</h2><p>Enter the dish details and stock for your menu.</p></div><button class="modal-close" type="button" data-close-food aria-label="Close">×</button></div>
        <form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?= foodEscape($csrf) ?>"><input type="hidden" name="action" value="add_food">
            <div class="food-form-grid">
                <div class="food-field wide"><label for="add_restaurant_id">Restaurant</label><select name="restaurant_id" id="add_restaurant_id"><option value="">Choose a restaurant (optional)</option><?php foreach ($restaurantOptions as $restaurant): ?><option value="<?= (int)$restaurant['id'] ?>"><?= foodEscape($restaurant['name']) ?><?= !empty($restaurant['cuisine']) ? ' · ' . foodEscape($restaurant['cuisine']) : '' ?></option><?php endforeach; ?></select></div>
                <div class="food-field wide"><label for="add_food_name">Food name</label><input id="add_food_name" type="text" name="food_name" maxlength="150" required></div>
                <div class="food-field wide"><label for="add_description">Description</label><textarea id="add_description" name="description" required></textarea></div>
                <div class="food-field"><label for="add_price">Selling price (₹)</label><input id="add_price" type="number" name="price" min="0" step="0.01" required></div>
                <div class="food-field"><label for="add_buying_price">Buying price (₹)</label><input id="add_buying_price" type="number" name="buying_price" min="0" step="0.01" required></div>
                <div class="food-field"><label for="add_quantity">Available stock</label><input id="add_quantity" type="number" name="quantity" min="0" step="1" required></div>
                <div class="food-field"><label for="add_food_image_file">Upload food photo</label><input id="add_food_image_file" type="file" name="food_image_file" accept="image/jpeg,image/png,image/webp"></div>
                <div class="food-field wide"><label for="add_food_image">Or image path</label><input id="add_food_image" type="text" name="food_image" placeholder="Optional; upload a photo above"></div>
                <label class="food-check wide"><input type="checkbox" name="is_available" value="1" checked> Available for customer orders</label>
            </div>
            <div class="food-modal-actions"><button type="button" data-close-food>Cancel</button><button type="submit" class="save-food">Add food item</button></div>
        </form>
    </div>
</section>
<section class="food-modal" id="editFoodModal" role="dialog" aria-modal="true" aria-labelledby="editFoodTitle" hidden>
    <div class="food-modal-card"><div class="food-modal-head"><div><div class="eyebrow">Menu management</div><h2 id="editFoodTitle">Edit food item</h2><p>Update the dish, price, photo or stock.</p></div><button class="modal-close" type="button" data-close-food aria-label="Close">×</button></div>
        <form method="post" enctype="multipart/form-data" id="editFoodForm"><input type="hidden" name="csrf_token" value="<?= foodEscape($csrf) ?>"><input type="hidden" name="action" value="update_food"><input type="hidden" name="food_id" id="edit_food_id">
            <div class="food-form-grid">
                <div class="food-field wide"><label for="edit_restaurant_id">Restaurant</label><select name="restaurant_id" id="edit_restaurant_id"><option value="">Choose a restaurant (optional)</option><?php foreach ($restaurantOptions as $restaurant): ?><option value="<?= (int)$restaurant['id'] ?>"><?= foodEscape($restaurant['name']) ?><?= !empty($restaurant['cuisine']) ? ' · ' . foodEscape($restaurant['cuisine']) : '' ?></option><?php endforeach; ?></select></div>
                <div class="food-field wide"><label for="edit_food_name">Food name</label><input id="edit_food_name" type="text" name="food_name" maxlength="150" required></div>
                <div class="food-field wide"><label for="edit_description">Description</label><textarea id="edit_description" name="description" required></textarea></div>
                <div class="food-field"><label for="edit_price">Selling price (₹)</label><input id="edit_price" type="number" name="price" min="0" step="0.01" required></div>
                <div class="food-field"><label for="edit_buying_price">Buying price (₹)</label><input id="edit_buying_price" type="number" name="buying_price" min="0" step="0.01" required></div>
                <div class="food-field"><label for="edit_quantity">Available stock</label><input id="edit_quantity" type="number" name="quantity" min="0" step="1" required></div>
                <div class="food-field"><label for="edit_food_image_file">Replace photo</label><input id="edit_food_image_file" type="file" name="food_image_file" accept="image/jpeg,image/png,image/webp"></div>
                <div class="food-field wide"><label for="edit_food_image">Current image path</label><input id="edit_food_image" type="text" name="food_image" placeholder="Leave unchanged or choose a new photo"></div>
                <label class="food-check wide"><input type="checkbox" name="is_available" id="edit_is_available" value="1"> Available for customer orders</label>
            </div>
            <div class="food-modal-actions"><button type="button" data-close-food>Cancel</button><button type="submit" class="save-food">Save changes</button></div>
        </form>
    </div>
</section>
<script>
const foodSearch = document.getElementById('foodSearch');
const availabilityFilter = document.getElementById('availabilityFilter');
const foodCards = Array.from(document.querySelectorAll('.food-card'));
function filterFood() {
    const query = (foodSearch.value || '').trim().toLowerCase();
    const filter = availabilityFilter.value;
    let visible = 0;
    foodCards.forEach(card => {
        const matchesText = card.dataset.search.includes(query);
        const matchesAvailability = filter === 'all' || card.dataset.availability === filter || (filter === 'low' && card.dataset.low === '1');
        const show = matchesText && matchesAvailability;
        card.hidden = !show;
        if (show) visible++;
    });
    document.getElementById('resultsCount').textContent = `${visible} item${visible === 1 ? '' : 's'} shown`;
}
foodSearch?.addEventListener('input', filterFood);
availabilityFilter?.addEventListener('change', filterFood);
const foodModals = [...document.querySelectorAll('.food-modal')];
function closeFoodModal(modal){modal.hidden=true;document.body.classList.remove('food-modal-open');}
function openFoodModal(modal){modal.hidden=false;document.body.classList.add('food-modal-open');modal.querySelector('input:not([type="hidden"]),select,textarea')?.focus({preventScroll:true});}
document.getElementById('openAddFood')?.addEventListener('click',()=>openFoodModal(document.getElementById('addFoodModal')));
document.querySelectorAll('[data-close-food]').forEach(button=>button.addEventListener('click',()=>closeFoodModal(button.closest('.food-modal'))));
foodModals.forEach(modal=>modal.addEventListener('click',event=>{if(event.target===modal)closeFoodModal(modal);}));
document.addEventListener('keydown',event=>{if(event.key==='Escape')foodModals.forEach(modal=>{if(!modal.hidden)closeFoodModal(modal);});});
document.querySelectorAll('[data-edit-food]').forEach(button=>button.addEventListener('click',()=>{
    document.getElementById('edit_food_id').value=button.dataset.id||'';
    document.getElementById('edit_restaurant_id').value=button.dataset.restaurant||'';
    document.getElementById('edit_food_name').value=button.dataset.name||'';
    document.getElementById('edit_description').value=button.dataset.description||'';
    document.getElementById('edit_price').value=button.dataset.price||'0';
    document.getElementById('edit_buying_price').value=button.dataset.buyingPrice||'0';
    document.getElementById('edit_quantity').value=button.dataset.quantity||'0';
    document.getElementById('edit_food_image').value=button.dataset.image||'';
    document.getElementById('edit_is_available').checked=button.dataset.available==='1';
    openFoodModal(document.getElementById('editFoodModal'));
}));
</script>
</body>
</html>
