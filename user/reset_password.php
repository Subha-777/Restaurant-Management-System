<?php
session_start();
require_once 'Configure.php';
require_once __DIR__ . '/../includes/otp.php';
require_once __DIR__ . '/../includes/mailer.php';

$email = $_SESSION['reset_email'] ?? '';
if ($email === '') { header('Location: forgot_password.php'); exit(); }
$error = '';
$info = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') === 'resend') {
        $st = $conn->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $st->bind_param('s', $email);
        $st->execute();
        $user = $st->get_result()->fetch_assoc();
        $st->close();
        $wait = otp_wait_remaining($conn, $email, 'reset');
        if ($wait > 0) {
            $error = "Please wait {$wait}s before requesting another code.";
        } else {
            if ($user) { send_otp_mail($email, otp_create($conn, $email, 'reset'), 'reset'); }
            $info = 'If that email has an account, a new code has been sent.';
        }
    } else {
        $new = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        if (strlen($new) < 6) {
            $error = 'Password must be at least 6 characters long.';
        } elseif ($new !== $confirm) {
            $error = 'Password and confirm password do not match.';
        } else {
            $res = otp_verify($conn, $email, 'reset', trim((string)($_POST['otp'] ?? '')));
            if (!$res['ok']) {
                $error = $res['error'];
            } else {
                $hash = password_hash($new, PASSWORD_DEFAULT);
                $up = $conn->prepare('UPDATE users SET password = ? WHERE email = ?');
                $up->bind_param('ss', $hash, $email);
                $up->execute();
                $up->close();
                unset($_SESSION['reset_email']);
                header('Location: login.php?reset=1');
                exit();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reset Password — Delicious Bites</title>
<link rel="stylesheet" href="auth.css">
</head>
<body class="auth-page">
<?php if (is_file(__DIR__ . '/sidenav.php')) { include 'sidenav.php'; } ?>
<main class="auth-wrap"><div class="auth-card">
    <h1>Reset password</h1>
    <p class="auth-sub">If <strong><?= htmlspecialchars($email) ?></strong> has an account, a code is on its way. Enter it with your new password.</p>
    <?php if ($error !== ''): ?><div class="alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if ($info !== ''): ?><div class="alert-ok"><?= htmlspecialchars($info) ?></div><?php endif; ?>
    <form method="POST" action="reset_password.php">
        <div class="field"><label for="otp">Verification code</label>
            <input class="otp-input" type="text" id="otp" name="otp" inputmode="numeric" pattern="\d{6}" maxlength="6" required autocomplete="one-time-code" autofocus></div>
        <div class="field"><label for="password">New password</label>
            <input type="password" id="password" name="password" minlength="6" required autocomplete="new-password"></div>
        <div class="field"><label for="confirm_password">Confirm new password</label>
            <input type="password" id="confirm_password" name="confirm_password" minlength="6" required autocomplete="new-password"></div>
        <button type="submit" class="btn-submit">Change password</button>
    </form>
    <form method="POST" action="reset_password.php" class="resend-row">
        <input type="hidden" name="action" value="resend">
        Didn't get it? <button type="submit" class="btn-link">Resend code</button>
    </form>
    <p class="auth-footer"><a href="login.php">Back to login</a></p>
</div></main>
</body></html>
