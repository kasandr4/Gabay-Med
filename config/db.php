<?php
// config/db.php
// This file creates ONE connection to MySQL that every other page will reuse.

// Without this, PHP defaults to UTC (8 hours behind Manila time), which
// throws off every "is this slot in the past" / "is this appointment
// overdue" check across the app.
date_default_timezone_set('Asia/Manila');

// Connection settings come from .env (security audit 2026-12-15, finding
// 6): DB_HOST, DB_USER, DB_PASS, DB_NAME. Left out, they fall back to the
// XAMPP defaults below so a fresh local copy still works. On the live
// server give GabayMed its own MySQL user (not root, with a password) that
// can only SELECT / INSERT / UPDATE / DELETE on this database.
require_once __DIR__ . '/env.php';
$gmEnv = function (string $key, string $default): string {
    $v = getenv($key);
    return ($v === false || $v === '') ? $default : (string) $v;
};
$db_host = $gmEnv('DB_HOST', 'localhost');
$db_user = $gmEnv('DB_USER', 'root');            // default XAMPP username
$db_pass = getenv('DB_PASS') === false ? '' : (string) getenv('DB_PASS'); // blank on XAMPP
$db_name = $gmEnv('DB_NAME', 'gabaymed-og');
unset($gmEnv);

// A failed connection shows visitors a plain message; the MySQL error
// (host, user, reason) goes to the PHP error log only.
try {
    $conn = new mysqli($db_host, $db_user, $db_pass, $db_name);
} catch (mysqli_sql_exception $e) {
    $conn = null;
    error_log('GabayMed DB connection failed: ' . $e->getMessage());
}
if (!$conn || $conn->connect_error) {
    if ($conn) {
        error_log('GabayMed DB connection failed: ' . $conn->connect_error);
    }
    http_response_code(503);
    exit('GabayMed is temporarily unavailable. Please try again in a few minutes.');
}

// Pin MySQL's session clock to Manila (UTC+8, no DST) so NOW()/CURDATE() -
// used by check-in, the no-show sweep, lab timestamps - agree with PHP's
// date_default_timezone_set() above no matter what timezone the database
// server itself runs in. A no-op on a Manila-configured XAMPP host.
$conn->query("SET time_zone = '+08:00'");

// Force UTF-8 so names with special characters (ñ, etc.) save correctly
$conn->set_charset("utf8mb4");
