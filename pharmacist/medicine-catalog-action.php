<?php
// pharmacist/medicine-catalog-action.php
// Manages the controlled Unit list used by the Medicine Catalog and
// Record Stock Batch pages. Medicine + batch creation itself lives in
// record-stock-batch-actions.php.
//
// CATEGORY RETIRED: this endpoint used to also manage medicine_categories
// (add_category/remove_category). The pharmacy only manages medicine
// stock (no equipment/supplies in the real inventory), and clinical
// category was never functionally used beyond an equipment/supplies
// exclusion — see the migration dropping medicine_categories and
// medicine_names.category. Units are still tracked, so that half of
// this endpoint is unchanged.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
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

$submittedToken = $_POST['csrf_token'] ?? '';
$expectedToken = $_SESSION['csrf_token'] ?? '';
if ($expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    respond(['success' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
}

$action = $_POST['action'] ?? '';
$pharmacistId = (int) $_SESSION['user_id'];

function catalogName(string $value, int $maxLength): string
{
    $value = trim($value);
    if ($value === '' || strlen($value) > $maxLength) {
        respond(['success' => false, 'error' => 'Enter a valid catalog name.'], 422);
    }
    return $value;
}

if ($action === 'add_unit') {
    $name = catalogName($_POST['name'] ?? '', 30);

    $check = $conn->prepare("SELECT unit_id FROM medicine_units WHERE LOWER(name) = LOWER(?) LIMIT 1");
    $check->bind_param('s', $name);
    $check->execute();
    $exists = $check->get_result()->fetch_assoc();
    $check->close();
    if ($exists) {
        respond(['success' => false, 'error' => 'That entry already exists.'], 422);
    }

    $insert = $conn->prepare("INSERT INTO medicine_units (name) VALUES (?)");
    $insert->bind_param('s', $name);
    try {
        $insert->execute();
    } catch (Throwable $e) {
        $insert->close();
        respond(['success' => false, 'error' => 'Could not add that entry.'], 500);
    }
    $insert->close();
    write_audit_log($conn, $pharmacistId, 'pharmacist', 'unit_added', 'medicine_catalog', "Added unit '{$name}'.");
    respond(['success' => true, 'message' => 'Unit added.']);
}

if ($action === 'remove_unit') {
    $id = (int) ($_POST['id'] ?? 0);
    if ($id <= 0) {
        respond(['success' => false, 'error' => 'Invalid catalog entry.'], 422);
    }

    $lookup = $conn->prepare("SELECT name FROM medicine_units WHERE unit_id = ?");
    $lookup->bind_param('i', $id);
    $lookup->execute();
    $entry = $lookup->get_result()->fetch_assoc();
    $lookup->close();
    if (!$entry) respond(['success' => false, 'error' => 'Unit not found.'], 404);

    $used = $conn->prepare("SELECT COUNT(*) AS total FROM inventory_medicines WHERE LOWER(unit) = LOWER(?)");
    $used->bind_param('s', $entry['name']);
    $used->execute();
    $usageCount = (int) $used->get_result()->fetch_assoc()['total'];
    $used->close();
    if ($usageCount > 0) {
        respond(['success' => false, 'error' => 'This entry is in use by existing medicines and cannot be removed.'], 409);
    }

    $delete = $conn->prepare("DELETE FROM medicine_units WHERE unit_id = ?");
    $delete->bind_param('i', $id);
    $delete->execute();
    $delete->close();
    write_audit_log($conn, $pharmacistId, 'pharmacist', 'unit_removed', 'medicine_catalog', "Removed unit '{$entry['name']}'.");
    respond(['success' => true, 'message' => 'Unit removed.']);
}

// Prescription classification (2026-10-01): Rx (needs a prescription, gets
// the Rx symbol on the reseta) or OTC. Saving it counts as the pharmacist's
// confirmation, so a "To confirm" note is replaced.
if ($action === 'set_rx') {
    $medicineId = (int) ($_POST['medicine_id'] ?? 0);
    $requiresRx = ($_POST['requires_rx'] ?? '') === '0' ? 0 : 1;
    $find = $conn->prepare("SELECT name FROM inventory_medicines WHERE medicine_id = ?");
    $find->bind_param('i', $medicineId);
    $find->execute();
    $medicine = $find->get_result()->fetch_assoc();
    $find->close();
    if (!$medicine) {
        respond(['success' => false, 'error' => 'Medicine not found.'], 404);
    }
    $note = 'Confirmed by pharmacist ' . date('M j, Y');
    $update = $conn->prepare("UPDATE inventory_medicines SET requires_rx = ?, rx_note = ? WHERE medicine_id = ?");
    $update->bind_param('isi', $requiresRx, $note, $medicineId);
    $update->execute();
    $update->close();
    write_audit_log(
        $conn,
        $pharmacistId,
        'pharmacist',
        'medicine_rx_class',
        'catalog',
        $medicine['name'] . ' set to ' . ($requiresRx ? 'prescription-only (Rx)' : 'over-the-counter (OTC)') . '.'
    );
    respond(['success' => true, 'requires_rx' => $requiresRx, 'note' => $note]);
}

// Shelf life + product code (2026-10-14, 057_expiry_from_box.sql): shelf
// life in months (1-120, blank = not checked) and the product code (GTIN,
// 8-14 digits; a GTIN-14 starting with 0 is kept as its EAN-13). One product
// code belongs to one medicine.
if ($action === 'set_shelf') {
    require_once '../includes/expiry_scan.php';
    $medicineId = (int) ($_POST['medicine_id'] ?? 0);
    $shelfRaw = trim((string) ($_POST['shelf_life_months'] ?? ''));
    if ($shelfRaw !== '' && (!preg_match('/^\d{1,3}$/', $shelfRaw) || (int) $shelfRaw < 1 || (int) $shelfRaw > 120)) {
        respond(['success' => false, 'error' => 'Shelf life: 1 to 120 months.'], 422);
    }
    $shelf = $shelfRaw === '' ? null : (int) $shelfRaw;
    $codeRaw = trim((string) ($_POST['barcode'] ?? ''));
    $code = $codeRaw === '' ? null : expiry_clean_gtin($codeRaw);
    if ($codeRaw !== '' && ($code === null || preg_match('/\D/', $codeRaw))) {
        respond(['success' => false, 'error' => 'Product code: 8 to 14 digits.'], 422);
    }
    $find = $conn->prepare("SELECT name, shelf_life_months, barcode FROM inventory_medicines WHERE medicine_id = ?");
    $find->bind_param('i', $medicineId);
    $find->execute();
    $medicine = $find->get_result()->fetch_assoc();
    $find->close();
    if (!$medicine) {
        respond(['success' => false, 'error' => 'Medicine not found.'], 404);
    }
    if ($code !== null) {
        $dup = $conn->prepare("SELECT name FROM inventory_medicines WHERE barcode = ? AND medicine_id <> ? LIMIT 1");
        $dup->bind_param('si', $code, $medicineId);
        $dup->execute();
        $other = $dup->get_result()->fetch_row();
        $dup->close();
        if ($other) {
            respond(['success' => false, 'error' => 'Already used by ' . $other[0] . '.'], 409);
        }
    }
    $update = $conn->prepare("UPDATE inventory_medicines SET shelf_life_months = ?, barcode = ? WHERE medicine_id = ?");
    $update->bind_param('isi', $shelf, $code, $medicineId);
    $update->execute();
    $update->close();
    $changes = [];
    if ((string) $medicine['shelf_life_months'] !== (string) $shelf) {
        $changes[] = 'shelf life ' . ($shelf === null ? 'cleared' : $shelf . ' months');
    }
    if ((string) $medicine['barcode'] !== (string) $code) {
        $changes[] = 'product code ' . ($code ?? 'cleared');
    }
    if ($changes) {
        write_audit_log($conn, $pharmacistId, 'pharmacist', 'medicine_shelf_life', 'catalog', $medicine['name'] . ': ' . implode(', ', $changes) . '.');
    }
    respond(['success' => true, 'shelf_life_months' => $shelf, 'barcode' => $code]);
}

// Recommended dosing moved to doctor/recommended-dosing-actions.php (2026-10-06): doctors only.

// Packaging moved to the Storage Inspector (2026-10-10): staff/packaging-actions.php.

respond(['success' => false, 'error' => 'Unknown action.'], 400);
