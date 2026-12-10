<?php
// laboratory/queue-actions.php
// JSON action endpoint behind laboratory/queue.php's "Sample collected"
// button. Action-routed, CSRF-checked, prepared statements, JSON on auth
// failure (require_role() - this filename ends in "-actions.php").
//
// RESULT FORMS (2026-10-14, 056_lab_results.sql): the old
// complete_lab_order action is gone. A test is no longer "completed" with a
// click - results are entered (result-entry.php) and released by the
// pathologist's verification (result-actions.php), or by uploading the
// outside lab's result for a referred test. Everything that saves or
// releases a result lives in result-actions.php.
//
// SECTION CHECK (2026-09-23, strict since 2026-09-27): a medical
// technologist assigned to a section can only act on that section's tests;
// a Pathologist can act on any section (includes/lab_results.php,
// lab_user_can_handle()). Re-checked here so a hidden row can't be acted on
// by posting its id directly.
//
// The UPDATE only matches a still-pending row, so two techs clicking at the
// same second can't both "win".

require_once '../includes/auth_guard.php';
require_role('laboratory');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/lab_results.php';
require_once '../includes/lab_request_slip.php';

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

$staff_id = (int) $_SESSION['user_id'];
$labOrderId = (int) ($_POST['lab_order_id'] ?? 0);
$action = $_POST['action'] ?? '';

if ($labOrderId <= 0) {
    respond(['success' => false, 'error' => 'Please select a valid lab order.'], 422);
}

$stmt = $conn->prepare("SELECT section_id, lab_test_id, lab_request_id FROM lab_orders WHERE lab_order_id = ? LIMIT 1");
$stmt->bind_param("i", $labOrderId);
$stmt->execute();
$target = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$target) {
    respond(['success' => false, 'error' => 'This lab order no longer exists. Please refresh the page.'], 404);
}

$targetSectionId = $target['section_id'] !== null ? (int) $target['section_id'] : null;
if (!lab_user_can_handle($conn, $staff_id, $targetSectionId)) {
    respond(['success' => false, 'error' => 'This test belongs to another lab section. Please refresh the page.'], 403);
}

switch ($action) {

    // "Sample collected": the lab has the specimen and is working on it.
    // The test's usual specimen is filled in so the result form starts
    // with it (the tech can change it there).
    // LF-001 (2026-12-08): the request's first one is also "Request
    // received", and gives the request its Sample ID (includes/lab_request_slip.php).
    case 'accept_lab_order': {
            // 2026-12-10: tests done outside OMCDH (lab_tests.performed_where =
            // 'referred') skip the sample here - they are referred out instead.
            if ($target['lab_test_id'] !== null) {
                $stmt = $conn->prepare("SELECT performed_where FROM lab_tests WHERE lab_test_id = ?");
                $tid = (int) $target['lab_test_id'];
                $stmt->bind_param("i", $tid);
                $stmt->execute();
                $where = $stmt->get_result()->fetch_column();
                $stmt->close();
                if ($where === 'referred') {
                    respond(['success' => false, 'error' => 'This test is done outside OMCDH. Use "Refer out" instead.'], 409);
                }
            }
            $conn->begin_transaction();
            $stmt = $conn->prepare(
                "UPDATE lab_orders lo
                 LEFT JOIN lab_tests t ON t.lab_test_id = lo.lab_test_id
                 SET lo.status = 'accepted', lo.accepted_by = ?, lo.accepted_at = NOW(),
                     lo.collected_at = COALESCE(lo.collected_at, NOW()),
                     lo.specimen = COALESCE(lo.specimen, t.specimen)
                 WHERE lo.lab_order_id = ? AND lo.status = 'pending'"
            );
            $stmt->bind_param("ii", $staff_id, $labOrderId);
            $stmt->execute();
            $applied = $stmt->affected_rows > 0;
            $stmt->close();

            $sampleId = null;
            if ($applied) {
                $requestId = $target['lab_request_id'] !== null ? (int) $target['lab_request_id'] : null;
                lab_mark_request_received($conn, $requestId, $staff_id);
                $sampleId = lab_assign_sample_id($conn, $requestId);
            }
            $conn->commit();

            if (!$applied) {
                respond(['success' => false, 'error' => 'This test was already picked up by someone else. Please refresh the page.'], 409);
            }
            respond(['success' => true, 'sample_id' => $sampleId]);
        }

    default:
        respond(['success' => false, 'error' => 'Unknown action.'], 400);
}
