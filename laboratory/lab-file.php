<?php
// laboratory/lab-file.php?id=LAB_ORDER_ID
// The file attached to a lab result (machine printout, signed reading,
// outside lab's result). Files live in uploads/lab_results/ behind a deny
// rule and are only ever served through these access-checked pages
// (2026-10-14, includes/lab_results.php).

require_once '../includes/auth_guard.php';
require_role('laboratory');
require_once '../config/db.php';
require_once '../includes/not_found.php'; // friendly not-found page (2026-10-16)
require_once '../includes/lab_results.php';

$staffId = (int) $_SESSION['user_id'];
$orderId = (int) ($_GET['id'] ?? 0);
$order = $orderId > 0 ? lab_load_order($conn, $orderId) : null;
if (!$order || !lab_user_can_handle($conn, $staffId, $order['section_id'] !== null ? (int) $order['section_id'] : null)) {
    gm_not_found('File not available', 'This file isn\'t available, or the test belongs to a section you don\'t handle.', [['Back to the queue', 'queue.php']]);
}
lab_send_attachment($order);
