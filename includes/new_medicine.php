<?php
// includes/new_medicine.php
//
// Donated medicines that are NOT in the catalog yet (2026-12-07,
// sql/donation_new_medicine_2026-12-07.sql). Shared by:
//   staff/receive-donations.php    - the inspector's "New medicine" form
//   staff/inspection-actions.php   - save_donation (validates new lines)
//   pharmacist/receipts-to-confirm.php + receipt-actions.php - "Add to
//                                    catalog" / "Match to existing medicine"
//   includes/inspections.php       - confirm is refused while a line is new
//
// A new line is an inspection_items row with medicine_id NULL and the typed
// new_medicine_name / new_strength / new_form / new_unit / new_units_per_box.
// Catalog names follow the existing pattern "Generic Strength (Form)",
// e.g. "Phenobarbital 60mg (Tablet)" - the form lives in the name (there is
// no form column), so the Form list is read from the names already there.

require_once __DIR__ . '/expiry_scan.php';

/**
 * Dosage forms already used in the catalog: the "(Form)" part of the
 * medicine names, used by at least 2 medicines (one-off typos and brand
 * names in brackets are left out), each in its most common spelling.
 * A spelling 1-2 letters away from a more common form is a typo of it.
 */
function catalog_forms(mysqli $conn): array
{
    $count = [];
    $spell = [];
    $res = $conn->query("SELECT name FROM inventory_medicines");
    while ($res && ($r = $res->fetch_row())) {
        if (!preg_match_all('/\(([A-Za-z][A-Za-z \/-]{2,38})\)/', (string) $r[0], $m)) {
            continue;
        }
        foreach ($m[1] as $raw) {
            $raw = preg_replace('/\s+/', ' ', trim($raw));
            $k = mb_strtolower($raw);
            $count[$k] = ($count[$k] ?? 0) + 1;
            $spell[$k][$raw] = ($spell[$k][$raw] ?? 0) + 1;
        }
    }
    arsort($count);
    $out = [];
    foreach ($count as $k => $n) {
        if ($n < 2) {
            break;
        }
        foreach (array_keys($out) as $kept) {
            if (levenshtein($k, $kept) <= 2) {
                continue 2;
            }
        }
        arsort($spell[$k]);
        $out[$k] = (string) array_key_first($spell[$k]);
    }
    $forms = array_values($out);
    natcasesort($forms);
    return array_values($forms);
}

/** Units new medicines can use (the catalog's controlled list). */
function catalog_units(mysqli $conn): array
{
    $out = [];
    $res = $conn->query("SELECT name FROM medicine_units ORDER BY name");
    while ($res && ($r = $res->fetch_row())) {
        $out[] = (string) $r[0];
    }
    return $out;
}

/** "Amoxicillin" + "500mg" + "Capsule" -> "Amoxicillin 500mg (Capsule)". */
function new_med_display_name(string $generic, ?string $strength, ?string $form): string
{
    $name = trim($generic);
    if (trim((string) $strength) !== '') {
        $name .= ' ' . trim((string) $strength);
    }
    if (trim((string) $form) !== '') {
        $name .= ' (' . trim((string) $form) . ')';
    }
    return $name;
}

/** Collapses spaces, strips control characters. */
function new_med_text($v, int $max): string
{
    $v = preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $v);
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $v)), 0, $max);
}

/**
 * Checks what the inspector typed for a new medicine. Returns
 * [clean array|null, error|null]. Clean keys: generic, strength, form, unit,
 * units_per_box (int|null), name (display name).
 * $forms / $units: the allowed lists (catalog_forms / catalog_units).
 */
function new_med_clean(array $raw, array $forms, array $units): array
{
    $generic = new_med_text($raw['generic'] ?? '', 120);
    $strength = new_med_text($raw['strength'] ?? '', 50);
    $formIn = new_med_text($raw['form'] ?? '', 40);
    $unitIn = new_med_text($raw['unit'] ?? '', 30);
    $boxRaw = trim((string) ($raw['units_per_box'] ?? ''));
    if (mb_strlen($generic) < 2) {
        return [null, 'Enter the generic name of the new medicine.'];
    }
    if ($strength === '') {
        return [null, "Enter the strength of {$generic} (e.g. 500mg)."];
    }
    $form = null;
    foreach ($forms as $f) {
        if (strcasecmp($f, $formIn) === 0) {
            $form = $f;
        }
    }
    if ($form === null) {
        return [null, "Choose the form of {$generic} from the list."];
    }
    $unit = null;
    foreach ($units as $u) {
        if (strcasecmp($u, $unitIn) === 0) {
            $unit = $u;
        }
    }
    if ($unit === null) {
        return [null, "Choose the unit of {$generic} from the list."];
    }
    $box = null;
    if ($boxRaw !== '') {
        if (!preg_match('/^\d{1,5}$/', $boxRaw) || (int) $boxRaw < 1) {
            return [null, "Pcs per box for {$generic}: a whole number from 1 to 99999 (or leave it blank)."];
        }
        $box = (int) $boxRaw;
    }
    return [[
        'generic' => $generic,
        'strength' => $strength,
        'form' => $form,
        'unit' => $unit,
        'units_per_box' => $box,
        'name' => new_med_display_name($generic, $strength, $form),
    ], null];
}

/** The catalog medicine with this exact name (spaces / case ignored), or null. */
function catalog_medicine_by_name(mysqli $conn, string $name): ?array
{
    $key = mb_strtolower(preg_replace('/\s+/u', '', $name));
    $stmt = $conn->prepare("SELECT medicine_id, name FROM inventory_medicines WHERE LOWER(REPLACE(REPLACE(name, ' ', ''), '\t', '')) = ? LIMIT 1");
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * The catalog medicine already using this product code, or null. Compared
 * as GTIN-14 (2026-12-09), so a 1D barcode (13 digits) and the 2D code's
 * GTIN (14 digits) of the same box find the same medicine.
 */
function catalog_medicine_by_code(mysqli $conn, ?string $code): ?array
{
    $key = expiry_gtin14($code);
    if ($key === null) {
        return null;
    }
    $stmt = $conn->prepare("SELECT medicine_id, name, barcode FROM inventory_medicines WHERE LPAD(barcode, 14, '0') = ? LIMIT 1");
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** Display name of an inspection line: the catalog name, else the typed new medicine. */
function inspection_item_name(array $it): string
{
    if (!empty($it['medicine_name'])) {
        return (string) $it['medicine_name'];
    }
    return new_med_display_name((string) ($it['new_medicine_name'] ?? ''), $it['new_strength'] ?? null, $it['new_form'] ?? null);
}

/** True while a line is a new medicine the pharmacist hasn't added or matched yet. */
function inspection_item_unresolved(array $it): bool
{
    return ($it['medicine_id'] ?? null) === null && trim((string) ($it['new_medicine_name'] ?? '')) !== '';
}

/** Shelf life pre-filled by dosage form, as in the Medicine Catalog: tablets / capsules 36, the rest 24. */
function new_med_default_shelf(string $form): int
{
    return preg_match('/tablet|capsule/i', $form) ? 36 : 24;
}

/**
 * Head pharmacist: puts a new-medicine line into the catalog. One
 * transaction: re-checks the line is still new on a waiting donation,
 * creates the medicine (generic found or added in medicine_names) with the
 * pharmacist's fields, links the line. $in: generic, strength, form, unit,
 * units_per_box, barcode, shelf_life_months, minimum_stock, requires_rx.
 * Returns ['ok' => bool, 'error' => string, 'name' => string].
 */
function new_med_add_to_catalog(mysqli $conn, int $itemId, int $pharmacistId, array $in): array
{
    $generic = new_med_text($in['generic'] ?? '', 120);
    $strength = new_med_text($in['strength'] ?? '', 50);
    $form = new_med_text($in['form'] ?? '', 40);
    $unitIn = new_med_text($in['unit'] ?? '', 30);
    $boxRaw = trim((string) ($in['units_per_box'] ?? ''));
    $codeRaw = trim((string) ($in['barcode'] ?? ''));
    $shelfRaw = trim((string) ($in['shelf_life_months'] ?? ''));
    $minRaw = trim((string) ($in['minimum_stock'] ?? ''));
    $rx = ($in['requires_rx'] ?? '1') === '0' ? 0 : 1;

    if (mb_strlen($generic) < 2) {
        return ['ok' => false, 'error' => 'Enter the generic name.', 'name' => ''];
    }
    if ($strength === '') {
        return ['ok' => false, 'error' => 'Enter the strength (e.g. 500mg).', 'name' => ''];
    }
    if ($form === '' || !preg_match('/^[A-Za-z][A-Za-z \/-]{1,39}$/', $form)) {
        return ['ok' => false, 'error' => 'Enter the dosage form (letters only, e.g. Tablet).', 'name' => ''];
    }
    $unit = null;
    foreach (catalog_units($conn) as $u) {
        if (strcasecmp($u, $unitIn) === 0) {
            $unit = $u;
        }
    }
    if ($unit === null) {
        return ['ok' => false, 'error' => 'Choose the unit from the list.', 'name' => ''];
    }
    if ($boxRaw !== '' && (!preg_match('/^\d{1,5}$/', $boxRaw) || (int) $boxRaw < 1)) {
        return ['ok' => false, 'error' => 'Pcs per box: a whole number from 1 to 99999.', 'name' => ''];
    }
    $box = $boxRaw === '' ? 1 : (int) $boxRaw;
    $code = $codeRaw === '' ? null : expiry_clean_gtin($codeRaw);
    if ($codeRaw !== '' && ($code === null || preg_match('/\D/', $codeRaw))) {
        return ['ok' => false, 'error' => 'Product code: 8 to 14 digits (or leave it blank).', 'name' => ''];
    }
    if (!preg_match('/^\d{1,3}$/', $shelfRaw) || (int) $shelfRaw < 1 || (int) $shelfRaw > 120) {
        return ['ok' => false, 'error' => 'Shelf life: 1 to 120 months (from the label or package insert).', 'name' => ''];
    }
    $shelf = (int) $shelfRaw;
    if ($minRaw !== '' && !preg_match('/^\d{1,7}$/', $minRaw)) {
        return ['ok' => false, 'error' => 'Reorder point: a whole number (0 if not set yet).', 'name' => ''];
    }
    $min = (int) $minRaw;
    $name = new_med_display_name($generic, $strength, $form);

    $conn->begin_transaction();
    try {
        $it = new_med_lock_line($conn, $itemId);
        if (($it['expiry_date'] ?? null) !== null && expiry_shelf_problem($it['expiry_date'], $shelf) !== null) {
            $left = expiry_months_left($it['expiry_date']);
            throw new RuntimeException('The box\'s expiry (' . date('M Y', strtotime($it['expiry_date'])) . ") is {$left} months away - longer than a {$shelf}-month shelf life. Check the shelf life on the label, or return the receipt to the inspector.");
        }
        if ($same = catalog_medicine_by_name($conn, $name)) {
            throw new RuntimeException("{$same['name']} is already in the catalog - use \"Match to existing medicine\" instead.");
        }
        if ($code !== null && ($owner = catalog_medicine_by_code($conn, $code))) {
            throw new RuntimeException("Product code {$code} already belongs to {$owner['name']} - if it is the same medicine, use \"Match to existing medicine\".");
        }
        // The generic (medicine_names) is shared by every strength / form.
        $g = $conn->prepare("SELECT generic_id FROM medicine_names WHERE LOWER(name) = LOWER(?) LIMIT 1 FOR UPDATE");
        $g->bind_param('s', $generic);
        $g->execute();
        $genericId = (int) ($g->get_result()->fetch_row()[0] ?? 0);
        $g->close();
        if ($genericId === 0) {
            $g = $conn->prepare("INSERT INTO medicine_names (name) VALUES (?)");
            $g->bind_param('s', $generic);
            $g->execute();
            $genericId = (int) $g->insert_id;
            $g->close();
        }
        $note = 'Confirmed by pharmacist ' . date('M j, Y');
        $ins = $conn->prepare(
            "INSERT INTO inventory_medicines (generic_id, name, strength, unit, requires_rx, rx_note, barcode, units_per_box, current_stock, minimum_stock, shelf_life_months)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)"
        );
        $ins->bind_param('isssissiii', $genericId, $name, $strength, $unit, $rx, $note, $code, $box, $min, $shelf);
        $ins->execute();
        $medicineId = (int) $ins->insert_id;
        $ins->close();
        $up = $conn->prepare("UPDATE inspection_items SET medicine_id = ?, new_resolution = 'added' WHERE item_id = ? AND medicine_id IS NULL");
        $up->bind_param('ii', $medicineId, $itemId);
        $up->execute();
        $up->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        $msg = ($e instanceof RuntimeException && !($e instanceof mysqli_sql_exception)) ? $e->getMessage() : 'Could not add the medicine. Please try again.';
        return ['ok' => false, 'error' => $msg, 'name' => ''];
    }
    require_once __DIR__ . '/audit_log.php';
    write_audit_log(
        $conn,
        $pharmacistId,
        'pharmacist',
        'medicine_added',
        'catalog',
        "Added {$name} to the catalog from donation {$it['iar_no']} (unit {$unit}, {$box} per box, shelf life {$shelf} months" . ($code !== null ? ", product code {$code}" : '') . ').'
    );
    return ['ok' => true, 'error' => '', 'name' => $name];
}

/**
 * Head pharmacist: the "new" medicine is really one already in the catalog
 * (typo / duplicate). Links the line to it after the same checks the
 * inspector's send runs (shelf life, lot already in stock). The box's
 * product code is saved to that medicine on confirm, if it has none yet.
 * Returns ['ok' => bool, 'error' => string, 'name' => string, 'note' => string].
 */
function new_med_match(mysqli $conn, int $itemId, int $pharmacistId, int $medicineId): array
{
    $conn->begin_transaction();
    try {
        $it = new_med_lock_line($conn, $itemId);
        $stmt = $conn->prepare("SELECT medicine_id, name, barcode, shelf_life_months FROM inventory_medicines WHERE medicine_id = ?");
        $stmt->bind_param('i', $medicineId);
        $stmt->execute();
        $med = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$med) {
            throw new RuntimeException('Choose the medicine from the list.');
        }
        $code = expiry_clean_gtin($it['gtin'] ?? null);
        if ($code !== null && ($owner = catalog_medicine_by_code($conn, $code)) && (int) $owner['medicine_id'] !== (int) $med['medicine_id']) {
            throw new RuntimeException("This box's product code {$code} belongs to {$owner['name']}, not {$med['name']}. Match it to {$owner['name']}, or return the receipt to the inspector.");
        }
        $problems = expiry_send_problems($conn, [
            'label' => $med['name'],
            'medicine_id' => (int) $med['medicine_id'],
            'accepted' => (int) $it['qty_accepted'],
            'expiry' => $it['expiry_date'],
            'source' => $it['expiry_source'],
            'lot' => $it['mfr_lot_no'],
            'shelf' => $med['shelf_life_months'] !== null ? (int) $med['shelf_life_months'] : null,
        ]);
        if ($problems) {
            throw new RuntimeException(implode(' ', $problems) . '. Return the receipt to the inspector, or update the shelf life in the Medicine Catalog first.');
        }
        $up = $conn->prepare("UPDATE inspection_items SET medicine_id = ?, new_resolution = 'matched' WHERE item_id = ? AND medicine_id IS NULL");
        $up->bind_param('ii', $medicineId, $itemId);
        $up->execute();
        $up->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        $msg = ($e instanceof RuntimeException && !($e instanceof mysqli_sql_exception)) ? $e->getMessage() : 'Could not match the medicine. Please try again.';
        return ['ok' => false, 'error' => $msg, 'name' => '', 'note' => ''];
    }
    $typed = new_med_display_name((string) $it['new_medicine_name'], $it['new_strength'], $it['new_form']);
    $note = '';
    if ($code !== null && ($med['barcode'] ?? '') !== '' && expiry_gtin14($med['barcode']) !== expiry_gtin14($code)) {
        $note = " {$med['name']} keeps its product code {$med['barcode']}; this box's code {$code} isn't saved.";
    }
    require_once __DIR__ . '/audit_log.php';
    write_audit_log($conn, $pharmacistId, 'pharmacist', 'new_medicine_matched', 'inspection', "{$it['iar_no']}: \"{$typed}\" matched to {$med['name']} (already in the catalog).");
    return ['ok' => true, 'error' => '', 'name' => $med['name'], 'note' => $note];
}

/** Locks a new-medicine line of a waiting donation (inside a transaction), or throws. */
function new_med_lock_line(mysqli $conn, int $itemId): array
{
    $stmt = $conn->prepare(
        "SELECT ii.*, i.status, i.type, i.iar_no FROM inspection_items ii
         JOIN inspections i ON i.inspection_id = ii.inspection_id
         WHERE ii.item_id = ? FOR UPDATE"
    );
    $stmt->bind_param('i', $itemId);
    $stmt->execute();
    $it = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$it || $it['type'] !== 'donation' || $it['status'] !== 'waiting') {
        throw new RuntimeException('This receipt is no longer waiting for confirmation.');
    }
    if (!inspection_item_unresolved($it)) {
        throw new RuntimeException('That line was already added to the catalog or matched.');
    }
    return $it;
}
