<?php
// pharmacist/records-actions.php
// JSON endpoint behind the detail drawer on the Pharmacist Portal's
// records pages - Inventory View, Expiry Tracking and Stock Issued
// (2026-09-24). Read-only, pharmacist-only. Pharmacist-portal twin of
// admin/records-actions.php (copied from doctor/records-actions.php).
//
//   GET records-actions.php?action=detail&module=<key>&id=<int>
//   -> { success: true, data: { title, subtitle, badge?, sections[], link? } }
//
// assets/js/admin-list.js fetches "records-actions.php" relative to the
// page, so the pharmacist pages reach this file. Module keys resolve only
// inside the 'pharmacist' portal registry (al_load_module($key,
// 'pharmacist')). Inventory data is hospital-wide - every pharmacist sees
// all of it - so there is no per-user ownership check to add here.
//
// Named *-actions.php on purpose: includes/auth_guard.php answers an
// expired session / wrong role on *-actions.php URLs with a JSON 401/403
// instead of an HTML redirect, so the drawer can show the real reason.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/admin_list.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function records_json_fail(int $code, string $message): void
{
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    records_json_fail(405, 'Method not allowed.');
}

$action = $_GET['action'] ?? '';
if ($action !== 'detail') {
    records_json_fail(400, 'Unknown action.');
}

$module = al_load_module((string) ($_GET['module'] ?? ''), 'pharmacist');
if (!$module || !isset($module['detail']) || !is_callable($module['detail'])) {
    records_json_fail(404, 'Unknown module.');
}

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($id === false || $id === null) {
    records_json_fail(400, 'Invalid record id.');
}

try {
    $data = $module['detail']($conn, (int) $id);
} catch (Throwable $e) {
    error_log('pharmacist records-actions detail failed: ' . $e->getMessage());
    records_json_fail(500, 'Could not load this record. Please try again.');
}

if (!$data) {
    records_json_fail(404, $module['singular'] . ' not found. It may have been removed.');
}

echo json_encode(['success' => true, 'data' => $data]);
