<?php
session_start();
require_once 'Configure.php';
require_once __DIR__ . '/../includes/otp.php';
require_once __DIR__ . '/../includes/mailer.php';

$error = '';
$email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        $st = $conn->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $st->bind_param('s', $email);
        $st->execute();
        $user = $st->get_result()->fetch_assoc();
        $st->close();
        // Same response whether or not the account exists (prevents email enumeration).
        if ($user && otp_wait_remaining($conn, $email, 'reset') === 0) {
            $otp = otp_create($conn, $email, 'reset');
            send_otp_mail($email, $otp, 'reset');
        }
        $_SESSION['reset_email'] = $email;
        header('Location: reset_password.php');
        exit();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Forgot Password — Delicious Bites</title>
<link rel="stylesheet" href="auth.css">
</head>
<body class="auth-page">
<?php if (is_file(__DIR__ . '/sidenav.php')) { include 'sidenav.php'; } ?>
<main class="auth-wrap"><div class="auth-card">
    <h1>Forgot password?</h1>
    <p class="auth-sub">Enter your account email and we'll send you a 6-digit code.</p>
    <?php if ($error !== ''): ?><div class="alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <form method="POST" action="forgot_password.php">
        <div class="field"><label for="email">Email</label>
            <input type="email" id="email" name="email" value="<?= htmlspecialchars($email) ?>" required autocomplete="email"></div>
        <button type="submit" class="btn-submit">Send code</button>
    </form>
    <p class="auth-footer"><a href="login.php">Back to login</a></p>
</div></main>
</body></html>
