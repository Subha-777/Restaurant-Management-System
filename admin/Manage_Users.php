<?php
session_start();
if (empty($_SESSION['admin_logged_in'])) { header('Location: alogin.php'); exit; }
require_once __DIR__ . '/Configure.php';

if (empty($_SESSION['manage_users_csrf'])) $_SESSION['manage_users_csrf'] = bin2hex(random_bytes(32));
$csrf = (string)$_SESSION['manage_users_csrf'];
$flash = (string)($_SESSION['manage_users_flash'] ?? '');
$flashType = (string)($_SESSION['manage_users_flash_type'] ?? 'success');
unset($_SESSION['manage_users_flash'], $_SESSION['manage_users_flash_type']);

function usersEscape($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function usersFlash(string $message, string $type = 'success'): void {
    $_SESSION['manage_users_flash'] = $message;
    $_SESSION['manage_users_flash_type'] = $type;
    header('Location: ' . basename((string)($_SERVER['PHP_SELF'] ?? 'Manage_Users.php')));
    exit;
}
function userPhoto(?string $path): string {
    $path = trim((string)$path);
    if ($path === '') return '';
    if (preg_match('#^(https?://|/)#i', $path)) return $path;
    $path = str_replace('\\', '/', $path);
    if (preg_match('#^\.\./#', $path)) return $path;
    if (preg_match('#^uploads/#i', $path)) return '../' . $path;
    return '../uploads/profile/' . rawurlencode(basename($path));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) usersFlash('Your session expired. Refresh and try again.', 'error');
    if ((string)($_POST['action'] ?? '') !== 'delete_user') usersFlash('Unknown user action.', 'error');
    $userId = (int)($_POST['user_id'] ?? 0);
    if ($userId < 1) usersFlash('Choose a valid customer account.', 'error');

    try {
        $conn->begin_transaction();
        $lock = $conn->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        if (!$lock) throw new RuntimeException('Could not check this account.');
        $lock->bind_param('i', $userId); $lock->execute(); $exists = $lock->get_result()->fetch_assoc(); $lock->close();
        if (!$exists) throw new RuntimeException('This customer account no longer exists.');

        $history = $conn->prepare('SELECT (SELECT COUNT(*) FROM orders WHERE user_id = ?) AS order_count, (SELECT COUNT(*) FROM reservation WHERE user_id = ?) AS reservation_count');
        if (!$history) throw new RuntimeException('Could not check the customer history.');
        $history->bind_param('ii', $userId, $userId); $history->execute(); $historyRow = $history->get_result()->fetch_assoc(); $history->close();
        if ((int)$historyRow['order_count'] > 0 || (int)$historyRow['reservation_count'] > 0) throw new RuntimeException('This customer has order or reservation history, so the account cannot be deleted without damaging those records.');

        $delete = $conn->prepare('DELETE FROM users WHERE id = ?');
        if (!$delete) throw new RuntimeException('Could not prepare the account removal.');
        $delete->bind_param('i', $userId);
        if (!$delete->execute() || $delete->affected_rows !== 1) { $delete->close(); throw new RuntimeException('The customer account could not be deleted.'); }
        $delete->close(); $conn->commit();
        usersFlash('Customer account deleted.');
    } catch (Throwable $e) {
        $conn->rollback(); usersFlash($e->getMessage(), 'error');
    }
}

$users = []; $pageError = '';
$result = $conn->query('SELECT id, username, email, phone, address, profile_image FROM users ORDER BY id DESC');
if ($result) $users = $result->fetch_all(MYSQLI_ASSOC); else $pageError = 'Customer accounts could not be loaded.';
$withPhone = 0; $withAddress = 0;
foreach ($users as $user) {
    if (trim((string)$user['phone']) !== '') $withPhone++;
    if (trim((string)$user['address']) !== '') $withAddress++;
}
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Manage Users | DineSphere Admin</title>
<style>
:root{--bg:#12100e;--panel:#1d1916;--panel2:#25201c;--text:#f6f2ec;--muted:#bdb3a9;--gold:#fbbf24;--amber:#f59e0b;--line:rgba(255,255,255,.1);--green:#74dfa2;--red:#ff8989;--blue:#86c8ff}*{box-sizing:border-box}body{margin:0;background:radial-gradient(ellipse at 83% 0%,rgba(245,158,11,.13),transparent 36%),var(--bg);color:var(--text);font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}.page{width:min(1400px,calc(100% - 44px));margin:36px auto 64px}.head{display:flex;justify-content:space-between;align-items:end;gap:18px;margin-bottom:22px}.eyebrow{color:var(--gold);font-size:12px;font-weight:850;letter-spacing:2px;text-transform:uppercase}.head h1{margin:5px 0;font-size:clamp(30px,4vw,42px);letter-spacing:-1px}.head h1 span{color:var(--gold)}.head p{margin:0;color:var(--muted)}.flash{margin:0 0 15px;padding:12px 14px;border:1px solid rgba(116,223,162,.25);border-radius:11px;background:rgba(116,223,162,.07);color:var(--green)}.flash.error{border-color:rgba(255,137,137,.27);background:rgba(255,137,137,.07);color:#ffaaaa}.metrics{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:13px;margin-bottom:18px}.metric{padding:16px 18px;border:1px solid var(--line);border-radius:15px;background:linear-gradient(145deg,#27221d,#1a1714)}.metric span{color:var(--muted);font-size:12px}.metric strong{display:block;margin-top:4px;font-size:25px}.metric.gold strong{color:var(--gold)}.toolbar{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px}.search{width:min(420px,100%);min-height:43px;padding:10px 13px;border:1px solid var(--line);border-radius:11px;background:#211d19;color:var(--text);font:inherit;outline:none}.search:focus{border-color:rgba(251,191,36,.55);box-shadow:0 0 0 3px rgba(251,191,36,.08)}.muted{color:var(--muted);font-size:12px}.user-list{display:grid;gap:12px}.user-card{display:grid;grid-template-columns:minmax(220px,1.05fr) minmax(0,1fr) auto;align-items:center;gap:18px;padding:16px 18px;border:1px solid var(--line);border-radius:16px;background:linear-gradient(145deg,#25201c,#1a1714);box-shadow:0 12px 28px rgba(0,0,0,.16);transition:.2s}.user-card:hover{border-color:rgba(251,191,36,.27);transform:translateY(-2px)}.user-primary{display:flex;align-items:center;gap:13px;min-width:0}.avatar{position:relative;display:grid;place-items:center;flex:0 0 52px;width:52px;height:52px;overflow:hidden;border:1px solid rgba(251,191,36,.25);border-radius:16px;background:linear-gradient(145deg,rgba(251,191,36,.23),rgba(245,158,11,.08));color:var(--gold);font-size:20px;font-weight:900}.avatar img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}.user-primary h2{overflow:hidden;margin:0;font-size:16px;text-overflow:ellipsis;white-space:nowrap}.user-id{display:block;margin-top:3px;color:var(--muted);font-size:10px}.contact{display:grid;gap:5px;min-width:0}.contact a,.contact span{overflow:hidden;color:#e9dfd5;text-decoration:none;text-overflow:ellipsis;white-space:nowrap;font-size:12px}.contact a:hover{color:var(--gold)}.contact .label{margin-right:6px;color:var(--muted);font-size:10px;text-transform:uppercase;letter-spacing:.4px}.address{grid-column:1/3;padding:9px 11px;border:1px solid rgba(255,255,255,.06);border-radius:9px;background:rgba(255,255,255,.018);color:var(--muted);font-size:11px}.address strong{margin-right:5px;color:#eee5dc}.card-actions{display:flex;justify-content:flex-end}.delete-button{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:38px;padding:9px 12px;border:1px solid rgba(255,137,137,.24);border-radius:10px;background:rgba(255,137,137,.07);color:#ffa0a0;font:inherit;font-size:11px;font-weight:850;cursor:pointer;transition:.18s}.delete-button:hover{background:rgba(255,137,137,.14);border-color:rgba(255,137,137,.4);transform:translateY(-1px)}.empty{padding:42px 20px;border:1px dashed var(--line);border-radius:16px;text-align:center;color:var(--muted)}.empty strong{display:block;margin-bottom:5px;color:var(--text);font-size:17px}.side-link[href="Manage_Users.php"]{background:var(--accent-soft);color:var(--accent-bright);padding-left:18px}@media(max-width:760px){.page{width:calc(100% - 24px);margin-top:24px}.head{align-items:flex-start;flex-direction:column}.metrics{gap:8px}.metric{padding:12px}.metric strong{font-size:21px}.user-card{grid-template-columns:1fr auto;gap:12px}.user-primary{grid-column:1}.contact{grid-column:1/-1;grid-row:2}.address{grid-column:1/-1;grid-row:3}.card-actions{grid-column:2;grid-row:1}.delete-button{padding:8px 10px}.search{width:100%}}@media(max-width:420px){.metrics{grid-template-columns:1fr 1fr}.metric:last-child{grid-column:1/-1}.user-card{padding:13px}.delete-button .delete-text{display:none}.delete-button{width:38px;padding:0}}
</style></head><body>
<?php $adminPageHeading = 'Manage Users'; include __DIR__ . '/sidenav.php'; ?>
<main class="page"><header class="head"><div><div class="eyebrow">Customer directory</div><h1>Manage <span>users</span></h1><p>Review customer contact details and account history safely.</p></div></header>
<?php if ($flash !== ''): ?><div class="flash <?= $flashType === 'error' ? 'error' : '' ?>" role="status"><?= usersEscape($flash) ?></div><?php endif; ?>
<?php if ($pageError !== ''): ?><div class="flash error"><?= usersEscape($pageError) ?></div><?php endif; ?>
<section class="metrics" aria-label="Customer summary"><article class="metric gold"><span>Total customer accounts</span><strong><?= number_format(count($users)) ?></strong></article><article class="metric"><span>With phone number</span><strong><?= number_format($withPhone) ?></strong></article><article class="metric"><span>With delivery address</span><strong><?= number_format($withAddress) ?></strong></article></section>
<div class="toolbar"><input class="search" id="userSearch" type="search" placeholder="Search name, email, phone or address…" aria-label="Search users"><span class="muted" id="userCount"><?= count($users) ?> users shown · newest account first</span></div>
<section class="user-list" id="userList">
<?php if (!$users): ?><div class="empty"><strong>No customer accounts yet</strong>Registered customers will appear here.</div><?php else: foreach ($users as $user): $initial = mb_strtoupper(mb_substr(trim((string)$user['username']),0,1,'UTF-8'),'UTF-8'); $search = strtolower(implode(' ',[(string)$user['username'],(string)$user['email'],(string)$user['phone'],(string)$user['address']])); $photo = userPhoto($user['profile_image'] ?? ''); ?>
<article class="user-card" data-search="<?= usersEscape($search) ?>"><div class="user-primary"><div class="avatar" aria-hidden="true"><?= usersEscape($initial ?: 'U') ?><?php if ($photo !== ''): ?><img src="<?= usersEscape($photo) ?>" alt="" onerror="this.remove()"><?php endif; ?></div><div style="min-width:0"><h2><?= usersEscape($user['username'] ?: 'Customer') ?></h2><span class="user-id">CUSTOMER #<?= (int)$user['id'] ?></span></div></div><div class="contact"><a href="mailto:<?= usersEscape($user['email']) ?>"><span class="label">Email</span><?= usersEscape($user['email']) ?></a><?php if (trim((string)$user['phone']) !== ''): ?><a href="tel:<?= usersEscape($user['phone']) ?>"><span class="label">Phone</span><?= usersEscape($user['phone']) ?></a><?php else: ?><span><span class="label">Phone</span>Not provided</span><?php endif; ?></div><div class="card-actions"><form method="post" onsubmit="return confirm('Delete this customer account? Accounts with orders or reservations are protected to preserve their history.');"><input type="hidden" name="csrf_token" value="<?= usersEscape($csrf) ?>"><input type="hidden" name="action" value="delete_user"><input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>"><button class="delete-button" type="submit"><span aria-hidden="true">⌫</span><span class="delete-text">Delete account</span></button></form></div><div class="address"><strong>Delivery address</strong><?= trim((string)$user['address']) !== '' ? usersEscape($user['address']) : 'Not provided' ?></div></article>
<?php endforeach; endif; ?></section></main>
<script>
const userSearch=document.getElementById('userSearch'),userCards=[...document.querySelectorAll('.user-card')];
function filterUsers(){const q=(userSearch.value||'').trim().toLowerCase();let shown=0;userCards.forEach(card=>{const match=card.dataset.search.includes(q);card.hidden=!match;if(match)shown++;});document.getElementById('userCount').textContent=`${shown} user${shown===1?'':'s'} shown`;}
userSearch?.addEventListener('input',filterUsers);
</script></body></html>
