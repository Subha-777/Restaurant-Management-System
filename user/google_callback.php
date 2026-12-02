<?php
session_start();
require_once 'Configure.php';
require_once __DIR__ . '/../includes/oauth.php';
oauth_handle_callback($conn, 'google');
