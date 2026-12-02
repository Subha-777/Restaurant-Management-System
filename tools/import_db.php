<?php
// One-time helper: imports db_hosted.sql into a hosted MySQL/TiDB database.
// Run from a terminal:  C:\xampp\php\php.exe tools\import_db.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$host = getenv('DB_HOST') ?: 'gateway01.ap-southeast-1.prod.aws.tidbcloud.com';
$port = (int)(getenv('DB_PORT') ?: 4000);
$user = getenv('DB_USER') ?: '3KvHc97QbFgf3xN.root';
$name = getenv('DB_NAME') ?: 'restie';
$pass = getenv('DB_PASS');
if ($pass === false || $pass === '') {
    echo "Enter the database password: ";
    $pass = trim((string)fgets(STDIN));
}

$sqlFile = __DIR__ . '/../db_hosted.sql';
$sql = @file_get_contents($sqlFile);
if ($sql === false) { exit("Cannot read db_hosted.sql\n"); }

mysqli_report(MYSQLI_REPORT_OFF);
$c = mysqli_init();
mysqli_options($c, MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, false);
if (!@$c->real_connect($host, $user, $pass, null, $port, null, MYSQLI_CLIENT_SSL)) {
    exit("Connection failed: " . $c->connect_error . "\n");
}
echo "Connected.\n";
$c->query("CREATE DATABASE IF NOT EXISTS `$name`");
if (!$c->select_db($name)) { exit("Cannot select database: " . $c->error . "\n"); }

if (!$c->multi_query($sql)) { exit("Import failed at start: " . $c->error . "\n"); }
$n = 0;
do {
    $n++;
    if ($res = $c->store_result()) { $res->free(); }
    if (!$c->more_results()) break;
    if (!$c->next_result()) { exit("Error in statement #" . ($n + 1) . ": " . $c->error . "\n"); }
} while (true);
if ($c->errno) { exit("Error: " . $c->error . "\n"); }

echo "Import finished ($n statements). Tables:\n";
$r = $c->query('SHOW TABLES');
while ($row = $r->fetch_row()) echo " - " . $row[0] . "\n";