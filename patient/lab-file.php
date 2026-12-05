<?php
// patient/lab-file.php?id=LAB_ORDER_ID
// The file attached to the patient's (or their child's) RELEASED lab result
// (2026-10-14, includes/lab_results.php).

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_once '../includes/not_found.php'; // friendly not-found page (2026-10-16)
require_once '../includes/family.php';
require_once '../includes/lab_results.php';
require_active_patient($conn);

$orderId = (int) ($_GET['id'] ?? 0);
$order = $orderId > 0 ? lab_load_order($conn, $orderId) : null;
if (!$order || $order['status'] !== 'completed' || !family_can_act_for($conn, (int) $_SESSION['user_id'], (int) $order['patient_id'])) {
    gm_not_found('File not available', 'This file isn\'t available yet - the laboratory may not have released the result.', [['Go to Laboratory', 'lab-orders.php']]);
}
lab_send_attachment($order);
