<?php
// pharmacist/receipt-actions.php
// Confirm or return an inspected receipt (2026-10-07). Form POST -> redirect
// back to receipts-to-confirm.php with a message. Logic:
// inspection_confirm() / inspection_return() in includes/inspections.php.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/inspections.php';

require_csrf('receipts-to-confirm.php', 'receipt_flash');

$pharmacistId = (int) $_SESSION['user_id'];
$id = (int) ($_POST['inspection_id'] ?? 0);
$action = $_POST['action'] ?? '';

if ($action === 'confirm') {
    $r = inspection_confirm($conn, $id, $pharmacistId);
    $_SESSION['receipt_flash'] = $r['ok']
        ? ['type' => 'success', 'message' => "{$r['iar_no']} confirmed - the stock is in." . (!empty($r['po_closed']) ? ' The PO is now fully received.' : '')]
        : ['type' => 'error', 'message' => $r['error']];
} elseif ($action === 'return') {
    $r = inspection_return($conn, $id, $pharmacistId, (string) ($_POST['note'] ?? ''));
    $_SESSION['receipt_flash'] = $r['ok']
        ? ['type' => 'success', 'message' => "{$r['iar_no']} returned to the Storage Inspector."]
        : ['type' => 'error', 'message' => $r['error']];
} else {
    $_SESSION['receipt_flash'] = ['type' => 'error', 'message' => 'Unknown action.'];
}
header('Location: receipts-to-confirm.php' . (($r['ok'] ?? false) ? '' : '?id=' . $id));
exit;
