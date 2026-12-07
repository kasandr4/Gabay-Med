<?php
// doctor/follow-up-process.php
// Books or reschedules a follow-up from doctor/follow-up.php.
//
// REWRITTEN (2026-10-15, 061_follow_up_appointments.sql): a follow-up is a
// REAL appointment now (appointments.is_follow_up = 1) on a free time in the
// doctor's own schedule, linked from follow_ups.appointment_id. Everything
// is checked again here - the picker in the browser is only a convenience:
//   * the patient is a real patient record (picked, not a typed name)
//   * the time is one of this doctor's free times that day
//     (includes/follow_ups.php fu_day(): weekly schedule + overrides, slot
//     length, lunch break LUNCH_START-LUNCH_END from includes/slot_grid.php,
//     max patients, taken times)
//   * the patient has no other upcoming appointment (one at a time)
//   * the UNIQUE keys on appointments are the final guard against a time
//     taken a moment ago (caught below)
// mode=book        new follow-up + its appointment
// mode=reschedule  moves the linked appointment (or books one for an older
//                  follow-up that never had one)

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/notifications.php';
require_once '../includes/follow_ups.php';
require_once '../includes/reference_number.php';

function backToFollowUps(string $type, string $message, string $query = ''): void
{
    $_SESSION['followup_flash'] = ["type" => $type, "message" => $message];
    header("Location: follow-up.php" . $query);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: follow-up.php");
    exit;
}
require_csrf('follow-up.php', 'followup_flash');

$doctorId = (int) $_SESSION['user_id'];
[$deptId, $deptName, $duration] = fu_doctor_context($conn, $doctorId);
$mode = ($_POST['mode'] ?? '') === 'reschedule' ? 'reschedule' : 'book';
$followUpId = (int) ($_POST['follow_up_id'] ?? 0);
$slot = trim((string) ($_POST['slot_start'] ?? ''));
$reason = trim((string) ($_POST['reason'] ?? ''));
$back = $mode === 'reschedule' ? '?reschedule=' . $followUpId : '?new=1';

if ($deptId <= 0) {
    backToFollowUps('error', 'Your account has no department, so a follow-up time can\'t be booked. Ask the admin to set it in User Management.');
}
if ($reason === '') {
    backToFollowUps('error', 'Add the reason for the follow-up.', $back);
}
$reason = mb_substr($reason, 0, 255);
if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $slot)) {
    backToFollowUps('error', 'Pick a day and a free time.', $back);
}

// ------------------------------------------------------------------
// Who, and (for a reschedule) which follow-up.
// ------------------------------------------------------------------
$existing = null;
if ($mode === 'reschedule') {
    $st = $conn->prepare("SELECT f.*, a.status AS appt_status FROM follow_ups f LEFT JOIN appointments a ON a.appointment_id = f.appointment_id
                          WHERE f.follow_up_id = ? AND f.doctor_id = ? AND f.status = 'scheduled'");
    $st->bind_param('ii', $followUpId, $doctorId);
    $st->execute();
    $existing = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$existing) {
        backToFollowUps('error', 'That follow-up could not be found, or it is no longer scheduled.');
    }
    $patientId = (int) $existing['patient_id'];
} else {
    $patientId = (int) ($_POST['patient_id'] ?? 0);
}
$st = $conn->prepare("SELECT user_id, first_name, last_name FROM users WHERE user_id = ? AND role = 'patient'");
$st->bind_param('i', $patientId);
$st->execute();
$patient = $st->get_result()->fetch_assoc();
$st->close();
if (!$patient) {
    backToFollowUps('error', 'Pick the patient from the list.', $back);
}
$patientName = trim($patient['first_name'] . ' ' . $patient['last_name']);
$keepAppointmentId = ($existing && in_array($existing['appt_status'], ['pending', 'confirmed'], true)) ? (int) $existing['appointment_id'] : 0;

// ------------------------------------------------------------------
// The time must be free in this doctor's schedule.
// ------------------------------------------------------------------
$date = substr($slot, 0, 10);
$day = fu_day($conn, $doctorId, $date, $duration, $keepAppointmentId);
if (!in_array(['t' => $slot, 'free' => true], $day['slots'], true)) {
    $why = ['past' => 'That day can\'t be booked.', 'off' => 'You\'re not on duty that day.', 'leave' => 'You\'re on leave that day.', 'full' => 'That day is full.'][$day['state']] ?? 'That time was just taken or has passed.';
    backToFollowUps('error', $why . ' Please pick another free time.', $back);
}
if ($act = fu_active_appointment($conn, $patientId, $keepAppointmentId)) {
    backToFollowUps('error', "{$patientName} already has an upcoming appointment (" . fu_active_text($act) . "). A patient can only have one at a time — finish or cancel that one first.", $back);
}
$slotEnd = date('Y-m-d H:i:s', strtotime($slot) + $duration * 60);
$whenText = date('D, M j, Y \a\t g:i A', strtotime($slot));
$symptom = mb_substr('Follow-up: ' . $reason, 0, 1000);

try {
    $conn->begin_transaction();

    if ($mode === 'reschedule' && $keepAppointmentId) {
        $up = $conn->prepare("UPDATE appointments SET slot_start = ?, slot_end = ?, checked_in_at = NULL, reminder_sent_at = NULL WHERE appointment_id = ? AND status IN ('pending', 'confirmed')");
        $up->bind_param('ssi', $slot, $slotEnd, $keepAppointmentId);
        $up->execute();
        $up->close();
        $appointmentId = $keepAppointmentId;
    } else {
        $ins = $conn->prepare(
            "INSERT INTO appointments (patient_id, doctor_id, department_id, symptom_description, slot_start, slot_end, status, booking_source, is_follow_up)
             VALUES (?, ?, ?, ?, ?, ?, 'confirmed', 'patient', 1)"
        );
        $ins->bind_param('iiisss', $patientId, $doctorId, $deptId, $symptom, $slot, $slotEnd);
        $ins->execute();
        $appointmentId = (int) $ins->insert_id;
        $ins->close();
    }

    if ($mode === 'reschedule') {
        $up = $conn->prepare("UPDATE follow_ups SET appointment_id = ?, followup_date = ?, followup_time = ?, reason = ? WHERE follow_up_id = ?");
        $t = substr($slot, 11);
        $up->bind_param('isssi', $appointmentId, $date, $t, $reason, $followUpId);
        $up->execute();
        $up->close();
    } else {
        // Original visit: the consultation this came from, else this doctor's last completed visit.
        $origId = (int) ($_POST['appointment_id'] ?? 0);
        $origAppointmentId = null;
        $origDate = null;
        if ($origId > 0) {
            $st = $conn->prepare("SELECT appointment_id, slot_start FROM appointments WHERE appointment_id = ? AND doctor_id = ? AND patient_id = ?");
            $st->bind_param('iii', $origId, $doctorId, $patientId);
            $st->execute();
            if ($o = $st->get_result()->fetch_assoc()) {
                $origAppointmentId = (int) $o['appointment_id'];
                $origDate = date('Y-m-d', strtotime($o['slot_start']));
            }
            $st->close();
        }
        if ($origAppointmentId === null) {
            $st = $conn->prepare("SELECT appointment_id, slot_start FROM appointments WHERE doctor_id = ? AND patient_id = ? AND status = 'completed' ORDER BY slot_start DESC LIMIT 1");
            $st->bind_param('ii', $doctorId, $patientId);
            $st->execute();
            if ($o = $st->get_result()->fetch_assoc()) {
                $origAppointmentId = (int) $o['appointment_id'];
                $origDate = date('Y-m-d', strtotime($o['slot_start']));
            }
            $st->close();
        }
        // The lab request is kept only if it's this doctor's, for this patient.
        $labId = (int) ($_POST['lab_request_id'] ?? 0);
        $labRequestId = null;
        if ($labId > 0) {
            $st = $conn->prepare("SELECT lab_request_id FROM lab_requests WHERE lab_request_id = ? AND patient_id = ? AND doctor_id = ?");
            $st->bind_param('iii', $labId, $patientId, $doctorId);
            $st->execute();
            if ($st->get_result()->fetch_row()) {
                $labRequestId = $labId;
            }
            $st->close();
        }
        $ins = $conn->prepare(
            "INSERT INTO follow_ups (patient_id, doctor_id, original_appointment_id, appointment_id, lab_request_id, original_visit_date, followup_date, followup_time, reason, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'scheduled')"
        );
        $t = substr($slot, 11);
        $ins->bind_param('iiiiissss', $patientId, $doctorId, $origAppointmentId, $appointmentId, $labRequestId, $origDate, $date, $t, $reason);
        $ins->execute();
        $ins->close();
    }

    $conn->commit();
} catch (mysqli_sql_exception $e) {
    $conn->rollback();
    if ($e->getCode() === 1062 && str_contains($e->getMessage(), 'unique_active_appointment_per_patient')) {
        backToFollowUps('error', "{$patientName} already has an upcoming appointment. A patient can only have one at a time.", $back);
    }
    if ($e->getCode() === 1062) {
        backToFollowUps('error', 'That time was just taken. Please pick another free time.', $back);
    }
    backToFollowUps('error', 'Something went wrong while saving. Please try again.', $back);
}

// Reference no. for the patient's message.
$st = $conn->prepare("SELECT created_at FROM appointments WHERE appointment_id = ?");
$st->bind_param('i', $appointmentId);
$st->execute();
$ref = format_appointment_reference($appointmentId, $st->get_result()->fetch_row()[0]);
$st->close();

$doctorName = 'Dr. ' . trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
create_notification(
    $conn,
    $patientId,
    $mode === 'reschedule'
        ? "Your follow-up visit with {$doctorName} was moved to {$whenText}. Reference no. {$ref}."
        : "A follow-up visit with {$doctorName} ({$deptName}) is booked for {$whenText}. Reference no. {$ref}.",
    'dashboard.php'
);

backToFollowUps('success', ($mode === 'reschedule' ? "Follow-up for {$patientName} moved to {$whenText}." : "Follow-up booked for {$patientName}: {$whenText}.") . " It's in your schedule (reference no. {$ref}).");
