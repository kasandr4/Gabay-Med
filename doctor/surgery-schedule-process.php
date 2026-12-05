<?php
// doctor/surgery-schedule-process.php
// Handles the "Schedule Surgery" form on confinement-record.php: the
// attending doctor books the patient's surgery directly with a surgeon.
// All validation (surgeon hours, overlaps, ownership, race safety) lives
// in book_surgery() - includes/surgery.php. Same redirect-with-flash
// pattern as the other confinement-*-process.php files.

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

$result = book_surgery(
    $conn,
    $doctorId,
    $confinementId,
    (int) ($_POST['surgeon_id'] ?? 0),
    (string) ($_POST['procedure_name'] ?? ''),
    trim((string) ($_POST['surgery_date'] ?? '')),
    trim((string) ($_POST['surgery_time'] ?? '')),
    (int) ($_POST['duration_minutes'] ?? 0),
    (string) ($_POST['notes'] ?? '')
);

if (isset($result['error'])) {
    backToRecord($confinementId, "error", $result['error']);
}

$surgery = get_surgery($conn, $result['surgery_id']);
$slot = format_surgery_slot($surgery['scheduled_start'], (int) $surgery['duration_minutes']);

// The surgeon hears about it unless they booked it themselves (a surgeon
// can also be a patient's attending doctor).
if ((int) $surgery['surgeon_id'] !== $doctorId) {
    create_notification(
        $conn,
        (int) $surgery['surgeon_id'],
        "New surgery scheduled: {$surgery['procedure_name']} for {$surgery['patient_name']} on {$slot}, booked by {$surgery['requested_by_name']}.",
        'surgery-schedule.php'
    );
}
create_notification(
    $conn,
    (int) $surgery['patient_id'],
    "Your surgery ({$surgery['procedure_name']}) with {$surgery['surgeon_name']} is scheduled for {$slot}.",
    'confinement-dashboard.php'
);

backToRecord($confinementId, "success", "Surgery scheduled with {$surgery['surgeon_name']} for {$slot}.");
