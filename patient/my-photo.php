<?php
// patient/my-photo.php
// Sends the signed-in patient their OWN profile photo (2026-12-05,
// sql/profile_photos_2026-12-05.sql) - never anyone else's: the account comes
// from the session, not the request.
//
//   GET my-photo.php            current photo
//   GET my-photo.php?pending=1  the new photo waiting for front desk review

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_once '../includes/profile_photos.php';

$me = (int) $_SESSION['user_id'];
if (!empty($_GET['pending'])) {
    $req = pp_pending_request($conn, $me);
    pp_serve($req['photo_path'] ?? null, 'my-photo-pending');
}
$p = pp_patient($conn, $me);
pp_serve($p['profile_photo_path'] ?? null, 'my-photo');
