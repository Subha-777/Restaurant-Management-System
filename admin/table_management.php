<?php
session_start();
if (empty($_SESSION['admin_logged_in'])) { header('Location: alogin.php'); exit; }
require_once __DIR__ . '/Configure.php';
date_default_timezone_set('Asia/Kolkata');
if ($conn instanceof mysqli) $conn->query("SET time_zone = '+05:30'");

if (empty($_SESSION['admin_reservations_csrf'])) $_SESSION['admin_reservations_csrf'] = bin2hex(random_bytes(32));
$csrf = (string)$_SESSION['admin_reservations_csrf'];
$flash = (string)($_SESSION['admin_reservations_flash'] ?? '');
$flashType = (string)($_SESSION['admin_reservations_flash_type'] ?? 'success');
unset($_SESSION['admin_reservations_flash'], $_SESSION['admin_reservations_flash_type']);

function reservationEscape($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function reservationFlash(string $message, string $type = 'success'): void {
    $_SESSION['admin_reservations_flash'] = $message;
    $_SESSION['admin_reservations_flash_type'] = $type;
    header('Location: ' . basename((string)($_SERVER['PHP_SELF'] ?? 'manage_reservations.php'))); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) reservationFlash('Your session expired. Reload and try again.', 'error');
    $id = (int)($_POST['reservation_id'] ?? 0);
    $status = trim((string)($_POST['status'] ?? ''));
    if ($id < 1 || !in_array($status, ['Reserved', 'Seated', 'Completed', 'Cancelled'], true)) reservationFlash('Choose a valid reservation and status.', 'error');
    try {
        $conn->begin_transaction();
        $stmt = $conn->prepare('SELECT r.table_name, r.payment_method, r.status, b.price AS table_price FROM reservation r LEFT JOIN book_tables b ON b.table_name = r.table_name WHERE r.id = ? FOR UPDATE');
        if (!$stmt) throw new RuntimeException('Could not load the reservation.');
        $stmt->bind_param('i', $id); $stmt->execute(); $booking = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$booking) throw new RuntimeException('Reservation not found.');
        $oldStatus = strtolower(trim((string)$booking['status']));
        if (in_array($oldStatus, ['cancelled', 'completed'], true) && strtolower($status) !== $oldStatus) throw new RuntimeException('A canceled or completed reservation cannot be reopened here.');
        if (strtolower($status) === 'cancelled') {
            if ($oldStatus === 'cancelled') throw new RuntimeException('This reservation is already canceled.');
            $paidOnline = in_array(strtolower(trim((string)$booking['payment_method'])), ['card payment', 'upi payment'], true);
            $refundAmount = $paidOnline ? round((float)$booking['table_price'] * 0.85, 2) : 0.0;
            $refundStatus = $paidOnline ? 'Pending' : 'Not applicable';
            $update = $conn->prepare("UPDATE reservation SET status = 'cancelled', refund_amount = ?, refund_status = ? WHERE id = ? AND status <> 'cancelled'");
            if (!$update) throw new RuntimeException('Could not cancel the reservation.');
            $update->bind_param('dsi', $refundAmount, $refundStatus, $id);
        } else {
            $refundAmount = 0.0; $refundStatus = 'Not applicable';
            $update = $conn->prepare('UPDATE reservation SET status = ? WHERE id = ?');
            if (!$update) throw new RuntimeException('Could not update the reservation.');
            $update->bind_param('si', $status, $id);
        }
        if (!$update->execute()) { $update->close(); throw new RuntimeException('Could not update the reservation.'); }
        $update->close();
        if (strtolower($status) === 'cancelled') {
            $release = $conn->prepare("UPDATE book_tables SET status = 'available' WHERE table_name = ? AND status = 'reserved'");
            if (!$release) throw new RuntimeException('Could not release the table.');
            $release->bind_param('s', $booking['table_name']);
            if (!$release->execute()) { $release->close(); throw new RuntimeException('Could not release the table.'); }
            $release->close();
        }
        $conn->commit();
        reservationFlash(strtolower($status) === 'cancelled'
            ? ($refundAmount > 0 ? 'Reservation canceled. ₹' . number_format($refundAmount, 2) . ' (85%) recorded as a pending refund.' : 'Reservation canceled. No online refund is due.')
            : 'Reservation status updated to ' . $status . '.');
    } catch (Throwable $e) {
        $conn->rollback(); reservationFlash($e->getMessage(), 'error');
    }
}

$reservations = [];
$pageError = '';
$result = $conn->query("SELECT r.id, r.user_id, r.table_name, r.name, r.email, r.phone, r.date, r.time, r.num_guests, r.special_requests,
                               r.payment_method, r.status, r.created_at, r.refund_amount, r.refund_status,
                               b.table_type, b.price AS table_price, b.table_image
                        FROM reservation r LEFT JOIN book_tables b ON b.table_name = r.table_name
                        ORDER BY CASE WHEN LOWER(r.status) IN ('reserved','seated') THEN 0 ELSE 1 END,
                                 r.date DESC, r.time DESC, r.id DESC");
if ($result) $reservations = $result->fetch_all(MYSQLI_ASSOC); else $pageError = 'Reservations could not be loaded. Check the reservation table and its fields.';
$counts = ['all'=>count($reservations), 'upcoming'=>0, 'today'=>0, 'cancelled'=>0];
$today = date('Y-m-d');
foreach ($reservations as $row) {
    $state = strtolower(trim((string)$row['status']));
    if (in_array($state, ['reserved','seated'], true) && (string)$row['date'] >= $today) $counts['upcoming']++;
    if (in_array($state, ['reserved','seated'], true) && (string)$row['date'] === $today) $counts['today']++;
    if ($state === 'cancelled') $counts['cancelled']++;
}
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Manage Reservations | DineSphere Admin</title>
<style>
:root{--bg:#12100e;--panel:#1d1916;--panel2:#25201c;--text:#f6f2ec;--muted:#bdb3a9;--gold:#fbbf24;--amber:#f59e0b;--line:rgba(255,255,255,.1);--green:#74dfa2;--red:#ff8989;--blue:#86c8ff}*{box-sizing:border-box}body{margin:0;background:radial-gradient(ellipse at 83% 0%,rgba(245,158,11,.13),transparent 36%),var(--bg);color:var(--text);font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}.page{width:min(1450px,calc(100% - 44px));margin:36px auto 64px}.head{display:flex;justify-content:space-between;align-items:end;gap:18px;margin-bottom:22px}.eyebrow{color:var(--gold);font-size:12px;font-weight:850;letter-spacing:2px;text-transform:uppercase}.head h1{margin:5px 0;font-size:clamp(30px,4vw,42px);letter-spacing:-1px}.head h1 span{color:var(--gold)}.head p{margin:0;color:var(--muted)}.head-link{padding:10px 14px;border:1px solid rgba(251,191,36,.25);border-radius:11px;background:linear-gradient(135deg,#ffc52f,#f59e0b);color:#19130b;text-decoration:none;font-size:12px;font-weight:850}.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:13px;margin-bottom:18px}.stat{padding:15px 17px;border:1px solid var(--line);border-radius:15px;background:linear-gradient(145deg,#27221d,#1a1714)}.stat span{color:var(--muted);font-size:12px}.stat strong{display:block;margin-top:3px;font-size:25px}.stat.gold strong{color:var(--gold)}.flash{margin:0 0 15px;padding:12px 14px;border:1px solid rgba(116,223,162,.25);border-radius:11px;background:rgba(116,223,162,.07);color:var(--green)}.flash.error{border-color:rgba(255,137,137,.27);background:rgba(255,137,137,.07);color:#ffaaaa}.toolbar{display:flex;gap:10px;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:14px}.filters{display:flex;gap:9px;flex-wrap:wrap}.input{min-height:41px;padding:9px 12px;border:1px solid var(--line);border-radius:10px;background:#211d19;color:var(--text);font:inherit;outline:none}.input:focus{border-color:rgba(251,191,36,.55);box-shadow:0 0 0 3px rgba(251,191,36,.08)}.search{width:min(350px,80vw)}.muted{color:var(--muted);font-size:12px}.list{display:grid;gap:12px}.booking{display:grid;grid-template-columns:minmax(0,1fr) 210px;gap:18px;padding:17px;border:1px solid var(--line);border-radius:17px;background:linear-gradient(145deg,#25201c,#1a1714);box-shadow:0 12px 30px rgba(0,0,0,.17)}.booking:hover{border-color:rgba(251,191,36,.28)}.booking-main{min-width:0}.topline{display:flex;align-items:center;gap:9px;flex-wrap:wrap}.guest{margin:0;font-size:18px}.id{color:var(--muted);font-size:11px}.pill{padding:4px 9px;border:1px solid var(--line);border-radius:99px;font-size:10px;font-weight:850;text-transform:capitalize}.pill.reserved{color:var(--green);border-color:rgba(116,223,162,.23);background:rgba(116,223,162,.06)}.pill.seated{color:var(--blue);border-color:rgba(134,200,255,.22);background:rgba(134,200,255,.06)}.pill.completed{color:#c6b7ff}.pill.cancelled{color:var(--red);border-color:rgba(255,137,137,.22)}.facts{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px;margin:13px 0}.fact{padding:9px 10px;border:1px solid rgba(255,255,255,.055);border-radius:10px;background:rgba(255,255,255,.018);min-width:0}.fact span{display:block;color:var(--muted);font-size:10px;text-transform:uppercase;letter-spacing:.45px}.fact strong{display:block;margin-top:2px;overflow-wrap:anywhere;font-size:12px}.request{padding:10px 12px;border-left:2px solid rgba(251,191,36,.55);border-radius:0 9px 9px 0;background:rgba(251,191,36,.045);color:#e0d5c8;font-size:12px}.request b{color:var(--gold)}.refund{margin-top:9px;color:var(--gold);font-size:11px;font-weight:750}.booking-side{display:flex;flex-direction:column;justify-content:center;gap:9px;padding-left:15px;border-left:1px solid var(--line)}.amount{color:var(--gold);font-size:19px;font-weight:900}.amount-label{margin-top:-8px;color:var(--muted);font-size:10px}.payment{color:var(--muted);font-size:11px}.status-form{display:grid;gap:7px;margin-top:4px}.status-form select,.status-form button{width:100%;min-height:37px;border-radius:9px;font:inherit;font-size:11px;font-weight:800}.status-form select{padding:7px 9px;border:1px solid var(--line);background:#211d19;color:var(--text)}.status-form button{border:0;background:linear-gradient(135deg,#ffc52f,#f59e0b);color:#18120a;cursor:pointer}.status-form button:hover{filter:brightness(1.08)}.empty{padding:40px 20px;border:1px dashed var(--line);border-radius:15px;text-align:center;color:var(--muted)}.empty b{display:block;color:var(--text);font-size:17px;margin-bottom:5px}.side-link[href="manage_reservations.php"]{background:var(--accent-soft);color:var(--accent-bright);padding-left:18px}@media(max-width:850px){.booking{grid-template-columns:minmax(0,1fr) 175px}.facts{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:620px){.page{width:calc(100% - 24px);margin-top:24px}.head{align-items:flex-start;flex-direction:column}.head-link{width:100%;text-align:center}.stats{grid-template-columns:repeat(2,1fr);gap:8px}.stat{padding:12px}.stat strong{font-size:21px}.search{width:100%}.filters{width:100%}.input{flex:1}.booking{grid-template-columns:1fr;gap:12px;padding:14px}.booking-side{padding:12px 0 0;border-left:0;border-top:1px solid var(--line)}.amount-label{margin:0}.status-form{grid-template-columns:1fr 1fr}}
</style></head><body>
<?php $adminPageHeading = 'Manage Reservations'; include __DIR__ . '/sidenav.php'; ?>
<main class="page">
<header class="head"><div><div class="eyebrow">Guest experience</div><h1>Manage <span>reservations</span></h1><p>Review guest bookings, table assignments, payment and reservation status.</p></div><a class="head-link" href="table_management.php">Manage tables&nbsp; →</a></header>
<?php if ($flash !== ''): ?><div class="flash <?= $flashType === 'error' ? 'error' : '' ?>" role="status"><?= reservationEscape($flash) ?></div><?php endif; ?>
<?php if ($pageError !== ''): ?><div class="flash error"><?= reservationEscape($pageError) ?></div><?php endif; ?>
<section class="stats"><article class="stat gold"><span>All reservations</span><strong><?= number_format($counts['all']) ?></strong></article><article class="stat"><span>Upcoming guests</span><strong><?= number_format($counts['upcoming']) ?></strong></article><article class="stat"><span>Expected today</span><strong><?= number_format($counts['today']) ?></strong></article><article class="stat"><span>Canceled</span><strong><?= number_format($counts['cancelled']) ?></strong></article></section>
<div class="toolbar"><div class="filters"><input class="input search" id="reservationSearch" type="search" placeholder="Search guest, table, email or phone…" aria-label="Search reservations"><select class="input" id="reservationFilter" aria-label="Filter reservations"><option value="all">All reservations</option><option value="upcoming">Upcoming</option><option value="reserved">Reserved</option><option value="seated">Seated</option><option value="completed">Completed</option><option value="cancelled">Canceled</option></select></div><span class="muted" id="reservationCount"><?= count($reservations) ?> reservations · newest first</span></div>
<section class="list" id="reservationList">
<?php if (!$reservations): ?><div class="empty"><b>No reservations yet</b>Customer table bookings will appear here.</div><?php else: foreach ($reservations as $booking):
    $statusKey = strtolower(trim((string)$booking['status'])); $statusClass = in_array($statusKey,['reserved','seated','completed','cancelled'],true) ? $statusKey : 'reserved';
    $dateStamp = strtotime((string)$booking['date']);
    $timeStamp = strtotime((string)$booking['time']);
    $stamp = strtotime(($dateStamp ? date('Y-m-d', $dateStamp) : (string)$booking['date']) . ' ' . (string)$booking['time']);
    $dateTimeLabel = ($dateStamp ? date('D, d M Y', $dateStamp) : (string)$booking['date'])
        . ($timeStamp ? ' · ' . date('h:i A', $timeStamp) : '');
    $online = in_array(strtolower(trim((string)$booking['payment_method'])), ['card payment','upi payment'], true);
    $search = strtolower(implode(' ', [(string)$booking['name'],(string)$booking['email'],(string)$booking['phone'],(string)$booking['table_name'],(string)$booking['id']]));
    $future = $stamp !== false && $stamp >= time();
    $canUpdate = !in_array($statusKey,['cancelled','completed'],true);
?>
<article class="booking" data-search="<?= reservationEscape($search) ?>" data-status="<?= reservationEscape($statusKey) ?>" data-upcoming="<?= $future && in_array($statusKey,['reserved','seated'],true) ? '1':'0' ?>">
<div class="booking-main"><div class="topline"><h2 class="guest"><?= reservationEscape($booking['name'] ?: 'Guest') ?></h2><span class="id">Reservation #<?= (int)$booking['id'] ?></span><span class="pill <?= $statusClass ?>"><?= reservationEscape($booking['status'] ?: 'Reserved') ?></span></div>
<div class="facts"><div class="fact"><span>Table</span><strong><?= reservationEscape($booking['table_name'] ?: 'Unassigned') ?><?= !empty($booking['table_type']) ? ' · '.reservationEscape($booking['table_type']) : '' ?></strong></div><div class="fact"><span>Date &amp; time</span><strong><?= reservationEscape($dateTimeLabel) ?></strong></div><div class="fact"><span>Guests</span><strong><?= number_format((int)$booking['num_guests']) ?></strong></div><div class="fact"><span>Contact</span><strong><?= reservationEscape($booking['phone'] ?: 'No phone') ?></strong></div></div>
<?php if (trim((string)$booking['email']) !== ''): ?><div class="muted" style="margin:0 0 9px">Email · <?= reservationEscape($booking['email']) ?></div><?php endif; ?>
<?php if (trim((string)$booking['special_requests']) !== ''): ?><div class="request"><b>Guest request · </b><?= nl2br(reservationEscape($booking['special_requests'])) ?></div><?php endif; ?>
<?php if ($statusKey === 'cancelled' && $online && (float)$booking['refund_amount'] > 0): ?><div class="refund">Refund ₹<?= number_format((float)$booking['refund_amount'],2) ?> · <?= reservationEscape($booking['refund_status'] ?: 'Pending') ?> (85%; 15% retained)</div><?php elseif ($statusKey === 'cancelled' && !$online): ?><div class="refund">No online refund due</div><?php endif; ?>
</div><aside class="booking-side"><div class="amount">₹<?= number_format((float)$booking['table_price'],2) ?></div><div class="amount-label">Table charge</div><div class="payment"><?= reservationEscape(preg_replace('/^demo\s+/i', '', (string)($booking['payment_method'] ?: 'Payment not recorded'))) ?></div>
<?php if ($canUpdate): ?><form class="status-form" method="post" data-online="<?= $online ? '1':'0' ?>" data-amount="<?= reservationEscape($booking['table_price']) ?>"><input type="hidden" name="csrf_token" value="<?= reservationEscape($csrf) ?>"><input type="hidden" name="reservation_id" value="<?= (int)$booking['id'] ?>"><select name="status" aria-label="Update reservation status"><option value="Reserved" <?= $statusKey==='reserved'?'selected':'' ?>>Reserved</option><option value="Seated" <?= $statusKey==='seated'?'selected':'' ?>>Seated</option><option value="Completed">Completed</option><option value="Cancelled">Cancel reservation</option></select><button type="submit">Update status</button></form><?php endif; ?></aside></article>
<?php endforeach; endif; ?></section>
</main>
<script>
const searchBox=document.getElementById('reservationSearch'), filterBox=document.getElementById('reservationFilter'), rows=[...document.querySelectorAll('.booking')];
function filterReservations(){const q=(searchBox.value||'').trim().toLowerCase(), f=filterBox.value;let shown=0;rows.forEach(row=>{const state=row.dataset.status;const statusMatch=f==='all'||(f==='upcoming'?row.dataset.upcoming==='1':state===f);const show=row.dataset.search.includes(q)&&statusMatch;row.hidden=!show;if(show)shown++;});document.getElementById('reservationCount').textContent=`${shown} reservation${shown===1?'':'s'} shown`}
searchBox?.addEventListener('input',filterReservations);filterBox?.addEventListener('change',filterReservations);
document.querySelectorAll('.status-form').forEach(form=>form.addEventListener('submit',event=>{const select=form.querySelector('select[name="status"]');if(select.value!=='Cancelled')return;const refund=form.dataset.online==='1'?(Number(form.dataset.amount)*.85).toFixed(2):'0.00';const prompt=form.dataset.online==='1'?`Cancel this reservation? ₹${refund} (85%) will be recorded as a pending refund; 15% is retained.`:'Cancel this reservation? No online refund is due.';if(!confirm(prompt))event.preventDefault();}));
</script></body></html>
