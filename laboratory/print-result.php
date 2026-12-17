<?php
// laboratory/print-result.php?id=LAB_ORDER_ID[&slip=1]
// Printed result of one released test, or (slip=1) the referral slip of a
// test sent to another laboratory (2026-10-14, includes/lab_result_print.php).

require_once '../includes/auth_guard.php';
require_role('laboratory');
require_once '../config/db.php';
require_once '../includes/not_found.php'; // friendly not-found page (2026-10-16)
require_once '../includes/family.php';
require_once '../includes/lab_result_print.php';
require_once '../includes/status_labels.php'; // status words for the Not released yet page

$staffId = (int) $_SESSION['user_id'];
$orderId = (int) ($_GET['id'] ?? 0);
$order = $orderId > 0 ? lab_load_order($conn, $orderId) : null;
if (!$order || !lab_user_can_handle($conn, $staffId, $order['section_id'] !== null ? (int) $order['section_id'] : null)) {
    gm_not_found('Lab test not found', 'This test doesn\'t exist, or it belongs to a section you don\'t handle.', [['Back to the queue', 'queue.php']]);
}

if (!empty($_GET['slip'])) {
    if (!in_array($order['status'], ['referred', 'completed'], true) || empty($order['referred_at'])) {
        gm_not_found('Not referred out', 'This test was done here, so there is no referral slip to print.', [['Back to the queue', 'queue.php']], 409);
    }
    lab_print_page('Referral - ' . $order['test_name'], lab_referral_slip_html($conn, $order), 'result.php?id=' . $orderId, lab_print_footer_right($order), 'Laboratory referral from GabayMed.');
    exit;
}
if ($order['status'] !== 'completed') {
    gm_not_found('Not released yet', 'This result can be printed once it is released.', [['Back to the queue', 'queue.php']], 409, [['Test', $order['test_name']], ['Status', get_lab_status_labels()[$order['status']] ?? $order['status']]]);
}
lab_print_page('Lab result - ' . $order['patient_name'] . ' - ' . $order['test_name'], lab_print_sheet_html($conn, $order), 'result.php?id=' . $orderId, lab_print_footer_right($order));
