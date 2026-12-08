<?php
// laboratory/print-lab-request.php
// The lab's copy of the request slip (OMCDH LF-001,
// includes/lab_request_slip.php, 2026-12-08): the same page the doctor
// prints, reprinted from the Lab Queue with the Sample ID and the request
// tracking (received / collected / encoded) filled in.
//
// ?lab_request_id=  one lab request (LR-####).

require_once '../includes/auth_guard.php';
require_role('laboratory');
require_once '../config/db.php';
require_once '../includes/lab_request_slip.php';

$labRequestId = (int) ($_GET['lab_request_id'] ?? 0);
if ($labRequestId <= 0) {
    http_response_code(400);
    exit('Missing lab_request_id.');
}

$stmt = $conn->prepare("SELECT lab_order_id FROM lab_orders WHERE lab_request_id = ?");
$stmt->bind_param('i', $labRequestId);
$stmt->execute();
$orderIds = array_map(fn($r) => (int) $r[0], $stmt->get_result()->fetch_all(MYSQLI_NUM));
$stmt->close();

$slips = lab_slip_requests($conn, $orderIds);
if (!$slips) {
    http_response_code(404);
    exit('Lab request not found.');
}

echo lab_request_slip_document($slips, 'Laboratory Request ' . ($slips[0]['request']['request_no'] ?? '') . ' - ' . $slips[0]['patient']['name']);
