<?php
// staff/id-file.php
// Shows one uploaded valid ID (front or back) to the FRONT DESK only
// (2026-10-14, 058_signup_verification.sql). uploads/valid_ids/ is blocked
// from the web (.htaccess), so this is the only way to see the files.
// Never cached; the file name is never taken from the request.
//
// side=selfie (2026-12-05, sql/profile_photos_2026-12-05.sql): the sign-up
// selfie, shown beside the ID so the front desk can compare the faces. It
// lives in uploads/profile_photos/ (also blocked from the web).
//
// PhilHealth (2026-12-08, includes/philhealth.php):
//   ?id=<request>&side=ph_front|ph_back   the sign-up's PhilHealth card
//                                          (front / back) or MDR (ph_front)
//   ?user_id=<patient>&side=ph_front|ph_back
//                                          a PhilHealth change sent from My
//                                          Profile (users.philhealth_*_path)

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('front_desk');
require_once '../config/db.php';
require_once '../includes/registration.php';

$side = (string) ($_GET['side'] ?? 'front');

function idf_send(?string $name, ?string $mime, string $download): void
{
    $path = $name ? REG_ID_DIR . '/' . basename($name) : null;
    if (!$path || !is_file($path) || !in_array($mime, ['image/jpeg', 'image/png', 'application/pdf'], true)) {
        http_response_code(404);
        exit('File not found.');
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: inline; filename="' . $download . '.' . pathinfo($path, PATHINFO_EXTENSION) . '"');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

// A PhilHealth change from My Profile (patient account).
if (isset($_GET['user_id'])) {
    $col = $side === 'ph_back' ? 'back' : 'front';
    $stmt = $conn->prepare("SELECT philhealth_{$col}_path AS p, philhealth_{$col}_mime AS m FROM users WHERE user_id = ? AND role = 'patient'");
    $uid = (int) $_GET['user_id'];
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $u = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    idf_send($u['p'] ?? null, $u['m'] ?? null, 'patient-' . $uid . '-philhealth-' . $col);
}

$r = reg_load($conn, (int) ($_GET['id'] ?? 0));
if (!$r || $r['status'] === 'email_pending') {
    http_response_code(404);
    exit('File not found.');
}
$base = $r['request_no'] ?: 'signup';

if ($side === 'selfie') {
    pp_serve($r['selfie_path'], $base . '-selfie');
}
if ($side === 'ph_front' || $side === 'ph_back') {
    $col = $side === 'ph_back' ? 'back' : 'front';
    idf_send($r['philhealth_' . $col . '_path'], $r['philhealth_' . $col . '_mime'], $base . '-philhealth-' . $col);
}
$side = $side === 'back' ? 'back' : 'front';
idf_send($r['id_' . $side . '_path'], $r['id_' . $side . '_mime'], $base . '-' . $side);
