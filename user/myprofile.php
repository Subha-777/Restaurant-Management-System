<?php
session_start();
require_once __DIR__ . '/Configure.php';
if (is_file(__DIR__ . '/media_helper.php')) {
    require_once __DIR__ . '/media_helper.php';
}

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
if (empty($_SESSION['profile_csrf'])) {
    $_SESSION['profile_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string)$_SESSION['profile_csrf'];
$flash = (string)($_SESSION['profile_flash'] ?? '');
$flashType = (string)($_SESSION['profile_flash_type'] ?? 'success');
unset($_SESSION['profile_flash'], $_SESSION['profile_flash_type']);

function profileFlash(string $message, string $type = 'success'): void
{
    $_SESSION['profile_flash'] = $message;
    $_SESSION['profile_flash_type'] = $type;
    header('Location: myprofile.php');
    exit;
}

function profileEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function profileImage(?string $path, string $folder = 'food'): string
{
    $path = trim((string)$path);
    if (function_exists('resolveRestaurantMedia')) {
        return resolveRestaurantMedia($path, '../assets/images/idly.jpg');
    }
    if ($path === '') return '../assets/images/idly.jpg';
    if (preg_match('#^(https?://|/|\.\./)#i', $path)) return $path;
    if (preg_match('#^(food|table|assets/images)/#i', $path)) return $path;
    return $folder . '/' . ltrim($path, '/');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf, $postedToken)) {
        profileFlash('Your session expired. Refresh the page and try again.', 'error');
    }

    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save_profile') {
        $name = trim((string)($_POST['username'] ?? ''));
        $phone = trim((string)($_POST['phone'] ?? ''));
        $address = trim((string)($_POST['address'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100 || mb_strlen($phone) > 30 || mb_strlen($address) > 1000) {
            profileFlash('Enter a name and check that your phone and address are not too long.', 'error');
        }
        $photoPath = null;
        if (isset($_FILES['profile_photo']) && $_FILES['profile_photo']['error'] !== UPLOAD_ERR_NO_FILE) {
            $upload = $_FILES['profile_photo'];
            if ($upload['error'] !== UPLOAD_ERR_OK || $upload['size'] > 4 * 1024 * 1024) {
                profileFlash('Choose an image smaller than 4 MB and try again.', 'error');
            }
            $imageInfo = @getimagesize($upload['tmp_name']);
            $mime = $imageInfo['mime'] ?? '';
            $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            if (!isset($extensions[$mime])) profileFlash('Profile photos must be JPG, PNG, or WEBP images.', 'error');
            $uploadDirectory = __DIR__ . '/../uploads/profile';
            if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
                profileFlash('The profile photo folder could not be created.', 'error');
            }
            $fileName = 'user-' . $userId . '-' . bin2hex(random_bytes(8)) . '.' . $extensions[$mime];
            if (!move_uploaded_file($upload['tmp_name'], $uploadDirectory . '/' . $fileName)) {
                profileFlash('The profile photo could not be saved. Check the uploads folder permissions.', 'error');
            }
            $photoPath = '../uploads/profile/' . $fileName;
        }
        if ($photoPath !== null) {
            $stmt = $conn->prepare('UPDATE users SET username = ?, phone = ?, address = ?, profile_image = ? WHERE id = ?');
        } else {
            $stmt = $conn->prepare('UPDATE users SET username = ?, phone = ?, address = ? WHERE id = ?');
        }
        if (!$stmt) profileFlash('Your profile could not be updated. Please try again.', 'error');
        if ($photoPath !== null) $stmt->bind_param('ssssi', $name, $phone, $address, $photoPath, $userId);
        else $stmt->bind_param('sssi', $name, $phone, $address, $userId);
        $ok = $stmt->execute();
        $stmt->close();
        if (!$ok) profileFlash('Your profile could not be updated. Please try again.', 'error');
        $_SESSION['username'] = $name;
        profileFlash($photoPath !== null ? 'Your profile photo and details have been saved.' : 'Your profile details have been saved.');
    }

    if ($action === 'cancel_order') {
        $orderId = (int)($_POST['order_id'] ?? 0);
        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare(
                "SELECT o.food_item_id, o.quantity, o.total_price, o.payment_method, o.order_date, o.status,
                        TIMESTAMPDIFF(SECOND, o.order_date, CURRENT_TIMESTAMP) AS order_age_seconds
                 FROM orders o WHERE o.id = ? AND o.user_id = ? FOR UPDATE"
            );
            if (!$stmt) throw new RuntimeException('Could not check this order.');
            $stmt->bind_param('ii', $orderId, $userId);
            $stmt->execute();
            $order = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $active = $order && in_array(strtolower(trim((string)$order['status'])), ['ordered', 'pending', 'in progress', 'preparing', 'on the way', 'out for delivery'], true);
            if (!$active) throw new RuntimeException('This order is no longer available to cancel.');
            $orderAge = (int)$order['order_age_seconds'];
            if ($orderAge < 0 || $orderAge > 15 * 60) {
                throw new RuntimeException('Orders can only be canceled within 15 minutes of being placed.');
            }

            $paidOnline = in_array(strtolower(trim((string)$order['payment_method'])), ['card payment', 'upi payment'], true);
            $refundAmount = $paidOnline ? round((float)$order['total_price'] * 0.85, 2) : 0.0;
            $refundStatus = $paidOnline ? 'Pending' : 'Not applicable';
            $cancel = $conn->prepare("UPDATE orders SET status = 'Cancelled', refund_amount = ?, refund_status = ? WHERE id = ? AND user_id = ?");
            $cancel->bind_param('dsii', $refundAmount, $refundStatus, $orderId, $userId);
            if (!$cancel->execute() || $cancel->affected_rows !== 1) throw new RuntimeException('The order could not be canceled.');
            $cancel->close();

            $foodId = (int)$order['food_item_id'];
            $quantity = (int)$order['quantity'];
            $stock = $conn->prepare('UPDATE food_items SET quantity = quantity + ?, order_count = GREATEST(COALESCE(order_count, 0) - ?, 0), is_available = 1 WHERE id = ?');
            if (!$stock) throw new RuntimeException('The order was not canceled. Please try again.');
            $stock->bind_param('iii', $quantity, $quantity, $foodId);
            if (!$stock->execute()) throw new RuntimeException('The order was not canceled. Please try again.');
            $stock->close();
            $conn->commit();
            profileFlash($paidOnline
                ? 'Order canceled. ₹' . number_format($refundAmount, 2) . ' refund recorded (85%); refund status is pending.'
                : 'Order canceled. No refund is due for cash on delivery.');
        } catch (Throwable $e) {
            $conn->rollback();
            profileFlash($e->getMessage(), 'error');
        }
    }

    if ($action === 'cancel_reservation') {
        $reservationId = (int)($_POST['reservation_id'] ?? 0);
        $stmt = $conn->prepare(
            "SELECT table_name, date, created_at, payment_method, price, status,
                    TIMESTAMPDIFF(SECOND, created_at, CURRENT_TIMESTAMP) AS booking_age_seconds,
                    (date > CURRENT_TIMESTAMP) AS is_upcoming
             FROM reservation WHERE id = ? AND user_id = ? LIMIT 1"
        );
        if (!$stmt) profileFlash('Could not check this reservation.', 'error');
        $stmt->bind_param('ii', $reservationId, $userId);
        $stmt->execute();
        $reservation = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $bookingTime = $reservation ? strtotime((string)$reservation['date']) : false;
        if (!$reservation || strtolower(trim((string)$reservation['status'])) !== 'reserved') {
            profileFlash('This reservation is no longer available to cancel.', 'error');
        }
        if (!$bookingTime || (int)$reservation['is_upcoming'] !== 1) {
            profileFlash('Only upcoming reservations can be canceled here.', 'error');
        }
        $bookingAge = (int)($reservation['booking_age_seconds'] ?? -1);
        if ($bookingAge < 0 || $bookingAge > 15 * 60) {
            profileFlash('Reservations can only be canceled within 15 minutes of being booked.', 'error');
        }
        try {
            $conn->begin_transaction();
            $paidOnline = in_array(strtolower(trim((string)$reservation['payment_method'])), ['card payment', 'upi payment'], true);
            $refundAmount = $paidOnline ? round((float)$reservation['price'] * 0.85, 2) : 0.0;
            $refundStatus = $paidOnline ? 'Pending' : 'Not applicable';
            $stmt = $conn->prepare("UPDATE reservation SET status = 'cancelled', refund_amount = ?, refund_status = ? WHERE id = ? AND user_id = ? AND status = 'reserved'");
            if (!$stmt) throw new RuntimeException('The reservation could not be canceled.');
            $stmt->bind_param('dsii', $refundAmount, $refundStatus, $reservationId, $userId);
            if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new RuntimeException('The reservation could not be canceled.');
            $stmt->close();
            $tableStmt = $conn->prepare("UPDATE book_tables SET status = 'available' WHERE table_name = ? AND status = 'reserved'");
            if (!$tableStmt) throw new RuntimeException('Could not release the table.');
            $tableStmt->bind_param('s', $reservation['table_name']);
            if (!$tableStmt->execute()) throw new RuntimeException('Could not release the table.');
            $tableStmt->close();
            $conn->commit();
            profileFlash($paidOnline
                ? 'Reservation canceled. ₹' . number_format($refundAmount, 2) . ' refund recorded (85%); refund status is pending. The table is available again.'
                : 'Reservation canceled. No refund is due. The table is available again.');
        } catch (Throwable $e) {
            $conn->rollback();
            profileFlash($e->getMessage(), 'error');
        }
    }
}

$stmt = $conn->prepare('SELECT id, username, email, phone, address, profile_image FROM users WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$user) {
    session_destroy();
    header('Location: login.php');
    exit;
}

$stmt = $conn->prepare(
    'SELECT o.id, o.food_item_id, o.quantity, o.total_price, o.payment_method, o.order_date, o.status,
            o.refund_amount, o.refund_status,
            TIMESTAMPDIFF(SECOND, o.order_date, CURRENT_TIMESTAMP) AS order_age_seconds,
            f.food_name, f.price, f.food_image
     FROM orders o JOIN food_items f ON f.id = o.food_item_id
     WHERE o.user_id = ? ORDER BY o.order_date DESC, o.id DESC LIMIT 100'
);
$stmt->bind_param('i', $userId);
$stmt->execute();
$orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$stmt = $conn->prepare(
    'SELECT r.id, r.payment_method, r.date, r.created_at, r.status, r.refund_amount, r.refund_status,
            TIMESTAMPDIFF(SECOND, r.created_at, CURRENT_TIMESTAMP) AS booking_age_seconds,
            (r.date > CURRENT_TIMESTAMP) AS is_upcoming,
            b.table_name, b.table_type, b.price, b.table_image
     FROM reservation r JOIN book_tables b ON r.table_name = b.table_name
     WHERE r.user_id = ? ORDER BY r.date DESC, r.id DESC LIMIT 100'
);
$stmt->bind_param('i', $userId);
$stmt->execute();
$reservations = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$activeOrders = 0;
$completedOrders = 0;
$canceledOrders = 0;
foreach ($orders as $order) {
    $status = strtolower(trim((string)$order['status']));
    if (in_array($status, ['ordered', 'pending', 'in progress'], true)) $activeOrders++;
    elseif ($status === 'cancelled') $canceledOrders++;
    else $completedOrders++;
}
$activeReservations = 0;
foreach ($reservations as $reservation) {
    if (strtolower(trim((string)$reservation['status'])) === 'reserved') $activeReservations++;
}
$initials = mb_strtoupper(mb_substr(trim((string)$user['username']), 0, 1));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>My Profile | DineSphere</title>
<style>
:root{--bg:#100f0d;--panel:#1b1815;--panel2:#24201c;--line:rgba(255,255,255,.11);--text:#f8f5ef;--muted:#b9afa4;--gold:#ffba1b;--gold2:#f59e0b;--red:#ff7878;--green:#6ee7a1;--shadow:0 22px 65px rgba(0,0,0,.28)}
*{box-sizing:border-box}body{margin:0;min-height:100vh;color:var(--text);font:15px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif;background:radial-gradient(ellipse at 88% 0%,rgba(245,158,11,.14),transparent 34%),var(--bg)}a{color:inherit}.topbar{height:72px;border-bottom:1px solid var(--line);background:rgba(16,15,13,.86);display:flex;align-items:center;position:sticky;top:0;z-index:5;backdrop-filter:blur(14px)}.top-inner{width:min(1460px,calc(100% - 40px));margin:auto;display:flex;align-items:center;justify-content:space-between}.brand{font-size:23px;font-weight:850;letter-spacing:-.7px;text-decoration:none}.brand span{color:var(--gold)}.nav{display:flex;align-items:center;gap:10px}.nav a{padding:9px 13px;text-decoration:none;color:var(--muted);border-radius:10px}.nav a:hover,.nav a.active{color:var(--gold);background:rgba(255,186,27,.09)}.user-nav{display:flex;align-items:center;gap:13px;color:var(--muted)}.logout{padding:9px 14px;border:1px solid var(--line);border-radius:10px;text-decoration:none;color:#ff9999}.shell{width:min(1320px,calc(100% - 40px));margin:46px auto 70px}.heading{display:flex;justify-content:space-between;align-items:end;gap:20px;margin-bottom:25px}.eyebrow{font-size:12px;letter-spacing:2px;text-transform:uppercase;color:var(--gold);font-weight:800}.heading h1{font-size:clamp(32px,4vw,46px);line-height:1.1;margin:8px 0}.heading p{margin:0;color:var(--muted);font-size:16px}.profile-hero{display:grid;grid-template-columns:1.3fr .7fr;gap:18px;margin-bottom:20px}.identity,.quick-card,.panel{border:1px solid var(--line);border-radius:20px;background:linear-gradient(145deg,rgba(39,33,27,.96),rgba(25,22,19,.96));box-shadow:var(--shadow)}.identity{padding:25px;display:flex;align-items:center;gap:19px;min-width:0}.avatar{width:78px;height:78px;flex:0 0 78px;display:grid;place-items:center;border-radius:24px;background:linear-gradient(140deg,var(--gold),var(--gold2));color:#19120a;font-size:31px;font-weight:900;box-shadow:0 12px 30px rgba(245,158,11,.2)}.identity h2{font-size:24px;margin:0 0 2px}.identity p{margin:0;color:var(--muted);overflow-wrap:anywhere}.identity-copy{min-width:0}.member-tag{display:inline-flex;margin-top:10px;padding:4px 10px;border:1px solid rgba(255,186,27,.25);border-radius:99px;background:rgba(255,186,27,.1);color:var(--gold);font-size:12px;font-weight:750}.quick-card{padding:22px;display:flex;flex-direction:column;justify-content:center}.quick-label{color:var(--muted);font-size:13px}.quick-number{font-size:30px;font-weight:850;color:var(--gold);line-height:1.25}.quick-text{color:var(--muted);font-size:13px}.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:13px;margin-bottom:22px}.stat{padding:18px 19px;border:1px solid var(--line);border-radius:16px;background:rgba(29,26,23,.86)}.stat-top{display:flex;justify-content:space-between;align-items:center;color:var(--muted);font-size:13px}.stat-icon{width:30px;height:30px;border-radius:10px;background:rgba(255,186,27,.11);color:var(--gold);display:grid;place-items:center}.stat strong{display:block;margin-top:8px;font-size:25px}.layout{display:grid;grid-template-columns:340px minmax(0,1fr);gap:20px;align-items:start}.panel{padding:22px}.panel h2{font-size:19px;margin:0 0 5px}.panel-lead{color:var(--muted);font-size:13px;margin:0 0 18px}.field{margin:15px 0}.field label{display:block;margin-bottom:6px;font-size:13px;font-weight:750}.field input,.field textarea{width:100%;min-height:45px;padding:11px 13px;border:1px solid var(--line);border-radius:11px;background:#211d19;color:var(--text);font:inherit;outline:none}.field textarea{min-height:92px;resize:vertical}.field input:focus,.field textarea:focus{border-color:var(--gold);box-shadow:0 0 0 3px rgba(255,186,27,.12)}.field input[readonly]{color:#b7afa5;background:#1a1714}.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:43px;padding:10px 15px;border:1px solid transparent;border-radius:11px;font:inherit;font-weight:800;text-decoration:none;cursor:pointer;transition:transform .18s,filter .18s}.btn:hover{transform:translateY(-1px);filter:brightness(1.08)}.btn-primary{background:linear-gradient(135deg,#ffc52f,#f59e0b);color:#1a1308}.btn-quiet{border-color:var(--line);background:#25211d;color:var(--text)}.btn-danger{border-color:rgba(255,120,120,.3);background:rgba(255,120,120,.08);color:#ff9c9c;min-height:36px;padding:7px 11px;font-size:12px}.account-note{padding:12px 13px;border:1px solid var(--line);border-radius:12px;color:var(--muted);font-size:12px;margin-top:15px}.flash{padding:12px 15px;border:1px solid rgba(110,231,161,.3);border-radius:12px;background:rgba(110,231,161,.09);color:var(--green);margin:0 0 18px}.flash.error{border-color:rgba(255,120,120,.34);background:rgba(255,120,120,.09);color:#ffabab}.section-head{display:flex;align-items:end;justify-content:space-between;gap:15px;margin:0 0 16px}.section-head h2{margin:0}.section-head p{margin:3px 0 0;color:var(--muted);font-size:13px}.history-block+.history-block{margin-top:22px}.records{display:grid;gap:11px}.record{display:grid;grid-template-columns:70px minmax(0,1fr) auto;gap:14px;align-items:center;padding:13px;border:1px solid var(--line);border-radius:15px;background:rgba(37,32,27,.72)}.record-image{width:70px;height:70px;object-fit:cover;border-radius:12px;background:#312a23}.record-main{min-width:0}.record-title{font-size:15px;font-weight:800;margin:0 0 3px;overflow-wrap:anywhere}.record-sub{font-size:12px;color:var(--muted);margin:2px 0}.record-price{font-weight:800;color:var(--gold);white-space:nowrap}.record-actions{display:flex;align-items:center;gap:8px;margin-top:8px;flex-wrap:wrap}.pill{display:inline-flex;align-items:center;padding:4px 9px;border:1px solid var(--line);border-radius:99px;font-size:11px;font-weight:750;color:#ddd2c4;text-transform:capitalize}.pill.active{color:var(--green);border-color:rgba(110,231,161,.24);background:rgba(110,231,161,.07)}.pill.cancelled{color:#ff9b9b;border-color:rgba(255,120,120,.24);background:rgba(255,120,120,.06)}.record-side{text-align:right;min-width:120px}.empty{padding:30px 20px;text-align:center;border:1px dashed rgba(255,255,255,.17);border-radius:15px;color:var(--muted)}.empty strong{display:block;color:var(--text);font-size:16px;margin-bottom:5px}.tab-row{display:flex;gap:8px;margin:0 0 17px;flex-wrap:wrap}.tab-row a{padding:8px 11px;border:1px solid var(--line);border-radius:10px;text-decoration:none;color:var(--muted);font-size:13px}.tab-row a:hover{border-color:rgba(255,186,27,.45);color:var(--gold)}.small-muted{font-size:11px;color:var(--muted)}@media(max-width:900px){.profile-hero{grid-template-columns:1fr}.layout{grid-template-columns:1fr}.stats{grid-template-columns:repeat(2,1fr)}}@media(max-width:580px){.top-inner,.shell{width:calc(100% - 24px)}.topbar{height:auto;min-height:64px}.top-inner{padding:11px 0;flex-wrap:wrap;gap:10px}.brand{font-size:20px}.nav{order:3;width:100%;overflow:auto}.nav a{padding:7px 9px;font-size:13px;white-space:nowrap}.user-nav{font-size:12px}.shell{margin:28px auto 48px}.heading{align-items:start;flex-direction:column}.identity{padding:19px}.avatar{width:62px;height:62px;flex-basis:62px;border-radius:19px;font-size:25px}.stats{gap:9px}.stat{padding:14px}.stat strong{font-size:21px}.panel{padding:16px}.record{grid-template-columns:54px minmax(0,1fr);gap:10px}.record-image{width:54px;height:54px}.record-side{grid-column:2;display:flex;align-items:center;justify-content:space-between;text-align:left;min-width:0}.record-price{font-size:13px}}
.nav a{transition:.2s}.nav a:hover,.nav a.active{box-shadow:inset 0 0 0 1px rgba(255,186,27,.22)}.logout{background:rgba(255,120,120,.06);transition:.2s}.logout:hover{background:rgba(255,120,120,.16)}.avatar{overflow:hidden}.avatar img{width:100%;height:100%;object-fit:cover}.btn-danger:disabled{opacity:.45;cursor:not-allowed;transform:none}.record{transition:border-color .2s,transform .2s}.record:hover{border-color:rgba(255,186,27,.28);transform:translateY(-1px)}.text-link{display:inline-flex;align-items:center;gap:7px;padding:8px 12px;border:1px solid rgba(255,186,27,.24);border-radius:10px;background:rgba(255,186,27,.07);color:var(--gold);text-decoration:none;font-size:12px;font-weight:750;transition:.2s}.text-link:hover{background:rgba(255,186,27,.15);border-color:rgba(255,186,27,.5);transform:translateY(-1px)}.photo-control{display:flex;align-items:center;gap:14px;padding:12px;border:1px solid var(--line);border-radius:13px;background:rgba(255,255,255,.025)}.photo-preview{width:54px;height:54px;flex:0 0 54px;border-radius:16px;overflow:hidden;display:grid;place-items:center;background:linear-gradient(140deg,var(--gold),var(--gold2));color:#1a1308;font-size:21px;font-weight:900}.photo-preview img{width:100%;height:100%;object-fit:cover}.photo-upload{min-width:0}.photo-upload input{font-size:12px;max-width:100%;color:var(--muted)}.photo-upload small{display:block;color:var(--muted);margin-top:4px}.progress{display:flex;align-items:center;gap:5px;margin:10px 0 2px;max-width:440px}.progress-step{display:flex;align-items:center;gap:5px;flex:1;color:#81776d;font-size:10px;white-space:nowrap}.progress-step:after{content:"";height:2px;flex:1;background:var(--line)}.progress-step:last-child:after{display:none}.progress-step.done{color:var(--gold)}.progress-dot{width:7px;height:7px;border-radius:50%;background:currentColor;flex:0 0 7px}.btn-danger:disabled{opacity:.48;cursor:not-allowed}.small-muted{font-size:11px;color:var(--muted)}
.avatar-wrap{position:relative;width:78px;height:78px;flex:0 0 78px}.avatar-wrap .avatar{width:100%;height:100%;flex:auto;overflow:hidden}.avatar img{width:100%;height:100%;object-fit:cover;border-radius:inherit}.camera-button{position:absolute;right:-7px;bottom:-6px;z-index:2;width:32px;height:32px;display:grid;place-items:center;border:2px solid #211b14;border-radius:50%;background:linear-gradient(135deg,#ffd44e,#f59e0b);color:#19120a;cursor:pointer;box-shadow:0 4px 14px #0008;transition:transform .18s,filter .18s}.camera-button:hover{transform:scale(1.09);filter:brightness(1.1)}.camera-button svg{width:15px;height:15px}.visually-hidden{position:absolute!important;width:1px!important;height:1px!important;padding:0!important;margin:-1px!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;white-space:nowrap!important;border:0!important}.photo-hint{display:block;margin:8px 0 15px;color:var(--muted);font-size:12px}.text-link{display:inline-flex;align-items:center;gap:7px;padding:8px 12px;border:1px solid rgba(255,186,27,.24);border-radius:10px;background:rgba(255,186,27,.07);color:var(--gold);text-decoration:none;font-size:12px;font-weight:750;transition:.2s}.text-link:hover{background:rgba(255,186,27,.15);border-color:rgba(255,186,27,.5);transform:translateY(-1px)}.nav a{transition:.2s}.nav a:hover,.nav a.active{box-shadow:inset 0 0 0 1px rgba(255,186,27,.22)}.btn-danger:disabled{opacity:.48;cursor:not-allowed;transform:none}.record{transition:border-color .2s,transform .2s}.record:hover{border-color:rgba(255,186,27,.28);transform:translateY(-1px)}@media(max-width:580px){.avatar-wrap{width:62px;height:62px;flex-basis:62px}}
.heading{position:relative}.heading h1{background:linear-gradient(100deg,#fff 15%,#ffd56b 72%,#f59e0b);-webkit-background-clip:text;background-clip:text;color:transparent;letter-spacing:-1.4px}.identity{position:relative;overflow:hidden;background:radial-gradient(circle at 92% 10%,rgba(255,186,27,.18),transparent 45%),linear-gradient(135deg,#2a2117,#191614 75%)}.identity:after{content:"";position:absolute;width:210px;height:210px;right:-92px;bottom:-150px;border:1px solid rgba(255,186,27,.18);border-radius:50%;box-shadow:0 0 0 18px rgba(255,186,27,.035),0 0 0 38px rgba(255,186,27,.025);pointer-events:none}.quick-card{position:relative;overflow:hidden;background:radial-gradient(circle at 100% 0%,rgba(255,186,27,.18),transparent 60%),linear-gradient(145deg,#241c13,#191614)}.quick-card:after{content:"✦";position:absolute;right:23px;bottom:7px;color:rgba(255,186,27,.22);font-size:70px;line-height:1}.stat{position:relative;overflow:hidden;transition:transform .2s,border-color .2s,background .2s}.stat:hover{transform:translateY(-3px);border-color:rgba(255,186,27,.35);background:rgba(48,38,26,.92)}.stat-icon{font-size:17px;font-weight:850}.panel{position:relative;border-color:rgba(255,255,255,.13);background:linear-gradient(150deg,rgba(35,30,25,.98),rgba(23,20,18,.98))}.panel:before{content:"";position:absolute;left:22px;right:22px;top:0;height:1px;background:linear-gradient(90deg,transparent,rgba(255,186,27,.35),transparent);pointer-events:none}.nav a{border:1px solid transparent;transition:.2s}.nav a:hover,.nav a.active{border-color:rgba(255,186,27,.23);background:linear-gradient(120deg,rgba(255,186,27,.13),rgba(255,186,27,.045));color:#ffd05a}.brand{transition:filter .2s}.brand:hover{filter:drop-shadow(0 0 10px rgba(255,186,27,.32))}.refund-panel{display:grid;gap:2px;margin-top:10px;padding:10px 12px;border:1px solid rgba(110,231,161,.26);border-radius:11px;background:rgba(110,231,161,.07);color:var(--green);font-size:12px}.refund-panel strong{font-size:13px}.refund-panel span{color:#b6cfc0}.refund-panel.no-refund{border-color:rgba(255,255,255,.13);background:rgba(255,255,255,.035);color:var(--muted)}.refund-panel.no-refund span{color:var(--muted)}
.confirm-overlay{position:fixed;inset:0;z-index:30;display:grid;place-items:center;padding:20px;background:rgba(8,7,6,.78);backdrop-filter:blur(8px)}.confirm-overlay[hidden]{display:none}.confirm-card{width:min(100%,440px);padding:27px;border:1px solid rgba(255,186,27,.28);border-radius:22px;background:radial-gradient(circle at 100% 0%,rgba(255,186,27,.15),transparent 50%),linear-gradient(145deg,#282018,#171513);box-shadow:0 30px 100px #0009;animation:confirmEnter .22s ease-out}.confirm-symbol{display:grid;place-items:center;width:46px;height:46px;margin-bottom:16px;border:1px solid rgba(255,186,27,.35);border-radius:15px;background:rgba(255,186,27,.1);color:var(--gold);font-size:25px;font-weight:900}.confirm-card h2{margin:0 0 8px;font-size:22px}.confirm-card p{margin:0;color:var(--muted);line-height:1.65}.confirm-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:22px}.confirm-final{background:linear-gradient(135deg,#ff8a8a,#e94c4c);color:white}.confirm-final:hover{filter:brightness(1.12)}@keyframes confirmEnter{from{opacity:0;transform:translateY(8px) scale(.98)}to{opacity:1;transform:none}}
</style>
</head>
<body>
<header class="topbar"><div class="top-inner">
    <a class="brand" href="index.php">Dine<span>Sphere</span></a>
    <nav class="nav" aria-label="Main navigation">
        <a href="index.php">Home</a><a href="order.php">Menu</a><a href="mycart.php">My cart</a><a class="active" href="myprofile.php">My profile</a>
    </nav>
    <div class="user-nav"><span>Hi, <strong><?= profileEscape($user['username']) ?></strong></span><a class="logout" href="logout.php">Logout</a></div>
</div></header>

<main class="shell">
    <div class="heading"><div><div class="eyebrow">Your account</div><h1>My profile</h1><p>Manage your details and keep track of your dining activity.</p></div><a class="btn btn-quiet" href="order.php">Explore the menu <span aria-hidden="true">→</span></a></div>
    <?php if ($flash !== ''): ?><div class="flash <?= $flashType === 'error' ? 'error' : '' ?>" role="status"><?= profileEscape($flash) ?></div><?php endif; ?>

    <section class="profile-hero">
        <div class="identity"><div class="avatar-wrap"><div class="avatar" id="profileAvatar" aria-hidden="true"><?php if (!empty($user['profile_image'])): ?><img src="<?= profileEscape($user['profile_image']) ?>" alt=""><?php else: ?><?= profileEscape($initials ?: 'U') ?><?php endif; ?></div><label class="camera-button" for="profile_photo" title="Change profile photo" aria-label="Change profile photo"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 4h-4L8 7H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3z"/><circle cx="12" cy="13" r="3"/></svg></label></div><div class="identity-copy"><h2><?= profileEscape($user['username']) ?></h2><p><?= profileEscape($user['email']) ?></p><span class="member-tag">DineSphere member</span></div></div>
        <div class="quick-card"><span class="quick-label">Upcoming table reservations</span><span class="quick-number"><?= $activeReservations ?></span><span class="quick-text">Your booked tables, all in one place</span></div>
    </section>

    <section class="stats" aria-label="Account activity">
        <div class="stat"><div class="stat-top"><span>Orders placed</span><span class="stat-icon">⌑</span></div><strong><?= count($orders) ?></strong></div>
        <div class="stat"><div class="stat-top"><span>In progress</span><span class="stat-icon">◷</span></div><strong><?= $activeOrders ?></strong></div>
        <div class="stat"><div class="stat-top"><span>Completed</span><span class="stat-icon">✓</span></div><strong><?= $completedOrders ?></strong></div>
        <div class="stat"><div class="stat-top"><span>Reservations</span><span class="stat-icon">▦</span></div><strong><?= count($reservations) ?></strong></div>
    </section>

    <div class="layout">
        <aside class="panel">
            <h2>Personal details</h2><p class="panel-lead">Keep your contact and delivery information up to date.</p>
            <form id="profileForm" method="post" action="myprofile.php" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= profileEscape($csrf) ?>"><input type="hidden" name="action" value="save_profile">
                <input id="profile_photo" name="profile_photo" type="file" accept="image/jpeg,image/png,image/webp" class="visually-hidden" aria-label="Choose a profile photo">
                <span id="photoHint" class="photo-hint">Tap the camera icon on your profile photo to choose a new image.</span>
                <div class="field"><label for="username">Full name</label><input id="username" name="username" maxlength="100" value="<?= profileEscape($user['username']) ?>" required></div>
                <div class="field"><label for="email">Email address</label><input id="email" value="<?= profileEscape($user['email']) ?>" readonly><span class="small-muted">Contact the restaurant to change your sign-in email.</span></div>
                <div class="field"><label for="phone">Phone number</label><input id="phone" name="phone" type="tel" maxlength="30" value="<?= profileEscape($user['phone']) ?>" autocomplete="tel"></div>
                <div class="field"><label for="address">Delivery address</label><textarea id="address" name="address" maxlength="1000" autocomplete="street-address"><?= profileEscape($user['address']) ?></textarea></div>
                <button class="btn btn-primary" type="submit">Save changes</button>
            </form>
            <div class="account-note">Your saved phone number and address can be used at checkout. You can update them here anytime.</div>
        </aside>

        <section class="panel">
            <div class="history-block">
                <div class="section-head"><div><h2>Order history</h2><p>Your recent food orders and their current status.</p></div><a class="text-link" href="mycart.php">Open cart <span>→</span></a></div>
                <?php if (!$orders): ?>
                    <div class="empty"><strong>No orders yet</strong>Your next favorite meal is waiting on the menu.</div>
                <?php else: ?><div class="records">
                    <?php foreach ($orders as $order): $status = strtolower(trim((string)$order['status'])); $delivered = in_array($status, ['delivered','delivered successfully','completed','complete'], true); $active = !$delivered && in_array($status, ['ordered','pending','in progress','preparing','on the way','out for delivery'], true); $stamp = strtotime((string)$order['order_date']); $ageSeconds = (int)$order['order_age_seconds']; $canCancel = $active && $ageSeconds >= 0 && $ageSeconds <= 900; $paidOnline = in_array(strtolower(trim((string)$order['payment_method'])), ['card payment','upi payment'], true); $refundEstimate = $paidOnline ? round((float)$order['total_price'] * 0.85, 2) : 0; $cancelConfirm = $paidOnline ? 'This order was paid online. Cancel it to request an 85% refund of ₹' . number_format($refundEstimate, 2) . '. The remaining 15% is retained. Continue?' : 'This is a cash-on-delivery order. Do you want to cancel it? No refund is due.'; $progress = $status === 'cancelled' ? 0 : ($delivered ? 4 : (in_array($status,['on the way','out for delivery'],true) ? 3 : (in_array($status,['in progress','preparing'],true) ? 2 : 1))); ?>
                    <article class="record">
                        <img class="record-image" src="<?= profileEscape(profileImage($order['food_image'] ?? null)) ?>" alt="<?= profileEscape($order['food_name']) ?>">
                        <div class="record-main"><h3 class="record-title"><?= profileEscape($order['food_name']) ?></h3><p class="record-sub">Qty <?= (int)$order['quantity'] ?> · <?= profileEscape($order['payment_method']) ?></p><p class="record-sub"><?= $stamp ? profileEscape(date('d M Y · h:i A', $stamp)) : profileEscape($order['order_date']) ?></p><div class="record-actions"><span class="pill <?= $active || $delivered ? 'active' : ($status === 'cancelled' ? 'cancelled' : '') ?>"><?= profileEscape($status ?: 'ordered') ?></span><?php if ($active): ?><form method="post" action="myprofile.php" data-confirm="<?= profileEscape($cancelConfirm) ?>"><input type="hidden" name="csrf_token" value="<?= profileEscape($csrf) ?>"><input type="hidden" name="action" value="cancel_order"><input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>"><button class="btn btn-danger" type="submit" <?= !$canCancel ? 'disabled title="The 15-minute cancellation window has closed."' : '' ?>><?= $canCancel ? 'Cancel order' : 'Cancellation closed' ?></button></form><?php endif; ?></div><?php if ($status !== 'cancelled'): ?><div class="progress" aria-label="Order progress"><?php foreach (['Received','Preparing','On the way','Delivered'] as $index => $step): ?><span class="progress-step <?= ($index + 1) <= $progress ? 'done' : '' ?>"><i class="progress-dot"></i><?= $step ?></span><?php endforeach; ?></div><?php elseif ($paidOnline && (float)$order['refund_amount'] > 0): ?><div class="refund-panel"><strong>Refund: ₹<?= number_format((float)$order['refund_amount'], 2) ?></strong><span><?= profileEscape($order['refund_status'] ?: 'Pending') ?> · 85% of paid amount; 15% retained</span></div><?php elseif (!$paidOnline && $status === 'cancelled'): ?><div class="refund-panel no-refund"><strong>No refund due</strong><span>Cash on delivery was not paid online.</span></div><?php endif; ?></div>
                        <div class="record-side"><span class="record-price">₹<?= number_format((float)$order['total_price'], 2) ?></span><span class="small-muted"><?= $paidOnline ? 'Paid online' : 'Pay on delivery' ?></span></div>
                    </article>
                    <?php endforeach; ?>
                </div><?php endif; ?>
            </div>

            <div class="history-block">
                <div class="section-head"><div><h2>Table reservations</h2><p>Review upcoming and past reservations.</p></div><a class="text-link" href="booking.php">Book a table <span>→</span></a></div>
                <?php if (!$reservations): ?>
                    <div class="empty"><strong>No reservations yet</strong>Find a table for your next visit.</div>
                <?php else: ?><div class="records">
                    <?php foreach ($reservations as $reservation): $status = strtolower(trim((string)$reservation['status'])); $bookingStamp = strtotime((string)$reservation['date']); $bookingAgeSeconds = $reservation['booking_age_seconds'] !== null ? (int)$reservation['booking_age_seconds'] : -1; $upcoming = $status === 'reserved' && (int)$reservation['is_upcoming'] === 1; $reservationCanCancel = $upcoming && $bookingAgeSeconds >= 0 && $bookingAgeSeconds <= 900; $reservationPaidOnline = in_array(strtolower(trim((string)$reservation['payment_method'])), ['card payment','upi payment'], true); $reservationRefundEstimate = $reservationPaidOnline ? round((float)$reservation['price'] * 0.85, 2) : 0; $reservationConfirm = $reservationPaidOnline ? 'This reservation was paid online. Cancel it to request an 85% refund of ₹' . number_format($reservationRefundEstimate, 2) . '. The remaining 15% is retained. Continue?' : 'Do you want to cancel this reservation?'; ?>
                    <article class="record">
                        <img class="record-image" src="<?= profileEscape(profileImage($reservation['table_image'] ?? null, 'table')) ?>" alt="<?= profileEscape($reservation['table_name']) ?>">
                        <div class="record-main"><h3 class="record-title"><?= profileEscape($reservation['table_name']) ?> <span class="small-muted">· <?= profileEscape($reservation['table_type']) ?></span></h3><p class="record-sub"><?= $bookingStamp ? profileEscape(date('D, d M Y · h:i A', $bookingStamp)) : profileEscape($reservation['date']) ?></p><p class="record-sub"><?= profileEscape($reservation['payment_method']) ?></p><div class="record-actions"><span class="pill <?= $status === 'reserved' ? 'active' : ($status === 'cancelled' ? 'cancelled' : '') ?>"><?= profileEscape($status) ?></span><?php if ($upcoming): ?><form method="post" action="myprofile.php" data-confirm="<?= profileEscape($reservationConfirm) ?>"><input type="hidden" name="csrf_token" value="<?= profileEscape($csrf) ?>"><input type="hidden" name="action" value="cancel_reservation"><input type="hidden" name="reservation_id" value="<?= (int)$reservation['id'] ?>"><button class="btn btn-danger" type="submit" <?= !$reservationCanCancel ? 'disabled title="The 15-minute reservation cancellation window has closed."' : '' ?>><span aria-hidden="true">×</span> <?= $reservationCanCancel ? 'Cancel reservation' : 'Cancellation closed' ?></button></form><?php endif; ?></div><?php if ($status === 'cancelled' && $reservationPaidOnline && (float)$reservation['refund_amount'] > 0): ?><div class="refund-panel"><strong>Refund: ₹<?= number_format((float)$reservation['refund_amount'], 2) ?></strong><span><?= profileEscape($reservation['refund_status'] ?: 'Pending') ?> · 85% of paid amount; 15% retained</span></div><?php elseif ($status === 'cancelled' && !$reservationPaidOnline): ?><div class="refund-panel no-refund"><strong>No refund due</strong><span>No online payment was recorded.</span></div><?php endif; ?></div>
                    </article>
                    <?php endforeach; ?>
                </div><?php endif; ?>
            </div>
        </section>
    </div>
</main>
<div class="confirm-overlay" id="cancelDialog" hidden>
    <section class="confirm-card" role="dialog" aria-modal="true" aria-labelledby="cancelDialogTitle">
        <div class="confirm-symbol" aria-hidden="true">!</div>
        <h2 id="cancelDialogTitle">Confirm cancellation</h2>
        <p id="cancelDialogMessage"></p>
        <div class="confirm-actions"><button class="btn btn-quiet" type="button" id="keepOrder">Keep it</button><button class="btn btn-danger confirm-final" type="button" id="confirmCancel">Yes, cancel</button></div>
    </section>
</div>
<script>
const photoInput = document.getElementById('profile_photo');
photoInput?.addEventListener('change', () => {
    const file = photoInput.files && photoInput.files[0];
    if (!file) return;
    if (!['image/jpeg','image/png','image/webp'].includes(file.type) || file.size > 4 * 1024 * 1024) {
        photoInput.value = '';
        document.getElementById('photoHint').textContent = 'Choose a JPG, PNG, or WEBP image smaller than 4 MB.';
        return;
    }
    const preview = URL.createObjectURL(file);
    document.getElementById('profileAvatar').innerHTML = `<img src="${preview}" alt="Selected profile photo">`;
    document.getElementById('photoHint').textContent = `Saving ${file.name} to your profile…`;
    document.getElementById('profileForm').requestSubmit();
});

const cancelDialog = document.getElementById('cancelDialog');
let pendingCancellation = null;
document.querySelectorAll('form[data-confirm]').forEach(form => {
    form.addEventListener('submit', event => {
        if (form.dataset.confirmed === 'yes') return;
        event.preventDefault();
        pendingCancellation = form;
        document.getElementById('cancelDialogMessage').textContent = form.dataset.confirm || 'Do you want to cancel?';
        cancelDialog.hidden = false;
        document.getElementById('confirmCancel').focus();
    });
});
function closeCancelDialog() {
    cancelDialog.hidden = true;
    pendingCancellation = null;
}
document.getElementById('keepOrder').addEventListener('click', closeCancelDialog);
cancelDialog.addEventListener('click', event => { if (event.target === cancelDialog) closeCancelDialog(); });
document.addEventListener('keydown', event => { if (event.key === 'Escape' && !cancelDialog.hidden) closeCancelDialog(); });
document.getElementById('confirmCancel').addEventListener('click', () => {
    if (!pendingCancellation) return;
    const form = pendingCancellation;
    form.dataset.confirmed = 'yes';
    form.requestSubmit();
});
</script>
</body>
</html>
