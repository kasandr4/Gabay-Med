<?php
// doctor/surgery-request-process.php
// Handles the "Request Surgery" form on confinement-record.php (2026-12-08,
// includes/surgery.php): the attending doctor of an ACTIVE confinement sends
// a surgery request to a surgeon on duty on the suggested date (or one on
// duty within the next 7 days). Creates status = requested and notifies the
// surgeon. This is the ONLY way a surgery is created - surgeons can't create
// one, patients can't book one. All checks live in request_surgery().
// Same redirect-with-flash pattern as the other confinement-*-process.php
// files.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/notifications.php';
require_once '../includes/surgery.php';

function backToRecord($confinementId, $type, $message)
{
    $_SESSION['confinement_record_flash'] = ["type" => $type, "message" => $message];
    header("Location: confinement-record.php?confinement_id=" . (int) $confinementId);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: confined-patients.php");
    exit;
}

require_csrf('confined-patients.php', 'confinement_record_flash');

$doctorId = (int) $_SESSION['user_id'];
$confinementId = isset($_POST['confinement_id']) ? (int) $_POST['confinement_id'] : 0;
if ($confinementId <= 0) {
    header("Location: confined-patients.php");
    exit;
}

$result = request_surgery(
    $conn,
    $doctorId,
    $confinementId,
    (int) ($_POST['surgeon_id'] ?? 0),
    (string) ($_POST['reason_diagnosis'] ?? ''),
    (string) ($_POST['urgency'] ?? ''),
    trim((string) ($_POST['suggested_date'] ?? '')),
    (string) ($_POST['notes'] ?? '')
);

if (isset($result['error'])) {
    backToRecord($confinementId, "error", $result['error']);
}

$s = get_surgery($conn, $result['surgery_id']);
$urgency = SURGERY_URGENCY_LABELS[$s['urgency']];
if ((int) $s['surgeon_id'] !== $doctorId) {
    surgery_notify(
        $conn,
        (int) $s['surgeon_id'],
        "New surgery request from {$s['requested_by_name']}: {$s['reason_diagnosis']} for {$s['patient_name']} ({$urgency}), suggested " . date('M j, Y', strtotime($s['suggested_date'])) . '.',
        'surgery-schedule.php?tab=requests',
        $s['urgency'] === 'elective' ? 'info' : 'warning'
    );
}

backToRecord($confinementId, "success", "Surgery request sent to {$s['surgeon_name']}. You'll see the status under Surgeries on this page.");
