<?php
// patient/print-lab-order.php
// The patient's reprint of the lab request slip - the same OMCDH LF-001
// page as doctor/print-lab-order.php (includes/lab_request_slip.php,
// 2026-12-08), for a patient who lost the paper the doctor gave them.
//
// Scoped to this account and, since 2026-10-12, the children linked to it
// in My Family. Anything else is a 404, the same answer as a request that
// doesn't exist.
//
// Entry points:
//   ?lab_request_id=   one request (patient/lab-orders.php's Print link)
//   ?consultation_id=  one outpatient visit's tests (older tests with no
//                      lab request number)
//   ?confinement_id=   every test of an inpatient stay - one page per request

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_once '../includes/lab_request_slip.php';
require_once '../includes/family.php';

$patientId = (int) $_SESSION['user_id'];
$familyIdsSql = family_ids_sql(family_people($conn, $patientId));
$labRequestId = (int) ($_GET['lab_request_id'] ?? 0);
$consultationId = (int) ($_GET['consultation_id'] ?? 0);
$confinementId = (int) ($_GET['confinement_id'] ?? 0);

if ($labRequestId > 0) {
    $sql = "SELECT lab_order_id FROM lab_orders WHERE lab_request_id = ? AND patient_id IN ($familyIdsSql)";
    $id = $labRequestId;
    $notFound = 'Lab request not found, or does not belong to you.';
} elseif ($consultationId > 0) {
    $sql = "SELECT lab_order_id FROM lab_orders WHERE consultation_id = ? AND patient_id IN ($familyIdsSql)";
    $id = $consultationId;
    $notFound = 'No lab tests were ordered for this visit, or it does not belong to you.';
} elseif ($confinementId > 0) {
    $sql = "SELECT lab_order_id FROM lab_orders WHERE confinement_id = ? AND patient_id IN ($familyIdsSql)";
    $id = $confinementId;
    $notFound = 'No lab tests were ordered for this stay, or it does not belong to you.';
} else {
    http_response_code(400);
    exit('Missing lab_request_id, consultation_id or confinement_id.');
}

$stmt = $conn->prepare($sql);
$stmt->bind_param('i', $id);
$stmt->execute();
$orderIds = array_map(fn($r) => (int) $r[0], $stmt->get_result()->fetch_all(MYSQLI_NUM));
$stmt->close();

$slips = lab_slip_requests($conn, $orderIds);
if (!$slips) {
    http_response_code(404);
    exit($notFound);
}

echo lab_request_slip_document($slips, 'Laboratory Request - ' . $slips[0]['patient']['name']);
