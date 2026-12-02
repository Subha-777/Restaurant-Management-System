<?php
session_start();
require_once 'Configure.php';
require_once __DIR__ . '/../includes/otp.php';
require_once __DIR__ . '/../includes/mailer.php';

$email = $_SESSION['pending_email'] ?? '';
if ($email === '') { header('Location: register.php'); exit(); }

$allowed = ['index.php', 'restaurant.php', 'mycart.php', 'order.php', 'reservation.php'];
$redirect = in_array($_GET['redirect'] ?? $_POST['redirect'] ?? '', $allowed, true) ? ($_GET['redirect'] ?? $_POST['redirect']) : 'index.php';
$qs = $redirect !== 'index.php' ? '&redirect=' . urlencode($redirect) : '';
$error = '';
$info = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'verify';
    if ($action === 'resend') {
        $wait = otp_wait_remaining($conn, $email, 'register');
        $st = $conn->prepare("SELECT payload FROM otp_requests WHERE email = ? AND purpose = 'register' ORDER BY id DESC LIMIT 1");
        $st->bind_param('s', $email);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        if ($wait > 0) {
            $error = "Please wait {$wait}s before requesting another code.";
        } elseif (!$row) {
            $error = 'Your signup session expired. Please register again.';
        } else {
            $otp = otp_create($conn, $email, 'register', json_decode($row['payload'], true) ?: []);
            $info = send_otp_mail($email, $otp, 'register') ? 'A new code has been sent.' : 'Could not send the email. Try again shortly.';
        }
    } else {
        $res = otp_verify($conn, $email, 'register', trim((string)($_POST['otp'] ?? '')));
        if (!$res['ok']) {
            $error = $res['error'];
        } else {
            $p = $res['payload'];
            $chk = $conn->prepare('SELECT id FROM users WHERE email = ? OR username = ? LIMIT 1');
            $chk->bind_param('ss', $email, $p['username']);
            $chk->execute();
            $exists = $chk->get_result()->fetch_assoc();
            $chk->close();
            if ($exists) {
                $error = 'An account with that email or username already exists.';
            } else {
                $ins = $conn->prepare('INSERT INTO users (username, email, password, phone, address) VALUES (?, ?, ?, ?, ?)');
                $ins->bind_param('sssss', $p['username'], $email, $p['password_hash'], $p['phone'], $p['address']);
                if ($ins->execute()) {
                    unset($_SESSION['pending_email']);
                    header('Location: login.php?registered=1' . $qs);
                    exit();
                }
                $error = 'Could not create your account. Please try again.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Verify Email — Delicious Bites</title>
<link rel="stylesheet" href="auth.css">
</head>
<body class="auth-page">
<?php if (is_file(__DIR__ . '/sidenav.php')) { include 'sidenav.php'; } ?>
<main class="auth-wrap"><div class="auth-card">
    <h1>Verify your email</h1>
    <p class="auth-sub">We sent a 6-digit code to <strong><?= htmlspecialchars($email) ?></strong>. Enter it below to create your account.</p>
    <?php if ($error !== ''): ?><div class="alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if ($info !== ''): ?><div class="alert-ok"><?= htmlspecialchars($info) ?></div><?php endif; ?>
    <form method="POST" action="verify_otp.php">
        <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirect) ?>">
        <input type="hidden" name="action" value="verify">
        <div class="field"><label for="otp">Verification code</label>
            <input class="otp-input" type="text" id="otp" name="otp" inputmode="numeric" pattern="\d{6}" maxlength="6" required autocomplete="one-time-code" autofocus></div>
        <button type="submit" class="btn-submit">Verify &amp; Create Account</button>
    </form>
    <form method="POST" action="verify_otp.php" class="resend-row">
        <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirect) ?>">
        <input type="hidden" name="action" value="resend">
        Didn't get it? <button type="submit" class="btn-link">Resend code</button>
    </form>
    <p class="auth-footer"><a href="register.php">Use a different email</a></p>
</div></main>
</body></html>
