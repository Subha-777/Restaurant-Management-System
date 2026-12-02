<?php
require_once __DIR__ . '/env.php';

/**
 * Sends email through Brevo's HTTPS API (Render's free tier blocks SMTP ports).
 * Returns true on success.
 */
function send_mail(string $to, string $subject, string $html): bool
{
    $apiKey = env('BREVO_API_KEY');
    $fromEmail = env('MAIL_FROM_EMAIL');
    if ($apiKey === '' || $fromEmail === '') {
        error_log('Mailer: BREVO_API_KEY or MAIL_FROM_EMAIL is not set.');
        return false;
    }
    $payload = json_encode([
        'sender' => ['name' => env('MAIL_FROM_NAME', 'Delicious Bites'), 'email' => $fromEmail],
        'to' => [['email' => $to]],
        'subject' => $subject,
        'htmlContent' => $html,
    ]);
    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['accept: application/json', 'content-type: application/json', 'api-key: ' . $apiKey],
    ]);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code < 200 || $code >= 300) {
        error_log("Mailer: Brevo responded $code: " . substr((string)$res, 0, 300));
        return false;
    }
    return true;
}

function send_otp_mail(string $to, string $otp, string $purpose): bool
{
    $what = $purpose === 'reset' ? 'reset your password' : 'verify your email and create your account';
    $html = '<div style="font-family:Arial,sans-serif;max-width:480px;margin:auto;padding:24px">'
        . '<h2 style="color:#d97706">Delicious Bites</h2>'
        . '<p>Use this code to ' . $what . ':</p>'
        . '<p style="font-size:34px;letter-spacing:8px;font-weight:bold;margin:20px 0">' . htmlspecialchars($otp) . '</p>'
        . '<p>This code expires in 10 minutes. If you did not request it, you can ignore this email.</p></div>';
    return send_mail($to, $purpose === 'reset' ? 'Your password reset code' : 'Your verification code', $html);
}
