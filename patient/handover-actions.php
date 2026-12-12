<?php
// patient/handover-actions.php
// The patient's answer to "Your appointment changed" (doctor emergency
// hand-over, 2026-12-12, includes/doctor_emergency.php):
//   action=keep        -> "Keep with Dr. B" (nothing moves; recorded)
//   action=reschedule  -> "Reschedule with Dr. A" at slot=<Y-m-d H:i:s>, one of
//                         Dr. A's open times on their next duty dates
// POST only, CSRF-checked. The hand-over must belong to the account holder or
// one of the children in their My Family (family_people()); anything else is
// refused the same way as an answered one. Back to the dashboard with a flash.

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/family.php';
require_once '../includes/doctor_emergency.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: dashboard.php');
    exit;
}
require_csrf('dashboard.php', 'handover_flash');

$userId = (int) $_SESSION['user_id'];
$patientIds = array_map('intval', array_keys(family_people($conn, $userId)));
$handoverId = ctype_digit((string) ($_POST['handover_id'] ?? '')) ? (int) $_POST['handover_id'] : 0;
$action = (string) ($_POST['action'] ?? '');

$error = null;
$message = '';
if ($handoverId <= 0) {
    $error = 'This change was already answered or is no longer open.';
} elseif ($action === 'keep') {
    $error = de_patient_keep($conn, $userId, $patientIds, $handoverId);
    $message = 'Thank you. The appointment stays as it is now.';
} elseif ($action === 'reschedule') {
    $slot = (string) ($_POST['slot'] ?? '');
    if ($slot === '') {
        $error = 'Please choose a time first.';
    } else {
        $error = de_patient_reschedule($conn, $userId, $patientIds, $handoverId, $slot);
        $message = 'Done. The appointment is now on ' . date('l, M j \a\t g:i A', strtotime($slot)) . ' with the same doctor as before.';
    }
} else {
    $error = 'Please choose one of the options.';
}

$_SESSION['handover_flash'] = $error !== null
    ? ['type' => 'error', 'message' => $error]
    : ['type' => 'success', 'message' => $message];
header('Location: dashboard.php#changed');
exit;
