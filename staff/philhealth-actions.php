<?php
// staff/philhealth-actions.php
// Check-in (Patient Admission) - "Mark PhilHealth verified" (2026-12-08,
// includes/philhealth.php). For numbers that were on file before PhilHealth
// verification existed ("not verified"), or still waiting: the front desk
// looks at the patient's card or MDR on their visit and either ticks "the
// number matches" or types the number from the document ("Correct number" -
// saved and logged with the old and new last 4 digits only).
// Goes back to the same patient on staff/check-in.php.
//
// action=set_membership (2026-12-20): a patient with no number on file -
// the front desk saves (or changes) their PhilHealth answer: "Member, no
// number on hand" or "Not a PhilHealth member yet". Typing a number above
// (mark_verified) makes it "Has a PhilHealth number" by itself.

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

$action = (string) ($_POST['action'] ?? '');
if ($action === 'set_membership') {
    $answer = ph_membership_posted($_POST['ph_membership'] ?? '');
    $patientId = (int) ($_POST['patient_id'] ?? 0);
    if (!in_array($answer, ['member_no_pin', 'not_member'], true)) {
        $_SESSION['checkin_flash'] = ['type' => 'error', 'message' => PH_MEMBERSHIP_ERROR];
    } else {
        $st = $conn->prepare("SELECT first_name, last_name FROM users WHERE user_id = ? AND role = 'patient' AND archived_at IS NULL");
        $st->bind_param('i', $patientId);
        $st->execute();
        $p = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$p) {
            $_SESSION['checkin_flash'] = ['type' => 'error', 'message' => 'Patient not found.'];
        } else {
            ph_set_membership($conn, $patientId, $answer);
            $who = trim($p['first_name'] . ' ' . $p['last_name']);
            write_audit_log($conn, $staffId, 'staff', 'philhealth_answer_saved', 'accounts', "Check-in: PhilHealth answer of {$who} saved - " . PH_MEMBERSHIP_LABELS[$answer] . '.', $patientId);
            $_SESSION['checkin_flash'] = ['type' => 'success', 'message' => "{$who}'s PhilHealth answer is saved: " . PH_MEMBERSHIP_LABELS[$answer] . '.'];
        }
    }
    header('Location: ' . $to);
    exit;
}
if ($action !== 'mark_verified') {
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
