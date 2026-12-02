<?php
session_start();
require_once 'Configure.php';

$allowedRedirects = ['index.php', 'restaurant.php', 'mycart.php', 'order.php', 'reservation.php'];
$redirectTarget = 'index.php';
if (isset($_GET['redirect']) && in_array($_GET['redirect'], $allowedRedirects, true)) {
    $redirectTarget = $_GET['redirect'];
} elseif (isset($_POST['redirect']) && in_array($_POST['redirect'], $allowedRedirects, true)) {
    $redirectTarget = $_POST['redirect'];
}

if (empty($_SESSION['login_csrf'])) {
    $_SESSION['login_csrf'] = bin2hex(random_bytes(32));
}
$errorMsg = '';
$loginIdentifier = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $loginIdentifier = trim((string)($_POST['username'] ?? $_POST['login'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $csrf = (string)($_POST['csrf_token'] ?? '');

    if (!hash_equals($_SESSION['login_csrf'], $csrf)) {
        $errorMsg = 'Your login form expired. Please refresh the page and try again.';
    } elseif ($loginIdentifier === '' || $password === '') {
        $errorMsg = 'Please enter both your email and password.';
    } elseif (!filter_var($loginIdentifier, FILTER_VALIDATE_EMAIL)) {
        $errorMsg = 'Please enter a valid email address.';
    } else {
        // Admin records take priority when an email exists in both account tables.
        $adminStmt = $conn->prepare('SELECT id, name, email, password FROM admin WHERE email = ? LIMIT 1');
        $admin = null;
        if ($adminStmt) {
            $adminStmt->bind_param('s', $loginIdentifier);
            $adminStmt->execute();
            $admin = $adminStmt->get_result()->fetch_assoc();
            $adminStmt->close();
        }

        if ($admin) {
            $stored = (string)($admin['password'] ?? '');
            $valid = password_verify($password, $stored);
            if (!$valid && $stored !== '' && hash_equals($stored, $password)) {
                $valid = true;
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $update = $conn->prepare('UPDATE admin SET password = ? WHERE id = ?');
                if ($update) {
                    $adminId = (int)$admin['id'];
                    $update->bind_param('si', $newHash, $adminId);
                    $update->execute();
                    $update->close();
                }
            }

            if ($valid) {
                session_regenerate_id(true);
                unset($_SESSION['user_id'], $_SESSION['username']);
                $_SESSION['admin_logged_in'] = true;
                $_SESSION['admin_id'] = (int)$admin['id'];
                $_SESSION['admin_name'] = (string)($admin['name'] ?? 'Admin');
                header('Location: ../admin/home.php');
                exit();
            }
            $errorMsg = 'Invalid email or password.';
        } else {
            $stmt = $conn->prepare('SELECT id, username, email, password FROM users WHERE email = ? LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('s', $loginIdentifier);
                $stmt->execute();
                $user = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                $passwordValid = false;
                if ($user) {
                    $storedPass = (string)$user['password'];
                    if (password_verify($password, $storedPass)) {
                        $passwordValid = true;
                    } elseif ($storedPass !== '' && hash_equals($storedPass, $password)) {
                        $passwordValid = true;
                        $rehash = password_hash($password, PASSWORD_DEFAULT);
                        $upPass = $conn->prepare('UPDATE users SET password = ? WHERE id = ?');
                        if ($upPass) {
                            $upPass->bind_param('si', $rehash, $user['id']);
                            $upPass->execute();
                            $upPass->close();
                        }
                    }
                }

                if ($user && $passwordValid) {
                    session_regenerate_id(true);
                    unset($_SESSION['admin_logged_in'], $_SESSION['admin_id'], $_SESSION['admin_name']);
                    $userId = (int)$user['id'];
                    $_SESSION['user_id'] = $userId;
                    $_SESSION['username'] = $user['username'] ?: $user['email'];
                // Merge guest cart items from session and/or cookie
                $guestIds = [];
                if (!empty($_SESSION['guest_id'])) {
                    $guestIds[] = (string)$_SESSION['guest_id'];
                }
                if (!empty($_COOKIE['guest_id'])) {
                    $guestIds[] = (string)$_COOKIE['guest_id'];
                }
                $guestIds = array_values(array_unique($guestIds));

                foreach ($guestIds as $gid) {
                    $mStmt = $conn->prepare("SELECT id, food_item_id, quantity FROM cart WHERE guest_id = ?");
                    if ($mStmt) {
                        $mStmt->bind_param("s", $gid);
                        $mStmt->execute();
                        $guestRows = $mStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                        $mStmt->close();

                        foreach ($guestRows as $gr) {
                            $gCartId = (int)$gr['id'];
                            $foodId = (int)$gr['food_item_id'];
                            $gQty = (int)$gr['quantity'];

                            $uChk = $conn->prepare("SELECT id, quantity FROM cart WHERE user_id = ? AND food_item_id = ? LIMIT 1");
                            $uChk->bind_param("ii", $userId, $foodId);
                            $uChk->execute();
                            $existingUserItem = $uChk->get_result()->fetch_assoc();
                            $uChk->close();

                            $pStmt = $conn->prepare("SELECT price FROM food_items WHERE id = ? LIMIT 1");
                            $pStmt->bind_param("i", $foodId);
                            $pStmt->execute();
                            $pRow = $pStmt->get_result()->fetch_assoc();
                            $pStmt->close();
                            $unitPrice = (float)($pRow['price'] ?? 0);

                            if ($existingUserItem) {
                                $mergedQty = (int)$existingUserItem['quantity'] + $gQty;
                                $mergedTotal = $unitPrice * $mergedQty;
                                $exId = (int)$existingUserItem['id'];
                                $upd = $conn->prepare("UPDATE cart SET quantity = ?, price = ?, total_price = ? WHERE id = ?");
                                $upd->bind_param("iddi", $mergedQty, $unitPrice, $mergedTotal, $exId);
                                $upd->execute();
                                $upd->close();

                                $del = $conn->prepare("DELETE FROM cart WHERE id = ?");
                                $del->bind_param("i", $gCartId);
                                $del->execute();
                                $del->close();
                            } else {
                                $lineTotal = $unitPrice * $gQty;
                                $claim = $conn->prepare("UPDATE cart SET user_id = ?, guest_id = NULL, price = ?, total_price = ? WHERE id = ?");
                                $claim->bind_param("iddi", $userId, $unitPrice, $lineTotal, $gCartId);
                                $claim->execute();
                                $claim->close();
                            }
                        }
                    }
                }

                unset($_SESSION['guest_id']);
                    if (isset($_COOKIE['guest_id'])) {
                        setcookie('guest_id', '', time() - 3600, '/');
                    }
                    header('Location: ' . $redirectTarget);
                    exit();
                }
                $errorMsg = 'Invalid email or password.';
            } else {
                $errorMsg = 'Unable to process login right now.';
            }
        }
    }
}
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login — Delicious Bites</title>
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
            max-width: 430px;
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
            margin-bottom: 16px;
        }

        .field label {
            display: block;
            font-size: 0.9rem;
            font-weight: 600;
            color: var(--text);
            margin-bottom: 7px;
        }

        .field input {
            width: 100%;
            padding: 12px 14px;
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
            <h1>Welcome Back</h1>
            <p class="auth-sub">Sign in to access your cart, orders, and table bookings.</p>

            <?php if (!empty($_GET['registered'])): ?><div class="alert-ok">Account created! Please log in.</div><?php endif; ?>
            <?php if (!empty($_GET['reset'])): ?><div class="alert-ok">Password changed. Please log in.</div><?php endif; ?>
            <?php if (!empty($_GET['oauth_error'])): ?><div class="alert-error"><?= htmlspecialchars((string)$_GET['oauth_error']) ?></div><?php endif; ?>

            <?php if ($errorMsg !== ''): ?>
                <div class="alert-error"><?= htmlspecialchars($errorMsg) ?></div>
            <?php endif; ?>

            <form method="POST" action="login.php<?= $redirectTarget !== 'index.php' ? '?redirect=' . urlencode($redirectTarget) : '' ?>">
                <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirectTarget) ?>">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['login_csrf']) ?>">

                <div class="field">
                    <label for="username">Email</label>
                    <input type="email" id="username" name="username" value="<?= htmlspecialchars($loginIdentifier) ?>" required autocomplete="email">
                </div>

                <div class="field">
                    <label for="password">Password</label>
                    <div class="password-field"><input type="password" id="password" name="password" required autocomplete="current-password"><button class="password-toggle" type="button" data-password-toggle aria-label="Show password" aria-controls="password" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg></button></div>
                </div>

                <a class="forgot-link" href="forgot_password.php">Forgot password?</a>
                <button type="submit" class="btn-submit">Login</button>
            </form>

            <div class="divider">or</div>
            <a class="social-btn" href="oauth_start.php?provider=google<?= $redirectTarget !== 'index.php' ? '&redirect=' . urlencode($redirectTarget) : '' ?>"><svg viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.8 2.4 30.3 0 24 0 14.6 0 6.5 5.4 2.6 13.2l7.9 6.1C12.4 13.6 17.7 9.5 24 9.5z"/><path fill="#4285F4" d="M46.5 24.5c0-1.6-.1-3.1-.4-4.5H24v9h12.7c-.6 3-2.3 5.5-4.8 7.2l7.6 5.9c4.4-4.1 7-10.1 7-17.6z"/><path fill="#FBBC05" d="M10.5 28.7A14.5 14.5 0 0 1 9.5 24c0-1.6.3-3.2.8-4.7l-7.9-6.1A24 24 0 0 0 0 24c0 3.9.9 7.5 2.6 10.8l7.9-6.1z"/><path fill="#34A853" d="M24 48c6.5 0 11.9-2.1 15.9-5.8l-7.6-5.9c-2.1 1.4-4.9 2.3-8.3 2.3-6.3 0-11.6-4.1-13.5-9.8l-7.9 6.1C6.5 42.6 14.6 48 24 48z"/></svg> Continue with Google</a>
            <a class="social-btn" href="oauth_start.php?provider=github<?= $redirectTarget !== 'index.php' ? '&redirect=' . urlencode($redirectTarget) : '' ?>"><svg viewBox="0 0 24 24" aria-hidden="true" fill="currentColor"><path d="M12 .5C5.7.5.5 5.7.5 12c0 5.1 3.3 9.4 7.9 10.9.6.1.8-.3.8-.6v-2c-3.2.7-3.9-1.5-3.9-1.5-.5-1.3-1.3-1.7-1.3-1.7-1-.7.1-.7.1-.7 1.1.1 1.7 1.2 1.7 1.2 1 1.7 2.7 1.2 3.3.9.1-.7.4-1.2.7-1.5-2.6-.3-5.3-1.3-5.3-5.7 0-1.3.5-2.3 1.2-3.1-.1-.3-.5-1.5.1-3.1 0 0 1-.3 3.2 1.2a11 11 0 0 1 5.8 0c2.2-1.5 3.2-1.2 3.2-1.2.6 1.6.2 2.8.1 3.1.8.8 1.2 1.8 1.2 3.1 0 4.4-2.7 5.4-5.3 5.7.4.4.8 1.1.8 2.2v3.2c0 .3.2.7.8.6A11.5 11.5 0 0 0 23.5 12C23.5 5.7 18.3.5 12 .5z"/></svg> Continue with GitHub</a>

            <p class="auth-footer">
                Don't have an account?
                <a href="register.php<?= $redirectTarget !== 'index.php' ? '?redirect=' . urlencode($redirectTarget) : '' ?>">Create an account</a>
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