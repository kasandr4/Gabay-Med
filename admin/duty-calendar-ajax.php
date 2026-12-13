<?php
// admin/duty-calendar-ajax.php
// JSON endpoint for the admin Doctor Schedules duty calendar (2026-12-08):
// the "Monthly Calendar" (all doctors) and "Set up by doctor" tabs on
// admin/doctor-schedule.php, assets/js/duty-calendar.js.
//
//   GET  ?month=YYYY-MM
//        Everything both tabs need for that month, one request: doctors
//        (OPD departments, Surgery and Anesthesiology), each one's on-duty dates as booking
//        sees them (includes/schedule_resolver.php: duty dates, the doctor's
//        own leave / hours win), leave days, booked counts and limits, and
//        whether an admin has published the month.
//   POST action=preview  doctor_id, month, dates (JSON array of Y-m-d)
//        The booked patients that publishing these dates would leave
//        without a doctor (no change is saved).
//   POST action=publish  doctor_id, month, dates, confirm_move (0|1)
//        Replaces that doctor's duty dates for the month in one
//        transaction and marks the month published. Refused (409, with
//        the list) when patients would be left without a doctor unless
//        confirm_move=1; then those patients are notified and appear in
//        the doctor's Needs Follow-Up panel (doctor/my-schedule.php) and
//        the front desk's list, like any other schedule conflict
//        (includes/schedule_conflicts.php calendar_orphan_sql()).
//
// Dates before today can't be changed once an admin has published the month:
// whatever they were stays as it was, whatever the request says. Until then
// (a month never published, or one converted from the old weekly schedule)
// its past days can still be set, so the record matches the printed sheet
// (it can't affect any booking: only today onward is checked).
// A month that is already over can't be published at all. Every duty day is whole-day 8:00 AM-5:00 PM;
// half days stay a doctor-side override (doctor/my-schedule.php).
// Admin only, CSRF on POST, prepared statements only.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/schedule_resolver.php';
require_once '../includes/slot_grid.php';
require_once '../includes/schedule_conflicts.php';
require_once '../includes/notifications.php';
require_once '../includes/audit_log.php';
require_once '../includes/duty_calendar.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function dc_respond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

// Helpers + the month payload: includes/duty_calendar.php

// =====================================================================
// GET: the month
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $monthStart = dc_month_start((string) ($_GET['month'] ?? date('Y-m')));
    if ($monthStart === null) {
        dc_respond(['ok' => false, 'error' => 'That month is not valid.'], 400);
    }
    dc_respond(['ok' => true] + dc_month_payload($conn, $monthStart));
}

// =====================================================================
// POST: preview / publish
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    dc_respond(['ok' => false, 'error' => 'Invalid request method.'], 405);
}
$submittedToken = (string) ($_POST['csrf_token'] ?? '');
$expectedToken = (string) ($_SESSION['csrf_token'] ?? '');
if ($expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    dc_respond(['ok' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
}

$action = (string) ($_POST['action'] ?? '');
if (!in_array($action, ['preview', 'publish'], true)) {
    dc_respond(['ok' => false, 'error' => 'Unknown action.'], 400);
}
$adminId = (int) $_SESSION['user_id'];
$doctorId = (int) ($_POST['doctor_id'] ?? 0);
$monthStart = dc_month_start((string) ($_POST['month'] ?? ''));
if ($monthStart === null) {
    dc_respond(['ok' => false, 'error' => 'That month is not valid.'], 422);
}
$doctors = dc_doctors($conn);
if (!isset($doctors[$doctorId])) {
    dc_respond(['ok' => false, 'error' => 'Please choose a valid doctor.'], 422);
}
$doctor = $doctors[$doctorId];
$doctorName = trim($doctor['first'] . ' ' . $doctor['last']);
$monthLabel = date('M Y', strtotime($monthStart));
$today = date('Y-m-d');
$monthEnd = date('Y-m-t', strtotime($monthStart));
if ($monthEnd < $today) {
    dc_respond(['ok' => false, 'error' => "{$monthLabel} is over, so it can't be changed."], 422);
}

$wasPublished = dc_is_published($conn, $doctorId, $monthStart);
$submitted = json_decode((string) ($_POST['dates'] ?? ''), true);
if (!is_array($submitted) || count($submitted) > 31) {
    dc_respond(['ok' => false, 'error' => 'Invalid dates submitted.'], 422);
}
$future = [];
foreach ($submitted as $d) {
    if (!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        dc_respond(['ok' => false, 'error' => 'Invalid dates submitted.'], 422);
    }
    if ($d < $monthStart || $d > $monthEnd) {
        dc_respond(['ok' => false, 'error' => "Every date must be in {$monthLabel}."], 422);
    }
    if ($d >= $today || !$wasPublished) {
        $future[$d] = true;
    }
}
// Once the month is published, past dates stay exactly as they are.
$newDates = array_keys($future);
if ($wasPublished) {
    foreach (dc_editor_dates($conn, $doctorId, $monthStart) as $d) {
        if ($d < $today) {
            $newDates[] = $d;
        }
    }
}
sort($newDates);

$before = dc_editor_dates($conn, $doctorId, $monthStart);
$affected = dc_affected($conn, $doctorId, $monthStart, $newDates, $before);

if ($action === 'preview') {
    dc_respond(['ok' => true, 'affected' => dc_affected_public($affected)]);
}

// ---- publish ----
if (!empty($affected) && ($_POST['confirm_move'] ?? '') !== '1') {
    dc_respond([
        'ok' => false,
        'needs_confirm' => true,
        'error' => 'Some booked patients would be left without a doctor.',
        'affected' => dc_affected_public($affected),
    ], 409);
}

$conn->begin_transaction();
try {
    $stmt = $conn->prepare('DELETE FROM doctor_duty_days WHERE doctor_id = ? AND duty_date BETWEEN ? AND ?');
    $stmt->bind_param('iss', $doctorId, $monthStart, $monthEnd);
    $stmt->execute();
    $stmt->close();

    if ($newDates) {
        $stmt = $conn->prepare('INSERT INTO doctor_duty_days (doctor_id, duty_date, created_by) VALUES (?, ?, ?)');
        foreach ($newDates as $d) {
            $stmt->bind_param('isi', $doctorId, $d, $adminId);
            $stmt->execute();
        }
        $stmt->close();
    }

    $stmt = $conn->prepare(
        'INSERT INTO doctor_duty_months (doctor_id, month_start, published_by, published_at) VALUES (?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE published_by = VALUES(published_by), published_at = VALUES(published_at)'
    );
    $stmt->bind_param('isi', $doctorId, $monthStart, $adminId);
    $stmt->execute();
    $stmt->close();

    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    dc_respond(['ok' => false, 'error' => 'Something went wrong while publishing. Nothing was changed. Please try again.'], 500);
}
duty_calendar_cache_reset();

// Patients left without a doctor: same heads-up as any schedule conflict;
// they now show in the doctor's Needs Follow-Up panel and the front desk's list.
if (!empty($affected)) {
    notify_patients_of_schedule_conflict($conn, $doctorName, $affected);
    notify_staff_of_calendar_conflict($conn, $doctorName, $monthLabel, count($affected));
    create_notification(
        $conn,
        $doctorId,
        "Your {$monthLabel} duty calendar was updated — " . count($affected)
            . (count($affected) === 1 ? ' booked patient is' : ' booked patients are')
            . ' now on a day you are not on duty. Please see Needs Follow-Up on My Schedule.',
        'my-schedule.php'
    );
}

$added = array_values(array_diff($newDates, $before));
$removed = array_values(array_diff($before, $newDates));
$fmt = fn(array $ds) => $ds ? implode(', ', array_map(fn($d) => date('M j', strtotime($d)), $ds)) : 'none';
write_audit_log(
    $conn,
    $adminId,
    'admin',
    'duty_calendar_published',
    'doctor_schedules',
    "Published Dr. {$doctorName}'s {$monthLabel} duty calendar (" . count($newDates) . ' days' . ($wasPublished ? '' : ', first time') . '). '
        . 'Added: ' . $fmt($added) . '. Removed: ' . $fmt($removed) . '.'
        . (!empty($affected) ? ' ' . count($affected) . ' booked patient(s) moved to Needs Follow-Up.' : '')
);

dc_respond([
    'ok' => true,
    'message' => "Dr. {$doctorName}'s {$monthLabel} schedule is published (" . count($newDates) . (count($newDates) === 1 ? ' day' : ' days') . ').'
        . (!empty($affected) ? ' ' . count($affected) . (count($affected) === 1 ? ' patient was' : ' patients were') . ' moved to Needs Follow-Up.' : ''),
    'moved' => count($affected),
]);
