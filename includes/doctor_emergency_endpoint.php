<?php
// includes/doctor_emergency_endpoint.php
// The JSON actions behind the "I can't attend today" / "Report emergency
// for this doctor" window (assets/js/emergency-handover.js), 2026-12-12.
// Included by doctor/emergency-actions.php, staff/emergency-actions.php and
// admin/emergency-actions.php, which check the role first and set:
//   $DE_ACTOR      ['id' => user id, 'role' => 'doctor'|'staff'|'admin']
//   $DE_DOCTOR_ID  the doctor reported for (a doctor: always themselves)
// POST only, CSRF checked. Actions:
//   start    the doctor, whether they can report today, step-1 choices
//   plan     step 2: patients, substitutes, defaults / chosen actions, times
//   confirm  step 3: saves everything (de_apply()); date must be today

require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/doctor_emergency.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function de_respond(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    de_respond(['ok' => false, 'error' => 'Invalid request method.'], 405);
}
$token = (string) ($_POST['csrf_token'] ?? '');
if (empty($_SESSION['csrf_token']) || !hash_equals((string) $_SESSION['csrf_token'], $token)) {
    de_respond(['ok' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
}

$doc = de_doctor($conn, (int) $DE_DOCTOR_ID);
if (!$doc) {
    de_respond(['ok' => false, 'error' => "This doesn't apply to this doctor (only outpatient doctors; surgeries use the surgery hand-over)."], 404);
}
$today = date('Y-m-d');
$date = (string) ($_POST['date'] ?? $today);
if ($date !== $today) {
    de_respond(['ok' => false, 'error' => 'An emergency can only be reported for today.'], 422);
}
$why = de_cannot_report($conn, $doc, $today);
$scope = (string) ($_POST['scope'] ?? 'from_now');
if (!isset(DE_SCOPES[$scope])) {
    $scope = 'from_now';
}

switch ((string) ($_POST['action'] ?? '')) {
    case 'start':
        de_respond([
            'ok'         => true,
            'can_report' => $why === null,
            'why_not'    => $why,
            'doctor'     => ['id' => (int) $doc['user_id'], 'name' => de_name($doc), 'short' => de_short($doc), 'department' => $doc['department_name']],
            'date'       => $today,
            'date_label' => date('l, F j, Y', strtotime($today)),
            'now_label'  => de_time(date('H:i:s')),
            'scopes'     => $why === null ? de_scope_summary($conn, $doc) : [],
            'reasons'    => DE_REASONS,
            'self'       => (int) $DE_ACTOR['id'] === (int) $doc['user_id'],
        ]);
        // no break (de_respond exits)

    case 'plan':
        if ($why !== null) {
            de_respond(['ok' => false, 'error' => $why], 422);
        }
        $plan = de_plan($conn, $doc, $scope, de_read_choices((string) ($_POST['choices'] ?? '{}')));
        de_respond(['ok' => true, 'plan' => de_public_plan($plan)]);
        // no break

    case 'confirm':
        if ($why !== null) {
            de_respond(['ok' => false, 'error' => $why], 422);
        }
        $res = de_apply(
            $conn,
            ['id' => (int) $DE_ACTOR['id'], 'role' => (string) $DE_ACTOR['role']],
            $doc,
            $scope,
            (string) ($_POST['reason_key'] ?? ''),
            (string) ($_POST['reason_text'] ?? ''),
            de_read_choices((string) ($_POST['choices'] ?? '{}'))
        );
        if (!$res['ok']) {
            de_respond(['ok' => false, 'error' => $res['error'], 'plan' => isset($res['plan']) ? de_public_plan($res['plan']) : null], 422);
        }
        $c = $res['plan']['counts'];
        de_respond([
            'ok'      => true,
            'message' => "Done. {$c['hand']} handed over, {$c['res']} to reschedule, {$c['can']} cancelled. Everyone was told.",
            'counts'  => $c,
        ]);
        // no break

    default:
        de_respond(['ok' => false, 'error' => 'Unknown action.'], 400);
}

/** The plan without contact details (the browser doesn't need them). */
function de_public_plan(array $plan): array
{
    foreach ($plan['rows'] as &$r) {
        unset($r['phone'], $r['email'], $r['patient_id'], $r['first_name'], $r['slot_end']);
    }
    unset($r);
    return $plan;
}
