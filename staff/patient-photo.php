<?php
// staff/patient-photo.php
// Sends a patient's profile photo to the FRONT DESK (2026-12-05,
// sql/profile_photos_2026-12-05.sql). uploads/profile_photos/ is blocked from
// the web (.htaccess), so this is the only way to see the files. Twin of
// staff/id-file.php. The file name always comes from the database.
//
//   GET patient-photo.php?patient_id=<user id>   current photo (walk-in desk,
//                                                Photo changes tab)
//   GET patient-photo.php?request_id=<id>        the new photo of a PENDING
//                                                change request

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('front_desk');
require_once '../config/db.php';
require_once '../includes/profile_photos.php';

$requestId = filter_var($_GET['request_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($requestId) {
    $req = pp_load_request($conn, $requestId);
    pp_serve($req && $req['status'] === 'pending' ? $req['photo_path'] : null, 'photo-request-' . $requestId);
}
$patientId = filter_var($_GET['patient_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$p = $patientId ? pp_patient($conn, $patientId) : null;
pp_serve($p['profile_photo_path'] ?? null, 'patient-' . (int) $patientId);
