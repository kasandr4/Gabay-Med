<?php
// Buffer all output from this point on. If anything (a stray PHP
// warning/notice from this file, an include, or a different php.ini's
// display_errors=On setting) prints text before we're ready to send
// our JSON response, respond() below discards it -- so the client
// always gets valid JSON back, never JSON prefixed with HTML error
// output that breaks JSON.parse() in the browser.
ob_start();
require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/audit_log.php';
require_once '../includes/excel_helper.php';
require_once '../includes/xlsx_helper.php';
require_once '../includes/notifications.php';
require_once '../includes/doc_numbers.php';

$pharmacistId = (int) $_SESSION['user_id'];

function respond($data, $status = 200)
{
    // Discard any buffered output (stray warnings/notices) so only
    // clean JSON ever reaches the client.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

const PR_FUNDING_SOURCES = ['maip', 'philhealth', 'pho', 'purchase_order', 'donated'];
// Every purchase request line is funded by Purchase Order. The form has no
// funding-source field any more; create/update below always store this,
// whatever a client sends, and pr-stock-in-actions.php credits the stock
// batch with the same source.
const PR_FUNDING_SOURCE = 'purchase_order';
// Estimated Unit Price sits in the same position PO_TEMPLATE_HEADER
// already uses (purchase-order-actions.php) -- right after the quantity
// column -- so Reorder Insights' export (which follows this same header
// shape) round-trips its price into the PR grid the same way it already
// round-trips quantity.
const PR_TEMPLATE_HEADER = ['Generic Name', 'Brand', 'Strength', 'Unit', 'Units per Box', 'Quantity Requested', 'Estimated Unit Price', 'Funding Source', 'Notes'];

// GET: template download (not JSON, so it's handled before the JSON/CSRF checks below)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'download_template') {
    csv_download('purchase_request_template.csv', PR_TEMPLATE_HEADER, [
        ['Amoxicillin', '', '500mg', 'Capsule', '100', '20', '2.50', 'purchase_order', 'e.g. for Ward 2 restock'],
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'error' => 'Invalid request method.'], 405);
}

// The CSV-parse action is multipart/form-data (file upload); everything
// else is JSON. Detect which one we got.
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
$isMultipart = stripos($contentType, 'multipart/form-data') !== false;

if ($isMultipart) {
    $action = $_POST['action'] ?? '';
    $submittedToken = $_POST['csrf_token'] ?? '';
} else {
    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true) ?: [];
    $action = $body['action'] ?? '';
    $submittedToken = $body['csrf_token'] ?? '';
}

$expectedToken = $_SESSION['csrf_token'] ?? '';
if ($expectedToken === '' || !hash_equals($expectedToken, (string) $submittedToken)) {
    respond(['success' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
}

// Head Pharmacist doesn't make purchase requests (2026-12-17, security
// audit finding 11): only the inventory staff create them (Restock
// Management, staff/restock-actions.php); the Head Pharmacist reviews,
// modifies, approves or returns them. The page lost its "New Purchase
// Request" and "Import from file" buttons in 2026-09 (Phase 5b), but these
// two actions still answered a hand-made request - now they are refused.
if ($action === 'create' || $action === 'parse_upload') {
    respond(['success' => false, 'error' => 'Purchase requests are made by the inventory staff on Restock Management. The Head Pharmacist reviews and approves them.'], 410);
}

// Modify removed (2026-12-17): the Head Pharmacist approves a request as
// the staff submitted it, or returns it with a reason - she doesn't change
// its items. The Modify button is gone from purchase-requests.php.
if ($action === 'update') {
    respond(['success' => false, 'error' => 'Purchase requests can no longer be modified here. Approve it, or return it to staff with a reason so they can send a corrected one.'], 410);
}

if ($action === 'parse_upload') {
    // Accept either a plain CSV (from the downloadable template) or the
    // official OMCDH PO/PR .xlsx -- so the pharmacist can upload the
    // exact document the hospital already fills out, without a separate
    // re-entry step. Both parsers return the same row shape, so
    // everything below this point is identical either way.
    $uploadedName = $_FILES['csv_file']['name'] ?? '';
    $uploadedExt = strtolower((string) pathinfo($uploadedName, PATHINFO_EXTENSION));
    try {
        if ($uploadedExt === 'xlsx') {
            $rows = xlsx_parse_upload('csv_file');
        } else {
            $rows = csv_parse_upload('csv_file');
        }
    } catch (RuntimeException $e) {
        respond(['success' => false, 'error' => $e->getMessage()], 422);
    }

    $validUnits = [];
    $unitRes = $conn->query("SELECT name FROM medicine_units");
    if ($unitRes) {
        while ($unitRow = $unitRes->fetch_assoc()) {
            $validUnits[strtolower($unitRow['name'])] = $unitRow['name']; // lower -> catalog spelling (2026-12-06)
        }
    }

    $items = [];
    $warnings = [];
    foreach ($rows as $index => $row) {
        $lineNo = $index + 2; // +1 for header, +1 for 1-indexing
        $genericName = trim($row['generic_name'] ?? '');
        $qty = (int) ($row['quantity_requested'] ?? 0);
        if ($genericName === '') {
            $warnings[] = "Row {$lineNo}: missing medicine name, skipped";
            continue;
        }
        if ($qty <= 0 || $qty > 9999999) { // 1 - 9,999,999 (2026-10-17)
            $warnings[] = "Row {$lineNo}: invalid quantity, skipped";
            continue;
        }
        $unit = trim($row['unit'] ?? '');
        if ($unit !== '' && !isset($validUnits[strtolower($unit)])) {
            $warnings[] = "Row {$lineNo}: \"{$unit}\" isn't a recognized unit, pick one in the grid before saving";
        }
        $source = strtolower(trim($row['funding_source'] ?? ''));
        if ($source !== '' && !in_array($source, PR_FUNDING_SOURCES, true)) {
            $warnings[] = "Row {$lineNo}: unrecognized funding source \"{$source}\", left blank";
            $source = '';
        }
        // Same validate-or-blank handling as purchase-order-actions.php's
        // own 'estimated_unit_price' column -- an unparseable or negative
        // value doesn't fail the row, it just leaves price for the
        // pharmacist to fill in on the grid.
        $priceInput = trim($row['estimated_unit_price'] ?? '');
        $price = '';
        if ($priceInput !== '') {
            $parsedPrice = filter_var($priceInput, FILTER_VALIDATE_FLOAT);
            if ($parsedPrice === false || $parsedPrice < 0 || $parsedPrice > 99999999.99) {
                $warnings[] = "Row {$lineNo}: invalid unit price, left blank";
            } else {
                $price = $parsedPrice;
            }
        }
        $items[] = [
            'generic_name' => $genericName,
            'brand' => trim($row['brand'] ?? ''),
            'strength' => trim($row['strength'] ?? ''),
            // Catalog spelling (2026-12-06): a file that says "pcs" is stored as 'PCS'.
            'unit' => $validUnits[strtolower($unit)] ?? $unit,
            'units_per_box' => trim($row['units_per_box'] ?? ''),
            'qty_requested' => $qty,
            'unit_price_estimated' => $price,
            'funding_source' => $source,
            'notes' => trim($row['notes'] ?? ''),
            'medicine_id' => null,
        ];
    }

    if (empty($items)) {
        respond(['success' => false, 'error' => 'No valid rows found in that file. Check the template columns and try again.'], 422);
    }

    respond(['success' => true, 'items' => $items, 'warnings' => $warnings]);
}

// REMOVED (2026-10-16, panel revisions): purchase requests can't be
// cancelled any more - the Cancel button, pop-up and Cancelled tab were
// taken off Purchase Requests earlier, and now the server refuses it too,
// so an old page or a hand-made request can't still cancel one.
if ($action === 'cancel') {
    respond(['success' => false, 'error' => 'Purchase requests can no longer be cancelled. Use Return to send it back to inventory staff with a reason.'], 410);
}

// Approve / Reject are done by the logged-in Head Pharmacist. The old
// hand-off action ('mark_sent') was removed: the approved PR is printed or
// exported as CSV and forwarded manually, outside GabayMed.

if ($action === 'approve') {
    // Approval is now done by the logged-in Head Pharmacist themselves
    // (see 031_pr_staff_restock.sql). The old typed "Chief of Hospital"
    // name and back-dated approval date are gone: the approver is the
    // session user and the timestamp is the moment of approval.
    $prId = (int) ($body['pr_id'] ?? 0);

    if ($prId <= 0) {
        respond(['success' => false, 'error' => 'Missing purchase request.'], 422);
    }

    // No approving your own request (2026-12-17, security audit finding
    // 11) - covers any request a Head Pharmacist made before Phase 5b.
    $ownStmt = $conn->prepare('SELECT requested_by FROM purchase_requests WHERE pr_id = ?');
    $ownStmt->bind_param('i', $prId);
    $ownStmt->execute();
    $ownRow = $ownStmt->get_result()->fetch_assoc();
    $ownStmt->close();
    if ($ownRow && (int) $ownRow['requested_by'] === (int) $pharmacistId) {
        respond(['success' => false, 'error' => "You can't approve a purchase request you made yourself."], 403);
    }

    $nameStmt = $conn->prepare("SELECT TRIM(CONCAT(first_name, ' ', last_name)) AS full_name FROM users WHERE user_id = ?");
    $nameStmt->bind_param('i', $pharmacistId);
    $nameStmt->execute();
    $nameRow = $nameStmt->get_result()->fetch_assoc();
    $nameStmt->close();
    $approvedByName = trim((string) ($nameRow['full_name'] ?? ''));
    if ($approvedByName === '') {
        respond(['success' => false, 'error' => 'Could not determine the approving pharmacist.'], 500);
    }

    $stmt = $conn->prepare(
        "UPDATE purchase_requests
         SET status = 'approved', approved_by = ?, approved_by_name = ?, approved_at = NOW()
         WHERE pr_id = ? AND status = 'open'"
    );
    $stmt->bind_param('isi', $pharmacistId, $approvedByName, $prId);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    if ($affected === 0) {
        respond(['success' => false, 'error' => 'This request is no longer open for approval.'], 409);
    }
    write_audit_log($conn, $pharmacistId, 'pharmacist', 'purchase_request_approved', 'procurement', "Approved PR {$prId} (approved by {$approvedByName}).");

    $prLookup = $conn->prepare('SELECT pr_no, requested_by FROM purchase_requests WHERE pr_id = ?');
    $prLookup->bind_param('i', $prId);
    $prLookup->execute();
    $prRow = $prLookup->get_result()->fetch_assoc();
    $prLookup->close();
    if ($prRow && $prRow['requested_by']) {
        create_notification(
            $conn,
            (int) $prRow['requested_by'],
            "Your purchase request {$prRow['pr_no']} was approved and moved to Approved Requests.",
            '../staff/restock-management.php',
            'success'
        );
    }

    respond(['success' => true]);
}

if ($action === 'reject') {
    // "Reject" internally — surfaced to both portals as "Return": the
    // pharmacist is sending the PR back to the requesting staff member,
    // who must submit a fresh Purchase Request. Same status value
    // ('rejected') and column names as before; only the user-facing
    // wording changed (see pr_status_label() in purchase-requests.php
    // and restock_status_label() in staff/restock-management.php).
    $prId = (int) ($body['pr_id'] ?? 0);
    $reason = trim((string) ($body['rejection_reason'] ?? ''));

    if ($prId <= 0) {
        respond(['success' => false, 'error' => 'Missing purchase request.'], 422);
    }
    if ($reason === '') {
        // 'fields': the page marks that box red (purchase-requests.php's #rejectionReason).
        respond(['success' => false, 'error' => 'Enter a reason for returning this request.', 'fields' => ['rejectionReason' => 'Enter a reason for returning this request.']], 422);
    }
    if (strlen($reason) > 255) {
        respond(['success' => false, 'error' => 'Reason is too long.', 'fields' => ['rejectionReason' => 'Reason is too long.']], 422);
    }

    $stmt = $conn->prepare(
        "UPDATE purchase_requests SET status = 'rejected', rejected_at = NOW(), rejection_reason = ? WHERE pr_id = ? AND status = 'open'"
    );
    $stmt->bind_param('si', $reason, $prId);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    if ($affected === 0) {
        respond(['success' => false, 'error' => 'This request is no longer open for review.'], 409);
    }
    write_audit_log($conn, $pharmacistId, 'pharmacist', 'purchase_request_returned', 'procurement', "Returned PR {$prId} to staff: {$reason}");

    $prLookup = $conn->prepare('SELECT pr_no, requested_by FROM purchase_requests WHERE pr_id = ?');
    $prLookup->bind_param('i', $prId);
    $prLookup->execute();
    $prRow = $prLookup->get_result()->fetch_assoc();
    $prLookup->close();
    if ($prRow && $prRow['requested_by']) {
        create_notification(
            $conn,
            (int) $prRow['requested_by'],
            "Your purchase request {$prRow['pr_no']} was returned: {$reason}. Please submit a new purchase request.",
            '../staff/restock-management.php',
            'warning'
        );
    }

    respond(['success' => true]);
}

if ($action === 'create') {
    $purpose = trim((string) ($body['purpose'] ?? ''));
    $notes = trim((string) ($body['notes'] ?? ''));
    $items = is_array($body['items'] ?? null) ? $body['items'] : [];

    if (strlen($purpose) > 255) {
        respond(['success' => false, 'error' => 'Purpose is too long.'], 422);
    }
    if (empty($items)) {
        respond(['success' => false, 'error' => 'Add at least one item.'], 422);
    }
    if (count($items) > 500) {
        respond(['success' => false, 'error' => 'Too many items in one request (500 max). Split it up.'], 422);
    }

    // Controlled vocabulary -- loaded once, checked per row below. The
    // frontend already renders Unit as a <select> dropdown built from
    // this table, but a request can reach this endpoint without going
    // through that UI (direct API call, or a stale/edited page), so the
    // server re-checks independently. This mirrors the same check in
    // record-stock-batch-actions.php.
    $validUnits = [];
    $unitRes = $conn->query("SELECT name FROM medicine_units");
    if ($unitRes) {
        while ($row = $unitRes->fetch_assoc()) {
            $validUnits[strtolower($row['name'])] = $row['name']; // lower -> catalog spelling (2026-12-06)
        }
    }

    $validated = [];
    foreach ($items as $i => $item) {
        $rowNo = $i + 1;
        $genericName = trim((string) ($item['generic_name'] ?? ''));
        $unit = trim((string) ($item['unit'] ?? ''));
        // Whole number >= 1 only (2026-12-06): "12.5" or "abc" is refused with
        // the row's quantity error instead of being cut down to 12 / 0.
        $qty = filter_var(trim((string) ($item['qty_requested'] ?? '')), FILTER_VALIDATE_INT);
        $qty = $qty === false ? 0 : (int) $qty;
        $brand = trim((string) ($item['brand'] ?? ''));
        $strength = trim((string) ($item['strength'] ?? ''));
        $unitsPerBox = $item['units_per_box'] !== '' && $item['units_per_box'] !== null ? (int) $item['units_per_box'] : null;
        $unitPriceEstimated = isset($item['unit_price_estimated']) && $item['unit_price_estimated'] !== '' && $item['unit_price_estimated'] !== null
            ? (float) $item['unit_price_estimated']
            : null;
        $itemNotes = trim((string) ($item['notes'] ?? ''));
        $medicineId = !empty($item['medicine_id']) ? (int) $item['medicine_id'] : null;

        // Unit is optional at the PR stage -- a PR is just "we need
        // this," not a commitment, so it shouldn't force the full
        // catalog-ready spec before the pharmacist even knows if this
        // will be ordered. It's still validated against the controlled
        // list when given (so a bad value can't sneak through), and
        // becomes mandatory once this is converted to a Purchase Order
        // -- see the same check in purchase-order-actions.php, which is
        // the point this actually needs to be catalog-ready.
        if ($genericName === '' || $qty <= 0) {
            respond(['success' => false, 'error' => "Row {$rowNo}: medicine name and a valid quantity are required."], 422);
        }
        // Upper limits (2026-10-17): the database columns hold up to these.
        if ($qty > 9999999) {
            respond(['success' => false, 'error' => "Row {$rowNo}: the quantity can be up to 9,999,999."], 422);
        }
        if ($unitsPerBox !== null && ($unitsPerBox < 1 || $unitsPerBox > 100000)) {
            respond(['success' => false, 'error' => "Row {$rowNo}: units per box must be from 1 to 100,000."], 422);
        }
        if ($unitPriceEstimated !== null && ($unitPriceEstimated < 0 || $unitPriceEstimated > 99999999.99)) {
            respond(['success' => false, 'error' => "Row {$rowNo}: the unit price must be from 0 to 99,999,999.99."], 422);
        }
        if (strlen($genericName) > 150 || strlen($unit) > 30 || strlen($brand) > 150 || strlen($strength) > 50 || strlen($itemNotes) > 255) {
            respond(['success' => false, 'error' => "Row {$rowNo}: one or more fields exceed the allowed length."], 422);
        }
        if ($unit !== '' && !isset($validUnits[strtolower($unit)])) {
            respond(['success' => false, 'error' => "Row {$rowNo}: \"{$unit}\" isn't a recognized unit. Choose one from the Medicine Catalog's unit list."], 422);
        }
        // Always save the catalog's own spelling ('pcs' on screen -> 'PCS' stored).
        if ($unit !== '') {
            $unit = $validUnits[strtolower($unit)];
        }
        if ($unitPriceEstimated !== null && $unitPriceEstimated < 0) {
            respond(['success' => false, 'error' => "Row {$rowNo}: estimated unit price can't be negative."], 422);
        }

        $validated[] = [
            'medicine_id' => $medicineId,
            'generic_name' => $genericName,
            'brand' => $brand !== '' ? $brand : null,
            'strength' => $strength !== '' ? $strength : null,
            'unit' => $unit,
            'units_per_box' => $unitsPerBox,
            'qty_requested' => $qty,
            'unit_price_estimated' => $unitPriceEstimated,
            'funding_source' => PR_FUNDING_SOURCE,
            'notes' => $itemNotes !== '' ? $itemNotes : null,
        ];
    }

    $conn->begin_transaction();
    try {
        // FIXED 2026-09-24: numbered from the highest existing PR number,
        // not "count + 1" (which collided once any PR had been deleted).
        // See includes/doc_numbers.php.
        $purposeParam = $purpose !== '' ? $purpose : null;
        $notesParam = $notes !== '' ? $notes : null;
        $prId = 0;
        $prNo = insert_with_doc_number($conn, 'purchase_requests', 'PR-' . date('Y') . '-', function (string $number) use ($conn, $pharmacistId, $purposeParam, $notesParam, &$prId) {
            $insertPr = $conn->prepare(
                'INSERT INTO purchase_requests (pr_no, requested_by, purpose, notes, status, created_at)
                 VALUES (?, ?, ?, ?, \'open\', NOW())'
            );
            $insertPr->bind_param('siss', $number, $pharmacistId, $purposeParam, $notesParam);
            try {
                $insertPr->execute();
                $prId = (int) $insertPr->insert_id;
            } finally {
                $insertPr->close();
            }
        });

        $insertItem = $conn->prepare(
            'INSERT INTO purchase_request_items
                (pr_id, medicine_id, generic_name, brand, strength, unit, units_per_box, qty_requested, unit_price_estimated, funding_source, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($validated as $item) {
            $insertItem->bind_param(
                'iissssiidss',
                $prId,
                $item['medicine_id'],
                $item['generic_name'],
                $item['brand'],
                $item['strength'],
                $item['unit'],
                $item['units_per_box'],
                $item['qty_requested'],
                $item['unit_price_estimated'],
                $item['funding_source'],
                $item['notes']
            );
            $insertItem->execute();
        }
        $insertItem->close();

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        respond(['success' => false, 'error' => 'Could not save this purchase request. Please try again.'], 500);
    }

    write_audit_log($conn, $pharmacistId, 'pharmacist', 'purchase_request_created', 'procurement', "Created {$prNo} with " . count($validated) . ' item(s).');
    respond(['success' => true, 'pr_id' => $prId, 'pr_no' => $prNo]);
}

// NEW 2026-09-20 (spec item 2 - "Edit a draft PR" was listed as a
// pharmacist capability but no action ever existed for it; a PR could
// only ever be created once and then moved forward through status
// transitions). Same validation as 'create' above, but replaces this
// PR's existing items wholesale (delete + reinsert) rather than
// inserting a new PR - and only while status is still 'open'. Once
// approved/sent/converted, this correctly falls through to "Unknown
// action" territory in the sense that it's rejected with a clear error,
// not a silent no-op - locking the fields "from casual editing after
// submission" per the spec, without needing a second code path to
// enforce it.
if ($action === 'update') {
    $prId = (int) ($body['pr_id'] ?? 0);
    $purpose = trim((string) ($body['purpose'] ?? ''));
    $notes = trim((string) ($body['notes'] ?? ''));
    $items = is_array($body['items'] ?? null) ? $body['items'] : [];

    if ($prId <= 0) {
        respond(['success' => false, 'error' => 'Missing purchase request.'], 422);
    }
    if (strlen($purpose) > 255) {
        respond(['success' => false, 'error' => 'Purpose is too long.'], 422);
    }
    if (empty($items)) {
        respond(['success' => false, 'error' => 'Add at least one item.'], 422);
    }
    if (count($items) > 500) {
        respond(['success' => false, 'error' => 'Too many items in one request (500 max). Split it up.'], 422);
    }

    $prCheck = $conn->prepare("SELECT pr_id FROM purchase_requests WHERE pr_id = ? AND status = 'open'");
    $prCheck->bind_param('i', $prId);
    $prCheck->execute();
    $prRow = $prCheck->get_result()->fetch_assoc();
    $prCheck->close();
    if (!$prRow) {
        respond(['success' => false, 'error' => "This request can no longer be edited — it's already moved past the draft stage."], 409);
    }

    $validUnits = [];
    $unitRes = $conn->query("SELECT name FROM medicine_units");
    if ($unitRes) {
        while ($row = $unitRes->fetch_assoc()) {
            $validUnits[strtolower($row['name'])] = $row['name']; // lower -> catalog spelling (2026-12-06)
        }
    }

    // Estimated Unit Cost is never trusted from the client here either —
    // the Modify form has no price field at all (see restock-actions.php
    // for the same rule at submission time). Re-looked-up server-side, by
    // medicine_id, right now, so a pharmacist editing an already-priced PR
    // doesn't silently wipe its prices to NULL by saving (that was the
    // actual bug: this action used to take unit_price_estimated from the
    // request body, which the form never sent, so every save reset it).
    $currentPrices = [];
    $medicineIdsInItems = array_values(array_unique(array_filter(array_map(function ($item) {
        return !empty($item['medicine_id']) ? (int) $item['medicine_id'] : null;
    }, $items))));
    if (!empty($medicineIdsInItems)) {
        $placeholders = implode(',', array_fill(0, count($medicineIdsInItems), '?'));
        $priceStmt = $conn->prepare("SELECT medicine_id, unit_price FROM medicine_current_prices WHERE medicine_id IN ({$placeholders})");
        $priceStmt->bind_param(str_repeat('i', count($medicineIdsInItems)), ...$medicineIdsInItems);
        $priceStmt->execute();
        $priceRes = $priceStmt->get_result();
        while ($row = $priceRes->fetch_assoc()) {
            $currentPrices[(int) $row['medicine_id']] = $row['unit_price'] !== null ? (float) $row['unit_price'] : null;
        }
        $priceStmt->close();
    }

    $validated = [];
    foreach ($items as $i => $item) {
        $rowNo = $i + 1;
        $genericName = trim((string) ($item['generic_name'] ?? ''));
        $unit = trim((string) ($item['unit'] ?? ''));
        // Whole number >= 1 only (2026-12-06): "12.5" or "abc" is refused with
        // the row's quantity error instead of being cut down to 12 / 0.
        $qty = filter_var(trim((string) ($item['qty_requested'] ?? '')), FILTER_VALIDATE_INT);
        $qty = $qty === false ? 0 : (int) $qty;
        $brand = trim((string) ($item['brand'] ?? ''));
        $strength = trim((string) ($item['strength'] ?? ''));
        $unitsPerBox = $item['units_per_box'] !== '' && $item['units_per_box'] !== null ? (int) $item['units_per_box'] : null;
        $itemNotes = trim((string) ($item['notes'] ?? ''));
        $medicineId = !empty($item['medicine_id']) ? (int) $item['medicine_id'] : null;
        // No medicine_id (a free-typed row with no catalog match) has no
        // known current price — same as it's always been for unmatched rows.
        $unitPriceEstimated = $medicineId !== null ? ($currentPrices[$medicineId] ?? null) : null;

        if ($genericName === '' || $qty <= 0) {
            respond(['success' => false, 'error' => "Row {$rowNo}: medicine name and a valid quantity are required."], 422);
        }
        if (strlen($genericName) > 150 || strlen($unit) > 30 || strlen($brand) > 150 || strlen($strength) > 50 || strlen($itemNotes) > 255) {
            respond(['success' => false, 'error' => "Row {$rowNo}: one or more fields exceed the allowed length."], 422);
        }
        if ($unit !== '' && !isset($validUnits[strtolower($unit)])) {
            respond(['success' => false, 'error' => "Row {$rowNo}: \"{$unit}\" isn't a recognized unit. Choose one from the Medicine Catalog's unit list."], 422);
        }
        // Always save the catalog's own spelling ('pcs' on screen -> 'PCS' stored).
        if ($unit !== '') {
            $unit = $validUnits[strtolower($unit)];
        }

        $validated[] = [
            'medicine_id' => $medicineId,
            'generic_name' => $genericName,
            'brand' => $brand !== '' ? $brand : null,
            'strength' => $strength !== '' ? $strength : null,
            'unit' => $unit,
            'units_per_box' => $unitsPerBox,
            'qty_requested' => $qty,
            'unit_price_estimated' => $unitPriceEstimated,
            'funding_source' => PR_FUNDING_SOURCE,
            'notes' => $itemNotes !== '' ? $itemNotes : null,
        ];
    }

    $conn->begin_transaction();
    try {
        $purposeParam = $purpose !== '' ? $purpose : null;
        $notesParam = $notes !== '' ? $notes : null;

        // Re-check status inside the transaction, immediately before
        // writing - narrows (doesn't eliminate) the race between the
        // pre-check above and this write. Same level of protection the
        // rest of this file's status-gated writes rely on (cancel/
        // approve/reject/mark_sent all gate the UPDATE's WHERE clause
        // itself rather than a separate lock) - not using UPDATE's own
        // affected_rows for this check because a no-op edit (items
        // changed, purpose/notes text identical) would misreport 0 rows
        // affected even though the row genuinely matched.
        $recheckStmt = $conn->prepare("SELECT pr_id FROM purchase_requests WHERE pr_id = ? AND status = 'open'");
        $recheckStmt->bind_param('i', $prId);
        $recheckStmt->execute();
        $stillOpen = (bool) $recheckStmt->get_result()->fetch_assoc();
        $recheckStmt->close();
        if (!$stillOpen) {
            throw new RuntimeException("This request can no longer be edited — it's already moved past the draft stage.");
        }

        $updatePr = $conn->prepare("UPDATE purchase_requests SET purpose = ?, notes = ?, modified_by = ?, modified_at = NOW() WHERE pr_id = ?");
        $updatePr->bind_param('ssii', $purposeParam, $notesParam, $pharmacistId, $prId);
        $updatePr->execute();
        $updatePr->close();

        $deleteItems = $conn->prepare("DELETE FROM purchase_request_items WHERE pr_id = ?");
        $deleteItems->bind_param('i', $prId);
        $deleteItems->execute();
        $deleteItems->close();

        $insertItem = $conn->prepare(
            'INSERT INTO purchase_request_items
                (pr_id, medicine_id, generic_name, brand, strength, unit, units_per_box, qty_requested, unit_price_estimated, funding_source, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($validated as $item) {
            $insertItem->bind_param(
                'iissssiidss',
                $prId,
                $item['medicine_id'],
                $item['generic_name'],
                $item['brand'],
                $item['strength'],
                $item['unit'],
                $item['units_per_box'],
                $item['qty_requested'],
                $item['unit_price_estimated'],
                $item['funding_source'],
                $item['notes']
            );
            $insertItem->execute();
        }
        $insertItem->close();

        $conn->commit();
    } catch (RuntimeException $e) {
        $conn->rollback();
        respond(['success' => false, 'error' => $e->getMessage()], 409);
    } catch (Throwable $e) {
        $conn->rollback();
        respond(['success' => false, 'error' => 'Could not save these changes. Please try again.'], 500);
    }

    write_audit_log($conn, $pharmacistId, 'pharmacist', 'purchase_request_updated', 'procurement', "Modified PR {$prId} (" . count($validated) . ' item(s)).');
    respond(['success' => true, 'pr_id' => $prId]);
}

respond(['success' => false, 'error' => 'Unknown action.'], 400);
