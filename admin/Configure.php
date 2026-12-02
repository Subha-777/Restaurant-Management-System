<?php
require_once __DIR__ . '/../includes/env.php';

$servername = env('DB_HOST', 'localhost');
$username   = env('DB_USER', 'root');
$password   = env('DB_PASS', '');
$dbname     = env('DB_NAME', 'restie');
$dbport     = (int)env('DB_PORT', 3306);

mysqli_report(MYSQLI_REPORT_OFF);
$conn = mysqli_init();
$flags = 0;
if (env('DB_SSL', '0') === '1') {           // needed by Aiven / TiDB Cloud
    mysqli_options($conn, MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, false);
    $flags = MYSQLI_CLIENT_SSL;
}
@$conn->real_connect($servername, $username, $password, $dbname, $dbport, null, $flags);

if ($conn->connect_error) {
    error_log('DB connection failed: ' . $conn->connect_error);
    die('Service temporarily unavailable. Please try again shortly.');
}
$conn->set_charset('utf8mb4');
?>
