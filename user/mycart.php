<?php
session_start();
require_once 'Configure.php';

if (is_file(__DIR__ . '/media_helper.php')) {
    require_once 'media_helper.php';
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
if (!$userId && empty($_SESSION['guest_id'])) {
    $_SESSION['guest_id'] = uniqid('guest_', true);
}
$guestId = $userId ? null : (string)$_SESSION['guest_id'];

if (empty($_SESSION['mycart_checkout_token'])) {
    $_SESSION['mycart_checkout_token'] = bin2hex(random_bytes(32));
}

function mycartJson(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit();
}

function mycartImage(?string $path): string
{
    if (function_exists('resolveRestaurantMedia')) {
        return resolveRestaurantMedia($path, '../assets/images/idly.jpg');
    }
    $clean = trim((string)$path);
    if ($clean === '') return '../assets/images/idly.jpg';
    if (preg_match('#^(https?://|\.\./|/UG_PROJECT/)#i', $clean)) return $clean;
    $clean = preg_replace('#^(?:\./|user/|assets/images/|food/)#i', '', $clean);
    return '../assets/images/' . ltrim($clean, '/');
}

function mycartItems(mysqli $conn, ?int $userId, ?string $guestId): array
{
    if ($userId) {
        $stmt = $conn->prepare(
            "SELECT c.id AS cart_id, c.food_item_id, c.quantity, c.added_at,
                    f.food_name, f.food_image, f.price,
                    f.quantity AS stock_left, f.is_available,
                    r.name AS restaurant_name
             FROM cart c
             JOIN food_items f ON f.id = c.food_item_id
             LEFT JOIN restaurants r ON r.id = f.restaurant_id
             WHERE c.user_id = ?
             ORDER BY c.added_at DESC"
        );
        if (!$stmt) return [];
        $stmt->bind_param('i', $userId);
    } else {
        $stmt = $conn->prepare(
            "SELECT c.id AS cart_id, c.food_item_id, c.quantity, c.added_at,
                    f.food_name, f.food_image, f.price,
                    f.quantity AS stock_left, f.is_available,
                    r.name AS restaurant_name
             FROM cart c
             JOIN food_items f ON f.id = c.food_item_id
             LEFT JOIN restaurants r ON r.id = f.restaurant_id
             WHERE c.guest_id = ?
             ORDER BY c.added_at DESC"
        );
        if (!$stmt) return [];
        $stmt->bind_param('s', $guestId);
    }

    $stmt->execute();
    $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $items;
}

function mycartOwnerRow(mysqli $conn, ?int $userId, ?string $guestId, int $cartId): ?array
{
    if ($userId) {
        $stmt = $conn->prepare(
            "SELECT c.id, c.food_item_id, c.quantity, f.price,
                    f.quantity AS stock_left, f.is_available
             FROM cart c JOIN food_items f ON f.id = c.food_item_id
             WHERE c.id = ? AND c.user_id = ? LIMIT 1"
        );
        if (!$stmt) return null;
        $stmt->bind_param('ii', $cartId, $userId);
    } else {
        $stmt = $conn->prepare(
            "SELECT c.id, c.food_item_id, c.quantity, f.price,
                    f.quantity AS stock_left, f.is_available
             FROM cart c JOIN food_items f ON f.id = c.food_item_id
             WHERE c.id = ? AND c.guest_id = ? LIMIT 1"
        );
        if (!$stmt) return null;
        $stmt->bind_param('is', $cartId, $guestId);
    }

    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

function mycartTotals(array $items): array
{
    $count = 0;
    $subtotal = 0.0;
    foreach ($items as $item) {
        $qty = (int)$item['quantity'];
        $count += $qty;
        $subtotal += (float)$item['price'] * $qty;
    }
    return [$count, $subtotal];
}

$notice = (string)($_SESSION['mycart_notice'] ?? '');
$noticeIsError = !empty($_SESSION['mycart_notice_is_error']);
unset($_SESSION['mycart_notice']);
unset($_SESSION['mycart_notice_is_error']);

/* Merge this browser's guest cart into the signed-in account without reserving stock. */
if ($userId && !empty($_SESSION['guest_id'])) {
    $guestToMerge = (string)$_SESSION['guest_id'];
    $guestStmt = $conn->prepare("SELECT id, food_item_id, quantity FROM cart WHERE guest_id = ?");
    if ($guestStmt) {
        $guestStmt->bind_param('s', $guestToMerge);
        $guestStmt->execute();
        $guestRows = $guestStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $guestStmt->close();

        foreach ($guestRows as $guestRow) {
            $guestCartId = (int)$guestRow['id'];
            $foodId = (int)$guestRow['food_item_id'];
            $guestQty = (int)$guestRow['quantity'];

            $foodStmt = $conn->prepare(
                "SELECT price, quantity, is_available FROM food_items WHERE id = ? LIMIT 1"
            );
            if (!$foodStmt) continue;
            $foodStmt->bind_param('i', $foodId);
            $foodStmt->execute();
            $food = $foodStmt->get_result()->fetch_assoc();
            $foodStmt->close();

            if (!$food || (int)$food['is_available'] !== 1 || (int)$food['quantity'] < 1) {
                $del = $conn->prepare("DELETE FROM cart WHERE id = ?");
                if ($del) {
                    $del->bind_param('i', $guestCartId);
                    $del->execute();
                    $del->close();
                }
                continue;
            }

            $existingStmt = $conn->prepare(
                "SELECT id, quantity FROM cart WHERE user_id = ? AND food_item_id = ? LIMIT 1"
            );
            if (!$existingStmt) continue;
            $existingStmt->bind_param('ii', $userId, $foodId);
            $existingStmt->execute();
            $existing = $existingStmt->get_result()->fetch_assoc();
            $existingStmt->close();

            $price = (float)$food['price'];
            $stock = (int)$food['quantity'];

            if ($existing) {
                $mergedQty = min($stock, (int)$existing['quantity'] + $guestQty);
                $lineTotal = $price * $mergedQty;
                $update = $conn->prepare("UPDATE cart SET quantity = ?, price = ?, total_price = ? WHERE id = ?");
                if ($update) {
                    $existingId = (int)$existing['id'];
                    $update->bind_param('iddi', $mergedQty, $price, $lineTotal, $existingId);
                    $update->execute();
                    $update->close();
                }
                $del = $conn->prepare("DELETE FROM cart WHERE id = ?");
                if ($del) {
                    $del->bind_param('i', $guestCartId);
                    $del->execute();
                    $del->close();
                }
            } else {
                $mergedQty = min($stock, $guestQty);
                $lineTotal = $price * $mergedQty;
                $claim = $conn->prepare(
                    "UPDATE cart SET user_id = ?, guest_id = NULL, quantity = ?, price = ?, total_price = ? WHERE id = ?"
                );
                if ($claim) {
                    $claim->bind_param('iiddi', $userId, $mergedQty, $price, $lineTotal, $guestCartId);
                    $claim->execute();
                    $claim->close();
                }
            }
        }
        unset($_SESSION['guest_id']);
        $guestId = null;
    }
}

/* Remove cart rows left behind by older checkout paths after the same dish was ordered.
   New adds update added_at, so newly added copies of a previously ordered dish stay in the cart. */
if ($userId) {
    $cleanup = $conn->prepare(
        "DELETE c FROM cart c
         WHERE c.user_id = ?
           AND EXISTS (
               SELECT 1 FROM orders o
               WHERE o.user_id = c.user_id
                 AND o.food_item_id = c.food_item_id
                 AND c.added_at < o.order_date
           )"
    );
    if ($cleanup) {
        $cleanup->bind_param('i', $userId);
        $cleanup->execute();
        $cleanup->close();
    }
}

/* Add-to-cart requests from menu and restaurant pages. Stock is checked but not reduced here. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['add_to_cart']) || ($_POST['action'] ?? '') === 'add_to_cart')) {
    $foodId = (int)($_POST['food_id'] ?? 0);
    $addQty = max(1, min(99, (int)($_POST['quantity'] ?? 1)));
    $noticeText = '';

    $conn->begin_transaction();
    try {
        $foodStmt = $conn->prepare(
            "SELECT price, quantity, is_available FROM food_items WHERE id = ? FOR UPDATE"
        );
        if (!$foodStmt) throw new RuntimeException('Could not check food availability.');
        $foodStmt->bind_param('i', $foodId);
        $foodStmt->execute();
        $food = $foodStmt->get_result()->fetch_assoc();
        $foodStmt->close();

        if (!$food || (int)$food['is_available'] !== 1 || (int)$food['quantity'] < 1) {
            throw new RuntimeException('This food is currently unavailable.');
        }

        $price = (float)$food['price'];
        $stock = (int)$food['quantity'];

        if ($userId) {
            $find = $conn->prepare("SELECT id, quantity FROM cart WHERE user_id = ? AND food_item_id = ? LIMIT 1");
            $find->bind_param('ii', $userId, $foodId);
        } else {
            $find = $conn->prepare("SELECT id, quantity FROM cart WHERE guest_id = ? AND food_item_id = ? LIMIT 1");
            $find->bind_param('si', $guestId, $foodId);
        }
        $find->execute();
        $existing = $find->get_result()->fetch_assoc();
        $find->close();

        $currentQty = (int)($existing['quantity'] ?? 0);
        if ($currentQty + $addQty > $stock) {
            throw new RuntimeException("Only {$stock} of this food are available.");
        }

        $newQty = $currentQty + $addQty;
        $lineTotal = $price * $newQty;

        if ($existing) {
            $cartId = (int)$existing['id'];
            $update = $conn->prepare("UPDATE cart SET quantity = ?, price = ?, total_price = ?, added_at = CURRENT_TIMESTAMP WHERE id = ?");
            $update->bind_param('iddi', $newQty, $price, $lineTotal, $cartId);
            $update->execute();
            $update->close();
        } elseif ($userId) {
            $insert = $conn->prepare(
                "INSERT INTO cart (user_id, guest_id, food_item_id, quantity, price, total_price)
                 VALUES (?, NULL, ?, ?, ?, ?)"
            );
            $insert->bind_param('iiidd', $userId, $foodId, $newQty, $price, $lineTotal);
            $insert->execute();
            $insert->close();
        } else {
            $insert = $conn->prepare(
                "INSERT INTO cart (user_id, guest_id, food_item_id, quantity, price, total_price)
                 VALUES (NULL, ?, ?, ?, ?, ?)"
            );
            $insert->bind_param('siidd', $guestId, $foodId, $newQty, $price, $lineTotal);
            $insert->execute();
            $insert->close();
        }

        $conn->commit();
        $noticeText = 'Item added to your cart.';
    } catch (Throwable $e) {
        $conn->rollback();
        $noticeText = $e->getMessage();
    }

    $_SESSION['mycart_notice'] = $noticeText;
    $_SESSION['mycart_notice_is_error'] = $noticeText !== 'Item added to your cart.';
    header('Location: mycart.php');
    exit();
}

/* AJAX quantity change and remove actions. */
$cartAction = (string)($_POST['action'] ?? '');
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    in_array($cartAction, ['update_quantity', 'remove_item'], true)
) {
    $token = (string)($_POST['token'] ?? '');
    if (
        empty($_SESSION['mycart_checkout_token']) ||
        !hash_equals((string)$_SESSION['mycart_checkout_token'], $token)
    ) {
        mycartJson(['ok' => false, 'message' => 'Your session expired. Reload the page.'], 403);
    }

    $cartId = (int)($_POST['cart_id'] ?? 0);
    $row = mycartOwnerRow($conn, $userId, $guestId, $cartId);
    if (!$row) mycartJson(['ok' => false, 'message' => 'This cart item was not found.'], 404);

    if ($cartAction === 'remove_item') {
        if ($userId) {
            $stmt = $conn->prepare("DELETE FROM cart WHERE id = ? AND user_id = ?");
            $stmt->bind_param('ii', $cartId, $userId);
        } else {
            $stmt = $conn->prepare("DELETE FROM cart WHERE id = ? AND guest_id = ?");
            $stmt->bind_param('is', $cartId, $guestId);
        }
        $ok = $stmt->execute();
        $stmt->close();
        if (!$ok) mycartJson(['ok' => false, 'message' => 'Could not remove this item.'], 500);
    } else {
        $delta = (int)($_POST['delta'] ?? 0);
        if (!in_array($delta, [-1, 1], true)) {
            mycartJson(['ok' => false, 'message' => 'Invalid quantity change.'], 400);
        }

        $currentQty = (int)$row['quantity'];
        $stock = max(0, (int)$row['stock_left']);
        $isAvailable = (int)$row['is_available'] === 1;

        if ($delta === 1 && (!$isAvailable || $currentQty >= $stock)) {
            mycartJson([
                'ok' => false,
                'message' => $isAvailable ? "Only {$stock} are available." : 'This food is unavailable.',
                'quantity' => $currentQty,
                'stock' => $stock
            ], 409);
        }

        if ($delta === -1 && $currentQty <= 1) {
            mycartJson(['ok' => false, 'message' => 'Use Remove to take this item out of the cart.'], 409);
        }

        $newQty = $currentQty + $delta;
        $price = (float)$row['price'];
        $lineTotal = $price * $newQty;

        if ($userId) {
            $stmt = $conn->prepare("UPDATE cart SET quantity = ?, price = ?, total_price = ?, added_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ?");
            $stmt->bind_param('iddii', $newQty, $price, $lineTotal, $cartId, $userId);
        } else {
            $stmt = $conn->prepare("UPDATE cart SET quantity = ?, price = ?, total_price = ?, added_at = CURRENT_TIMESTAMP WHERE id = ? AND guest_id = ?");
            $stmt->bind_param('iddis', $newQty, $price, $lineTotal, $cartId, $guestId);
        }
        $ok = $stmt->execute();
        $stmt->close();
        if (!$ok) mycartJson(['ok' => false, 'message' => 'Could not update the quantity.'], 500);
    }

    $items = mycartItems($conn, $userId, $guestId);
    [$count, $subtotal] = mycartTotals($items);
    $response = ['ok' => true, 'item_count' => $count, 'subtotal' => $subtotal];

    if ($cartAction === 'update_quantity') {
        $updatedRow = mycartOwnerRow($conn, $userId, $guestId, $cartId);
        $response['quantity'] = (int)($updatedRow['quantity'] ?? 0);
        $response['stock'] = (int)($updatedRow['stock_left'] ?? 0);
        $response['line_total'] = (float)($updatedRow['price'] ?? 0) * (int)($updatedRow['quantity'] ?? 0);
    }
    mycartJson($response);
}

/* Load account delivery details and current cart. */
$user = ['username' => '', 'phone' => '', 'address' => ''];
if ($userId) {
    $stmt = $conn->prepare("SELECT username, phone, address FROM users WHERE id = ? LIMIT 1");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc() ?: $user;
    $stmt->close();
}

$errorMessage = '';
$successInfo = null;

if (
    $_SERVER['REQUEST_METHOD'] === 'GET' &&
    isset($_GET['complete']) &&
    !empty($_SESSION['mycart_order_success'])
) {
    $successInfo = $_SESSION['mycart_order_success'];
    unset($_SESSION['mycart_order_success']);
}

$cartItems = mycartItems($conn, $userId, $guestId);

/* Place the order directly from mycart.php; payment.php is not used. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'place_order') {
    if (!$userId) {
        header('Location: login.php?redirect=mycart.php');
        exit();
    }

    $token = (string)($_POST['token'] ?? '');
    $method = (string)($_POST['payment_method'] ?? '');
    $name = trim((string)($_POST['name'] ?? ''));
    $phone = trim((string)($_POST['phone'] ?? ''));
    $address = trim((string)($_POST['address'] ?? ''));
    $allowedMethods = ['Card Payment', 'UPI Payment', 'Cash on Delivery'];

    if (
        empty($_SESSION['mycart_checkout_token']) ||
        !hash_equals((string)$_SESSION['mycart_checkout_token'], $token)
    ) {
        $errorMessage = 'Your session expired. Reload and try again.';
    } elseif (!in_array($method, $allowedMethods, true)) {
        $errorMessage = 'Choose Card, UPI, or Cash on delivery.';
    } elseif ($name === '' || $phone === '' || $address === '') {
        $errorMessage = 'Enter your name, phone number, and delivery address.';
    } elseif (!$cartItems) {
        $errorMessage = 'Your cart is empty.';
    } else {
        $status = 'Ordered';
        $transactionId = 'ORD-' . strtoupper(bin2hex(random_bytes(5)));
        $cartName = 'N/A';
        $cvvValue = 'N/A';
        $orderTotal = 0.0;

        try {
            $conn->begin_transaction();

            $saveUser = $conn->prepare("UPDATE users SET username = ?, phone = ?, address = ? WHERE id = ?");
            if (!$saveUser) throw new RuntimeException('Could not save delivery details.');
            $saveUser->bind_param('sssi', $name, $phone, $address, $userId);
            if (!$saveUser->execute()) throw new RuntimeException('Could not save delivery details.');
            $saveUser->close();

            $lock = $conn->prepare(
                "SELECT c.quantity, f.quantity AS stock_left, f.price, f.is_available, f.food_name
                 FROM cart c JOIN food_items f ON f.id = c.food_item_id
                 WHERE c.id = ? AND c.user_id = ?
                 FOR UPDATE"
            );
            $reduceStock = $conn->prepare(
                "UPDATE food_items
                 SET quantity = quantity - ?, order_count = COALESCE(order_count, 0) + ?
                 WHERE id = ? AND quantity >= ? AND is_available = 1"
            );
            $soldOut = $conn->prepare("UPDATE food_items SET is_available = 0 WHERE id = ? AND quantity <= 0");
            $insertOrder = $conn->prepare(
                "INSERT INTO orders
                 (user_id, food_item_id, quantity, total_price, status, payment_method,
                  transaction_id, cart_name, cvv)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );

            if (!$lock || !$reduceStock || !$soldOut || !$insertOrder) {
                throw new RuntimeException('Could not prepare the order.');
            }

            foreach ($cartItems as $item) {
                $cartId = (int)$item['cart_id'];
                $foodId = (int)$item['food_item_id'];

                $lock->bind_param('ii', $cartId, $userId);
                $lock->execute();
                $fresh = $lock->get_result()->fetch_assoc();

                if (!$fresh) throw new RuntimeException('STOCK: A cart item changed. Reload and review your order.');

                $qty = (int)$fresh['quantity'];
                $stock = max(0, (int)$fresh['stock_left']);
                $price = (float)$fresh['price'];

                if ((int)$fresh['is_available'] !== 1 || $qty > $stock) {
                    $foodName = (string)$fresh['food_name'];
                    throw new RuntimeException("STOCK: {$foodName} has only {$stock} available. Update your cart.");
                }

                $lineTotal = $price * $qty;
                $insertOrder->bind_param(
                    'iiidsssss',
                    $userId, $foodId, $qty, $lineTotal, $status, $method,
                    $transactionId, $cartName, $cvvValue
                );
                if (!$insertOrder->execute()) throw new RuntimeException('Could not save an order item.');

                $reduceStock->bind_param('iiii', $qty, $qty, $foodId, $qty);
                $reduceStock->execute();
                if ($reduceStock->affected_rows !== 1) {
                    throw new RuntimeException('STOCK: Food stock changed. Review your cart and try again.');
                }

                if ($stock - $qty <= 0) {
                    $soldOut->bind_param('i', $foodId);
                    $soldOut->execute();
                }
                $orderTotal += $lineTotal;
            }

            $lock->close();
            $reduceStock->close();
            $soldOut->close();
            $insertOrder->close();

            $clear = $conn->prepare("DELETE FROM cart WHERE user_id = ?");
            if (!$clear) throw new RuntimeException('Could not clear the cart.');
            $clear->bind_param('i', $userId);
            if (!$clear->execute()) throw new RuntimeException('Could not clear the cart.');
            $clear->close();

            $conn->commit();

            $_SESSION['mycart_order_success'] = [
                'method' => $method,
                'name' => $name,
                'total' => $orderTotal
            ];
            header('Location: mycart.php?complete=1');
            exit();
        } catch (Throwable $e) {
            $conn->rollback();
            $message = $e->getMessage();
            $errorMessage = strpos($message, 'STOCK: ') === 0
                ? substr($message, 7)
                : 'The order could not be completed. Please try again.';
        }
    }

    $cartItems = mycartItems($conn, $userId, $guestId);
}

if (!$cartItems && !$successInfo) {
    $emptyCart = true;
} else {
    $emptyCart = false;
}

[$totalCount, $totalPrice] = mycartTotals($cartItems);
$nameValue = (string)($_POST['name'] ?? $user['username']);
$phoneValue = (string)($_POST['phone'] ?? $user['phone']);
$addressValue = (string)($_POST['address'] ?? $user['address']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Cart & Checkout — Delicious Bites</title>
<style>
:root{--bg:#12100e;--surface:#1b1714;--surface2:#25201c;--text:#fff;--soft:#f5f2ed;--muted:#c2b8ae;--accent:#f59e0b;--bright:#fbbf24;--softaccent:rgba(245,158,11,.16);--border:rgba(255,255,255,.12);--danger:#fca5a5}
*{box-sizing:border-box;margin:0;padding:0}
body{min-height:100vh;padding-bottom:36px;color:var(--soft);font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:radial-gradient(circle at 85% 8%,rgba(245,158,11,.16),transparent 42%),var(--bg)}
.page{width:min(100% - 32px,1280px);margin:30px auto}
.eyebrow{display:inline-block;margin-bottom:7px;color:var(--bright);font-size:.8rem;font-weight:750;letter-spacing:.1em;text-transform:uppercase}
h1{color:var(--text);font-size:clamp(1.7rem,4vw,2.25rem)}
.intro{margin-top:5px;color:var(--muted)}
.grid{display:grid;grid-template-columns:minmax(0,60fr) minmax(320px,40fr);gap:20px;align-items:start;margin-top:22px}
.panel{min-width:0;padding:22px;border:1px solid var(--border);border-radius:18px;background:linear-gradient(175deg,rgba(37,32,28,.86),var(--surface) 60%);box-shadow:0 18px 42px rgba(0,0,0,.28)}
.panel h2{margin-bottom:14px;color:var(--text);font-size:1.15rem}
.field{margin-bottom:13px}
.field label{display:block;margin-bottom:6px;color:var(--soft);font-size:.88rem;font-weight:650}
.field input,.field textarea{width:100%;padding:11px 13px;border:1px solid var(--border);border-radius:10px;outline:none;background:var(--surface2);color:var(--text);font:inherit}
.field input:focus,.field textarea:focus{border-color:var(--bright);box-shadow:0 0 0 3px rgba(251,191,36,.1)}
.field textarea{min-height:74px;resize:vertical}
.items-heading{margin:20px 0 11px;color:var(--text);font-size:1rem}
.items{display:grid;gap:10px}
.item{display:grid;grid-template-columns:64px minmax(0,1fr) auto;align-items:center;gap:12px;padding:10px;border:1px solid var(--border);border-radius:12px;background:rgba(255,255,255,.025)}
.item-image{width:64px;height:64px;border-radius:9px;object-fit:cover}
.item-name{color:var(--text);font-weight:700}
.item-meta{margin-top:3px;color:var(--muted);font-size:.82rem}
.item-price{color:var(--soft);font-weight:700;white-space:nowrap}
.quantity-control{display:inline-flex;align-items:center;gap:8px;margin-top:7px}
.quantity-control button{display:grid;width:28px;height:28px;place-items:center;border:1px solid rgba(251,191,36,.45);border-radius:8px;background:var(--softaccent);color:var(--bright);font-size:1.05rem;font-weight:800;cursor:pointer}
.quantity-control button:disabled{opacity:.4;cursor:not-allowed}
.quantity-value{min-width:18px;color:var(--text);text-align:center;font-weight:700}
.item-actions{display:flex;flex-direction:column;align-items:flex-end;gap:8px}
.remove-button{padding:5px 9px;border:1px solid rgba(239,68,68,.4);border-radius:8px;background:rgba(239,68,68,.12);color:#fca5a5;font:inherit;font-size:.8rem;cursor:pointer}
.remove-button:hover{background:rgba(239,68,68,.24)}
.summary-line{display:flex;justify-content:space-between;gap:12px;padding:12px 0;border-bottom:1px solid var(--border);color:var(--muted)}
.summary-line strong{color:var(--text)}
.summary-total{display:flex;justify-content:space-between;gap:12px;margin-top:16px;color:var(--text);font-size:1.08rem}
.summary-total strong{color:var(--bright);font-size:1.2rem}
.method-button{display:flex;align-items:center;gap:11px;width:100%;margin-top:10px;padding:13px;border:1px solid var(--border);border-radius:12px;background:var(--surface2);color:var(--soft);text-align:left;cursor:pointer;transition:border-color .2s,background .2s,transform .2s}
.method-button:hover{transform:translateY(-1px);border-color:var(--bright)}
.method-button strong,.method-button small{display:block}
.method-button small{margin-top:3px;color:var(--muted)}
.method-icon{display:grid;width:38px;height:38px;flex:0 0 38px;place-items:center;border:1px solid var(--border);border-radius:9px;color:var(--bright);font-weight:800}
.back-link{display:inline-block;margin-top:17px;color:var(--bright);font-weight:650;text-decoration:none}
.back-link:hover{color:#fff;text-decoration:underline}
.error,.notice-error{margin-bottom:15px;padding:12px 14px;border:1px solid rgba(239,68,68,.4);border-radius:11px;background:rgba(239,68,68,.14);color:var(--danger)}
.notice-success{margin-bottom:15px;padding:12px 14px;border:1px solid rgba(251,191,36,.38);border-radius:11px;background:rgba(245,158,11,.14);color:var(--bright)}
.modal-backdrop{position:fixed;inset:0;z-index:400;display:none;place-items:center;padding:18px;background:rgba(7,6,5,.78);backdrop-filter:blur(7px)}
.modal-backdrop.open{display:grid}
.modal{position:relative;width:min(100%,470px);max-height:min(92vh,820px);overflow-y:auto;padding:24px;border:1px solid rgba(251,191,36,.28);border-radius:20px;background:linear-gradient(160deg,#241d17,var(--surface));box-shadow:0 28px 80px rgba(0,0,0,.55);animation:modalIn .3s cubic-bezier(.2,.8,.2,1) both}
@keyframes modalIn{from{opacity:0;transform:translateY(18px) scale(.96)}to{opacity:1;transform:translateY(0) scale(1)}}
.modal-close{position:absolute;top:13px;right:14px;width:34px;height:34px;border:1px solid var(--border);border-radius:9px;background:var(--surface2);color:var(--soft);font-size:1.2rem;cursor:pointer}
.modal h2{margin:2px 38px 5px 0;color:var(--text)}
.modal-sub{margin-bottom:18px;color:var(--muted);font-size:.9rem}
.card-preview{min-height:145px;margin-bottom:17px;padding:16px;border:1px solid rgba(255,255,255,.28);border-radius:15px;background:radial-gradient(circle at 90% 10%,rgba(255,255,255,.18),transparent 35%),linear-gradient(135deg,#51300f,#b87919 55%,#302015);box-shadow:0 12px 24px rgba(0,0,0,.25)}
.card-brand{color:#fff2d2;text-align:right;font-size:.8rem;font-weight:800;letter-spacing:.12em}
.card-chip{width:34px;height:25px;margin-top:11px;border:1px solid #f6dfa7;border-radius:6px;background:linear-gradient(135deg,#f5d58b,#b98a3d)}
.card-number-display{margin-top:12px;color:#fff;letter-spacing:.14em}
.card-name-display{margin-top:7px;color:#ffebc2;font-size:.75rem;text-transform:uppercase}
.payment-fields{display:grid;gap:11px}
.payment-fields input{width:100%;padding:11px 12px;border:1px solid var(--border);border-radius:10px;outline:none;background:var(--surface2);color:var(--text);font:inherit}
.payment-fields input:focus{border-color:var(--bright)}
.payment-row{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.qr-code{display:block;width:min(100%,205px);aspect-ratio:1;margin:0 auto 14px;padding:9px;border-radius:12px;background:#fff;object-fit:contain}
.upi-copy{margin-bottom:14px;color:var(--muted);text-align:center;line-height:1.45}
.cod-details{display:grid;gap:9px;margin:16px 0}
.cod-line{padding:11px 12px;border:1px solid var(--border);border-radius:10px;background:var(--surface2)}
.cod-line span{display:block;color:var(--muted);font-size:.78rem}
.cod-line strong{display:block;margin-top:3px;color:var(--text);overflow-wrap:anywhere}
.modal-total{display:flex;justify-content:space-between;gap:12px;margin-top:16px;padding-top:14px;border-top:1px solid var(--border)}
.modal-total strong{color:var(--bright)}
.modal-pay{width:100%;margin-top:16px;padding:13px 15px;border:0;border-radius:11px;background:linear-gradient(135deg,var(--bright),var(--accent));color:#14100c;font:inherit;font-weight:800;cursor:pointer}
.modal-pay:hover{filter:brightness(1.06)}
.success-screen{position:fixed;inset:0;z-index:600;display:grid;place-items:center;padding:20px;background:rgba(10,9,8,.94);backdrop-filter:blur(9px)}
.success-card{width:min(100%,430px);padding:34px 25px;border:1px solid rgba(251,191,36,.3);border-radius:22px;background:linear-gradient(160deg,#241c13,var(--surface));text-align:center;box-shadow:0 25px 70px rgba(0,0,0,.5);animation:modalIn .45s cubic-bezier(.2,.8,.2,1) both}
.tick{display:grid;width:84px;height:84px;place-items:center;margin:0 auto 18px;border:2px solid var(--bright);border-radius:50%;color:var(--bright);font-size:2.7rem;animation:tickIn .5s .1s cubic-bezier(.2,.8,.2,1) both}
@keyframes tickIn{from{opacity:0;transform:scale(.35) rotate(-20deg)}to{opacity:1;transform:scale(1) rotate(0)}}
.success-card h2{margin-bottom:7px;color:var(--text)}
.success-card p{margin-bottom:20px;color:var(--muted)}
.success-link{display:inline-block;padding:11px 18px;border-radius:10px;background:linear-gradient(135deg,var(--bright),var(--accent));color:#14100c;font-weight:750;text-decoration:none}
.empty-state{padding:40px 22px;border:1px solid var(--border);border-radius:18px;background:var(--surface);text-align:center}
.empty-state p{margin-top:8px;color:var(--muted)}
.empty-state a{display:inline-block;margin-top:16px;padding:10px 18px;border-radius:10px;background:var(--accent);color:#14100c;font-weight:700;text-decoration:none}
@media(max-width:880px){.grid{grid-template-columns:1fr}}
@media(max-width:520px){.page{width:min(100% - 22px,1280px);margin:21px auto}.panel,.modal{padding:17px}.item{grid-template-columns:52px minmax(0,1fr)}.item-image{width:52px;height:52px}.item-actions{grid-column:2;grid-row:2;width:100%;flex-direction:row;align-items:center;justify-content:space-between}}
</style>
</head>
<body>
<?php if (is_file(__DIR__ . '/sidenav.php')) { include 'sidenav.php'; } ?>

<?php if ($successInfo): ?>
    <?php
        $successMethod = (string)($successInfo['method'] ?? '');
        $successMessage = $successMethod === 'Cash on Delivery'
            ? 'Your order is confirmed. Pay when it arrives.'
            : 'Your order has been submitted.';
    ?>
    <section class="success-screen" aria-live="polite">
        <div class="success-card">
            <div class="tick" aria-hidden="true">✓</div>
            <h2>Order placed</h2>
            <p><?= htmlspecialchars((string)($successInfo['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?></p>
            <a class="success-link" href="myprofile.php">View my orders</a>
        </div>
    </section>
<?php else: ?>
<main class="page">
    <span class="eyebrow">My cart & checkout</span>
    <h1>Review your order</h1>
    <p class="intro">Update quantities, confirm delivery details, then choose how to pay.</p>

    <?php if ($notice !== ''): ?>
        <div class="<?= $noticeIsError ? 'notice-error' : 'notice-success' ?>" role="status"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($errorMessage !== ''): ?>
        <div class="error"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($emptyCart): ?>
        <section class="empty-state">
            <h2>Your cart is empty</h2>
            <p>Choose dishes from the menu and they will appear here.</p>
            <a href="index.php">Explore dishes</a>
        </section>
    <?php else: ?>
    <form id="checkoutForm" method="POST" action="mycart.php">
        <input type="hidden" name="action" value="place_order">
        <input type="hidden" name="token" value="<?= htmlspecialchars($_SESSION['mycart_checkout_token'], ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="payment_method" id="paymentMethod" value="">

        <div class="grid">
            <section class="panel">
                <h2>Delivery details</h2>
                <?php if (!$userId): ?>
                    <p class="intro">Sign in to complete checkout and save your order.</p>
                <?php else: ?>
                    <div class="field">
                        <label for="name">Name</label>
                        <input id="name" type="text" name="name" maxlength="100" value="<?= htmlspecialchars($nameValue, ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div class="field">
                        <label for="phone">Phone number</label>
                        <input id="phone" type="tel" name="phone" maxlength="30" value="<?= htmlspecialchars($phoneValue, ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div class="field">
                        <label for="address">Delivery address</label>
                        <textarea id="address" name="address" maxlength="1000" required><?= htmlspecialchars($addressValue, ENT_QUOTES, 'UTF-8') ?></textarea>
                    </div>
                <?php endif; ?>

                <h3 class="items-heading">Your items · <span id="itemCount"><?= $totalCount ?></span></h3>
                <div class="items" id="orderItems">
                    <?php foreach ($cartItems as $item): ?>
                        <?php
                            $cartId = (int)$item['cart_id'];
                            $foodId = (int)$item['food_item_id'];
                            $quantity = (int)$item['quantity'];
                            $price = (float)$item['price'];
                            $stock = max(0, (int)$item['stock_left']);
                            $available = (int)$item['is_available'] === 1 && $stock > 0;
                            $lineTotal = $price * $quantity;
                        ?>
                        <article class="item" data-cart-id="<?= $cartId ?>" data-food-id="<?= $foodId ?>" data-stock="<?= $stock ?>">
                            <img class="item-image" src="<?= htmlspecialchars(mycartImage($item['food_image'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string)$item['food_name'], ENT_QUOTES, 'UTF-8') ?>">
                            <div>
                                <div class="item-name"><?= htmlspecialchars((string)$item['food_name'], ENT_QUOTES, 'UTF-8') ?></div>
                                <div class="item-meta">
                                    <?php if (!empty($item['restaurant_name'])): ?>
                                        <?= htmlspecialchars((string)$item['restaurant_name'], ENT_QUOTES, 'UTF-8') ?> ·
                                    <?php endif; ?>
                                    <?= $stock ?> available
                                </div>
                                <div class="quantity-control">
                                    <button type="button" class="quantity-button" data-delta="-1" aria-label="Decrease quantity" <?= $quantity <= 1 ? 'disabled' : '' ?>>−</button>
                                    <span class="quantity-value"><?= $quantity ?></span>
                                    <button type="button" class="quantity-button" data-delta="1" aria-label="Increase quantity" <?= (!$available || $quantity >= $stock) ? 'disabled' : '' ?>>+</button>
                                </div>
                            </div>
                            <div class="item-actions">
                                <div class="item-price">₹<span class="line-total"><?= number_format($lineTotal, 2) ?></span></div>
                                <button type="button" class="remove-button">Remove</button>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>

                <?php if (!$userId): ?>
                    <a class="success-link" href="login.php?redirect=mycart.php">Sign in to checkout</a>
                <?php endif; ?>
            </section>

            <aside class="panel">
                <h2>Order summary</h2>
                <div class="summary-line"><span>Items</span><strong id="summaryCount"><?= $totalCount ?></strong></div>
                <div class="summary-line"><span>Subtotal</span><strong id="subtotal">₹<?= number_format($totalPrice, 2) ?></strong></div>
                <div class="summary-total"><span>Total payable</span><strong id="totalPayable">₹<?= number_format($totalPrice, 2) ?></strong></div>

                <?php if ($userId): ?>
                    <h3 class="items-heading">Choose payment</h3>
                    <button type="button" class="method-button" data-method="Card Payment">
                        <span class="method-icon">▰</span><span><strong>Card</strong><small>Credit or debit card</small></span>
                    </button>
                    <button type="button" class="method-button" data-method="UPI Payment">
                        <span class="method-icon">⌗</span><span><strong>UPI</strong><small>Scan and pay</small></span>
                    </button>
                    <button type="button" class="method-button" data-method="Cash on Delivery">
                        <span class="method-icon">₹</span><span><strong>Cash on delivery</strong><small>Pay when your order arrives</small></span>
                    </button>
                <?php endif; ?>

                <a class="back-link" href="index.php">← Add more dishes</a>
            </aside>
        </div>

        <div class="modal-backdrop" id="paymentModal" aria-hidden="true">
            <section class="modal" role="dialog" aria-modal="true" aria-labelledby="cardModalTitle">
                <button class="modal-close" type="button" id="closeModal" aria-label="Close">×</button>

                <div id="cardModalContent" hidden>
                    <h2 id="cardModalTitle">Card payment</h2>
                    <p class="modal-sub">Enter your card details to continue.</p>
                    <div class="card-preview">
                        <div class="card-brand">VISA&nbsp;&nbsp;••••</div>
                        <div class="card-chip"></div>
                        <div class="card-number-display">•••• &nbsp;•••• &nbsp;•••• &nbsp;••••</div>
                        <div class="card-name-display">CARDHOLDER NAME</div>
                    </div>
                    <div class="payment-fields" id="cardFields">
                        <input type="text" id="cardName" autocomplete="cc-name" placeholder="Name on card">
                        <input type="text" id="cardNumber" inputmode="numeric" autocomplete="cc-number" placeholder="Card number">
                        <div class="payment-row">
                            <input type="text" id="cardExpiry" autocomplete="cc-exp" placeholder="MM/YY">
                            <input type="password" id="cardCvv" inputmode="numeric" autocomplete="cc-csc" placeholder="CVV">
                        </div>
                    </div>
                    <div class="modal-total"><span>Amount</span><strong class="modalAmount">₹<?= number_format($totalPrice, 2) ?></strong></div>
                    <button class="modal-pay" type="button" id="cardPay">Pay now</button>
                </div>

                <div id="upiModalContent" hidden>
                    <h2>UPI payment</h2>
                    <p class="modal-sub">Scan the restaurant QR code using your UPI app.</p>
                    <img class="qr-code" src="../assets/images/QR.jpg" alt="Restaurant UPI QR code">
                    <p class="upi-copy">After completing payment, select the button below.</p>
                    <div class="modal-total"><span>Amount</span><strong class="modalAmount">₹<?= number_format($totalPrice, 2) ?></strong></div>
                    <button class="modal-pay" type="button" id="upiPaid">I have paid</button>
                </div>

                <div id="codModalContent" hidden>
                    <h2>Cash on delivery</h2>
                    <p class="modal-sub">Confirm these delivery details.</p>
                    <div class="cod-details">
                        <div class="cod-line"><span>Name</span><strong id="codName"></strong></div>
                        <div class="cod-line"><span>Phone</span><strong id="codPhone"></strong></div>
                        <div class="cod-line"><span>Delivery address</span><strong id="codAddress"></strong></div>
                    </div>
                    <div class="modal-total"><span>Total due on delivery</span><strong class="modalAmount">₹<?= number_format($totalPrice, 2) ?></strong></div>
                    <button class="modal-pay" type="button" id="placeCod">Place order</button>
                </div>
            </section>
        </div>
    </form>
    <?php endif; ?>
</main>
<?php endif; ?>

<?php if (!$successInfo && $cartItems): ?>
<script>
const form = document.getElementById('checkoutForm');
const token = form.querySelector('input[name="token"]').value;
const methodInput = document.getElementById('paymentMethod');
const modal = document.getElementById('paymentModal');
const currency = new Intl.NumberFormat('en-IN', {style:'currency', currency:'INR', minimumFractionDigits:2});

function openModal(method) {
    methodInput.value = method;
    document.getElementById('cardModalContent').hidden = method !== 'Card Payment';
    document.getElementById('upiModalContent').hidden = method !== 'UPI Payment';
    document.getElementById('codModalContent').hidden = method !== 'Cash on Delivery';

    document.getElementById('codName').textContent = document.getElementById('name')?.value.trim() || '';
    document.getElementById('codPhone').textContent = document.getElementById('phone')?.value.trim() || '';
    document.getElementById('codAddress').textContent = document.getElementById('address')?.value.trim() || '';
    modal.classList.add('open');
    modal.setAttribute('aria-hidden', 'false');
}

function closeModal() {
    modal.classList.remove('open');
    modal.setAttribute('aria-hidden', 'true');
}

document.querySelectorAll('.method-button').forEach(button => {
    button.addEventListener('click', () => {
        if (form.reportValidity()) openModal(button.dataset.method);
    });
});
document.getElementById('closeModal').addEventListener('click', closeModal);
modal.addEventListener('click', event => { if (event.target === modal) closeModal(); });
document.addEventListener('keydown', event => { if (event.key === 'Escape') closeModal(); });

function placeOrder(method) {
    if (!form.reportValidity()) return;
    methodInput.value = method;
    form.requestSubmit();
}

document.getElementById('cardPay').addEventListener('click', () => {
    const fields = ['cardName', 'cardNumber', 'cardExpiry', 'cardCvv']
        .map(id => document.getElementById(id));
    const empty = fields.find(field => !field.value.trim());
    if (empty) {
        empty.focus();
        alert('Please complete all card details.');
        return;
    }
    placeOrder('Card Payment');
});
document.getElementById('upiPaid').addEventListener('click', () => placeOrder('UPI Payment'));
document.getElementById('placeCod').addEventListener('click', () => placeOrder('Cash on Delivery'));

function updateTotals(count, subtotal) {
    document.getElementById('itemCount').textContent = count;
    document.getElementById('summaryCount').textContent = count;
    document.getElementById('subtotal').textContent = currency.format(subtotal);
    document.getElementById('totalPayable').textContent = currency.format(subtotal);
    document.querySelectorAll('.modalAmount').forEach(node => node.textContent = currency.format(subtotal));
}

async function cartRequest(payload) {
    const response = await fetch('mycart.php', {
        method: 'POST',
        headers: {'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},
        body: new URLSearchParams(payload)
    });
    return response.json();
}

document.querySelectorAll('.quantity-button').forEach(button => {
    button.addEventListener('click', async () => {
        const item = button.closest('.item');
        button.disabled = true;
        try {
            const result = await cartRequest({
                action:'update_quantity',
                token,
                cart_id:item.dataset.cartId,
                delta:button.dataset.delta
            });
            if (!result.ok) {
                alert(result.message || 'Could not update quantity.');
                return;
            }

            const qty = Number(result.quantity);
            const stock = Number(item.dataset.stock);
            item.querySelector('.quantity-value').textContent = qty;
            item.querySelector('.line-total').textContent = Number(result.line_total).toFixed(2);
            item.querySelector('[data-delta="1"]').disabled = qty >= stock;
            item.querySelector('[data-delta="-1"]').disabled = qty <= 1;
            updateTotals(result.item_count, Number(result.subtotal));
        } catch (error) {
            alert('Could not update quantity. Please try again.');
        } finally {
            if (item.isConnected) {
                const qty = Number(item.querySelector('.quantity-value').textContent);
                const stock = Number(item.dataset.stock);
                item.querySelector('[data-delta="1"]').disabled = qty >= stock;
                item.querySelector('[data-delta="-1"]').disabled = qty <= 1;
            }
        }
    });
});

document.querySelectorAll('.remove-button').forEach(button => {
    button.addEventListener('click', async () => {
        const item = button.closest('.item');
        button.disabled = true;
        try {
            const result = await cartRequest({
                action:'remove_item',
                token,
                cart_id:item.dataset.cartId
            });
            if (!result.ok) {
                alert(result.message || 'Could not remove this item.');
                button.disabled = false;
                return;
            }
            item.remove();
            if (Number(result.item_count) === 0) {
                window.location.reload();
                return;
            }
            updateTotals(result.item_count, Number(result.subtotal));
        } catch (error) {
            alert('Could not remove this item. Please try again.');
            button.disabled = false;
        }
    });
});
</script>
<?php endif; ?>

<?php if (is_file(__DIR__ . '/selection_banner.php')) { include 'selection_banner.php'; } ?>
</body>
</html>
