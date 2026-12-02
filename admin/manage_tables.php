<?php
session_start();
if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
require_once __DIR__ . '/Configure.php';

if (empty($_SESSION['admin_tables_csrf'])) $_SESSION['admin_tables_csrf'] = bin2hex(random_bytes(32));
$csrf = (string)$_SESSION['admin_tables_csrf'];
$flash = (string)($_SESSION['admin_tables_flash'] ?? '');
$flashType = (string)($_SESSION['admin_tables_flash_type'] ?? 'success');
unset($_SESSION['admin_tables_flash'], $_SESSION['admin_tables_flash_type']);

function tablesEscape($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function tablesFlash(string $message, string $type = 'success'): void {
    $_SESSION['admin_tables_flash'] = $message;
    $_SESSION['admin_tables_flash_type'] = $type;
    header('Location: ' . basename((string)($_SERVER['PHP_SELF'] ?? 'manage_tables.php')));
    exit;
}
function tablePhoto(?string $path): string {
    $path = trim((string)$path);
    if ($path === '') return '../assets/images/group.jpg';
    if (preg_match('#^(https?://|/)#i', $path)) return $path;
    $relative = ltrim(str_replace('\\', '/', $path), './');
    $file = basename($relative);
    $root = dirname(__DIR__);
    $candidates = [
        [__DIR__ . '/' . $relative, $relative],
        [$root . '/' . $relative, '../' . $relative],
        [$root . '/user/' . $relative, '../user/' . $relative],
        [$root . '/uploads/' . $file, '../uploads/' . rawurlencode($file)],
        [$root . '/assets/images/' . $file, '../assets/images/' . rawurlencode($file)],
        [$root . '/user/images/' . $file, '../user/images/' . rawurlencode($file)],
    ];
    foreach ($candidates as [$diskPath, $webPath]) if (is_file($diskPath)) return $webPath;
    return '../assets/images/group.jpg';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) tablesFlash('Your session expired. Refresh and try again.', 'error');
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'set_availability') {
        $id = (int)($_POST['table_id'] ?? 0);
        $newStatus = (string)($_POST['new_status'] ?? '');
        if ($id < 1 || !in_array($newStatus, ['available', 'reserved'], true)) tablesFlash('Choose a valid table status.', 'error');
        $stmt = $conn->prepare('SELECT status FROM book_tables WHERE id = ? LIMIT 1');
        if (!$stmt) tablesFlash('Could not check this table.', 'error');
        $stmt->bind_param('i', $id); $stmt->execute(); $existing = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$existing) tablesFlash('Table not found.', 'error');
        if ($newStatus === 'available') {
            $active = $conn->prepare("SELECT COUNT(*) AS total FROM reservation WHERE table_name = (SELECT table_name FROM book_tables WHERE id = ?) AND status = 'reserved' AND date > CURRENT_TIMESTAMP");
            if (!$active) tablesFlash('Could not check reservations for this table.', 'error');
            $active->bind_param('i', $id); $active->execute(); $activeBooking = (int)$active->get_result()->fetch_assoc()['total']; $active->close();
            if ($activeBooking > 0) tablesFlash('This table has an upcoming reservation. Complete or cancel that reservation before making it available.', 'error');
        }
        $stmt = $conn->prepare('UPDATE book_tables SET status = ? WHERE id = ?');
        if (!$stmt) tablesFlash('Could not update this table.', 'error');
        $stmt->bind_param('si', $newStatus, $id); $ok = $stmt->execute(); $stmt->close();
        tablesFlash($ok ? 'Table availability updated.' : 'Could not update this table.', $ok ? 'success' : 'error');
    }

    if ($action === 'replace_image') {
        $id = (int)($_POST['table_id'] ?? 0);
        $image = $_FILES['table_image'] ?? null;
        if ($id < 1 || !$image || ($image['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) tablesFlash('Choose an image file first.', 'error');
        if ((int)$image['size'] > 5 * 1024 * 1024) tablesFlash('The image must be 5 MB or smaller.', 'error');
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($image['tmp_name']);
        $extensions = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'];
        if (!isset($extensions[$mime])) tablesFlash('Use a JPG, PNG or WebP table image.', 'error');
        $uploadDir = __DIR__ . '/../user/images/tables';
        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) tablesFlash('Could not create the table image folder.', 'error');
        $fileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
        if (!move_uploaded_file($image['tmp_name'], $uploadDir . DIRECTORY_SEPARATOR . $fileName)) tablesFlash('Could not save the image. Check that the user images folder is writable.', 'error');
        $imagePath = '../user/images/tables/' . $fileName;
        $stmt = $conn->prepare('UPDATE book_tables SET table_image = ? WHERE id = ?');
        if (!$stmt) { @unlink($uploadDir . DIRECTORY_SEPARATOR . $fileName); tablesFlash('Could not update the table image.', 'error'); }
        $stmt->bind_param('si', $imagePath, $id); $ok = $stmt->execute(); $stmt->close();
        if (!$ok) { @unlink($uploadDir . DIRECTORY_SEPARATOR . $fileName); tablesFlash('Could not update the table image.', 'error'); }
        tablesFlash('Table photo updated.');
    }

    if ($action === 'add_table') {
        $tableName = trim((string)($_POST['table_name'] ?? ''));
        $tableType = trim((string)($_POST['table_type'] ?? ''));
        $price = filter_var($_POST['price'] ?? null, FILTER_VALIDATE_FLOAT);
        $image = $_FILES['table_image'] ?? null;
        if ($tableName === '' || mb_strlen($tableName) > 60 || !in_array($tableType, ['Couple Table', 'Family Table', 'Outdoor Table'], true) || $price === false || $price < 0) tablesFlash('Enter a table name, type and valid non-negative price.', 'error');
        if (!$image || ($image['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) tablesFlash('Choose a table image to upload.', 'error');
        if ((int)$image['size'] > 5 * 1024 * 1024) tablesFlash('The image must be 5 MB or smaller.', 'error');
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($image['tmp_name']);
        $extensions = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'];
        if (!isset($extensions[$mime])) tablesFlash('Use a JPG, PNG or WebP table image.', 'error');
        $check = $conn->prepare('SELECT id FROM book_tables WHERE table_name = ? LIMIT 1');
        if (!$check) tablesFlash('Could not check the table name.', 'error');
        $check->bind_param('s', $tableName); $check->execute(); $duplicate = $check->get_result()->fetch_assoc(); $check->close();
        if ($duplicate) tablesFlash('That table name already exists. Choose a different name.', 'error');

        $uploadDir = __DIR__ . '/../user/images/tables';
        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) tablesFlash('Could not create the table image folder.', 'error');
        $fileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
        if (!move_uploaded_file($image['tmp_name'], $uploadDir . DIRECTORY_SEPARATOR . $fileName)) tablesFlash('Could not save the image. Check that the user images folder is writable.', 'error');
        $imagePath = '../user/images/tables/' . $fileName;
        $status = 'available';
        $stmt = $conn->prepare('INSERT INTO book_tables (table_name, table_type, table_image, price, status) VALUES (?, ?, ?, ?, ?)');
        if (!$stmt) { @unlink($uploadDir . DIRECTORY_SEPARATOR . $fileName); tablesFlash('Could not prepare the table record.', 'error'); }
        $stmt->bind_param('sssds', $tableName, $tableType, $imagePath, $price, $status);
        $ok = $stmt->execute(); $stmt->close();
        if (!$ok) { @unlink($uploadDir . DIRECTORY_SEPARATOR . $fileName); tablesFlash('The table could not be added.', 'error'); }
        tablesFlash('Table added and set as available for reservations.');
    }

    tablesFlash('Unknown table action.', 'error');
}

$tables = []; $pageError = ''; $activeReservationNames = [];
$activeResult = $conn->query("SELECT DISTINCT table_name FROM reservation WHERE status = 'reserved' AND date > CURRENT_TIMESTAMP");
if ($activeResult) while ($activeRow = $activeResult->fetch_assoc()) $activeReservationNames[(string)$activeRow['table_name']] = true;
$result = $conn->query('SELECT id, table_name, table_type, table_image, price, status FROM book_tables ORDER BY id DESC');
if ($result) $tables = $result->fetch_all(MYSQLI_ASSOC); else $pageError = 'Tables could not be loaded. Check the book_tables table.';
$counts = ['all'=>count($tables), 'available'=>0, 'reserved'=>0, 'unavailable'=>0];
foreach ($tables as $table) {
    $state = strtolower(trim((string)$table['status']));
    if ($state === 'available') $counts['available']++;
    elseif ($state === 'reserved') $counts['reserved']++;
    else $counts['unavailable']++;
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Manage Tables | DineSphere Admin</title>
<style>
:root{--bg:#12100e;--panel:#1d1916;--panel2:#25201c;--text:#f6f2ec;--muted:#bdb3a9;--gold:#fbbf24;--amber:#f59e0b;--line:rgba(255,255,255,.1);--green:#74dfa2;--red:#ff8989;--blue:#86c8ff}*{box-sizing:border-box}body{margin:0;background:radial-gradient(ellipse at 82% 0%,rgba(245,158,11,.13),transparent 36%),var(--bg);color:var(--text);font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}.page{width:min(1440px,calc(100% - 44px));margin:36px auto 64px}.head{display:flex;justify-content:space-between;align-items:end;gap:18px;margin-bottom:22px}.eyebrow{color:var(--gold);font-size:12px;font-weight:850;letter-spacing:2px;text-transform:uppercase}.head h1{margin:5px 0;font-size:clamp(30px,4vw,42px);letter-spacing:-1px}.head h1 span{color:var(--gold)}.head p{margin:0;color:var(--muted)}.flash{margin:0 0 15px;padding:12px 14px;border:1px solid rgba(116,223,162,.25);border-radius:11px;background:rgba(116,223,162,.07);color:var(--green)}.flash.error{border-color:rgba(255,137,137,.27);background:rgba(255,137,137,.07);color:#ffaaaa}.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:13px;margin-bottom:18px}.stat{padding:15px 17px;border:1px solid var(--line);border-radius:15px;background:linear-gradient(145deg,#27221d,#1a1714)}.stat span{color:var(--muted);font-size:12px}.stat strong{display:block;margin-top:3px;font-size:25px}.stat.gold strong{color:var(--gold)}.toolbar{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px}.filters{display:flex;gap:9px;flex:1;flex-wrap:wrap}.input{min-height:42px;padding:9px 12px;border:1px solid var(--line);border-radius:10px;background:#211d19;color:var(--text);font:inherit;outline:none}.input:focus{border-color:rgba(251,191,36,.55);box-shadow:0 0 0 3px rgba(251,191,36,.08)}.search{width:min(350px,80vw)}.muted{color:var(--muted);font-size:12px}.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:15px}.card{overflow:hidden;border:1px solid var(--line);border-radius:17px;background:linear-gradient(145deg,#25201c,#1a1714);box-shadow:0 12px 30px rgba(0,0,0,.17);transition:.2s}.card:hover{transform:translateY(-3px);border-color:rgba(251,191,36,.28)}.photo{height:175px;position:relative;background:#28221c}.photo img{width:100%;height:100%;object-fit:cover;display:block}.status{position:absolute;top:11px;left:11px;padding:5px 9px;border:1px solid rgba(255,255,255,.14);border-radius:99px;background:rgba(15,13,11,.8);font-size:10px;font-weight:850;text-transform:capitalize}.status.available{color:var(--green)}.status.reserved{color:var(--blue)}.status.unavailable{color:var(--red)}.body{padding:15px}.body h2{margin:0;font-size:19px}.type{margin:3px 0 14px;color:var(--muted);font-size:12px}.price{display:flex;align-items:center;justify-content:space-between;padding:10px 0 13px;border-top:1px solid var(--line);font-size:12px;color:var(--muted)}.price strong{color:var(--gold);font-size:17px}.actions{display:flex;gap:8px}.button{display:inline-flex;align-items:center;justify-content:center;min-height:38px;padding:8px 11px;border:1px solid rgba(251,191,36,.22);border-radius:9px;background:rgba(251,191,36,.08);color:var(--gold);font:inherit;font-size:11px;font-weight:850;cursor:pointer;transition:.18s}.button:hover{background:rgba(251,191,36,.16);transform:translateY(-1px)}.button.submit{width:100%;margin-top:13px;border:0;background:linear-gradient(135deg,#ffc52f,#f59e0b);color:#18120a}.button.open{border-color:rgba(116,223,162,.2);color:var(--green)}.button.close{border-color:rgba(255,137,137,.2);color:var(--red)}.button:disabled{opacity:.55;cursor:not-allowed;transform:none}.empty{grid-column:1/-1;padding:40px 20px;border:1px dashed var(--line);border-radius:15px;text-align:center;color:var(--muted)}.empty b{display:block;color:var(--text);font-size:17px;margin-bottom:5px}.add-panel{display:grid;grid-template-columns:minmax(0,1fr) minmax(270px,.75fr);gap:20px;margin-top:24px;padding:22px;border:1px solid var(--line);border-radius:18px;background:linear-gradient(145deg,#25201c,#1a1714)}.add-copy h2{margin:0 0 5px;font-size:20px}.add-copy p{margin:0;color:var(--muted);font-size:13px}.add-form{display:grid;grid-template-columns:1fr 1fr;gap:10px}.field{display:grid;gap:5px}.field label{font-size:11px;font-weight:800;color:#e8dfd6}.field input,.field select{width:100%;min-height:41px;padding:9px 10px;border:1px solid var(--line);border-radius:9px;background:#211d19;color:var(--text);font:inherit;font-size:12px}.field input:focus,.field select:focus{outline:none;border-color:rgba(251,191,36,.55)}.field.wide{grid-column:1/-1}.upload-hint{color:var(--muted);font-size:10px}.side-link[href="manage_tables.php"]{background:var(--accent-soft);color:var(--accent-bright);padding-left:18px}@media(max-width:800px){.stats{grid-template-columns:repeat(2,1fr)}.add-panel{grid-template-columns:1fr}}@media(max-width:620px){.page{width:calc(100% - 24px);margin-top:24px}.head{align-items:flex-start;flex-direction:column}.stats{gap:8px}.stat{padding:12px}.stat strong{font-size:21px}.search{width:100%}.filters{width:100%}.input{flex:1}.grid{grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:10px}.add-panel{padding:16px}.add-form{grid-template-columns:1fr}.field.wide{grid-column:auto}}@media(max-width:420px){.grid{grid-template-columns:1fr}}
 .head-actions{display:flex;gap:9px;align-items:center}.add-trigger,.close-trigger{min-height:42px;padding:10px 15px;border:1px solid rgba(251,191,36,.25);border-radius:11px;background:linear-gradient(135deg,#ffc52f,#f59e0b);color:#19130b;font:inherit;font-size:12px;font-weight:850;cursor:pointer;transition:transform .18s,box-shadow .18s,filter .18s}.add-trigger:hover,.close-trigger:hover{transform:translateY(-2px);filter:brightness(1.08);box-shadow:0 9px 22px rgba(245,158,11,.2)}.close-trigger{border-color:var(--line);background:#29231e;color:var(--text)}.add-panel[hidden]{display:none!important}.add-panel{position:fixed;inset:0;z-index:3000;width:100%;height:100vh;height:100dvh;max-height:none;margin:0;padding:18px;display:flex;align-items:center;justify-content:center;overflow:auto;background:rgba(8,7,6,.78);backdrop-filter:blur(7px)}.add-modal{display:grid;grid-template-columns:minmax(0,1fr) minmax(270px,.95fr);gap:22px;width:min(790px,100%);max-height:calc(100vh - 36px);max-height:calc(100dvh - 36px);overflow:auto;padding:24px;border:1px solid rgba(255,255,255,.13);border-radius:20px;background:linear-gradient(145deg,#27221d,#191614);box-shadow:0 28px 90px rgba(0,0,0,.65)}body.modal-open{overflow:hidden}.photo-form{display:grid;grid-template-columns:minmax(0,1fr);gap:8px;margin:0 0 12px;padding-top:11px;border-top:1px solid var(--line)}.photo-title{margin:0;color:var(--muted);font-size:10px;font-weight:800;letter-spacing:.3px}.file-picker{display:flex;align-items:center;gap:9px;min-width:0}.photo-form input.file-input{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;clip-path:inset(50%);border:0}.choose-photo{display:inline-flex;align-items:center;justify-content:center;gap:7px;flex:0 0 auto;min-height:38px;padding:8px 11px;border:1px solid rgba(255,255,255,.12);border-radius:10px;background:linear-gradient(145deg,#302a24,#211d19);color:#f3e7d4;font-size:11px;font-weight:800;cursor:pointer;transition:.18s}.choose-photo:hover{border-color:rgba(251,191,36,.45);background:#352c20;color:var(--gold)}.choose-photo svg{width:15px;height:15px;stroke:currentColor}.file-name{min-width:0;overflow:hidden;color:var(--muted);font-size:10px;text-overflow:ellipsis;white-space:nowrap}.photo-form .upload-photo{width:100%;min-height:39px;border-color:rgba(251,191,36,.32);background:linear-gradient(135deg,rgba(251,191,36,.18),rgba(245,158,11,.1));color:#ffd56a}.actions form{width:100%}.actions .button{width:100%;min-height:42px;gap:8px;border-radius:11px;font-size:12px}.actions .button.close{border-color:rgba(255,137,137,.25);background:linear-gradient(135deg,rgba(255,137,137,.12),rgba(255,137,137,.045));color:#ff9a9a}.actions .button.open{border-color:rgba(116,223,162,.25);background:linear-gradient(135deg,rgba(116,223,162,.13),rgba(116,223,162,.045));color:#8debb3}.btn-icon{display:grid;place-items:center;width:22px;height:22px;border:1px solid currentColor;border-radius:7px;font-size:14px;line-height:1}@media(max-width:620px){.add-modal{grid-template-columns:1fr;padding:18px}}
</style>
</head>
<body>
<?php $adminPageHeading = 'Manage Tables'; include __DIR__ . '/sidenav.php'; ?>
<main class="page">
<header class="head"><div><div class="eyebrow">Dining room setup</div><h1>Manage <span>tables</span></h1><p>Add dining options and control which tables customers can reserve.</p></div><div class="head-actions"><button class="add-trigger" id="showAddTable" type="button" aria-expanded="false" aria-controls="addTablePanel">＋ Add table</button></div></header>
<?php if ($flash !== ''): ?><div class="flash <?= $flashType === 'error' ? 'error' : '' ?>" role="status"><?= tablesEscape($flash) ?></div><?php endif; ?>
<?php if ($pageError !== ''): ?><div class="flash error"><?= tablesEscape($pageError) ?></div><?php endif; ?>
<section class="stats" aria-label="Table summary"><article class="stat gold"><span>Total tables</span><strong><?= number_format($counts['all']) ?></strong></article><article class="stat"><span>Available</span><strong><?= number_format($counts['available']) ?></strong></article><article class="stat"><span>Reserved / blocked</span><strong><?= number_format($counts['reserved']) ?></strong></article><article class="stat"><span>Other status</span><strong><?= number_format($counts['unavailable']) ?></strong></article></section>
<div class="toolbar"><div class="filters"><input class="input search" id="tableSearch" type="search" placeholder="Search table name or type…" aria-label="Search tables"><select class="input" id="tableFilter" aria-label="Filter table status"><option value="all">All tables</option><option value="available">Available</option><option value="reserved">Reserved / blocked</option><option value="unavailable">Other status</option></select></div><span class="muted" id="tableCount"><?= count($tables) ?> tables shown</span></div>
<section class="grid" id="tableGrid">
<?php if (!$tables): ?><div class="empty"><b>No tables added yet</b>Use the form below to add the first dining table.</div><?php else: foreach ($tables as $table):
    $statusKey = strtolower(trim((string)$table['status']));
    $statusClass = in_array($statusKey, ['available', 'reserved'], true) ? $statusKey : 'unavailable';
    $searchText = strtolower((string)$table['table_name'] . ' ' . (string)$table['table_type']);
?>
<article class="card" data-search="<?= tablesEscape($searchText) ?>" data-status="<?= tablesEscape($statusClass) ?>">
<div class="photo"><img src="<?= tablesEscape(tablePhoto($table['table_image'] ?? '')) ?>" alt="<?= tablesEscape($table['table_name']) ?>" loading="lazy"><span class="status <?= $statusClass ?>"><?= tablesEscape($table['status'] ?: 'unavailable') ?></span></div>
<div class="body"><h2><?= tablesEscape($table['table_name']) ?></h2><p class="type"><?= tablesEscape($table['table_type']) ?></p><div class="price"><span>Reservation charge</span><strong>₹<?= number_format((float)$table['price'], 2) ?></strong></div>
<form class="photo-form" method="post" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?= tablesEscape($csrf) ?>"><input type="hidden" name="action" value="replace_image"><input type="hidden" name="table_id" value="<?= (int)$table['id'] ?>"><p class="photo-title">Table photo</p><div class="file-picker"><input class="file-input" id="table-photo-<?= (int)$table['id'] ?>" type="file" name="table_image" accept="image/jpeg,image/png,image/webp" required><label class="choose-photo" for="table-photo-<?= (int)$table['id'] ?>"><svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" aria-hidden="true"><path d="M4 7h3l1.5-2h7L17 7h3v12H4z"/><circle cx="12" cy="13" r="3.5"/></svg>Choose photo</label><span class="file-name" id="file-name-<?= (int)$table['id'] ?>">No new photo selected</span></div><button class="button upload-photo" type="submit"><span class="btn-icon" aria-hidden="true">↑</span>Upload new photo</button></form>
<div class="actions"><?php if ($statusClass === 'reserved' && isset($activeReservationNames[(string)$table['table_name']])): ?><button class="button close" type="button" disabled title="This table has an upcoming reservation"><span class="btn-icon" aria-hidden="true">•</span>Reserved · protected</button><?php else: ?><form method="post" onsubmit="return confirm('<?= $statusClass === 'available' ? 'Block' : 'Make available' ?> <?= tablesEscape($table['table_name']) ?>?');"><input type="hidden" name="csrf_token" value="<?= tablesEscape($csrf) ?>"><input type="hidden" name="action" value="set_availability"><input type="hidden" name="table_id" value="<?= (int)$table['id'] ?>"><input type="hidden" name="new_status" value="<?= $statusClass === 'available' ? 'reserved' : 'available' ?>"><button class="button <?= $statusClass === 'available' ? 'close' : 'open' ?>" type="submit"><span class="btn-icon" aria-hidden="true"><?= $statusClass === 'available' ? '×' : '✓' ?></span><?= $statusClass === 'available' ? 'Block table' : 'Make available' ?></button></form><?php endif; ?></div></div></article>
<?php endforeach; endif; ?>
</section>
<section class="add-panel" id="addTablePanel" role="dialog" aria-modal="true" aria-labelledby="addTableTitle" hidden><div class="add-modal"><div class="add-copy"><div class="eyebrow">Expand your dining room</div><h2 id="addTableTitle">Add a table</h2><p>New tables start as available. The system will keep reserved tables protected while a booking is active.</p><button class="close-trigger" id="hideAddTable" type="button" style="margin-top:15px">Close form</button></div>
<form class="add-form" method="post" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?= tablesEscape($csrf) ?>"><input type="hidden" name="action" value="add_table">
<div class="field"><label for="table_name">Table name</label><input id="table_name" type="text" name="table_name" maxlength="60" required placeholder="For example, C4"></div>
<div class="field"><label for="table_type">Table type</label><select id="table_type" name="table_type" required><option value="Couple Table">Couple Table</option><option value="Family Table">Family Table</option><option value="Outdoor Table">Outdoor Table</option></select></div>
<div class="field"><label for="price">Reservation charge (₹)</label><input id="price" type="number" name="price" min="0" step="0.01" required placeholder="0.00"></div>
<div class="field"><label for="table_image">Table image</label><input id="table_image" type="file" name="table_image" accept="image/jpeg,image/png,image/webp" required><span class="upload-hint">JPG, PNG or WebP · maximum 5 MB</span></div>
<div class="field wide"><button class="button submit" type="submit">＋ Add table</button></div>
</form></div></section>
</main>
<script>
const searchBox=document.getElementById('tableSearch'),filterBox=document.getElementById('tableFilter'),cards=[...document.querySelectorAll('.card')];
function filterTables(){const q=(searchBox.value||'').trim().toLowerCase(),filter=filterBox.value;let shown=0;cards.forEach(card=>{const matches=card.dataset.search.includes(q)&&(filter==='all'||card.dataset.status===filter);card.hidden=!matches;if(matches)shown++;});document.getElementById('tableCount').textContent=`${shown} table${shown===1?'':'s'} shown`;}
searchBox?.addEventListener('input',filterTables);filterBox?.addEventListener('change',filterTables);
const addPanel=document.getElementById('addTablePanel'),showAdd=document.getElementById('showAddTable');
const closeAdd=document.getElementById('hideAddTable');
function closeAddModal(){addPanel.hidden=true;document.body.classList.remove('modal-open');showAdd?.setAttribute('aria-expanded','false');showAdd?.focus();}
showAdd?.addEventListener('click',()=>{addPanel.hidden=false;document.body.classList.add('modal-open');showAdd.setAttribute('aria-expanded','true');document.getElementById('table_name')?.focus({preventScroll:true});});
closeAdd?.addEventListener('click',closeAddModal);
addPanel?.addEventListener('click',event=>{if(event.target===addPanel)closeAddModal();});
document.addEventListener('keydown',event=>{if(event.key==='Escape'&&addPanel&&!addPanel.hidden)closeAddModal();});
document.querySelectorAll('.photo-form input[type="file"]').forEach(input=>input.addEventListener('change',()=>{const label=document.getElementById(input.id.replace('table-photo-','file-name-'));if(label)label.textContent=input.files?.[0]?.name||'No new photo selected';}));
</script>
</body></html>
