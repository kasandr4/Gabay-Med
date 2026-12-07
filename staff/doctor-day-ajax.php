<?php
// staff/doctor-day-ajax.php
// JSON for the floating "View day" panel on Doctor Availability
// (staff/schedule-conflicts.php, assets/js/doctor-day-panel.js), 2026-12-07.
//
// GET doctor_id=<int>&date=<Y-m-d>  (date defaults to today)
// Front desk only. A doctor the front desk doesn't see - one whose
// department takes no outpatient bookings (Surgery), or any id that isn't an
// active doctor - gets 404 "Doctor not found.", even if typed in the URL.
// All numbers come from includes/doctor_day.php, the same code the page's
// cards use, so the panel and the cards always agree.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('front_desk');
require_once '../config/db.php';
require_once '../includes/no_show_policy.php';
require_once '../includes/csrf.php';
require_once '../includes/doctor_day.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function dd_fail(int $code, string $message): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $message]);
    exit;
}

$doctorId = ctype_digit((string) ($_GET['doctor_id'] ?? '')) ? (int) $_GET['doctor_id'] : 0;
$date = (string) ($_GET['date'] ?? '');
if ($date === '') {
    $date = date('Y-m-d');
}
if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
    dd_fail(400, 'That date is not valid.');
}

$doc = da_front_desk_doctor($conn, $doctorId);
if (!$doc) {
    dd_fail(404, 'Doctor not found.');
}

// A patient past the no-show grace shows as No-show, like everywhere else.
run_no_show_sweep($conn);

echo json_encode(['ok' => true, 'csrf' => csrf_token()] + doctor_day_payload($conn, $doc, $date));
