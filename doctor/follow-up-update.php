<?php
// doctor/follow-up-update.php
// "Cancel" (and, for older follow-ups only, "Mark Completed") from the
// follow-up list on follow-up.php.
//
// 2026-10-15 (061_follow_up_appointments.sql): a follow-up booked as an
// appointment follows that appointment - it turns Completed when the
// consultation is done and Missed on a no-show (includes/follow_ups.php
// fu_sync()), so "Mark Completed" is refused for those. Cancelling one also
// cancels its appointment (the time is freed) and tells the patient.
// "missed" is never set by hand.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/notifications.php';

function backToFollowUps($type, $message)
{
    $_SESSION['followup_flash'] = ["type" => $type, "message" => $message];
    header("Location: follow-up.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: follow-up.php");
    exit;
}
require_csrf('follow-up.php', 'followup_flash');

$doctorId = (int) $_SESSION['user_id'];
$followUpId = (int) ($_POST['follow_up_id'] ?? 0);
$action = $_POST['action'] ?? '';
if ($followUpId <= 0 || !in_array($action, ['complete', 'cancel'], true)) {
    backToFollowUps("error", "That follow-up action could not be completed. Please try again.");
}

// Only this doctor's own, still scheduled follow-ups.
$st = $conn->prepare("SELECT f.follow_up_id, f.patient_id, f.appointment_id, f.followup_date, a.slot_start, a.status AS appt_status
                      FROM follow_ups f LEFT JOIN appointments a ON a.appointment_id = f.appointment_id
                      WHERE f.follow_up_id = ? AND f.doctor_id = ? AND f.status = 'scheduled'");
$st->bind_param('ii', $followUpId, $doctorId);
$st->execute();
$f = $st->get_result()->fetch_assoc();
$st->close();
if (!$f) {
    backToFollowUps("error", "That follow-up could not be updated. It may have already been resolved.");
}

if ($action === 'complete') {
    if ($f['appointment_id']) {
        backToFollowUps("error", "This follow-up is an appointment in your schedule — it is marked Completed by itself when you finish that consultation.");
    }
    $up = $conn->prepare("UPDATE follow_ups SET status = 'completed' WHERE follow_up_id = ? AND status = 'scheduled'");
    $up->bind_param('i', $followUpId);
    $up->execute();
    $up->close();
    backToFollowUps("success", "Follow-up marked as completed.");
}

// Cancel: the follow-up and its appointment together.
$conn->begin_transaction();
$up = $conn->prepare("UPDATE follow_ups SET status = 'cancelled' WHERE follow_up_id = ? AND status = 'scheduled'");
$up->bind_param('i', $followUpId);
$up->execute();
$up->close();
if ($f['appointment_id'] && in_array($f['appt_status'], ['pending', 'confirmed'], true)) {
    $why = 'Follow-up cancelled by the doctor.';
    $up = $conn->prepare("UPDATE appointments SET status = 'cancelled', cancellation_reason = ? WHERE appointment_id = ? AND status IN ('pending', 'confirmed')");
    $up->bind_param('si', $why, $f['appointment_id']);
    $up->execute();
    $up->close();
}
$conn->commit();

$when = $f['slot_start'] ? date('M j, Y \a\t g:i A', strtotime($f['slot_start'])) : date('M j, Y', strtotime($f['followup_date']));
create_notification($conn, (int) $f['patient_id'], "Your follow-up visit on {$when} was cancelled by the doctor.", 'dashboard.php', 'warning');

backToFollowUps("success", "Follow-up cancelled. The time is free again and the patient was told.");
