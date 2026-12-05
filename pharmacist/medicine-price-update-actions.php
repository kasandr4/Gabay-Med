<?php
// pharmacist/medicine-price-update-actions.php
//
// Backend for the "Medicine Price Update" module (bulk price revision
// during the admin-configured update months - System Settings > Medicine
// Pricing, default June and October; June/October only until 2026-09-24). Two-step, same shape as stock-import-actions.php:
//   parse_upload  reads the file, matches rows to the catalog by
//                 Medicine ID, computes the proposed selling price.
//                 Changes nothing; returns a preview.
//   confirm       the ONLY place prices actually change. One
//                 transaction: medicine_current_prices, price history,
//                 the update run record, and the schedule's last-completed
//                 period all move together or not at all.
//   download_template (GET) every catalog medicine with an empty
//                 New Unit Price column to fill in.
//
// SECURITY: every action re-checks role (require_role) and the
// update-month + once-per-month eligibility (mpu_eligibility())
// independently of whatever the page's UI shows or disabled — a direct
// POST to this endpoint outside the eligible window is rejected exactly
// the same as a click on a disabled button would have been.
//
// File format (header row required; column names case-insensitive):
//   Medicine ID       required — the only field actually used to match
//   Medicine Name     optional, display/verification only (a mismatch
//                     against the catalog name flags the row, it does
//                     not block it — Medicine ID is authoritative)
//   New Unit Price    required, > 0
// Selling price is never read from the file — it is always
// unit price x 1.30, computed here, never trusted from the client.

ob_start();
require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/audit_log.php';
require_once '../includes/excel_helper.php';
require_once '../includes/xlsx_helper.php';
require_once 'includes/price_update_helpers.php';

$pharmacistId = (int) $_SESSION['user_id'];

const MPU_TEMPLATE_HEADER = ['Medicine ID', 'Medicine Name', 'New Unit Price'];
const MPU_MAX_ROWS = 500;
const MPU_MAX_PRICE = 99999999.99;

const MPU_ALIASES = [
    'id' => ['medicine_id', 'id'],
    'name' => ['medicine_name', 'medicine', 'name', 'generic_name', 'description'],
    'price' => ['new_unit_price', 'unit_price', 'new_price', 'price'],
];

function respond($data, $status = 200)
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

/** Lowercase, collapse whitespace, trim stray punctuation — for name-match verification only. */
function mpu_norm(string $s): string
{
    $s = strtolower(trim($s));
    $s = preg_replace('/\s+/', ' ', $s);
    return trim($s, " \t,;.-");
}

/** First non-empty value among a row's aliased columns. */
function mpu_pick(array $row, string $field): ?string
{
    foreach (MPU_ALIASES[$field] as $alias) {
        if (array_key_exists($alias, $row)) {
            return trim((string) $row[$alias]);
        }
    }
    return null;
}

/** Reads the first sheet of an uploaded .xlsx as normalized rows, same shape csv_parse_upload() gives. */
function mpu_read_xlsx(string $fieldName): array
{
    $file = $_FILES[$fieldName];
    if ($file['size'] > 5 * 1024 * 1024) {
        throw new RuntimeException('The file is too large (5MB max).');
    }
    $cellsByRow = xlsx_read_first_sheet($file['tmp_name']);

    $idAliases = MPU_ALIASES['id'];
    $headerRow = null;
    $headers = [];
    foreach ($cellsByRow as $rowNum => $cells) {
        if ($rowNum > 30) {
            break;
        }
        $found = [];
        foreach ($cells as $col => $value) {
            $found[$col] = normalize_csv_header((string) $value);
        }
        if (array_intersect($found, $idAliases)) {
            $headerRow = $rowNum;
            $headers = $found;
            break;
        }
    }
    if ($headerRow === null) {
        throw new RuntimeException('No header row was found. The first row needs column names such as "Medicine ID" and "New Unit Price".');
    }

    $rows = [];
    foreach ($cellsByRow as $rowNum => $cells) {
        if ($rowNum <= $headerRow) {
            continue;
        }
        $row = ['_line' => $rowNum];
        $any = false;
        foreach ($headers as $col => $key) {
            if ($key === '') {
                continue;
            }
            $value = trim((string) ($cells[$col] ?? ''));
            if ($value !== '') {
                $any = true;
            }
            $row[$key] = $value;
        }
        if ($any) {
            $rows[] = $row;
        }
        if (count($rows) > MPU_MAX_ROWS) {
            throw new RuntimeException('This file has more than ' . MPU_MAX_ROWS . ' rows. Please split it into smaller files.');
        }
    }
    if (empty($rows)) {
        throw new RuntimeException('The file has a header row but no data rows.');
    }
    return $rows;
}

/** Every medicine + its current official price, keyed by medicine_id. */
function mpu_load_catalog(mysqli $conn): array
{
    $cat = [];
    $res = $conn->query(
        'SELECT im.medicine_id, im.name, im.strength, im.unit,
                mcp.unit_price AS current_unit_price, mcp.selling_price AS current_selling_price
         FROM inventory_medicines im
         LEFT JOIN medicine_current_prices mcp ON mcp.medicine_id = im.medicine_id'
    );
    while ($m = $res->fetch_assoc()) {
        $cat[(int) $m['medicine_id']] = $m;
    }
    return $cat;
}

// ---------------------------------------------------------------------
// GET: template listing every catalog medicine with an empty price column
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'download_template') {
    $rows = [];
    $res = $conn->query('SELECT medicine_id, name FROM inventory_medicines ORDER BY name ASC');
    while ($m = $res->fetch_assoc()) {
        $rows[] = [$m['medicine_id'], $m['name'], ''];
    }
    csv_download('medicine_price_update_template.csv', MPU_TEMPLATE_HEADER, $rows);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'error' => 'Invalid request method.'], 405);
}

$isMultipart = stripos($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') !== false;
$body = [];
if ($isMultipart) {
    $action = $_POST['action'] ?? '';
    $submittedToken = $_POST['csrf_token'] ?? '';
} else {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = $body['action'] ?? '';
    $submittedToken = $body['csrf_token'] ?? '';
}
$expectedToken = $_SESSION['csrf_token'] ?? '';
if ($expectedToken === '' || !hash_equals($expectedToken, (string) $submittedToken)) {
    respond(['success' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
}

// Every action below changes or previews a price change, so every one of
// them is gated by the same eligibility check the page itself used to
// decide whether to show an enabled button. This is what makes the
// update-months restriction a server-side rule instead of a UI one.
// (The months come from System Settings > Medicine Pricing since
// 2026-09-24 - see includes/price_update_helpers.php.)
if (in_array($action, ['parse_upload', 'confirm'], true)) {
    $eligibility = mpu_eligibility($conn);
    if (!$eligibility['eligible']) {
        $message = $eligibility['status'] === 'locked_completed'
            ? 'The ' . mpu_month_label($eligibility['current_month']) . ' ' . $eligibility['year'] . ' price update has already been completed.'
            : 'Price updates are only available during ' . mpu_months_label($eligibility['months'])
            . '. Next scheduled update: ' . mpu_month_label($eligibility['next_month']) . ' ' . $eligibility['next_year'] . '.';
        respond(['success' => false, 'error' => $message], 403);
    }
}

// ---------------------------------------------------------------------
// parse_upload: read + match + compute proposed selling price. Changes nothing.
// ---------------------------------------------------------------------
if ($action === 'parse_upload') {
    if (!isset($_FILES['import_file']) || $_FILES['import_file']['error'] === UPLOAD_ERR_NO_FILE) {
        respond(['success' => false, 'error' => 'Please choose a file to import.'], 422);
    }
    $ext = strtolower((string) pathinfo((string) $_FILES['import_file']['name'], PATHINFO_EXTENSION));
    try {
        if ($ext === 'xlsx') {
            if ($_FILES['import_file']['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException('The file could not be uploaded. Please try again.');
            }
            $rows = mpu_read_xlsx('import_file');
        } elseif ($ext === 'csv' || $ext === 'txt') {
            $rows = csv_parse_upload('import_file', MPU_MAX_ROWS);
            foreach ($rows as $i => $r) {
                $rows[$i]['_line'] = $i + 2; // +1 for the header row, +1 for 1-indexing
            }
        } else {
            throw new RuntimeException('Please upload a .csv or .xlsx file.');
        }
    } catch (RuntimeException $e) {
        respond(['success' => false, 'error' => $e->getMessage()], 422);
    }

    $keys = array_keys($rows[0]);
    if (!array_intersect(MPU_ALIASES['id'], $keys)) {
        respond(['success' => false, 'error' => 'The file needs a "Medicine ID" column. Download the template to see the layout.'], 422);
    }

    $catalog = mpu_load_catalog($conn);
    $items = [];
    $seenIds = [];
    $duplicateIds = [];

    // First pass: find which IDs repeat, so every occurrence of a
    // duplicate can be flagged (never silently pick one — spec §13).
    foreach ($rows as $row) {
        $idRaw = mpu_pick($row, 'id') ?? '';
        if (ctype_digit($idRaw)) {
            $seenIds[$idRaw] = ($seenIds[$idRaw] ?? 0) + 1;
        }
    }
    foreach ($seenIds as $id => $count) {
        if ($count > 1) {
            $duplicateIds[$id] = true;
        }
    }

    foreach ($rows as $row) {
        $line = $row['_line'];
        $idRaw = mpu_pick($row, 'id') ?? '';
        $fileName = mpu_pick($row, 'name') ?? '';
        $priceRaw = mpu_pick($row, 'price') ?? '';

        $item = [
            'line' => $line,
            'medicine_id' => null,
            'medicine_name' => '',
            'strength' => '',
            'unit' => '',
            'file_name' => $fileName,
            'current_unit_price' => null,
            'current_selling_price' => null,
            'new_unit_price' => null,
            'new_selling_price' => null,
            'status' => 'invalid',
            'note' => '',
            'duplicate' => false,
        ];

        if ($idRaw === '' && $fileName === '' && $priceRaw === '') {
            continue; // fully blank row
        }

        if (!ctype_digit($idRaw) || !isset($catalog[(int) $idRaw])) {
            $item['note'] = $idRaw === '' ? 'Missing Medicine ID' : 'Medicine ID not found in the catalog';
            $items[] = $item;
            continue;
        }
        if (isset($duplicateIds[$idRaw])) {
            $item['medicine_id'] = (int) $idRaw;
            $item['medicine_name'] = $catalog[(int) $idRaw]['name'];
            $item['note'] = 'Duplicate Medicine ID in this file — every occurrence was left out. Remove the extra row(s) and re-upload.';
            $item['duplicate'] = true;
            $items[] = $item;
            continue;
        }

        $medicine = $catalog[(int) $idRaw];
        $item['medicine_id'] = (int) $idRaw;
        $item['medicine_name'] = $medicine['name'];
        $item['strength'] = $medicine['strength'];
        $item['unit'] = $medicine['unit'];
        $item['current_unit_price'] = $medicine['current_unit_price'] !== null ? (float) $medicine['current_unit_price'] : null;
        $item['current_selling_price'] = $medicine['current_selling_price'] !== null ? (float) $medicine['current_selling_price'] : null;

        $parsedPrice = filter_var($priceRaw, FILTER_VALIDATE_FLOAT);
        if ($priceRaw === '' || $parsedPrice === false || $parsedPrice <= 0 || $parsedPrice > MPU_MAX_PRICE) {
            $item['note'] = 'New Unit Price must be a number greater than 0';
            $items[] = $item;
            continue;
        }

        $newUnitPrice = round($parsedPrice, 2);
        $item['new_unit_price'] = $newUnitPrice;
        $item['new_selling_price'] = mpu_selling_price($newUnitPrice);

        $notes = [];
        if ($fileName !== '' && mpu_norm($fileName) !== mpu_norm($medicine['name'])) {
            $notes[] = 'file lists this medicine as "' . $fileName . '" — verify before applying';
        }

        $unchanged = $item['current_unit_price'] !== null && abs($item['current_unit_price'] - $newUnitPrice) < 0.005;
        $item['status'] = $unchanged ? 'unchanged' : 'valid';
        if ($notes) {
            $item['note'] = ucfirst(implode('; ', $notes));
        }
        $items[] = $item;
    }

    if (empty($items)) {
        respond(['success' => false, 'error' => 'No usable rows were found. Fill in "New Unit Price" for the medicines you want to update, then upload again.'], 422);
    }

    $valid = 0;
    $unchanged = 0;
    $invalid = 0;
    foreach ($items as $it) {
        if ($it['status'] === 'valid') {
            $valid++;
        } elseif ($it['status'] === 'unchanged') {
            $unchanged++;
        } else {
            $invalid++;
        }
    }

    respond([
        'success' => true,
        'items' => $items,
        'summary' => ['total' => count($items), 'valid' => $valid, 'unchanged' => $unchanged, 'invalid' => $invalid],
        'period' => ['month' => $eligibility['current_month'], 'year' => $eligibility['year']],
    ]);
}

// ---------------------------------------------------------------------
// confirm: the ONLY place prices actually change
// ---------------------------------------------------------------------
if ($action === 'confirm') {
    $submitted = is_array($body['items'] ?? null) ? $body['items'] : [];
    if (empty($submitted)) {
        respond(['success' => false, 'error' => 'There is nothing selected to apply.'], 422);
    }
    if (count($submitted) > MPU_MAX_ROWS) {
        respond(['success' => false, 'error' => 'Too many rows in one update.'], 422);
    }

    // Full server-side re-validation — never trust the preview payload,
    // including any selling price it may carry (§11: always recomputed here).
    $validated = [];
    $seen = [];
    foreach ($submitted as $i => $line) {
        $rowNo = $i + 1;
        $medicineId = filter_var($line['medicine_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($medicineId === false) {
            respond(['success' => false, 'error' => "Row {$rowNo}: missing medicine."], 422);
        }
        if (isset($seen[$medicineId])) {
            respond(['success' => false, 'error' => "Medicine ID {$medicineId} appears more than once in this submission."], 422);
        }
        $seen[$medicineId] = true;

        $priceInput = trim((string) ($line['new_unit_price'] ?? ''));
        $parsed = filter_var($priceInput, FILTER_VALIDATE_FLOAT);
        if ($priceInput === '' || $parsed === false || $parsed <= 0 || $parsed > MPU_MAX_PRICE) {
            respond(['success' => false, 'error' => "Row {$rowNo}: enter a valid New Unit Price above 0."], 422);
        }
        $unitPrice = round($parsed, 2);
        $validated[] = [
            'medicine_id' => $medicineId,
            'unit_price' => $unitPrice,
            'selling_price' => mpu_selling_price($unitPrice),
        ];
    }

    $updateMonth = $eligibility['current_month'];
    $updateYear = $eligibility['year'];
    $totalRows = count($validated);
    $updatedCount = 0;
    $unchangedCount = 0;

    $conn->begin_transaction();
    try {
        // Re-check inside the transaction, under a lock on the schedule
        // row, which serialises confirms: two submissions arriving at
        // nearly the same moment queue here, and the second one sees the
        // first one's completed run. Also catches the admin unticking
        // this month between the page loading and the confirm.
        $lockRes = $conn->query('SELECT * FROM medicine_price_update_schedule WHERE id = 1 FOR UPDATE');
        $schedule = $lockRes ? $lockRes->fetch_assoc() : null;
        if (
            !$schedule
            || !in_array($updateMonth, mpu_update_months($conn), true)
            || mpu_period_completed($conn, $updateMonth, $updateYear)
        ) {
            throw new RuntimeException('This price update period is no longer open. Please refresh the page.');
        }

        // Every medicine must still exist; locked so a concurrent edit
        // elsewhere can't leave this transaction reading stale prices.
        $ids = array_column($validated, 'medicine_id');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $existingStmt = $conn->prepare("SELECT medicine_id FROM inventory_medicines WHERE medicine_id IN ({$placeholders}) FOR UPDATE");
        $existingStmt->bind_param(str_repeat('i', count($ids)), ...$ids);
        $existingStmt->execute();
        $found = [];
        $existingRes = $existingStmt->get_result();
        while ($r = $existingRes->fetch_assoc()) {
            $found[(int) $r['medicine_id']] = true;
        }
        $existingStmt->close();
        foreach ($ids as $id) {
            if (!isset($found[$id])) {
                throw new RuntimeException('A medicine in this update is no longer in the catalog. Nothing was changed — please read the file again.');
            }
        }

        // Current (pre-update) prices, locked, so "previous price" in
        // history reflects exactly what was true the instant before this
        // transaction changed it.
        $currentStmt = $conn->prepare("SELECT medicine_id, unit_price, selling_price FROM medicine_current_prices WHERE medicine_id IN ({$placeholders}) FOR UPDATE");
        $currentStmt->bind_param(str_repeat('i', count($ids)), ...$ids);
        $currentStmt->execute();
        $previous = [];
        $currentRes = $currentStmt->get_result();
        while ($r = $currentRes->fetch_assoc()) {
            $previous[(int) $r['medicine_id']] = [
                'unit_price' => $r['unit_price'] !== null ? (float) $r['unit_price'] : null,
                'selling_price' => $r['selling_price'] !== null ? (float) $r['selling_price'] : null,
            ];
        }
        $currentStmt->close();

        // Insert the run record now to get a run_id for the history rows below.
        $runStmt = $conn->prepare(
            'INSERT INTO medicine_price_update_runs (update_month, update_year, performed_by, total_rows, updated_count, unchanged_count, invalid_count)
             VALUES (?, ?, ?, ?, 0, 0, 0)'
        );
        $runStmt->bind_param('iiii', $updateMonth, $updateYear, $pharmacistId, $totalRows);
        $runStmt->execute();
        $runId = $runStmt->insert_id;
        $runStmt->close();

        $upsertStmt = $conn->prepare(
            'INSERT INTO medicine_current_prices (medicine_id, unit_price, selling_price, last_updated_at, last_updated_by)
             VALUES (?, ?, ?, NOW(), ?)
             ON DUPLICATE KEY UPDATE unit_price = VALUES(unit_price), selling_price = VALUES(selling_price),
                 last_updated_at = VALUES(last_updated_at), last_updated_by = VALUES(last_updated_by)'
        );
        $historyStmt = $conn->prepare(
            'INSERT INTO medicine_price_history
                (medicine_id, run_id, previous_unit_price, new_unit_price, previous_selling_price, new_selling_price, update_month, update_year, performed_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        foreach ($validated as $line) {
            $prev = $previous[$line['medicine_id']] ?? ['unit_price' => null, 'selling_price' => null];
            $changed = $prev['unit_price'] === null || abs($prev['unit_price'] - $line['unit_price']) >= 0.005;

            $upsertStmt->bind_param('iddi', $line['medicine_id'], $line['unit_price'], $line['selling_price'], $pharmacistId);
            $upsertStmt->execute();

            if ($changed) {
                $historyStmt->bind_param(
                    'iiddddiii',
                    $line['medicine_id'],
                    $runId,
                    $prev['unit_price'],
                    $line['unit_price'],
                    $prev['selling_price'],
                    $line['selling_price'],
                    $updateMonth,
                    $updateYear,
                    $pharmacistId
                );
                $historyStmt->execute();
                $updatedCount++;
            } else {
                $unchangedCount++;
            }
        }
        $upsertStmt->close();
        $historyStmt->close();

        $summaryStmt = $conn->prepare('UPDATE medicine_price_update_runs SET updated_count = ?, unchanged_count = ? WHERE run_id = ?');
        $summaryStmt->bind_param('iii', $updatedCount, $unchangedCount, $runId);
        $summaryStmt->execute();
        $summaryStmt->close();

        // Record the most recent completed period (display info only - the
        // once-per-month rule reads medicine_price_update_runs), and only on
        // a successful commit. There is no "next month" to flip to any
        // more: every ticked month is open once.
        $advanceStmt = $conn->prepare(
            'UPDATE medicine_price_update_schedule
             SET last_completed_month = ?, last_completed_year = ?, last_completed_at = NOW(), last_completed_by = ?
             WHERE id = 1'
        );
        $advanceStmt->bind_param('iii', $updateMonth, $updateYear, $pharmacistId);
        $advanceStmt->execute();
        $advanceStmt->close();

        $conn->commit();
    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        error_log('medicine price update confirm failed: ' . $e->getMessage());
        respond(['success' => false, 'error' => 'Could not apply this price update. Nothing was changed — please try again.'], 500);
    } catch (RuntimeException $e) {
        $conn->rollback();
        respond(['success' => false, 'error' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('medicine price update confirm failed: ' . $e->getMessage());
        respond(['success' => false, 'error' => 'Could not apply this price update. Nothing was changed — please try again.'], 500);
    }

    write_audit_log(
        $conn,
        $pharmacistId,
        'pharmacist',
        'medicine_price_bulk_update',
        'medicine_pricing',
        'Bulk price update (' . mpu_month_label($updateMonth) . " {$updateYear}): {$updatedCount} updated, {$unchangedCount} unchanged, out of {$totalRows} submitted."
    );

    respond([
        'success' => true,
        'updated' => $updatedCount,
        'unchanged' => $unchangedCount,
        'total' => $totalRows,
        'next_month' => (function () use ($conn, $updateMonth, $updateYear) {
            $next = mpu_next_open_month(mpu_update_months($conn), $updateMonth, $updateYear);
            return mpu_month_label($next['month']) . ' ' . $next['year'];
        })(),
    ]);
}

respond(['success' => false, 'error' => 'Unknown action.'], 400);
