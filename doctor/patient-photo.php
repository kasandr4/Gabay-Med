<?php
// doctor/patient-photo.php
// Sends a patient's profile photo to the DOCTOR for the
// patient View panel and its "Patient photo & ID" pop-up (2026-12-05,
// sql/profile_photos_2026-12-05.sql). uploads/profile_photos/ is blocked from
// the web (.htaccess), so this is the only way to see the files. Twin of
// doctor/patient-id-file.php: the patient id picks the account, the file name
// comes from the database, never from the request. The photo is kept with
// the account - unlike the ID scans, it is not deleted after 30 days.
//
//   GET patient-photo.php?patient_id=<user id>

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/profile_photos.php';

$patientId = filter_var($_GET['patient_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$p = $patientId ? pp_patient($conn, $patientId) : null;
pp_serve($p['profile_photo_path'] ?? null, 'patient-' . (int) $patientId);
