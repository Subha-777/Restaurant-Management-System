<?php
session_start();
require_once 'Configure.php';
require_once __DIR__ . '/../includes/otp.php';
require_once __DIR__ . '/../includes/mailer.php';

$allowedRedirects = ['index.php', 'restaurant.php', 'mycart.php', 'order.php', 'reservation.php'];
$redirectTarget = 'index.php';
if (isset($_GET['redirect']) && in_array($_GET['redirect'], $allowedRedirects, true)) {
    $redirectTarget = $_GET['redirect'];
} elseif (isset($_POST['redirect']) && in_array($_POST['redirect'], $allowedRedirects, true)) {
    $redirectTarget = $_POST['redirect'];
}

$errorMsg = '';
$formData = [
    'username' => '',
    'email' => '',
    'phone' => '',
    'address' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formData['username'] = trim((string)($_POST['username'] ?? ''));
    $formData['email'] = trim((string)($_POST['email'] ?? ''));
    $formData['phone'] = trim((string)($_POST['phone'] ?? ''));
    $formData['address'] = trim((string)($_POST['address'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');

    if ($formData['username'] === '' || $formData['email'] === '' || $password === '') {
        $errorMsg = 'Please fill in username, email, and password.';
    } elseif (!filter_var($formData['email'], FILTER_VALIDATE_EMAIL)) {
        $errorMsg = 'Please enter a valid email address.';
    } elseif ($password !== $confirmPassword) {
        $errorMsg = 'Password and confirm password do not match.';
    } elseif (strlen($password) < 6) {
        $errorMsg = 'Password must be at least 6 characters long.';
    } elseif ($formData['phone'] !== '' && !preg_match('/^\d{10}$/', $formData['phone'])) {
        $errorMsg = 'Please enter a valid 10-digit phone number.';
    } else {
        $chk = $conn->prepare("SELECT id FROM users WHERE email = ? OR username = ? LIMIT 1");
        if ($chk) {
            $chk->bind_param("ss", $formData['email'], $formData['username']);
            $chk->execute();
            $exists = $chk->get_result()->fetch_assoc();
            $chk->close();

            if ($exists) {
                $errorMsg = 'An account with that email or username already exists.';
            } else {
                $wait = otp_wait_remaining($conn, strtolower($formData['email']), 'register');
                if ($wait > 0) {
                    $errorMsg = "Please wait {$wait}s before requesting another code.";
                } else {
                    $payload = [
                        'username' => $formData['username'],
                        'phone' => $formData['phone'],
                        'address' => $formData['address'],
                        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    ];
                    $mailEmail = $formData['email'];
                    $otp = otp_create($conn, $mailEmail, 'register', $payload);
                    if (send_otp_mail($mailEmail, $otp, 'register')) {
                        $_SESSION['pending_email'] = $mailEmail;
                        header('Location: verify_otp.php' . ($redirectTarget !== 'index.php' ? '?redirect=' . urlencode($redirectTarget) : ''));
                        exit();
                    }
                    $errorMsg = 'We could not send the verification email. Please check the address and try again.';
                }
            }
        } else {
            $errorMsg = 'Unable to verify account details right now.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account — Delicious Bites</title>
    <style>
        :root {
            --bg: #12100e;
            --surface: #1b1714;
            --surface-2: #25201c;
            --text: #ffffff;
            --text-soft: #f5f2ed;
            --muted: #c2b8ae;
            --accent: #f59e0b;
            --accent-bright: #fbbf24;
            --danger-bg: rgba(239, 68, 68, 0.14);
            --danger-border: rgba(239, 68, 68, 0.4);
            --danger-text: #fca5a5;
            --border: rgba(255, 255, 255, 0.12);
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
            background:
                radial-gradient(circle at 80% 12%, rgba(245, 158, 11, 0.16), transparent 45%),
                var(--bg);
            color: var(--text-soft);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }

        .auth-wrap {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 36px 20px;
        }

        .auth-card {
            width: 100%;
            max-width: 460px;
            background: linear-gradient(175deg, rgba(37, 32, 28, 0.72), var(--surface) 45%);
            border: 1px solid var(--border);
            border-radius: 22px;
            padding: 30px 26px;
            box-shadow: 0 20px 44px rgba(0, 0, 0, 0.45);
        }

        .auth-card h1 {
            font-size: 1.65rem;
            color: var(--text);
            margin-bottom: 6px;
        }

        .auth-sub {
            color: var(--muted);
            font-size: 0.92rem;
            margin-bottom: 22px;
        }

        .alert-error {
            background: var(--danger-bg);
            border: 1px solid var(--danger-border);
            color: var(--danger-text);
            padding: 11px 14px;
            border-radius: 12px;
            font-size: 0.9rem;
            margin-bottom: 18px;
        }

        .field {
            margin-bottom: 15px;
        }

        .field label {
            display: block;
            font-size: 0.9rem;
            font-weight: 600;
            color: var(--text);
            margin-bottom: 6px;
        }

        .field input {
            width: 100%;
            padding: 11px 14px;
            border-radius: 11px;
            border: 1px solid var(--border);
            background: var(--surface-2);
            color: var(--text);
            font-size: 0.95rem;
            outline: none;
            transition: border-color 0.2s ease;
        }

        .field input:focus {
            border-color: var(--accent-bright);
        }

        .btn-submit {
            width: 100%;
            margin-top: 6px;
            padding: 12px 18px;
            border-radius: 11px;
            border: none;
            background: linear-gradient(135deg, var(--accent-bright), var(--accent));
            color: #14100c;
            font-size: 0.98rem;
            font-weight: 700;
            cursor: pointer;
            transition: transform 0.2s ease, filter 0.2s ease;
        }

        .btn-submit:hover {
            transform: translateY(-2px);
            filter: brightness(1.06);
        }

        .auth-footer {
            margin-top: 20px;
            text-align: center;
            font-size: 0.9rem;
            color: var(--muted);
        }

        .auth-footer a {
            color: var(--accent-bright);
            text-decoration: none;
            font-weight: 600;
        }

        .auth-footer a:hover {
            text-decoration: underline;
        }
        .password-field { position: relative; display: block; width: 100%; }
        .password-field input { width: 100%; padding-right: 58px !important; }
        .password-toggle {
            position: absolute !important; top: 50% !important; right: 12px !important; left: auto !important;
            transform: translateY(-50%) !important; z-index: 3; width: 34px; height: 34px;
            display: inline-flex; align-items: center; justify-content: center;
            padding: 0 !important; margin: 0 !important; color: #fbbf24 !important;
            background: transparent !important; border: 0 !important; border-radius: 8px;
            line-height: 0; cursor: pointer; box-shadow: none !important;
        }
        .password-toggle:hover, .password-toggle:focus-visible {
            color: #ffc533 !important; background: rgba(251, 191, 36, .12) !important; outline: none;
        }
        .password-field input[type="password"]::-ms-reveal,
        .password-field input[type="password"]::-ms-clear {
            display: none !important; width: 0 !important; height: 0 !important;
        }
    <style>
.password-field { position: relative; }
.password-field input { padding-right: 54px !important; }
.password-toggle {
    position: absolute; right: 10px; top: 50%; transform: translateY(-50%);
    width: 38px; height: 38px; display: inline-flex; align-items: center; justify-content: center;
    color: #c2b8ae; background: transparent; border: 0; border-radius: 10px;
    cursor: pointer; transition: color .18s ease, background .18s ease;
}
.password-toggle:hover, .password-toggle:focus-visible { color: #fbbf24; background: rgba(251,191,36,.1); outline: none; }
.password-toggle svg { width: 20px; height: 20px; stroke: currentColor; fill: none; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
</style>
<style>
        .password-toggle svg {
            display: block; width: 21px; height: 21px; stroke: #fbbf24 !important; fill: none;
            stroke-width: 1.9; stroke-linecap: round; stroke-linejoin: round;
        }
    </style>
    <link rel="stylesheet" href="auth.css">
</head>
<body>
    <?php if (is_file(__DIR__ . '/sidenav.php')) { include 'sidenav.php'; } ?>

    <main class="auth-wrap">
        <div class="auth-card">
            <h1>Create Account</h1>
            <p class="auth-sub">Join to save orders, reserve tables, and check out faster.</p>

            <?php if ($errorMsg !== ''): ?>
                <div class="alert-error"><?= htmlspecialchars($errorMsg) ?></div>
            <?php endif; ?>

            <form method="POST" action="register.php<?= $redirectTarget !== 'index.php' ? '?redirect=' . urlencode($redirectTarget) : '' ?>">
                <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirectTarget) ?>">

                <div class="field">
                    <label for="username">Username</label>
                    <input type="text" id="username" name="username" value="<?= htmlspecialchars($formData['username']) ?>" required autocomplete="username">
                </div>

                <div class="field">
                    <label for="email">Email</label>
                    <input type="email" id="email" name="email" value="<?= htmlspecialchars($formData['email']) ?>" required autocomplete="email">
                </div>

                <div class="field">
                    <label for="phone">Phone (10 digits)</label>
                    <input type="text" id="phone" name="phone" value="<?= htmlspecialchars($formData['phone']) ?>" maxlength="10" pattern="\d{10}" required>
                </div>

                <div class="field">
                    <label for="address">Delivery Address</label>
                    <input type="text" id="address" name="address" value="<?= htmlspecialchars($formData['address']) ?>" placeholder="Street, area, location" required>
                </div>

                <div class="field">
                    <label for="password">Password</label>
                    <div class="password-field"><input type="password" id="password" name="password" minlength="6" required autocomplete="new-password"><button class="password-toggle" type="button" data-password-toggle aria-label="Show password" aria-controls="password" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg></button></div>
                </div>

                <div class="field">
                    <label for="confirm_password">Confirm Password</label>
                    <div class="password-field"><input type="password" id="confirm_password" name="confirm_password" minlength="6" required autocomplete="new-password"><button class="password-toggle" type="button" data-password-toggle aria-label="Show password" aria-controls="confirm_password" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg></button></div>
                </div>

                <button type="submit" class="btn-submit">Register</button>
            </form>

            
            <p class="auth-footer">
                Already have an account?
                <a href="login.php<?= $redirectTarget !== 'index.php' ? '?redirect=' . urlencode($redirectTarget) : '' ?>">Login here</a>
            </p>
        </div>
    </main>
<script>
document.addEventListener('click', function (event) {
    const button = event.target.closest('[data-password-toggle]');
    if (!button) return;
    const field = document.getElementById(button.getAttribute('aria-controls'));
    if (!field) return;
    const reveal = field.type === 'password';
    field.type = reveal ? 'text' : 'password';
    button.setAttribute('aria-label', reveal ? 'Hide password' : 'Show password');
    button.setAttribute('aria-pressed', reveal ? 'true' : 'false');
    button.innerHTML = reveal
        ? '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 10.6a2 2 0 002.8 2.8"/><path d="M9.9 5.2A10.8 10.8 0 0112 5c5 0 9 4 10 7a11.7 11.7 0 01-3.1 4.7"/><path d="M6.2 6.2C3.9 7.5 2.5 9.5 2 12c1 3 5 7 10 7 1.3 0 2.5-.3 3.6-.8"/></svg>'
        : '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>';
});
</script>
</body>
</html>