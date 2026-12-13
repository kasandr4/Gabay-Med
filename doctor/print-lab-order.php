<?php
// doctor/print-lab-order.php
// Print request slip: the lab request on OMCDH's form LF-001 - one page
// per lab request (LR-####), laid out like the paper form
// (includes/lab_request_slip.php, 2026-12-08). The doctor gives it to the
// patient, who brings it to the Laboratory; the request also reaches the
// Laboratory portal (laboratory/queue.php) under the same LR number.
//
// Scoped to the logged-in doctor's own orders only.
//
// Entry points:
//   ?lab_request_id=        one request (the doctor ordered it, or it
//                           belongs to their consultation / confinement)
//   ?consultation_id=       the tests ordered in one of their consultations
//   ?confinement_id=[&ids=] tests ordered for one of their confined patients:
//                           only the lab_order_ids just submitted (ids=),
//                           or every order of the stay ("Print All") - one
//                           page per request either way.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/lab_request_slip.php';

$doctorId = (int) $_SESSION['user_id'];
$labRequestId = (int) ($_GET['lab_request_id'] ?? 0);
$consultationId = (int) ($_GET['consultation_id'] ?? 0);
$confinementId = (int) ($_GET['confinement_id'] ?? 0);

/** The lab_order_ids from a prepared query with one row per order. */
function print_order_ids(mysqli $conn, string $sql, string $types, array $params): array
{
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $ids = array_map(fn($r) => (int) $r[0], $stmt->get_result()->fetch_all(MYSQLI_NUM));
    $stmt->close();
    return $ids;
}

if ($labRequestId > 0) {
    $orderIds = print_order_ids(
        $conn,
        "SELECT lo.lab_order_id
         FROM lab_requests r
         JOIN lab_orders lo ON lo.lab_request_id = r.lab_request_id
         LEFT JOIN consultations c ON c.consultation_id = r.consultation_id
         LEFT JOIN confinements cf ON cf.confinement_id = r.confinement_id
         WHERE r.lab_request_id = ? AND (r.doctor_id = ? OR c.doctor_id = ? OR cf.attending_doctor_id = ?)",
        'iiii',
        [$labRequestId, $doctorId, $doctorId, $doctorId]
    );
    $notFound = 'Lab request not found, or does not belong to you.';
} elseif ($consultationId > 0) {
    $orderIds = print_order_ids(
        $conn,
        "SELECT lo.lab_order_id
         FROM consultations c JOIN lab_orders lo ON lo.consultation_id = c.consultation_id
         WHERE c.consultation_id = ? AND c.doctor_id = ?",
        'ii',
        [$consultationId, $doctorId]
    );
    $notFound = 'No lab tests were ordered for this consultation, or it does not belong to you.';
} elseif ($confinementId > 0) {
    $orderIds = print_order_ids(
        $conn,
        "SELECT lo.lab_order_id
         FROM confinements cf JOIN lab_orders lo ON lo.confinement_id = cf.confinement_id
         WHERE cf.confinement_id = ? AND cf.attending_doctor_id = ?",
        'ii',
        [$confinementId, $doctorId]
    );
    // ids= : only the orders just submitted (a stay can have many requests).
    $only = array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? ''))));
    if ($only) {
        $orderIds = array_values(array_intersect($orderIds, $only));
    }
    $notFound = 'No lab tests were ordered for this confinement, or it does not belong to you.';
} else {
    http_response_code(400);
    exit('Missing lab_request_id, consultation_id or confinement_id.');
}

$slips = lab_slip_requests($conn, $orderIds);
if (!$slips) {
    http_response_code(404);
    exit($notFound);
}

echo lab_request_slip_document($slips, 'Laboratory Request - ' . $slips[0]['patient']['name']);
