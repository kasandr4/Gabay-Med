<?php
// admin/doctor-day-ajax.php
// JSON for the "View day" panel on the admin Doctor Schedules > Monthly
// Calendar tab (admin/doctor-schedule.php, assets/js/doctor-day-panel.js),
// 2026-12-08. Same payload as the front desk's staff/doctor-day-ajax.php
// (includes/doctor_day.php), read-only: the admin sees any active doctor,
// Surgery included, and gets no check-in / admit / walk-in actions.
//
// GET doctor_id=<int>&date=<Y-m-d>  (date defaults to today). Admin only.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/doctor_day.php';
require_once '../includes/csrf.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function add_fail(int $code, string $message): void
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
    add_fail(400, 'That date is not valid.');
}

$doc = null;
if ($doctorId > 0) {
    $stmt = $conn->prepare(
        "SELECT u.user_id, u.first_name, u.last_name, u.department_id, COALESCE(d.department_name, '') AS department_name
         FROM users u LEFT JOIN departments d ON d.department_id = u.department_id
         WHERE u.user_id = ? AND u.role = 'doctor' AND u.is_active = 1"
    );
    $stmt->bind_param('i', $doctorId);
    $stmt->execute();
    $doc = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
}
if (!$doc) {
    add_fail(404, 'Doctor not found.');
}

$payload = doctor_day_payload($conn, $doc, $date);
// Read-only for the admin: no front-desk actions.
$payload['can_book'] = false;
unset($payload['book_url']);
foreach ($payload['patients'] as &$p) {
    $p['can_check_in'] = false;
    $p['admit_url'] = null;
    $p['opens'] = null;
}
unset($p);

// The one action the admin has here: "Report emergency for this doctor"
// (admin/emergency-actions.php, 2026-12-12) - it needs the CSRF token.
echo json_encode(['ok' => true, 'csrf' => csrf_token()] + $payload);
