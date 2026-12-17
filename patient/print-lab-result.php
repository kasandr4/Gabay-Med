<?php
// patient/print-lab-result.php?lab_request_id=ID
// Printable copy of the patient's (or their child's) RELEASED lab results,
// one sheet per test (2026-10-14, includes/lab_result_print.php).

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_once '../includes/not_found.php'; // friendly not-found page (2026-10-16)
require_once '../includes/family.php';
require_once '../includes/lab_result_print.php';
require_active_patient($conn);

$userId = (int) $_SESSION['user_id'];
$requestId = (int) ($_GET['lab_request_id'] ?? 0);
$stmt = $conn->prepare("SELECT patient_id FROM lab_requests WHERE lab_request_id = ?");
$stmt->bind_param('i', $requestId);
$stmt->execute();
$req = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$req || !family_can_act_for($conn, $userId, (int) $req['patient_id'])) {
    gm_not_found('Lab results not found', 'We couldn\'t find these lab results for you or your family. Open them again from the Laboratory page.', [['Go to Laboratory', 'lab-orders.php']]);
}

$sheets = '';
$title = 'Lab results';
$footerRight = '';
$res = $conn->query("SELECT lab_order_id FROM lab_orders WHERE lab_request_id = {$requestId} AND status = 'completed' ORDER BY lab_order_id");
while ($row = $res->fetch_assoc()) {
    $o = lab_load_order($conn, (int) $row['lab_order_id']);
    $title = 'Lab results - ' . $o['patient_name'] . ($o['request_no'] ? ' - ' . $o['request_no'] : '');
    $footerRight = lab_print_footer_right($o);
    $sheets .= lab_print_sheet_html($conn, $o);
}
if ($sheets === '') {
    gm_not_found('Nothing to print yet', 'The laboratory hasn\'t released these results yet. You\'ll get a notification when they\'re ready.', [['Go to Laboratory', 'lab-orders.php']], 409, lab_request_wait_details($conn, $requestId));
}
lab_print_page($title, $sheets, 'lab-result.php?lab_request_id=' . $requestId, $footerRight);
