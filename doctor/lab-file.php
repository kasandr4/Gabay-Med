<?php
// doctor/lab-file.php?id=LAB_ORDER_ID
// The file attached to a RELEASED lab result (signed reading, printout,
// outside lab's result) - 2026-10-14, includes/lab_results.php. Any doctor;
// a confidential test only for the ordering doctor.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/not_found.php'; // friendly not-found page (2026-10-16)
require_once '../includes/lab_results.php';

$orderId = (int) ($_GET['id'] ?? 0);
$order = $orderId > 0 ? lab_load_order($conn, $orderId) : null;
if (
    !$order || $order['status'] !== 'completed'
    || ((int) $order['is_confidential'] === 1 && (int) $order['doctor_id'] !== (int) $_SESSION['user_id'])
) {
    gm_not_found('File not available', 'This attachment isn\'t available - the result may not be released yet, or it\'s a confidential result for the ordering doctor only.', [['Back to Home', 'dashboard.php']]);
}
lab_send_attachment($order);
