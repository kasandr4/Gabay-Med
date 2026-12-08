<?php
// doctor/anesthesia-actions.php
// JSON endpoint for the anesthesiologist's side of the surgery workflow
// (2026-12-08, includes/surgery.php). The ANES portal may reach this
// endpoint (includes/doctor_portal.php, ANES_ALLOWED_PAGES) but not
// surgery-actions.php.
//
//   handover   the ASSIGNED anesthesiologist hands the surgery to another
//              anesthesiologist on duty that date, with a reason. The new
//              one has to evaluate again. Notifies both anesthesiologists
//              and the surgeon.
//
// The evaluation itself is saved by doctor/anesthesia-evaluation.php (a
// normal form post) through record_anesthesia_evaluation(). CSRF-checked;
// anyone but the assigned anesthesiologist is refused.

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
$surgeryId = (int) ($_POST['surgery_id'] ?? 0);
$surgery = $surgeryId > 0 ? get_surgery($conn, $surgeryId) : null;
if (!$surgery || (int) ($surgery['anesthesiologist_id'] ?? 0) !== $userId) {
    respond(['success' => false, 'error' => 'That surgery could not be found.'], 404);
}

switch ($_POST['action'] ?? '') {
    case 'handover':
        $toId = (int) ($_POST['to_doctor_id'] ?? 0);
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $res = handover_anesthesia($conn, $surgeryId, $userId, $toId, $reason);
        if (!$res['ok']) {
            respond(['success' => false, 'error' => $res['error']], 422);
        }
        $slot = format_surgery_slot($surgery['scheduled_start'], (int) $surgery['duration_minutes']);
        $from = 'Dr. ' . trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
        surgery_notify($conn, $toId, "Anesthesia hand-over: {$from} handed you {$surgery['procedure_name']} for {$surgery['patient_name']} ({$slot}). Reason: {$reason}. Please evaluate.", 'anesthesia-evaluation.php?surgery_id=' . $surgeryId);
        surgery_notify($conn, $userId, "You handed {$surgery['procedure_name']} for {$surgery['patient_name']} ({$slot}) to {$res['to']['name']}.", 'my-surgeries.php');
        surgery_notify($conn, (int) $surgery['surgeon_id'], "Anesthesiologist changed for {$surgery['procedure_name']} ({$surgery['patient_name']}, {$slot}): {$from} handed over to {$res['to']['name']}. Reason: {$reason}", 'surgery-schedule.php');
        respond(['success' => true, 'message' => 'Handed over to ' . $res['to']['name'] . '.']);

    default:
        respond(['success' => false, 'error' => 'Unknown action.'], 400);
}
