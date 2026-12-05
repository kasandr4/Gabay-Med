<?php
// staff/id-file.php
// Shows one uploaded valid ID (front or back) to the FRONT DESK only
// (2026-10-14, 058_signup_verification.sql). uploads/valid_ids/ is blocked
// from the web (.htaccess), so this is the only way to see the files.
// Never cached; the file name is never taken from the request.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('front_desk');
require_once '../config/db.php';
require_once '../includes/registration.php';

$r = reg_load($conn, (int) ($_GET['id'] ?? 0));
$side = ($_GET['side'] ?? 'front') === 'back' ? 'back' : 'front';
$name = $r ? $r['id_' . $side . '_path'] : null;
$mime = $r ? $r['id_' . $side . '_mime'] : null;
$path = $name ? REG_ID_DIR . '/' . basename($name) : null;
if (!$r || $r['status'] === 'email_pending' || !$path || !is_file($path) || !in_array($mime, ['image/jpeg', 'image/png', 'application/pdf'], true)) {
    http_response_code(404);
    exit('ID file not found.');
}
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="' . ($r['request_no'] ?: 'signup') . '-' . $side . '.' . pathinfo($path, PATHINFO_EXTENSION) . '"');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
readfile($path);
