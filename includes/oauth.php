<?php
require_once __DIR__ . '/env.php';

function oauth_base_url(): string
{
    $base = rtrim((string)env('APP_URL'), '/');
    if ($base === '') {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        $base = ($https ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'];
        $dir = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/\\');
        $base .= $dir;
    }
    return $base;
}

function oauth_redirect_uri(string $provider): string
{
    return oauth_base_url() . '/user/' . $provider . '_callback.php';
}

function oauth_http(string $url, array $opts = []): array
{
    $ch = curl_init($url);
    $headers = $opts['headers'] ?? [];
    $headers[] = 'User-Agent: DeliciousBites-App';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if (isset($opts['post'])) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($opts['post']));
    }
    $res = curl_exec($ch);
    curl_close($ch);
    return json_decode((string)$res, true) ?: [];
}

function oauth_start(string $provider): void
{
    $cfg = [
        'google' => ['id' => env('GOOGLE_CLIENT_ID'), 'url' => 'https://accounts.google.com/o/oauth2/v2/auth', 'scope' => 'openid email profile'],
        'github' => ['id' => env('GITHUB_CLIENT_ID'), 'url' => 'https://github.com/login/oauth/authorize', 'scope' => 'read:user user:email'],
    ];
    if (!isset($cfg[$provider]) || $cfg[$provider]['id'] === '') {
        header('Location: login.php?oauth_error=' . urlencode('Social login is not configured yet.'));
        exit();
    }
    $_SESSION['oauth_state'] = bin2hex(random_bytes(24));
    $params = [
        'client_id' => $cfg[$provider]['id'],
        'redirect_uri' => oauth_redirect_uri($provider),
        'scope' => $cfg[$provider]['scope'],
        'state' => $_SESSION['oauth_state'],
    ];
    if ($provider === 'google') {
        $params['response_type'] = 'code';
        $params['prompt'] = 'select_account';
    }
    header('Location: ' . $cfg[$provider]['url'] . '?' . http_build_query($params));
    exit();
}

/** Returns ['email'=>..., 'name'=>...] or null. Email is always provider-verified. */
function oauth_fetch_profile(string $provider, string $code): ?array
{
    if ($provider === 'google') {
        $tok = oauth_http('https://oauth2.googleapis.com/token', ['post' => [
            'code' => $code, 'client_id' => env('GOOGLE_CLIENT_ID'), 'client_secret' => env('GOOGLE_CLIENT_SECRET'),
            'redirect_uri' => oauth_redirect_uri('google'), 'grant_type' => 'authorization_code',
        ]]);
        if (empty($tok['access_token'])) return null;
        $me = oauth_http('https://openidconnect.googleapis.com/v1/userinfo', ['headers' => ['Authorization: Bearer ' . $tok['access_token']]]);
        if (empty($me['email']) || empty($me['email_verified'])) return null;
        return ['email' => strtolower($me['email']), 'name' => (string)($me['name'] ?? '')];
    }
    if ($provider === 'github') {
        $tok = oauth_http('https://github.com/login/oauth/access_token', ['headers' => ['Accept: application/json'], 'post' => [
            'code' => $code, 'client_id' => env('GITHUB_CLIENT_ID'), 'client_secret' => env('GITHUB_CLIENT_SECRET'),
            'redirect_uri' => oauth_redirect_uri('github'),
        ]]);
        if (empty($tok['access_token'])) return null;
        $h = ['Authorization: Bearer ' . $tok['access_token'], 'Accept: application/vnd.github+json'];
        $emails = oauth_http('https://api.github.com/user/emails', ['headers' => $h]);
        $email = '';
        foreach ($emails as $e) {
            if (is_array($e) && !empty($e['primary']) && !empty($e['verified'])) { $email = $e['email']; break; }
        }
        if ($email === '') return null;
        $me = oauth_http('https://api.github.com/user', ['headers' => $h]);
        return ['email' => strtolower($email), 'name' => (string)($me['name'] ?? $me['login'] ?? '')];
    }
    return null;
}

/** Shared callback: validates state, logs in or creates the customer account, redirects. */
function oauth_handle_callback(mysqli $conn, string $provider): void
{
    $fail = function (string $msg) {
        header('Location: login.php?oauth_error=' . urlencode($msg));
        exit();
    };
    $state = (string)($_GET['state'] ?? '');
    if (empty($_SESSION['oauth_state']) || !hash_equals($_SESSION['oauth_state'], $state)) $fail('Login session expired. Please try again.');
    unset($_SESSION['oauth_state']);
    if (isset($_GET['error']) || empty($_GET['code'])) $fail('Sign-in was cancelled.');

    $profile = oauth_fetch_profile($provider, (string)$_GET['code']);
    if (!$profile) $fail('Could not read a verified email from your ' . ucfirst($provider) . ' account.');
    $email = $profile['email'];

    // Never let social login into an admin account.
    $a = $conn->prepare('SELECT id FROM admin WHERE email = ? LIMIT 1');
    $a->bind_param('s', $email);
    $a->execute();
    $isAdmin = (bool)$a->get_result()->fetch_assoc();
    $a->close();
    if ($isAdmin) $fail('Admin accounts must sign in with email and password.');

    $s = $conn->prepare('SELECT id, username, email FROM users WHERE email = ? LIMIT 1');
    $s->bind_param('s', $email);
    $s->execute();
    $user = $s->get_result()->fetch_assoc();
    $s->close();

    if (!$user) {
        $base = preg_replace('/[^a-zA-Z0-9_]/', '', strstr($email, '@', true)) ?: 'user';
        $username = $base;
        for ($i = 0; $i < 20; $i++) {
            $c = $conn->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
            $c->bind_param('s', $username);
            $c->execute();
            $taken = (bool)$c->get_result()->fetch_assoc();
            $c->close();
            if (!$taken) break;
            $username = $base . random_int(100, 9999);
        }
        $pw = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT); // unusable random password
        $phone = '';
        $addr = '';
        $ins = $conn->prepare('INSERT INTO users (username, email, password, phone, address) VALUES (?, ?, ?, ?, ?)');
        $ins->bind_param('sssss', $username, $email, $pw, $phone, $addr);
        if (!$ins->execute()) $fail('Could not create your account. Please try again.');
        $user = ['id' => $ins->insert_id, 'username' => $username, 'email' => $email];
        $ins->close();
    }

    session_regenerate_id(true);
    unset($_SESSION['admin_logged_in'], $_SESSION['admin_id'], $_SESSION['admin_name']);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['username'] = $user['username'] ?: $user['email'];

    $allowed = ['index.php', 'restaurant.php', 'mycart.php', 'order.php', 'reservation.php'];
    $target = $_SESSION['oauth_redirect'] ?? 'index.php';
    unset($_SESSION['oauth_redirect']);
    header('Location: ' . (in_array($target, $allowed, true) ? $target : 'index.php'));
    exit();
}
