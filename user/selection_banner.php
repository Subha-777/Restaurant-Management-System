<?php
// Expects $conn (mysqli) and active session ($user_id / $guest_id)
if (!isset($conn)) {
    return;
}

$bannerUserId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$bannerGuestId = isset($_SESSION['guest_id']) ? (string)$_SESSION['guest_id'] : null;

$bannerTotalQty = 0;
$bannerSubtotal = 0.0;
$latestItem = null;

if ($bannerUserId) {
    $sumStmt = $conn->prepare("
        SELECT COALESCE(SUM(c.quantity), 0) AS total_qty,
               COALESCE(SUM(c.quantity * f.price), 0) AS subtotal
        FROM cart c
        JOIN food_items f ON c.food_item_id = f.id
        WHERE c.user_id = ?
    ");
    if ($sumStmt) {
        $sumStmt->bind_param("i", $bannerUserId);
        $sumStmt->execute();
        $sumRow = $sumStmt->get_result()->fetch_assoc();
        $sumStmt->close();
        $bannerTotalQty = (int)($sumRow['total_qty'] ?? 0);
        $bannerSubtotal = (float)($sumRow['subtotal'] ?? 0);
    }

    $lastStmt = $conn->prepare("
        SELECT f.food_name, f.price, c.quantity
        FROM cart c
        JOIN food_items f ON c.food_item_id = f.id
        WHERE c.user_id = ?
        ORDER BY c.id DESC
        LIMIT 1
    ");
    if ($lastStmt) {
        $lastStmt->bind_param("i", $bannerUserId);
        $lastStmt->execute();
        $latestItem = $lastStmt->get_result()->fetch_assoc();
        $lastStmt->close();
    }
} elseif ($bannerGuestId) {
    $sumStmt = $conn->prepare("
        SELECT COALESCE(SUM(c.quantity), 0) AS total_qty,
               COALESCE(SUM(c.quantity * f.price), 0) AS subtotal
        FROM cart c
        JOIN food_items f ON c.food_item_id = f.id
        WHERE c.guest_id = ?
    ");
    if ($sumStmt) {
        $sumStmt->bind_param("s", $bannerGuestId);
        $sumStmt->execute();
        $sumRow = $sumStmt->get_result()->fetch_assoc();
        $sumStmt->close();
        $bannerTotalQty = (int)($sumRow['total_qty'] ?? 0);
        $bannerSubtotal = (float)($sumRow['subtotal'] ?? 0);
    }

    $lastStmt = $conn->prepare("
        SELECT f.food_name, f.price, c.quantity
        FROM cart c
        JOIN food_items f ON c.food_item_id = f.id
        WHERE c.guest_id = ?
        ORDER BY c.id DESC
        LIMIT 1
    ");
    if ($lastStmt) {
        $lastStmt->bind_param("s", $bannerGuestId);
        $lastStmt->execute();
        $latestItem = $lastStmt->get_result()->fetch_assoc();
        $lastStmt->close();
    }
}

if ($bannerTotalQty <= 0 || !$latestItem) {
    return;
}

$selectedFoodName = htmlspecialchars((string)$latestItem['food_name']);
$selectedFoodQty = (int)$latestItem['quantity'];
$selectedLinePrice = (float)$latestItem['price'] * $selectedFoodQty;
?>
<style>
    .bottom-selection-bar {
        position: fixed;
        left: 50%;
        bottom: 16px;
        transform: translateX(-50%);
        z-index: 950;
        width: calc(100% - 32px);
        max-width: 820px;
        background: linear-gradient(135deg, #2a1f15, #181411);
        border: 1px solid rgba(251, 191, 36, 0.65);
        border-radius: 16px;
        padding: 14px 20px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
        box-shadow: 0 20px 44px rgba(0, 0, 0, 0.7), 0 0 24px rgba(245, 158, 11, 0.22);
        text-decoration: none;
        color: #ffffff;
        transition: transform 0.2s ease, border-color 0.2s ease;
    }

    .bottom-selection-bar:hover {
        transform: translateX(-50%) translateY(-2px);
        border-color: #fbbf24;
    }

    .bottom-selection-title {
        font-size: 0.98rem;
        font-weight: 700;
        color: #fbbf24;
        margin-bottom: 3px;
    }

    .bottom-selection-sub {
        font-size: 0.85rem;
        color: #d6ccc2;
    }

    .bottom-selection-cta {
        background: linear-gradient(135deg, #fbbf24, #f59e0b);
        color: #14100c;
        padding: 10px 16px;
        border-radius: 10px;
        font-weight: 700;
        font-size: 0.9rem;
        white-space: nowrap;
    }
</style>

<a href="mycart.php" class="bottom-selection-bar" aria-label="Go to My Cart to place order">
    <div>
        <div class="bottom-selection-title">
            Selected: <?= $selectedFoodName ?> &times; <?= $selectedFoodQty ?> — ₹<?= number_format($selectedLinePrice, 2) ?>
        </div>
        <div class="bottom-selection-sub">
            Total in Cart: <?= $bannerTotalQty ?> <?= $bannerTotalQty === 1 ? 'item' : 'items' ?> (₹<?= number_format($bannerSubtotal, 2) ?>) • Tap to open My Cart &amp; order
        </div>
    </div>
    <span class="bottom-selection-cta">My Cart →</span>
</a>