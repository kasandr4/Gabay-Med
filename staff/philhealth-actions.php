<?php
// staff/philhealth-actions.php
// Check-in (Patient Admission) - "Mark PhilHealth verified" (2026-12-08,
// includes/philhealth.php). For numbers that were on file before PhilHealth
// verification existed ("not verified"), or still waiting: the front desk
// looks at the patient's card or MDR on their visit and either ticks "the
// number matches" or types the number from the document ("Correct number" -
// saved and logged with the old and new last 4 digits only).
// Goes back to the same patient on staff/check-in.php.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('front_desk');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/philhealth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: check-in.php');
    exit;
}
require_csrf('check-in.php', 'checkin_flash');

$staffId = (int) $_SESSION['user_id'];
$ref = trim((string) ($_POST['back'] ?? ''));
// Back to the same patient: the appointment reference (4- or 32-character signature).
$to = 'check-in.php' . (preg_match('/^GM-\d{4}-\d{6}-([A-Z0-9]{4}|[A-Z0-9]{32})$/i', $ref) ? '?q=' . rawurlencode($ref) : '');

if (($_POST['action'] ?? '') !== 'mark_verified') {
    header('Location: ' . $to);
    exit;
}
$fixed = trim((string) ($_POST['philhealth_id'] ?? ''));
if ($fixed === '' && ($_POST['chk_ph'] ?? '') !== '1') {
    $_SESSION['checkin_flash'] = ['type' => 'error', 'message' => 'Tick "the number matches", or type the number from the card or MDR.'];
    header('Location: ' . $to);
    exit;
}
$res = ph_mark_verified($conn, (int) ($_POST['patient_id'] ?? 0), $staffId, $fixed, 'Check-in');
if ($res['ok']) {
    $who = trim($res['patient']['first_name'] . ' ' . $res['patient']['last_name']);
    $_SESSION['checkin_flash'] = ['type' => 'success', 'message' => "{$who}'s PhilHealth number is verified" . ($res['corrected'] ? ' (corrected from the document and logged)' : '') . '.'];
} else {
    $_SESSION['checkin_flash'] = ['type' => 'error', 'message' => $res['error']];
}
header('Location: ' . $to);
exit;
