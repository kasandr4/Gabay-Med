<?php
// doctor/surgery-actions.php
// JSON endpoint for the surgery workflow (2026-12-08, includes/surgery.php)
// used by the attending doctor's confinement record and the surgeon's
// Surgery Schedule (assets/js/surgery.js):
//
//   surgeon_options          attending doctor of the confinement: surgeons on
//                            duty on a date (or within the next 7 days)
//   preview_accept           assigned surgeon: checks the accept form and says
//                            who the anesthesia request will go to, BEFORE saving
//   accept_surgery           assigned surgeon: requested -> scheduled, auto-assigns
//                            the anesthesiologist on duty
//   decline_surgery          assigned surgeon: requested -> declined (reason)
//   assign_anesthesiologist  assigned surgeon: retry the automatic assignment
//                            when none was on duty
//   complete_surgery         assigned surgeon, only once cleared
//   cancel_surgery           attending/requesting doctor at any open stage;
//                            the surgeon once scheduled (reason required)
//
// The anesthesiologist's actions are in anesthesia-actions.php (the ANES
// portal may only reach that endpoint - includes/doctor_portal.php).
// CSRF-checked; every rule is enforced in includes/surgery.php; anyone not
// involved gets the same answer as a surgery that doesn't exist.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/notifications.php';
require_once '../includes/surgery.php';

header('Content-Type: application/json');

function respond($data, $status = 200)
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'error' => 'Invalid request method.'], 405);
}

$submittedToken = $_POST['csrf_token'] ?? '';
$expectedToken = $_SESSION['csrf_token'] ?? '';
if ($expectedToken === '' || !hash_equals($expectedToken, (string) $submittedToken)) {
    respond(['success' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
}

$userId = (int) $_SESSION['user_id'];
$action = (string) ($_POST['action'] ?? '');
$actor = 'Dr. ' . trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));

/* ---- surgeon options for the request form (no surgery yet) ---- */
if ($action === 'surgeon_options') {
    $confinementId = (int) ($_POST['confinement_id'] ?? 0);
    $stmt = $conn->prepare("SELECT 1 FROM confinements WHERE confinement_id = ? AND attending_doctor_id = ? AND discharge_date IS NULL");
    $stmt->bind_param('ii', $confinementId, $userId);
    $stmt->execute();
    $mine = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    if (!$mine) {
        respond(['success' => false, 'error' => 'Only the attending doctor of an active confinement can request surgery.'], 403);
    }
    $date = (string) ($_POST['date'] ?? '');
    if (!surgery_valid_date($date) || $date < date('Y-m-d')) {
        respond(['success' => false, 'error' => 'Please choose a suggested date from today on.'], 422);
    }
    $o = surgeon_options_for_date($conn, $date);
    $fmt = fn(array $list) => array_map(fn($s) => [
        'id' => $s['user_id'],
        'name' => $s['name'],
        'dates' => array_map('surgery_short_date', $s['dates'] ?? []),
    ], $list);
    respond(['success' => true, 'date_label' => surgery_short_date($date), 'on_duty' => $fmt($o['on_duty']), 'nearby' => $fmt($o['nearby'])]);
}

$surgeryId = (int) ($_POST['surgery_id'] ?? 0);
$surgery = $surgeryId > 0 ? get_surgery($conn, $surgeryId) : null;
if (!$surgery || !surgery_is_involved($surgery, $userId)) {
    respond(['success' => false, 'error' => 'That surgery could not be found.'], 404);
}

$confinementLink = 'confinement-record.php?confinement_id=' . (int) $surgery['confinement_id'];

/**
 * Notify each involved doctor once, never the person who acted.
 * $who: any of surgeon, attending, requester, anes.
 */
$notifyDoctors = function (array $s, string $message, array $who, string $type = 'info') use ($conn, $userId, $confinementLink): void {
    $targets = [];
    if (in_array('surgeon', $who, true)) {
        $targets[(int) $s['surgeon_id']] ??= 'surgery-schedule.php';
    }
    if (in_array('attending', $who, true)) {
        $targets[(int) $s['attending_doctor_id']] ??= $confinementLink;
    }
    if (in_array('requester', $who, true)) {
        // No longer the attending doctor: hears about it, no link to a page they can't open.
        $targets[(int) $s['requested_by']] ??= null;
    }
    if (in_array('anes', $who, true) && !empty($s['anesthesiologist_id'])) {
        $targets[(int) $s['anesthesiologist_id']] ??= 'my-surgeries.php';
    }
    foreach ($targets as $doctorId => $link) {
        if ($doctorId !== $userId) {
            surgery_notify($conn, $doctorId, $message, $link, $type);
        }
    }
};

$isSurgeon = (int) $surgery['surgeon_id'] === $userId;
$acceptInput = fn() => [
    trim((string) ($_POST['procedure_name'] ?? '')),
    trim((string) ($_POST['surgery_date'] ?? '')),
    trim((string) ($_POST['surgery_time'] ?? '')),
    (int) ($_POST['duration_minutes'] ?? 0),
];

switch ($action) {
    case 'preview_accept':
        if (!$isSurgeon || $surgery['status'] !== 'requested') {
            respond(['success' => false, 'error' => 'This request can\'t be accepted.'], 409);
        }
        [$proc, $date, $time, $dur] = $acceptInput();
        $chk = check_surgery_accept($conn, $surgery, $date, $time, $dur, $proc === '' ? 'x' : $proc);
        if (!$chk['ok']) {
            respond(['success' => true, 'ok' => false, 'error' => $chk['error']]);
        }
        $msg = $chk['anes']
            ? 'Anesthesia request will go to ' . $chk['anes']['name'] . ' (on duty ' . date('M j', strtotime($date)) . ')'
              . ($chk['anes']['also'] ? '; ' . implode(', ', $chk['anes']['also']) . ' also on duty, with more surgeries that day' : '')
              . '. You don\'t pick the anesthesiologist.'
            : '';
        respond(['success' => true, 'ok' => true, 'anes' => $msg, 'warnings' => $chk['warnings']]);

    case 'accept_surgery':
        if (!$isSurgeon) {
            respond(['success' => false, 'error' => 'That surgery could not be found.'], 404);
        }
        [$proc, $date, $time, $dur] = $acceptInput();
        $res = accept_surgery($conn, $surgeryId, $userId, $proc, $date, $time, $dur);
        if (!$res['ok']) {
            respond(['success' => false, 'error' => $res['error']], 422);
        }
        $s = get_surgery($conn, $surgeryId);
        $slot = format_surgery_slot($s['scheduled_start'], (int) $s['duration_minutes']);
        $anesText = $res['anes'] ? $res['anes']['name'] : 'none on duty that date (admin alerted)';
        $notifyDoctors($s, "Surgery scheduled: {$s['procedure_name']} for {$s['patient_name']} on {$slot} by {$s['surgeon_name']}. Anesthesiologist: {$anesText}.", ['attending', 'requester']);
        if ($res['anes']) {
            surgery_notify($conn, (int) $s['anesthesiologist_id'], "Anesthesia request: {$s['procedure_name']} for {$s['patient_name']} on {$slot} ({$s['surgeon_name']}). Please do the pre-anesthesia evaluation.", 'anesthesia-evaluation.php?surgery_id=' . $surgeryId);
        } else {
            $day = date('M j, Y', strtotime($s['scheduled_start']));
            foreach (all_admin_ids($conn) as $adminId) {
                surgery_notify($conn, $adminId, "Surgery on {$day} has no anesthesiologist on duty: {$s['procedure_name']} for {$s['patient_name']} ({$s['surgeon_name']}). Please update the duty calendar.", 'doctor-schedule.php?tab=calendar&month=' . substr($s['scheduled_start'], 0, 7), 'warning');
            }
        }
        surgery_notify($conn, (int) $s['patient_id'], "Your surgery ({$s['procedure_name']}) with {$s['surgeon_name']} is scheduled for {$slot}.", 'confinement-dashboard.php');
        respond(['success' => true, 'warnings' => $res['warnings'], 'message' => 'Surgery scheduled for ' . $slot . '. Anesthesiologist: ' . $anesText . '.']);

    case 'decline_surgery':
        if (!$isSurgeon) {
            respond(['success' => false, 'error' => 'That surgery could not be found.'], 404);
        }
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $res = decline_surgery($conn, $surgery, $userId, $reason);
        if (!$res['ok']) {
            respond(['success' => false, 'error' => $res['error']], 422);
        }
        $notifyDoctors($surgery, "Surgery request declined by {$surgery['surgeon_name']}: {$surgery['reason_diagnosis']} for {$surgery['patient_name']}. Reason: {$reason}", ['attending', 'requester'], 'warning');
        respond(['success' => true]);

    case 'assign_anesthesiologist':
        $res = retry_anesthesiologist_assignment($conn, $surgery, $userId);
        if (!$res['ok']) {
            respond(['success' => false, 'error' => $res['error']], 422);
        }
        $s = get_surgery($conn, $surgeryId);
        $slot = format_surgery_slot($s['scheduled_start'], (int) $s['duration_minutes']);
        surgery_notify($conn, $res['anes']['user_id'], "Anesthesia request: {$s['procedure_name']} for {$s['patient_name']} on {$slot} ({$s['surgeon_name']}). Please do the pre-anesthesia evaluation.", 'anesthesia-evaluation.php?surgery_id=' . $surgeryId);
        $notifyDoctors($s, "Anesthesiologist assigned: {$res['anes']['name']} for {$s['procedure_name']} ({$s['patient_name']}, {$slot}).", ['attending']);
        respond(['success' => true, 'message' => 'Assigned to ' . $res['anes']['name'] . '.']);

    case 'complete_surgery':
        $res = complete_surgery($conn, $surgery, $userId);
        if (!$res['ok']) {
            respond(['success' => false, 'error' => $res['error']], 409);
        }
        $slot = format_surgery_slot($surgery['scheduled_start'], (int) $surgery['duration_minutes']);
        $notifyDoctors($surgery, "Surgery completed: {$surgery['procedure_name']} for {$surgery['patient_name']} ({$slot}), by {$surgery['surgeon_name']}. The patient is back in the attending doctor's care.", ['attending', 'requester', 'anes']);
        respond(['success' => true]);

    case 'cancel_surgery':
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $wasScheduled = $surgery['status'] !== 'requested';
        $res = cancel_surgery($conn, $surgery, $userId, $reason);
        if (!$res['ok']) {
            respond(['success' => false, 'error' => $res['error']], 422);
        }
        $slot = format_surgery_slot($surgery['scheduled_start'], (int) $surgery['duration_minutes']);
        $notifyDoctors($surgery, 'Surgery cancelled: ' . surgery_ref($surgery) . ($slot ? " ({$slot})" : '') . " by {$actor}. Reason: {$reason}", ['surgeon', 'attending', 'requester', 'anes'], 'warning');
        if ($wasScheduled) {
            // The patient was told it was scheduled; a withdrawn request they never heard of stays quiet.
            surgery_notify($conn, (int) $surgery['patient_id'], "Your surgery ({$surgery['procedure_name']}) scheduled for {$slot} has been cancelled. Your doctor will discuss the next steps with you.", 'confinement-dashboard.php');
        }
        respond(['success' => true]);

    default:
        respond(['success' => false, 'error' => 'Unknown action.'], 400);
}
