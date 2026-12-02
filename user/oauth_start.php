<?php
session_start();
require_once __DIR__ . '/../includes/oauth.php';
$allowed = ['index.php', 'restaurant.php', 'mycart.php', 'order.php', 'reservation.php'];
$_SESSION['oauth_redirect'] = in_array($_GET['redirect'] ?? '', $allowed, true) ? $_GET['redirect'] : 'index.php';
$provider = (string)($_GET['provider'] ?? '');
oauth_start(in_array($provider, ['google', 'github'], true) ? $provider : '');
