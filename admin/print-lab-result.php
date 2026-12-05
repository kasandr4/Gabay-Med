<?php
// doctor/print-lab-result.php?lab_request_id=ID[&lab_order_id=ID]
// Printed results of a lab request (every released test, one sheet each),
// or one test (2026-10-14, includes/lab_result_print.php). Any doctor can
// print; a confidential test (HIV) only for the ordering doctor.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/family.php';
require_once '../includes/lab_result_print.php';

$doctorId = (int) $_SESSION['user_id'];
$requestId = (int) ($_GET['lab_request_id'] ?? 0);
$onlyOrder = (int) ($_GET['lab_order_id'] ?? 0);

$stmt = $conn->prepare("SELECT doctor_id FROM lab_requests WHERE lab_request_id = ?");
$stmt->bind_param('i', $requestId);
$stmt->execute();
$req = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$req) {
    http_response_code(404);
    exit('Lab request not found.');
}
$isOrdering = (int) $req['doctor_id'] === $doctorId;

$sheets = '';
$title = 'Lab results';
$footerRight = '';
$res = $conn->query("SELECT lab_order_id FROM lab_orders WHERE lab_request_id = {$requestId} AND status = 'completed' ORDER BY lab_order_id");
while ($row = $res->fetch_assoc()) {
    if ($onlyOrder && (int) $row['lab_order_id'] !== $onlyOrder) {
        continue;
    }
    $o = lab_load_order($conn, (int) $row['lab_order_id']);
    if ((int) $o['is_confidential'] === 1 && !$isOrdering) {
        continue;
    }
    $title = 'Lab results - ' . $o['patient_name'] . ($o['request_no'] ? ' - ' . $o['request_no'] : '');
    $footerRight = lab_print_footer_right($o);
    $sheets .= lab_print_sheet_html($conn, $o);
}
if ($sheets === '') {
    http_response_code(404);
    exit('No released results to print.');
}
lab_print_page($title, $sheets, 'lab-results.php?lab_request_id=' . $requestId, $footerRight);
