<?php
// staff/inspection-actions.php
// Storage Inspector saves (2026-10-07, 052_storage_inspector.sql). JSON.
//   save_po_inspection - a delivery inspection against an approved PR (PO no.
//                        typed from the paper PO), as a draft or sent to the
//                        pharmacist ("waiting"). Stock is NOT credited here;
//                        the pharmacist confirms first.
//                        2026-10-09: per line only Received, Expiry and
//                        Condition (Requested / Variance are worked out).
//   2026-10-14 (057_expiry_from_box.sql): the expiry comes from the box -
//   scanned (GS1 2D code) or Month / Year picked from the label (saved as the
//   month's last day); never typed. Each line also carries the manufacturer's
//   lot no. and the product code read from the box. "Send" is refused while a
//   line going into stock has no expiry, an expiry longer than the medicine's
//   shelf life, or a lot already in stock with another expiry
//   (includes/expiry_scan.php). Save draft is always allowed.
//   2026-12-07 (sql/donation_new_medicine_2026-12-07.sql): save_donation also
//   takes NEW medicines (not in the catalog yet) - saved without a
//   medicine_id for the pharmacist to add or match; no shelf-life check for
//   them. Product codes scanned on donations reach the catalog on confirm.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('storage_inspector');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/audit_log.php';
require_once '../includes/notifications.php';
require_once '../includes/inspections.php';
require_once '../includes/expiry_scan.php';
require_once '../includes/new_medicine.php';

header('Content-Type: application/json');

function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'error' => 'Method not allowed.'], 405);
}
$submitted = (string) ($_POST['csrf_token'] ?? '');
$expected = (string) ($_SESSION['csrf_token'] ?? '');
if ($expected === '' || !hash_equals($expected, $submitted)) {
    respond(['success' => false, 'error' => 'Your session expired. Please reload the page.'], 403);
}

$inspectorId = (int) $_SESSION['user_id'];
$action = $_POST['action'] ?? '';

function valid_ymd(string $v): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v;
}

/**
 * A line's expiry as sent by the page: [expiry|null, source|null, lot|null, gtin|null].
 * No source = no expiry (it can't be typed any more); a label pick is the
 * last day of its month.
 */
function line_expiry(array $raw): array
{
    $source = in_array($raw['expiry_source'] ?? '', ['scanned', 'label'], true) ? $raw['expiry_source'] : null;
    $expiry = valid_ymd((string) ($raw['expiry_date'] ?? '')) ? (string) $raw['expiry_date'] : null;
    if ($source === null || $expiry === null) {
        $source = $expiry = null;
    } elseif ($source === 'label') {
        $expiry = expiry_month_end($expiry);
        // 2026-10-17: a month / year picked from the label can't be in a past
        // year (the page only lists this year onward) - treated as not picked.
        if ((int) substr($expiry, 0, 4) < (int) date('Y')) {
            $source = $expiry = null;
        }
    }
    // 2026-12-09: the product code is kept whatever the source - an ordinary
    // barcode gives the code, the label the expiry ("Picked from label").
    $gtin = expiry_clean_gtin($raw['gtin'] ?? '');
    return [$expiry, $source, expiry_clean_lot($raw['lot_no'] ?? null), $gtin];
}

/** The orange "can't send yet" message. */
function send_blocked(array $problems): void
{
    respond([
        'success' => false,
        'blocked' => $problems,
        'error' => "Can't send to the pharmacist yet:\n- " . implode("\n- ", $problems) . "\nFix these, or Save draft. If the box is right and the medicine really lasts longer, ask the pharmacist to update its shelf life in the Medicine Catalog."
    ], 422);
}

if ($action === 'save_po_inspection') {
    $p = json_decode((string) ($_POST['payload'] ?? ''), true);
    if (!is_array($p)) {
        respond(['success' => false, 'error' => 'Nothing to save.'], 422);
    }
    $submit = ($p['mode'] ?? '') === 'submit';
    // Deliveries are inspected against the approved PR; the PO is paper
    // (issued outside GabayMed), so its number and the supplier are typed.
    $prId = (int) ($p['pr_id'] ?? 0);
    $poNo = mb_substr(trim((string) ($p['po_no'] ?? '')), 0, 40);
    $supplier = mb_substr(trim((string) ($p['supplier'] ?? '')), 0, 150);
    $inspectionId = (int) ($p['inspection_id'] ?? 0);
    $drNo = mb_substr(trim((string) ($p['dr_no'] ?? '')), 0, 60);
    $invoiceNo = mb_substr(trim((string) ($p['invoice_no'] ?? '')), 0, 60);
    $deliveredDate = (string) ($p['delivered_date'] ?? '');
    $checklist = array_values(array_intersect(array_keys(INSPECTION_CHECKLIST), (array) ($p['checklist'] ?? [])));

    if (!valid_ymd($deliveredDate) || $deliveredDate > date('Y-m-d') || $deliveredDate < date('Y') . '-01-01') {
        $m = 'Enter the date delivered: from Jan 1, ' . date('Y') . ' up to today.';
        // 'fields': the page marks those boxes red (ids on inspect-deliveries.php).
        respond(['success' => false, 'error' => $m, 'fields' => ['deliveredDate' => $m]], 422);
    }
    if ($submit && ($poNo === '' || $supplier === '')) {
        $m = 'Enter the PO no. (from the hardcopy PO) and the supplier.';
        respond(['success' => false, 'error' => $m, 'fields' => array_filter(['poNo' => $poNo === '' ? $m : null, 'supplier' => $supplier === '' ? $m : null])], 422);
    }
    if ($submit && $drNo === '') {
        $m = 'Enter the Delivery Receipt (DR) number.';
        respond(['success' => false, 'error' => $m, 'fields' => ['drNo' => $m]], 422);
    }
    if ($submit && count($checklist) !== count(INSPECTION_CHECKLIST)) {
        respond(['success' => false, 'error' => 'Tick every item of the inspection checklist before sending.'], 422);
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("SELECT pr_id, pr_no, status, received_at FROM purchase_requests WHERE pr_id = ? FOR UPDATE");
        $stmt->bind_param('i', $prId);
        $stmt->execute();
        $pr = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$pr || $pr['status'] !== 'approved' || $pr['received_at'] !== null) {
            throw new RuntimeException('That purchase request is no longer open for delivery (not approved, or already received).');
        }
        $po = ['po_no' => $poNo !== '' ? $poNo : $pr['pr_no'], 'supplier_name' => $supplier];
        $stmt = $conn->prepare("SELECT inspection_id, status FROM inspections WHERE pr_id = ? AND type = 'po' AND status IN ('draft','waiting','returned') FOR UPDATE");
        $stmt->bind_param('i', $prId);
        $stmt->execute();
        $openRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($openRows as $o) {
            if ($o['status'] === 'waiting') {
                throw new RuntimeException('This delivery is already with the pharmacist for confirmation.');
            }
            if ($inspectionId === 0) {
                $inspectionId = (int) $o['inspection_id']; // continue, never duplicate
            }
        }

        $poItems = [];
        foreach (inspection_pr_items($conn, $prId) as $it) {
            $poItems[(int) $it['pri_id']] = $it;
        }

        // 2026-10-09: Requested / Received / Variance + Condition. No lot no.,
        // rejected or problem is typed: what goes into stock is the Received
        // count when the condition adds to stock (INSPECTION_CONDITIONS),
        // nothing otherwise. Excess pieces go in with the rest.
        $lines = [];
        $blocked = [];
        $anyAccepted = false;
        $partial = false;
        $soon = date('Y-m-d', strtotime('+12 months'));
        foreach ((array) ($p['items'] ?? []) as $raw) {
            $poiId = (int) ($raw['pri_id'] ?? 0);
            if (!isset($poItems[$poiId]) || $poItems[$poiId]['outstanding'] <= 0) {
                throw new RuntimeException('One of the items does not belong to this purchase request. Please reload the page.');
            }
            $it = $poItems[$poiId];
            $label = $it['label'];
            if ($it['medicine_id'] === null) {
                throw new RuntimeException("{$label} isn't linked to the medicine catalog yet - ask the pharmacist to add it first.");
            }
            $requested = (int) $it['outstanding'];
            $receivedRaw = trim((string) ($raw['received'] ?? ''));
            if ($receivedRaw === '' && $submit) {
                throw new RuntimeException("Enter how many of {$label} were received (0 if none).");
            }
            if ($receivedRaw !== '' && !preg_match('/^\d{1,7}$/', $receivedRaw)) {
                throw new RuntimeException("The received quantity for {$label} must be a whole number.");
            }
            $received = (int) $receivedRaw;
            [$expiry, $source, $mfrLot, $gtin] = line_expiry($raw);
            $condition = array_key_exists($raw['condition'] ?? '', INSPECTION_CONDITIONS) ? $raw['condition'] : 'good';
            // An expiry under 12 months on a Good line is flagged as short expiry.
            if ($condition === 'good' && $expiry !== null && $expiry >= date('Y-m-d') && $expiry < $soon) {
                $condition = 'short_expiry';
            }
            // A box whose product code belongs to another catalog medicine
            // (2026-12-18): not this line's medicine, unless the line is marked
            // as the wrong item / strength (then its code is never learned).
            if ($gtin !== null && INSPECTION_CONDITIONS[$condition][2] !== 'wrong') {
                $owner = catalog_medicine_by_code($conn, $gtin);
                if ($owner && (int) $owner['medicine_id'] !== (int) $it['medicine_id']) {
                    throw new RuntimeException("Product code {$gtin} belongs to {$owner['name']}, not {$label} - check the box and scan it again, or set the line's condition to \"Wrong item\".");
                }
            }
            $adds = inspection_condition_adds($condition);
            $accepted = $adds ? $received : 0;
            $rejected = $received - $accepted;
            if ($submit && $accepted > 0) {
                if ($expiry !== null && $expiry < date('Y-m-d')) {
                    throw new RuntimeException("{$label} has already expired - set its condition to \"Expired / Near expiry\".");
                }
                $blocked = array_merge($blocked, expiry_send_problems($conn, [
                    'label' => $label,
                    'medicine_id' => (int) $it['medicine_id'],
                    'accepted' => $accepted,
                    'expiry' => $expiry,
                    'source' => $source,
                    'lot' => $mfrLot,
                    'shelf' => $it['shelf_life_months'] !== null ? (int) $it['shelf_life_months'] : null,
                ]));
            }
            // Problem filed for the reports: the condition's, else the variance.
            $problem = INSPECTION_CONDITIONS[$condition][2];
            if ($problem === null && $receivedRaw !== '' && $received !== $requested) {
                $problem = $received < $requested ? 'short' : 'excess';
            }
            $note = $condition !== 'good' ? inspection_condition_label($condition) : null;
            if ($accepted > 0) {
                $anyAccepted = true;
            }
            if ($received < $requested || $rejected > 0) {
                $partial = true;
            }
            $lines[] = [$poiId, (int) $it['medicine_id'], $requested, $received, $accepted, $rejected, $problem, $note, null, $expiry, $condition, $it['unit_price_estimated'] !== null ? (float) $it['unit_price_estimated'] : null, $mfrLot, $source, $gtin];
        }
        if ($blocked) {
            $conn->rollback();
            send_blocked($blocked);
        }
        if (!$lines) {
            throw new RuntimeException('There are no items to inspect.');
        }
        if ($submit && !$anyAccepted) {
            throw new RuntimeException('Nothing was accepted. If the whole delivery was refused, tell the pharmacist instead of sending an empty receipt.');
        }

        $status = $submit ? 'waiting' : 'draft';
        $result = $partial ? 'partial' : 'complete';
        $checkStr = implode(',', $checklist);
        if ($inspectionId > 0) {
            $stmt = $conn->prepare(
                "UPDATE inspections SET po_no = ?, supplier_name = ?, dr_no = ?, invoice_no = ?, delivered_date = ?, checklist = ?, result = ?, status = ?,
                        inspected_by = ?, inspected_at = " . ($submit ? 'NOW()' : 'inspected_at') . "
                 WHERE inspection_id = ? AND pr_id = ? AND status IN ('draft','returned')"
            );
            $poNoValue = $poNo !== '' ? $poNo : null;
            $supplierValue = $supplier !== '' ? $supplier : null;
            $stmt->bind_param('ssssssssiii', $poNoValue, $supplierValue, $drNo, $invoiceNo, $deliveredDate, $checkStr, $result, $status, $inspectorId, $inspectionId, $prId);
            $stmt->execute();
            if ($stmt->affected_rows < 0) {
                throw new RuntimeException('Could not update the inspection.');
            }
            $stmt->close();
            $iarNo = $conn->query("SELECT iar_no FROM inspections WHERE inspection_id = " . (int) $inspectionId)->fetch_row()[0];
            $del = $conn->prepare("DELETE FROM inspection_items WHERE inspection_id = ?");
            $del->bind_param('i', $inspectionId);
            $del->execute();
            $del->close();
        } else {
            $iarNo = inspection_next_iar($conn);
            $stmt = $conn->prepare(
                "INSERT INTO inspections (iar_no, type, pr_id, po_no, supplier_name, dr_no, invoice_no, delivered_date, checklist, result, status, inspected_by, inspected_at)
                 VALUES (?, 'po', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, " . ($submit ? 'NOW()' : 'NULL') . ")"
            );
            $poNoValue = $poNo !== '' ? $poNo : null;
            $supplierValue = $supplier !== '' ? $supplier : null;
            $stmt->bind_param('sissssssssi', $iarNo, $prId, $poNoValue, $supplierValue, $drNo, $invoiceNo, $deliveredDate, $checkStr, $result, $status, $inspectorId);
            $stmt->execute();
            $inspectionId = (int) $stmt->insert_id;
            $stmt->close();
        }
        $ins = $conn->prepare(
            "INSERT INTO inspection_items (inspection_id, pri_id, medicine_id, qty_ordered, qty_delivered, qty_accepted, qty_rejected, problem_type, problem_note, lot_no, mfr_lot_no, expiry_date, expiry_source, gtin, item_condition, unit_price)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($lines as $l) {
            $ins->bind_param('iiiiiiissssssssd', $inspectionId, $l[0], $l[1], $l[2], $l[3], $l[4], $l[5], $l[6], $l[7], $l[8], $l[12], $l[9], $l[13], $l[14], $l[10], $l[11]);
            $ins->execute();
            // The product code goes to the catalog when the pharmacist
            // confirms (2026-12-18, as donations: inspection_confirm()), not
            // on every save - a draft or a "Wrong item" line taught it too early.
        }
        $ins->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        respond(['success' => false, 'error' => $e instanceof RuntimeException ? $e->getMessage() : 'Could not save. Please try again.'], 422);
    }

    if ($submit) {
        write_audit_log(
            $conn,
            $inspectorId,
            'staff',
            'po_inspected',
            'inspection',
            "{$iarNo}: inspected the delivery of {$pr['pr_no']} (PO {$po['po_no']}, {$po['supplier_name']}) - " . ($result === 'partial' ? 'partial delivery' : 'complete') . ', sent to the pharmacist.'
        );
        $ph = $conn->query("SELECT user_id FROM users WHERE role = 'pharmacist' AND (status IS NULL OR status = 'active')");
        while ($ph && ($r = $ph->fetch_row())) {
            create_notification($conn, (int) $r[0], "{$iarNo}: delivery of {$pr['pr_no']} (PO {$po['po_no']}) inspected - please confirm before it goes into stock.", 'receipts-to-confirm.php', 'warning');
        }
        $_SESSION['inspection_flash'] = ['type' => 'success', 'message' => "{$iarNo} sent to the pharmacist for confirmation."];
        respond(['success' => true, 'redirect' => 'inspect-deliveries.php', 'inspection_id' => $inspectionId, 'iar_no' => $iarNo]);
    }
    $_SESSION['inspection_flash'] = ['type' => 'success', 'message' => "Draft {$iarNo} saved."];
    respond(['success' => true, 'redirect' => 'inspect-deliveries.php?inspection_id=' . $inspectionId . '#inspectForm', 'inspection_id' => $inspectionId, 'iar_no' => $iarNo]);
}

if ($action === 'save_donation') {
    // Donated medicines (no PO): same inspection, then the pharmacist confirms.
    $p = json_decode((string) ($_POST['payload'] ?? ''), true);
    if (!is_array($p)) {
        respond(['success' => false, 'error' => 'Nothing to save.'], 422);
    }
    $submit = ($p['mode'] ?? '') === 'submit';
    $inspectionId = (int) ($p['inspection_id'] ?? 0);
    $donor = mb_substr(trim((string) ($p['donor'] ?? '')), 0, 150);
    $ref = mb_substr(trim((string) ($p['donation_ref'] ?? '')), 0, 60);
    $date = (string) ($p['received_date'] ?? '');
    $checklist = array_values(array_intersect(array_keys(DONATION_CHECKLIST), (array) ($p['checklist'] ?? [])));
    if ($donor === '') {
        $m = 'Enter who donated the medicines.';
        // 'fields': the page marks those boxes red (ids on receive-donations.php).
        respond(['success' => false, 'error' => $m, 'fields' => ['donor' => $m]], 422);
    }
    if (!valid_ymd($date) || $date > date('Y-m-d') || $date < date('Y') . '-01-01') {
        $m = 'Enter the date received: from Jan 1, ' . date('Y') . ' up to today.';
        respond(['success' => false, 'error' => $m, 'fields' => ['receivedDate' => $m]], 422);
    }
    if ($submit && $ref === '') {
        $m = 'Enter the deed of donation / reference no.';
        respond(['success' => false, 'error' => $m, 'fields' => ['donationRef' => $m]], 422);
    }
    if ($submit && count($checklist) !== count(DONATION_CHECKLIST)) {
        respond(['success' => false, 'error' => 'Tick every item of the inspection checklist before sending.'], 422);
    }

    // 2026-10-10: bulk, like the old Manual Stock - one row per ticked
    // medicine with Received, Expiry and Condition only (no lot no.,
    // rejected or problem). The condition decides what goes into stock
    // (INSPECTION_CONDITIONS), same as Inspect Deliveries.
    // 2026-12-07: a line is either a catalog medicine (medicine_id) or a NEW
    // medicine not in the catalog yet ('new' => generic / strength / form /
    // unit / units_per_box, includes/new_medicine.php), saved without a
    // medicine_id for the pharmacist to add to the catalog or match. A
    // scanned product code must not belong to another medicine, and a
    // medicine that already has a different code can't take this one (stops
    // wrong links). The code is written to the catalog when the pharmacist
    // confirms (inspection_confirm), not here.
    $lines = [];
    $blocked = [];
    $anyAccepted = false;
    $partial = false;
    $seen = [];
    $codeTo = []; // product code => the line it was linked to in this donation
    $forms = $units = null;
    $soon = date('Y-m-d', strtotime('+12 months'));
    foreach ((array) ($p['items'] ?? []) as $raw) {
        $medId = (int) ($raw['medicine_id'] ?? 0);
        $new = null;
        [$expiry, $source, $mfrLot, $gtin] = line_expiry($raw);
        if ($medId === 0 && is_array($raw['new'] ?? null)) {
            $forms ??= catalog_forms($conn);
            $units ??= catalog_units($conn);
            [$new, $err] = new_med_clean($raw['new'], $forms, $units);
            if ($new === null) {
                respond(['success' => false, 'error' => $err], 422);
            }
            if ($same = catalog_medicine_by_name($conn, $new['name'])) {
                respond(['success' => false, 'error' => "{$same['name']} is already in the catalog - remove the New medicine row and pick it from the catalog instead."], 422);
            }
            if ($gtin !== null && ($owner = catalog_medicine_by_code($conn, $gtin))) {
                respond(['success' => false, 'error' => "Product code {$gtin} already belongs to {$owner['name']} - remove the New medicine row and scan the box again."], 422);
            }
            $med = ['name' => $new['name'], 'shelf_life_months' => null];
            $medKey = 'new:' . mb_strtolower($new['name']);
        } else {
            $stmt = $conn->prepare("SELECT name, shelf_life_months, barcode FROM inventory_medicines WHERE medicine_id = ?");
            $stmt->bind_param('i', $medId);
            $stmt->execute();
            $med = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$med) {
                respond(['success' => false, 'error' => 'Choose each medicine from the list (it must be in the medicine catalog).'], 422);
            }
            if ($gtin !== null) {
                $owner = catalog_medicine_by_code($conn, $gtin);
                if ($owner && (int) $owner['medicine_id'] !== $medId) {
                    respond(['success' => false, 'error' => "Product code {$gtin} belongs to {$owner['name']}, not {$med['name']} - check the box and scan it again."], 422);
                }
                $own = expiry_clean_gtin($med['barcode']);
                if ($own !== null && expiry_gtin14($own) !== expiry_gtin14($gtin)) {
                    respond(['success' => false, 'error' => "{$med['name']} has another product code ({$own}) - this box ({$gtin}) can't be linked to it."], 422);
                }
            }
            $medKey = (string) $medId;
        }
        $label = $med['name'];
        if ($gtin !== null) {
            $codeKey = expiry_gtin14($gtin);
            if (isset($codeTo[$codeKey]) && $codeTo[$codeKey] !== $medKey) {
                respond(['success' => false, 'error' => "Product code {$gtin} is linked to two different medicines in this donation - check the boxes."], 422);
            }
            $codeTo[$codeKey] = $medKey;
        }
        // 2026-10-14: the same medicine may come in boxes from different lots -
        // one row per lot. The same lot twice should be one row.
        $seenKey = $medKey . '|' . strtoupper((string) $mfrLot);
        if (isset($seen[$seenKey])) {
            respond(['success' => false, 'error' => "{$label} is listed twice" . ($mfrLot !== null ? " with lot {$mfrLot}" : ' without a lot no.') . ' - combine them into one row, or enter each row\'s lot no.'], 422);
        }
        $seen[$seenKey] = true;
        $receivedRaw = trim((string) ($raw['received'] ?? ''));
        if ($receivedRaw === '' && !$submit) {
            $receivedRaw = '0';
        }
        if (!preg_match('/^\d{1,7}$/', $receivedRaw) || ($submit && (int) $receivedRaw <= 0)) {
            respond(['success' => false, 'error' => "Enter how many of {$label} were received."], 422);
        }
        $received = (int) $receivedRaw;
        $condition = array_key_exists($raw['condition'] ?? '', INSPECTION_CONDITIONS) ? $raw['condition'] : 'good';
        // Less than 12 months left on a Good line: flagged as short expiry (WHO donation guidance).
        if ($condition === 'good' && $expiry !== null && $expiry >= date('Y-m-d') && $expiry < $soon) {
            $condition = 'short_expiry';
        }
        $accepted = inspection_condition_adds($condition) ? $received : 0;
        $rejected = $received - $accepted;
        if ($submit && $accepted > 0) {
            if ($expiry !== null && $expiry < date('Y-m-d')) {
                respond(['success' => false, 'error' => "{$label} has already expired - set its condition to \"Expired / Near expiry\"."], 422);
            }
            $blocked = array_merge($blocked, expiry_send_problems($conn, [
                'label' => $label,
                'medicine_id' => $medId,
                'accepted' => $accepted,
                'expiry' => $expiry,
                'source' => $source,
                'lot' => $mfrLot,
                'shelf' => $med['shelf_life_months'] !== null ? (int) $med['shelf_life_months'] : null,
            ]));
        }
        $problem = INSPECTION_CONDITIONS[$condition][2];
        $note = $condition !== 'good' ? inspection_condition_label($condition) : null;
        if ($accepted > 0) {
            $anyAccepted = true;
        }
        if ($rejected > 0) {
            $partial = true;
        }
        $lines[] = [$medId ?: null, $received, $received, $accepted, $rejected, $problem, $note, null, $expiry, $condition, $mfrLot, $source, $gtin, $new];
    }
    if ($blocked) {
        send_blocked($blocked);
    }
    if (!$lines) {
        respond(['success' => false, 'error' => 'Add at least one medicine.'], 422);
    }
    if ($submit && !$anyAccepted) {
        respond(['success' => false, 'error' => 'Nothing was accepted - there is nothing to send to the pharmacist.'], 422);
    }

    $status = $submit ? 'waiting' : 'draft';
    $result = $partial ? 'partial' : 'complete';
    $checkStr = implode(',', $checklist);
    $conn->begin_transaction();
    try {
        if ($inspectionId > 0) {
            $stmt = $conn->prepare(
                "UPDATE inspections SET donor_name = ?, donation_ref = ?, delivered_date = ?, checklist = ?, result = ?, status = ?,
                        inspected_by = ?, inspected_at = " . ($submit ? 'NOW()' : 'inspected_at') . "
                 WHERE inspection_id = ? AND type = 'donation' AND status IN ('draft','returned')"
            );
            $stmt->bind_param('ssssssii', $donor, $ref, $date, $checkStr, $result, $status, $inspectorId, $inspectionId);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();
            $row = $conn->query("SELECT iar_no, status FROM inspections WHERE inspection_id = " . (int) $inspectionId . " AND type = 'donation'")->fetch_row();
            if (!$row || $row[1] !== $status) {
                throw new RuntimeException('This donation can no longer be changed (it is already with the pharmacist or confirmed).');
            }
            $iarNo = $row[0];
            $del = $conn->prepare("DELETE FROM inspection_items WHERE inspection_id = ?");
            $del->bind_param('i', $inspectionId);
            $del->execute();
            $del->close();
        } else {
            $iarNo = inspection_next_iar($conn);
            $stmt = $conn->prepare(
                "INSERT INTO inspections (iar_no, type, donor_name, donation_ref, delivered_date, checklist, result, status, inspected_by, inspected_at)
                 VALUES (?, 'donation', ?, ?, ?, ?, ?, ?, ?, " . ($submit ? 'NOW()' : 'NULL') . ")"
            );
            $stmt->bind_param('sssssssi', $iarNo, $donor, $ref, $date, $checkStr, $result, $status, $inspectorId);
            $stmt->execute();
            $inspectionId = (int) $stmt->insert_id;
            $stmt->close();
        }
        $ins = $conn->prepare(
            "INSERT INTO inspection_items (inspection_id, medicine_id, new_medicine_name, new_strength, new_form, new_unit, new_units_per_box,
                                           qty_ordered, qty_delivered, qty_accepted, qty_rejected, problem_type, problem_note, lot_no, mfr_lot_no, expiry_date, expiry_source, gtin, item_condition)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($lines as $l) {
            $nw = $l[13];
            $nName = $nw['generic'] ?? null;
            $nStrength = $nw['strength'] ?? null;
            $nForm = $nw['form'] ?? null;
            $nUnit = $nw['unit'] ?? null;
            $nBox = $nw['units_per_box'] ?? null;
            $ins->bind_param('iissssiiiiissssssss', $inspectionId, $l[0], $nName, $nStrength, $nForm, $nUnit, $nBox, $l[1], $l[2], $l[3], $l[4], $l[5], $l[6], $l[7], $l[10], $l[8], $l[11], $l[12], $l[9]);
            $ins->execute();
            // The product code goes to the catalog when the pharmacist confirms (2026-12-07).
        }
        $ins->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        respond(['success' => false, 'error' => $e instanceof RuntimeException ? $e->getMessage() : 'Could not save. Please try again.'], 422);
    }
    if ($submit) {
        write_audit_log(
            $conn,
            $inspectorId,
            'staff',
            'donation_inspected',
            'inspection',
            "{$iarNo}: donation from {$donor}" . ($ref !== '' ? " ({$ref})" : '') . ' inspected - ' . count($lines) . ' medicine(s), sent to the pharmacist.'
        );
        $ph = $conn->query("SELECT user_id FROM users WHERE role = 'pharmacist' AND (status IS NULL OR status = 'active')");
        while ($ph && ($r = $ph->fetch_row())) {
            create_notification($conn, (int) $r[0], "{$iarNo}: donation from {$donor} inspected - please confirm before it goes into stock.", 'receipts-to-confirm.php', 'warning');
        }
        $_SESSION['inspection_flash'] = ['type' => 'success', 'message' => "{$iarNo} sent to the pharmacist for confirmation."];
        respond(['success' => true, 'redirect' => 'receive-donations.php', 'inspection_id' => $inspectionId, 'iar_no' => $iarNo]);
    }
    $_SESSION['inspection_flash'] = ['type' => 'success', 'message' => "Draft {$iarNo} saved."];
    respond(['success' => true, 'redirect' => 'receive-donations.php?inspection_id=' . $inspectionId . '#donationForm', 'inspection_id' => $inspectionId, 'iar_no' => $iarNo]);
}

respond(['success' => false, 'error' => 'Unknown action.'], 400);
