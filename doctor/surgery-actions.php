<?php
// doctor/surgery-actions.php
// JSON endpoint for a scheduled surgery's two status changes, used by
// both the surgeon's Surgery Schedule page and the attending doctor's
// confinement record:
//   complete_surgery - surgeon only, from the scheduled start time on
//   cancel_surgery   - surgeon, booking doctor or current attending
//                      doctor; a reason is required
// Who-may-do-what lives in includes/surgery.php. Same *-actions.php
// pattern as laboratory/queue-actions.php: CSRF-checked, JSON auth
// failures (is_json_action_endpoint()), status guarded in the UPDATE so
// two clicks can't both succeed.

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
if ($expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    respond(['success' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
}

$userId = (int) $_SESSION['user_id'];
$surgeryId = (int) ($_POST['surgery_id'] ?? 0);
$action = $_POST['action'] ?? '';

$surgery = $surgeryId > 0 ? get_surgery($conn, $surgeryId) : null;
if (!$surgery) {
    respond(['success' => false, 'error' => 'That surgery could not be found.'], 404);
}
// Anyone not involved gets the same answer as a surgery that doesn't exist.
if (!surgery_can_cancel($surgery, $userId)) {
    respond(['success' => false, 'error' => 'That surgery could not be found.'], 404);
}

$slot = format_surgery_slot($surgery['scheduled_start'], (int) $surgery['duration_minutes']);
$confinementLink = 'confinement-record.php?confinement_id=' . (int) $surgery['confinement_id'];

/** Notify each involved doctor once, never the person who acted. */
$notifyDoctors = function (string $message) use ($conn, $surgery, $userId, $confinementLink): void {
    $targets = [
        (int) $surgery['surgeon_id'] => 'surgery-schedule.php',
        (int) $surgery['attending_doctor_id'] => $confinementLink,
    ];
    // The booking doctor, if no longer the attending one, still hears -
    // pointed at the surgery page they can't open is worse than none, so
    // no link.
    if (!isset($targets[(int) $surgery['requested_by']])) {
        $targets[(int) $surgery['requested_by']] = null;
    }
    foreach ($targets as $doctorId => $link) {
        if ($doctorId !== $userId) {
            create_notification($conn, $doctorId, $message, $link);
        }
    }
};

switch ($action) {
    case 'complete_surgery':
        $result = complete_surgery($conn, $surgery, $userId);
        if (!$result['ok']) {
            respond(['success' => false, 'error' => $result['error']], 409);
        }
        $notifyDoctors("Surgery completed: {$surgery['procedure_name']} for {$surgery['patient_name']} ({$slot}), by {$surgery['surgeon_name']}.");
        respond(['success' => true]);

    case 'cancel_surgery':
        $reason = (string) ($_POST['reason'] ?? '');
        $result = cancel_surgery($conn, $surgery, $userId, $reason);
        if (!$result['ok']) {
            respond(['success' => false, 'error' => $result['error']], 422);
        }
        $actor = 'Dr. ' . trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
        $reason = trim($reason);
        $notifyDoctors("Surgery cancelled: {$surgery['procedure_name']} for {$surgery['patient_name']} ({$slot}) by {$actor}. Reason: {$reason}");
        create_notification(
            $conn,
            (int) $surgery['patient_id'],
            "Your surgery ({$surgery['procedure_name']}) scheduled for {$slot} has been cancelled. Your doctor will discuss the next steps with you.",
            'confinement-dashboard.php'
        );
        respond(['success' => true]);

    default:
        respond(['success' => false, 'error' => 'Unknown action.'], 400);
}
