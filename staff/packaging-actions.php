<?php
// staff/packaging-actions.php
// Storage Inspector saves a medicine's packaging (2026-10-10, moved from
// pharmacist/medicine-catalog-action.php). JSON. Same rules as before.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('storage_inspector');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/audit_log.php';

header('Content-Type: application/json');

function respond($data, $status = 200)
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'error' => 'Invalid request method.'], 405);
}
$submittedToken = (string) ($_POST['csrf_token'] ?? '');
$expectedToken = (string) ($_SESSION['csrf_token'] ?? '');
if ($expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    respond(['success' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
}

$inspectorId = (int) $_SESSION['user_id'];
$action = $_POST['action'] ?? '';

// Packaging (2026-10-06, 051_packaging_boxes_strips.sql; strips removed
// 2026-12-03): pieces per box and its name. Stock itself stays in pieces -
// this only sets how boxes convert. Empty / 0 box size = pieces only.
// Saving also clears any old strip size (units_per_strip -> NULL); the
// strip columns themselves stay in the table for now.
if ($action === 'set_packaging') {
    require_once '../includes/pack_units.php';
    $medicineId = (int) ($_POST['medicine_id'] ?? 0);
    $box = (int) ($_POST['units_per_box'] ?? 0);
    $boxLabel = in_array($_POST['box_label'] ?? '', ['Box', 'Case', 'Pack', 'Carton'], true) ? $_POST['box_label'] : 'Box';
    if ($box < 0 || $box > 100000) {
        respond(['success' => false, 'error' => 'Please enter sensible numbers.'], 422);
    }
    if ($box === 1) {
        respond(['success' => false, 'error' => 'A box of 1 piece is just a piece - leave the box size empty instead.'], 422);
    }
    $find = $conn->prepare("SELECT name, unit FROM inventory_medicines WHERE medicine_id = ?");
    $find->bind_param('i', $medicineId);
    $find->execute();
    $medicine = $find->get_result()->fetch_assoc();
    $find->close();
    if (!$medicine) {
        respond(['success' => false, 'error' => 'Medicine not found.'], 404);
    }
    $boxValue = $box > 0 ? $box : 1;           // the column can't be empty: 1 = no box size
    $update = $conn->prepare("UPDATE inventory_medicines SET units_per_box = ?, units_per_strip = NULL, box_label = ? WHERE medicine_id = ?");
    $update->bind_param('isi', $boxValue, $boxLabel, $medicineId);
    $update->execute();
    $update->close();
    $pack = pack_of(['units_per_box' => $boxValue, 'box_label' => $boxLabel, 'unit' => $medicine['unit']]);
    $means = pack_description($pack) ?: 'Pieces only';
    write_audit_log($conn, $inspectorId, 'staff', 'medicine_packaging', 'catalog', $medicine['name'] . ' packaging: ' . $means . '.');
    respond(['success' => true, 'has_box' => $pack['box'] > 0, 'means' => $means]);
}

respond(['success' => false, 'error' => 'Unknown action.'], 400);
