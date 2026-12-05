<?php
// doctor/patient-id-file.php
// Shows a patient's sign-up valid ID (front or back) to a DOCTOR inside the
// patient record pop-up (2026-10-30). Twin of staff/id-file.php.
// uploads/valid_ids/ is blocked from the web (.htaccess), so this is the only
// way a doctor can see the files. The file name is never taken from the
// request: the patient id picks the latest APPROVED sign-up request linked to
// that account, and the path comes from the database. The front desk deletes
// the files REG_KEEP_ID_DAYS after the decision (Data Privacy Act), after
// which this returns 404 - the pop-up says so instead of showing a broken image.
//
//   GET patient-id-file.php?patient_id=<user id>&side=front|back

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/registration.php';

$patientId = filter_var($_GET['patient_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$side = ($_GET['side'] ?? 'front') === 'back' ? 'back' : 'front';

$r = null;
if ($patientId) {
    $stmt = $conn->prepare(
        "SELECT request_no, id_front_path, id_back_path, id_front_mime, id_back_mime
         FROM registration_requests
         WHERE user_id = ? AND status = 'approved' AND id_files_deleted_at IS NULL
         ORDER BY request_id DESC LIMIT 1"
    );
    $stmt->bind_param('i', $patientId);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

$name = $r ? $r['id_' . $side . '_path'] : null;
$mime = $r ? $r['id_' . $side . '_mime'] : null;
$path = $name ? REG_ID_DIR . '/' . basename($name) : null;
if (!$r || !$path || !is_file($path) || !in_array($mime, ['image/jpeg', 'image/png', 'application/pdf'], true)) {
    http_response_code(404);
    exit('ID file not found.');
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="' . ($r['request_no'] ?: 'signup') . '-' . $side . '.' . pathinfo($path, PATHINFO_EXTENSION) . '"');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
readfile($path);
