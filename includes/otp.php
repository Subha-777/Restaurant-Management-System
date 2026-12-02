<?php
const OTP_TTL = 600;        // 10 minutes
const OTP_MAX_ATTEMPTS = 5;
const OTP_RESEND_WAIT = 30; // seconds

function otp_ensure_table(mysqli $conn): void
{
    $conn->query("CREATE TABLE IF NOT EXISTS otp_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(100) NOT NULL,
        purpose VARCHAR(20) NOT NULL,
        otp_hash VARCHAR(255) NOT NULL,
        payload TEXT NULL,
        attempts INT NOT NULL DEFAULT 0,
        created_at INT NOT NULL,
        expires_at INT NOT NULL,
        INDEX idx_email_purpose (email, purpose)
    )");
}

/** Seconds the user must still wait before requesting another code (0 = allowed). */
function otp_wait_remaining(mysqli $conn, string $email, string $purpose): int
{
    otp_ensure_table($conn);
    $st = $conn->prepare('SELECT created_at FROM otp_requests WHERE email = ? AND purpose = ? ORDER BY id DESC LIMIT 1');
    $st->bind_param('ss', $email, $purpose);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) return 0;
    return max(0, OTP_RESEND_WAIT - (time() - (int)$row['created_at']));
}

/** Creates a fresh OTP (replacing older ones) and returns the plain 6-digit code. */
function otp_create(mysqli $conn, string $email, string $purpose, array $payload = []): string
{
    otp_ensure_table($conn);
    $del = $conn->prepare('DELETE FROM otp_requests WHERE email = ? AND purpose = ?');
    $del->bind_param('ss', $email, $purpose);
    $del->execute();
    $del->close();

    $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $hash = password_hash($otp, PASSWORD_DEFAULT);
    $json = json_encode($payload);
    $now = time();
    $exp = $now + OTP_TTL;
    $ins = $conn->prepare('INSERT INTO otp_requests (email, purpose, otp_hash, payload, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)');
    $ins->bind_param('ssssii', $email, $purpose, $hash, $json, $now, $exp);
    $ins->execute();
    $ins->close();
    return $otp;
}

/** @return array{ok:bool,error:string,payload:array} */
function otp_verify(mysqli $conn, string $email, string $purpose, string $code): array
{
    otp_ensure_table($conn);
    $st = $conn->prepare('SELECT id, otp_hash, payload, attempts, expires_at FROM otp_requests WHERE email = ? AND purpose = ? ORDER BY id DESC LIMIT 1');
    $st->bind_param('ss', $email, $purpose);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();

    $fail = fn(string $m) => ['ok' => false, 'error' => $m, 'payload' => []];
    if (!$row) return $fail('No active code found. Please request a new one.');

    $id = (int)$row['id'];
    $drop = function () use ($conn, $id) {
        $d = $conn->prepare('DELETE FROM otp_requests WHERE id = ?');
        $d->bind_param('i', $id);
        $d->execute();
        $d->close();
    };
    if ((int)$row['expires_at'] < time()) { $drop(); return $fail('This code has expired. Please request a new one.'); }
    if ((int)$row['attempts'] >= OTP_MAX_ATTEMPTS) { $drop(); return $fail('Too many wrong attempts. Please request a new code.'); }

    if (!preg_match('/^\d{6}$/', $code) || !password_verify($code, $row['otp_hash'])) {
        $up = $conn->prepare('UPDATE otp_requests SET attempts = attempts + 1 WHERE id = ?');
        $up->bind_param('i', $id);
        $up->execute();
        $up->close();
        return $fail('Incorrect code. Please try again.');
    }
    $drop();
    return ['ok' => true, 'error' => '', 'payload' => json_decode((string)$row['payload'], true) ?: []];
}
