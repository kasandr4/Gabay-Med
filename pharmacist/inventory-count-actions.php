<?php
// pharmacist/inventory-count-actions.php
// JSON action endpoint backing inventory-count.php's "Assign Count" and
// "Confirm & Finalize" actions. Mirrors the conventions already
// established across this app's other action endpoints (delivery-actions.php,
// dispense-actions.php, admin/inventory-actions.php): single
// action-routed JSON endpoint, CSRF-checked, prepared statements only.
//
// assign_batch snapshots inventory_medicines.current_stock into
// system_count AT THE MOMENT OF ASSIGNMENT for every medicine in the
// batch — that's the "hidden from staff" number staff/inventory-count.php
// never selects/echoes to the counting screen.
//
// confirm_batch is the merged Review & Recount + Final Confirmation step
// (see the scope note atop inventory-count.php for why these two OMCDH
// mockup screens are one action here). It writes each line's final_count
// (defaulting to staff_count if the pharmacist didn't type a correction)
// and remarks, marks the batch confirmed, and rolls
// the count forward from the moment it was TAKEN (not the moment it's
// being confirmed) using medicine_batches deliveries and
// medicine_exit_log dispenses recorded since then, so a delivery or
// dispense that happened while the batch sat in "Awaiting Review" isn't
// silently wiped out by an overwrite.
//
// BATCH RECONCILIATION: the same confirmation also applies its result to
// medicine_batches, not just inventory_medicines.current_stock, so
// current_stock and SUM(units_remaining) stay equal (the rule dispense-
// actions.php and expiry-batch-actions.php already rely on). A shortage
// is taken out of batches soonest-expiry-first (the dispensing order);
// stock found beyond what the system expected is added as a new batch with
// source 'count_adjustment'. Every batch touched is saved on the report
// line (batch_changes) so the correction is traceable per batch.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/notifications.php';
require_once '../includes/audit_log.php';
require_once '../includes/inventory_count_rules.php'; // due date, review window, one open count per medicine (2026-10-17)

header('Content-Type: application/json');

function respond($data, $status = 200)
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

/**
 * Makes SUM(medicine_batches.units_remaining) for one medicine equal
 * $targetStock. Call inside the caller's open transaction.
 *
 * The difference is measured against the batches themselves, not against
 * current_stock, so the result is exact even if the two had already drifted.
 * Returns the batches touched: [batch_id, batch_no, expiry_date, units]
 * where units is negative for units removed and positive for units added.
 *
 * A count is taken per medicine, not per batch, so WHICH batch lost units is
 * an allocation rule (soonest expiry first, same as dispensing), not an
 * observed fact.
 */
function reconcileBatchesToStock($conn, $medicineId, $targetStock, $countNumber)
{
    $sel = $conn->prepare(
        "SELECT batch_id, batch_no, expiry_date, units_remaining
         FROM medicine_batches
         WHERE medicine_id = ? AND units_remaining > 0
         ORDER BY (expiry_date IS NULL) ASC, expiry_date ASC, batch_id ASC
         FOR UPDATE"
    );
    $sel->bind_param('i', $medicineId);
    $sel->execute();
    $batches = $sel->get_result()->fetch_all(MYSQLI_ASSOC);
    $sel->close();

    $batchTotal = 0;
    foreach ($batches as $b) {
        $batchTotal += (int) $b['units_remaining'];
    }

    $delta = $targetStock - $batchTotal;
    $changes = [];

    if ($delta < 0) {
        $toRemove = -$delta;
        foreach ($batches as $b) {
            if ($toRemove <= 0) {
                break;
            }
            $take = min($toRemove, (int) $b['units_remaining']);
            $upd = $conn->prepare("UPDATE medicine_batches SET units_remaining = units_remaining - ? WHERE batch_id = ?");
            $upd->bind_param('ii', $take, $b['batch_id']);
            $upd->execute();
            $upd->close();
            $changes[] = [
                'batch_id' => (int) $b['batch_id'],
                'batch_no' => $b['batch_no'],
                'expiry_date' => $b['expiry_date'],
                'units' => -$take,
            ];
            $toRemove -= $take;
        }
    } elseif ($delta > 0) {
        // created_by stays NULL on purpose: across this app that column marks
        // manually recorded stock (dashboards, Stock Received report, batch
        // history all filter on it), and a count correction is not a delivery.
        // Who confirmed it is on the saved report and in the audit log.
        $batchNo = 'COUNT-' . $countNumber;
        $note = 'Found stock recorded at Final Confirmation of ' . $countNumber;
        $ins = $conn->prepare(
            "INSERT INTO medicine_batches (medicine_id, source, donor_notes, batch_no, units_received, units_remaining, expiry_date, received_at, created_by)
             VALUES (?, 'count_adjustment', ?, ?, ?, ?, NULL, NOW(), NULL)"
        );
        $ins->bind_param('issii', $medicineId, $note, $batchNo, $delta, $delta);
        try {
            $ins->execute();
        } catch (\Throwable $e) {
            // 1265 = "Data truncated": strict-mode MySQL rejecting an ENUM value
            // the column doesn't have yet (migration 019 not run).
            // Caught as \Throwable and checked with instanceof (2026-10-16):
            // the editor flagged `throw $e;` when $e was typed as
            // mysqli_sql_exception (its PHP stubs don't always know the
            // class). Same behaviour - anything else is re-thrown as is.
            if ($e instanceof \mysqli_sql_exception && (int) $e->getCode() === 1265) {
                throw new Exception('count_adjustment_source_missing');
            }
            throw $e;
        }
        $newBatchId = (int) $ins->insert_id;
        $ins->close();

        // If the database hasn't had 019_add_count_adjustment_batch_source.sql
        // run yet, a non-strict MySQL setting stores an unknown ENUM value as
        // '' instead of erroring. Catch that here so the whole confirmation
        // rolls back rather than saving a batch with a blank source.
        $srcChk = $conn->prepare("SELECT source FROM medicine_batches WHERE batch_id = ?");
        $srcChk->bind_param('i', $newBatchId);
        $srcChk->execute();
        $storedSource = $srcChk->get_result()->fetch_assoc()['source'] ?? '';
        $srcChk->close();
        if ($storedSource !== 'count_adjustment') {
            throw new Exception('count_adjustment_source_missing');
        }
        $changes[] = [
            'batch_id' => $newBatchId,
            'batch_no' => $batchNo,
            'expiry_date' => null,
            'units' => $delta,
        ];
    }

    // Safety net: if the batches still don't add up to the target, abort so
    // the caller's transaction rolls back rather than saving a half-fix.
    $chk = $conn->prepare("SELECT COALESCE(SUM(units_remaining), 0) AS total FROM medicine_batches WHERE medicine_id = ?");
    $chk->bind_param('i', $medicineId);
    $chk->execute();
    $after = (int) $chk->get_result()->fetch_assoc()['total'];
    $chk->close();
    if ($after !== (int) $targetStock) {
        throw new Exception('Batch quantities could not be reconciled for medicine ' . $medicineId . '.');
    }

    return $changes;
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

switch ($action) {

    // ------------------------------------------------------------
    // Assign New Count
    // ------------------------------------------------------------
    case 'assign_batch': {
            $assignedTo = (int) ($_POST['assigned_to'] ?? 0);
            $assignmentMode = $_POST['assignment_mode'] ?? 'selection';
            $fromItem = filter_var($_POST['from_item'] ?? null, FILTER_VALIDATE_INT);
            $toItem = filter_var($_POST['to_item'] ?? null, FILTER_VALIDATE_INT);
            $assignedDate = trim($_POST['assigned_date'] ?? date('Y-m-d'));
            $dueDate = trim($_POST['due_date'] ?? '');
            $notes = trim($_POST['notes'] ?? '');
            $medicineIds = array_map('intval', $_POST['medicine_ids'] ?? []);
            $medicineIds = array_values(array_unique(array_filter($medicineIds, fn($id) => $id > 0)));

            $parsedAssignedDate = DateTime::createFromFormat('!Y-m-d', $assignedDate);
            if (!$parsedAssignedDate || $parsedAssignedDate->format('Y-m-d') !== $assignedDate) {
                respond(['success' => false, 'error' => 'Enter a valid assignment date.'], 422);
            }
            // Date limits (2026-10-17): a count is assigned from today up to a
            // year ahead, and is due on or after the day it's assigned.
            if ($assignedDate < date('Y-m-d') || $assignedDate > date('Y-m-d', strtotime('+1 year'))) {
                respond(['success' => false, 'error' => 'The assignment date must be from today up to one year ahead.'], 422);
            }
            // Rule 1: every count has a due date - 7 days after it's assigned
            // unless the pharmacist picks another.
            if ($dueDate === '') {
                $dueDate = ic_default_due($assignedDate);
            }
            if ($dueDate !== '') {
                $parsedDueDate = DateTime::createFromFormat('!Y-m-d', $dueDate);
                if (!$parsedDueDate || $parsedDueDate->format('Y-m-d') !== $dueDate) {
                    respond(['success' => false, 'error' => 'Enter a valid due date.'], 422);
                }
                if ($dueDate < $assignedDate || $dueDate > date('Y-m-d', strtotime($assignedDate . ' +1 year'))) {
                    respond(['success' => false, 'error' => 'The due date must be on or after the assignment date, within one year.'], 422);
                }
            }
            if (mb_strlen($notes) > 1000) {
                respond(['success' => false, 'error' => 'Notes can be up to 1,000 characters.'], 422);
            }

            if ($assignmentMode === 'range') {
                if ($fromItem === false || $toItem === false || $fromItem < 1 || $toItem < $fromItem) {
                    respond(['success' => false, 'error' => 'Enter a valid item number range.'], 422);
                }

                $rangeStmt = $conn->prepare(
                    "SELECT im.medicine_id
                     FROM inventory_medicines im
                     WHERE im.medicine_id BETWEEN ? AND ?
                     ORDER BY im.medicine_id ASC"
                );
                $rangeStmt->bind_param("ii", $fromItem, $toItem);
                $rangeStmt->execute();
                $rangeRows = $rangeStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $rangeStmt->close();
                foreach ($rangeRows as $row) {
                    $medicineIds[] = (int) $row['medicine_id'];
                }
                $medicineIds = array_values(array_unique($medicineIds));
            } elseif ($assignmentMode !== 'selection') {
                respond(['success' => false, 'error' => 'Invalid assignment mode.'], 422);
            }

            if ($assignedTo <= 0 || empty($medicineIds)) {
                respond(['success' => false, 'error' => $assignmentMode === 'range' ? 'No medicines were found in that item number range.' : 'Select a staff member and at least one medicine.'], 422);
            }

            // Rule 4: a medicine can be in only one open count at a time.
            $conflicts = ic_open_conflicts($conn, $medicineIds);
            if ($conflicts) {
                $names = array_map(fn($c) => $c['name'] . ' (' . $c['batch'] . ')', array_slice(array_values($conflicts), 0, 5));
                $more = count($conflicts) > 5 ? ' and ' . (count($conflicts) - 5) . ' more' : '';
                respond(['success' => false, 'error' => 'Already in an open count: ' . implode(', ', $names) . $more . '. Finish or cancel that count first, or leave these out.'], 409);
            }

            // Confirm assignedTo really is an active INVENTORY staff
            // account — a tampered/mistaken user_id landing on a
            // front-desk staff, patient, or doctor row would otherwise
            // pass a plain role='staff' check but make no sense (see
            // 013_staff_subtype.sql).
            $check = $conn->prepare("SELECT user_id FROM users WHERE user_id = ? AND role = 'staff' AND staff_type = 'inventory' AND is_active = 1");
            $check->bind_param("i", $assignedTo);
            $check->execute();
            $validStaff = $check->get_result()->fetch_assoc();
            $check->close();
            if (!$validStaff) {
                respond(['success' => false, 'error' => 'Selected staff member is not valid.'], 422);
            }

            $conn->begin_transaction();
            try {
                $year = date('Y');
                $seed = $conn->prepare(
                    "INSERT INTO inventory_count_batches (batch_number, assigned_to, assigned_by, assigned_at, due_date, notes, status)
                     VALUES ('', ?, ?, ?, ?, ?, 'pending')"
                );
                $assignedAt = $assignedDate . ' 00:00:00';
                $dueDateParam = $dueDate !== '' ? $dueDate : null;
                $notesParam = $notes !== '' ? $notes : null;
                $seed->bind_param("iisss", $assignedTo, $pharmacistId, $assignedAt, $dueDateParam, $notesParam);
                $seed->execute();
                $batchId = $seed->insert_id;
                $seed->close();

                // IC-YYYY-NNNNNN, same sequential-per-year convention as
                // PO numbers in admin/inventory-actions.php.
                $batchNumber = sprintf('IC-%s-%06d', $year, $batchId);
                $upd = $conn->prepare("UPDATE inventory_count_batches SET batch_number = ? WHERE batch_id = ?");
                $upd->bind_param("si", $batchNumber, $batchId);
                $upd->execute();
                $upd->close();

                // Snapshot current_stock for every selected medicine NOW —
                // this is the hidden "correct" number staff never sees.
                $placeholders = implode(',', array_fill(0, count($medicineIds), '?'));
                $types = str_repeat('i', count($medicineIds));
                $stockStmt = $conn->prepare(
                    "SELECT im.medicine_id, im.current_stock
                     FROM inventory_medicines im
                     WHERE im.medicine_id IN ($placeholders)"
                );
                $stockStmt->bind_param($types, ...$medicineIds);
                $stockStmt->execute();
                $stockResult = $stockStmt->get_result();
                $stockByMedicine = [];
                while ($row = $stockResult->fetch_assoc()) {
                    $stockByMedicine[(int) $row['medicine_id']] = (int) $row['current_stock'];
                }
                $stockStmt->close();

                if (count($stockByMedicine) !== count($medicineIds)) {
                    throw new Exception('One or more selected medicines no longer exist.');
                }

                $itemStmt = $conn->prepare(
                    "INSERT INTO inventory_count_items (batch_id, medicine_id, system_count) VALUES (?, ?, ?)"
                );
                foreach ($medicineIds as $medId) {
                    $systemCount = $stockByMedicine[$medId];
                    $itemStmt->bind_param("iii", $batchId, $medId, $systemCount);
                    $itemStmt->execute();
                }
                $itemStmt->close();

                $conn->commit();
            } catch (Exception $e) {
                $conn->rollback();
                // Surface our own validation messages ("medicine no longer
                // exists") as-is — only mask genuine unexpected DB failures
                // behind the generic message, same distinction
                // admin/inventory-actions.php's create_purchase_order makes
                // between its own thrown messages and a real 500.
                $knownMessages = [
                    'One or more selected medicines no longer exist.',
                ];
                $message = in_array($e->getMessage(), $knownMessages, true)
                    ? $e->getMessage()
                    : 'Could not create the count batch. Please try again.';
                respond(['success' => false, 'error' => $message], $message === $e->getMessage() ? 422 : 500);
            }

            create_notification(
                $conn,
                $assignedTo,
                "New inventory count assigned to you — {$batchNumber} (" . count($medicineIds) . " item" . (count($medicineIds) === 1 ? '' : 's') . ").",
                'inventory-count.php',
                'info'
            );
            // Name, not "staff user 36" (2026-10-16).
            $assigneeStmt = $conn->prepare("SELECT CONCAT(first_name, ' ', last_name) AS n FROM users WHERE user_id = ?");
            $assigneeStmt->bind_param('i', $assignedTo);
            $assigneeStmt->execute();
            $assigneeName = $assigneeStmt->get_result()->fetch_assoc()['n'] ?? ('staff user ' . $assignedTo);
            $assigneeStmt->close();
            write_audit_log($conn, $pharmacistId, 'pharmacist', 'batch_assigned', 'inventory', "Assigned {$batchNumber} to {$assigneeName} with " . count($medicineIds) . ' medicine item' . (count($medicineIds) === 1 ? '' : 's') . '.');

            respond(['success' => true, 'message' => 'Count batch assigned.', 'batch_id' => $batchId]);
            break;
        }

        // ------------------------------------------------------------
        // Confirm & Finalize (merged Review & Recount + Final Confirmation)
        // ------------------------------------------------------------
    case 'confirm_batch': {
            $batchId = (int) ($_POST['batch_id'] ?? 0);
            $finalCounts = $_POST['final_count'] ?? [];   // item_id => value
            $remarks = $_POST['remarks'] ?? [];           // item_id => text

            $batchStmt = $conn->prepare(
                "SELECT batch_id, batch_number, assigned_to, status, submitted_at FROM inventory_count_batches WHERE batch_id = ? AND assigned_by = ?"
            );
            $batchStmt->bind_param("ii", $batchId, $pharmacistId);
            $batchStmt->execute();
            $batch = $batchStmt->get_result()->fetch_assoc();
            $batchStmt->close();

            if (!$batch) respond(['success' => false, 'error' => 'Batch not found.'], 404);
            if ($batch['status'] !== 'submitted') {
                respond(['success' => false, 'error' => 'This batch is not awaiting review.'], 409);
            }
            // Rule 3: a count is confirmed within IC_REVIEW_DAYS of being
            // submitted - an older one no longer matches the shelf.
            if (ic_is_stale($batch)) {
                respond(['success' => false, 'error' => 'This count was submitted on ' . date('M j, Y', strtotime($batch['submitted_at'])) . ', more than ' . IC_REVIEW_DAYS . ' days ago, so it no longer matches the shelf. Send it back for a recount instead.'], 409);
            }

            $expectedCol = ic_has_expected($conn) ? 'ici.expected_count' : 'NULL';
            $itemsStmt = $conn->prepare(
                "SELECT ici.item_id, ici.medicine_id, ici.system_count, $expectedCol AS expected_count, ici.staff_count, im.name AS medicine_name,
                        im.unit
                 FROM inventory_count_items ici
                 JOIN inventory_medicines im ON im.medicine_id = ici.medicine_id
                 WHERE ici.batch_id = ?"
            );
            $itemsStmt->bind_param("i", $batchId);
            $itemsStmt->execute();
            $items = $itemsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $itemsStmt->close();

            // Limits (2026-10-17): a final count is a whole number from 0 to
            // 9,999,999 and a remark is up to 255 characters (its column size).
            foreach ((array) $finalCounts as $fcValue) {
                if ($fcValue !== null && $fcValue !== '' && !preg_match('/^\d{1,7}$/', trim((string) $fcValue))) {
                    respond(['success' => false, 'error' => 'Each final count must be a whole number from 0 to 9,999,999.'], 422);
                }
            }
            foreach ((array) $remarks as $rmValue) {
                if (mb_strlen(trim((string) $rmValue)) > 255) {
                    respond(['success' => false, 'error' => 'Each remark can be up to 255 characters.'], 422);
                }
            }

            $reportLines = [];
            $totalFinalCount = 0;
            $unitsRemovedFromBatches = 0;
            $unitsAddedToBatches = 0;
            $conn->begin_transaction();
            try {
                // Roll-forward cutoff: the count was TAKEN when Staff
                // submitted, not right now — see header comment. Fetched
                // once, used for every item in this batch.
                $sinceStmt = $conn->prepare("SELECT submitted_at FROM inventory_count_batches WHERE batch_id = ?");
                $sinceStmt->bind_param("i", $batchId);
                $sinceStmt->execute();
                $submittedAt = $sinceStmt->get_result()->fetch_assoc()['submitted_at'];
                $sinceStmt->close();

                foreach ($items as $item) {
                    $itemId = (int) $item['item_id'];
                    $medicineId = (int) $item['medicine_id'];

                    // Default to what staff counted; pharmacist can type a
                    // correction in the Final Count field per line.
                    $submittedFinal = $finalCounts[$itemId] ?? null;
                    $final = ($submittedFinal !== null && $submittedFinal !== '')
                        ? (int) $submittedFinal
                        : (int) $item['staff_count'];
                    if ($final < 0) $final = 0;

                    $remark = trim($remarks[$itemId] ?? '');
                    $remarkParam = $remark !== '' ? $remark : null;
                    $totalFinalCount += $final;
                    $reportLines[] = [
                        'item_number' => $itemId,
                        'medicine_id' => $medicineId,
                        'medicine' => $item['medicine_name'],
                        'unit' => $item['unit'],
                        'system_count' => (int) $item['system_count'],
                        // Rule 5: stock when the count was submitted (falls
                        // back to the stock at assignment for older counts).
                        'expected_count' => $item['expected_count'] !== null ? (int) $item['expected_count'] : (int) $item['system_count'],
                        'staff_count' => (int) $item['staff_count'],
                        'final_count' => $final,
                        'difference' => $final - ($item['expected_count'] !== null ? (int) $item['expected_count'] : (int) $item['system_count']),
                        'remarks' => $remark,
                    ];

                    $upd = $conn->prepare("UPDATE inventory_count_items SET final_count = ?, remarks = ? WHERE item_id = ?");
                    $upd->bind_param("isi", $final, $remarkParam, $itemId);
                    $upd->execute();
                    $upd->close();

                    // Roll-forward: add back any delivery and
                    // subtract any dispense recorded since the count was
                    // submitted, before writing current_stock — otherwise
                    // a delivery or dispense that lands while the batch
                    // sits in "Awaiting Review" would be silently erased
                    // by a flat overwrite.
                    $deliveredSince = $conn->prepare(
                        "SELECT COALESCE(SUM(units_received), 0) AS total FROM medicine_batches WHERE medicine_id = ? AND received_at > ? AND source <> 'count_adjustment'"
                    );
                    $deliveredSince->bind_param("is", $medicineId, $submittedAt);
                    $deliveredSince->execute();
                    $unitsDeliveredSince = (int) $deliveredSince->get_result()->fetch_assoc()['total'];
                    $deliveredSince->close();

                    $dispensedSince = $conn->prepare(
                        "SELECT COALESCE(SUM(units_deducted), 0) AS total FROM medicine_exit_log WHERE medicine_id = ? AND scanned_at > ?"
                    );
                    $dispensedSince->bind_param("is", $medicineId, $submittedAt);
                    $dispensedSince->execute();
                    $unitsDispensedSince = (int) $dispensedSince->get_result()->fetch_assoc()['total'];
                    $dispensedSince->close();

                    $newStock = max(0, $final + $unitsDeliveredSince - $unitsDispensedSince);

                    // Apply the same correction to the batches (see the
                    // BATCH RECONCILIATION note in the header) and keep what
                    // changed on this line of the saved report.
                    $batchChanges = reconcileBatchesToStock($conn, $medicineId, $newStock, $batch['batch_number']);
                    $reportLines[count($reportLines) - 1]['batch_changes'] = $batchChanges;
                    foreach ($batchChanges as $change) {
                        if ($change['units'] < 0) {
                            $unitsRemovedFromBatches += -$change['units'];
                        } else {
                            $unitsAddedToBatches += $change['units'];
                        }
                    }

                    $stockUpd = $conn->prepare("UPDATE inventory_medicines SET current_stock = ? WHERE medicine_id = ?");
                    $stockUpd->bind_param("ii", $newStock, $medicineId);
                    $stockUpd->execute();
                    $stockUpd->close();
                }

                $closeBatch = $conn->prepare(
                    "UPDATE inventory_count_batches SET status = 'confirmed', confirmed_by = ?, confirmed_at = NOW() WHERE batch_id = ?"
                );
                $closeBatch->bind_param("ii", $pharmacistId, $batchId);
                $closeBatch->execute();
                $closeBatch->close();

                $reportName = 'Final Confirmation Report - ' . date('Y-m-d');
                $snapshotData = json_encode($reportLines, JSON_UNESCAPED_SLASHES);
                if ($snapshotData === false) {
                    throw new Exception('Could not encode the report snapshot.');
                }
                $reportInsert = $conn->prepare(
                    "INSERT INTO inventory_count_reports
                        (batch_id, report_name, saved_by, total_items, total_count, snapshot_data)
                     VALUES (?, ?, ?, ?, ?, ?)"
                );
                $totalItems = count($reportLines);
                $reportInsert->bind_param('isiiis', $batchId, $reportName, $pharmacistId, $totalItems, $totalFinalCount, $snapshotData);
                $reportInsert->execute();
                $reportInsert->close();

                $conn->commit();
            } catch (Exception $e) {
                $conn->rollback();
                if ($e->getMessage() === 'count_adjustment_source_missing') {
                    respond(['success' => false, 'error' => 'This database has not been updated for count adjustments yet. Run 019_add_count_adjustment_batch_source.sql, then confirm this batch again.'], 500);
                }
                respond(['success' => false, 'error' => 'Could not finalize this batch. Please try again.'], 500);
            }

            create_notification(
                $conn,
                $batch['assigned_to'],
                "Your inventory count {$batch['batch_number']} was reviewed and confirmed.",
                'inventory-count.php',
                'success'
            );
            write_audit_log($conn, $pharmacistId, 'pharmacist', 'batch_confirmed', 'inventory', "Confirmed {$batch['batch_number']} with " . count($reportLines) . " items and total final count {$totalFinalCount}. Batch adjustments: {$unitsRemovedFromBatches} unit(s) removed, {$unitsAddedToBatches} unit(s) added.");

            respond(['success' => true, 'message' => 'Batch confirmed — inventory updated.']);
            break;
        }

        // ------------------------------------------------------------
        // Send Back for Recount — partial, item-level. Only the specific
        // flagged item(s) get cleared and re-opened to staff; everything
        // else in the batch keeps its already-submitted staff_count.
        // Reverting the WHOLE batch to 'pending' (rather than adding a
        // per-item status) is what re-enables staff's editable form —
        // staff/inventory-count-actions.php already gates all editing on
        // status === 'pending', so no staff-side changes were needed for
        // this feature at all.
        // ------------------------------------------------------------
    case 'request_recount': {
            $batchId = (int) ($_POST['batch_id'] ?? 0);
            $recountItemIds = array_map('intval', $_POST['recount_item_ids'] ?? []);
            $recountItemIds = array_values(array_unique(array_filter($recountItemIds, fn($id) => $id > 0)));

            if (empty($recountItemIds)) {
                respond(['success' => false, 'error' => 'Select at least one item to send back for recount.'], 422);
            }

            $batchStmt = $conn->prepare(
                "SELECT batch_id, batch_number, assigned_to, notes, status, due_date, submitted_at FROM inventory_count_batches WHERE batch_id = ? AND assigned_by = ?"
            );
            $batchStmt->bind_param("ii", $batchId, $pharmacistId);
            $batchStmt->execute();
            $batch = $batchStmt->get_result()->fetch_assoc();
            $batchStmt->close();

            if (!$batch) respond(['success' => false, 'error' => 'Batch not found.'], 404);
            if ($batch['status'] !== 'submitted') {
                respond(['success' => false, 'error' => 'This batch is not awaiting review.'], 409);
            }

            // Only touch items that actually belong to this batch — same
            // tamper guard staff-side save_progress/submit_batch use.
            $validStmt = $conn->prepare("SELECT item_id FROM inventory_count_items WHERE batch_id = ?");
            $validStmt->bind_param("i", $batchId);
            $validStmt->execute();
            $validItemIds = array_column($validStmt->get_result()->fetch_all(MYSQLI_ASSOC), 'item_id');
            $validStmt->close();
            $recountItemIds = array_values(array_intersect($recountItemIds, $validItemIds));
            // A count too old to confirm (rule 3) is recounted in full - the
            // other lines are just as old as the ones that look wrong.
            if (ic_is_stale($batch)) {
                $recountItemIds = array_values(array_map('intval', $validItemIds));
            }
            if (empty($recountItemIds)) {
                respond(['success' => false, 'error' => 'Select at least one item to send back for recount.'], 422);
            }

            $conn->begin_transaction();
            try {
                $placeholders = implode(',', array_fill(0, count($recountItemIds), '?'));
                $types = str_repeat('i', count($recountItemIds));
                $clear = $conn->prepare(
                    "UPDATE inventory_count_items SET staff_count = NULL WHERE batch_id = ? AND item_id IN ($placeholders)"
                );
                $clear->bind_param('i' . $types, $batchId, ...$recountItemIds);
                $clear->execute();
                $clear->close();

                // Appended to the SAME notes field staff already sees as
                // "Instructions" — deliberately generic (item count only,
                // no medicine names, no system counts, no pharmacist
                // reasoning) so the blind-count guarantee holds: staff
                // learns a recount is needed, never why or by how much.
                $recountNote = count($recountItemIds) . ' item' . (count($recountItemIds) === 1 ? '' : 's') . ' need' . (count($recountItemIds) === 1 ? 's' : '') . ' to be recounted.';
                $existingNotes = trim((string) ($batch['notes'] ?? ''));
                $newNotes = $existingNotes !== '' ? $existingNotes . ' | Recount requested: ' . $recountNote : 'Recount requested: ' . $recountNote;

                // A recount gets a fresh due date when the old one has passed
                // or is too close (rule 1/2) - otherwise it would be overdue
                // the moment it is sent back.
                $recountDue = max((string) ($batch['due_date'] ?? ''), ic_default_due(date('Y-m-d')));
                $revert = $conn->prepare(
                    "UPDATE inventory_count_batches SET status = 'pending', submitted_at = NULL, notes = ?, due_date = ? WHERE batch_id = ?"
                );
                $revert->bind_param("ssi", $newNotes, $recountDue, $batchId);
                $revert->execute();
                $revert->close();

                $conn->commit();
            } catch (Exception $e) {
                $conn->rollback();
                respond(['success' => false, 'error' => 'Could not send this batch back for recount. Please try again.'], 500);
            }

            create_notification(
                $conn,
                $batch['assigned_to'],
                "{$batch['batch_number']} needs a recount on " . count($recountItemIds) . " item" . (count($recountItemIds) === 1 ? '' : 's') . " before it can be reviewed.",
                'inventory-count.php',
                'warning'
            );
            write_audit_log($conn, $pharmacistId, 'pharmacist', 'recount_requested', 'inventory', "Sent {$batch['batch_number']} back for recount on " . count($recountItemIds) . ' item(s).');

            respond(['success' => true, 'message' => 'Sent back for recount.']);
            break;
        }

        // ------------------------------------------------------------
        // Extend the due date of a count still being counted (2026-10-17,
        // rule 2) - the way out of "Overdue".
        // ------------------------------------------------------------
    case 'extend_due': {
            $batchId = (int) ($_POST['batch_id'] ?? 0);
            $newDue = trim((string) ($_POST['due_date'] ?? ''));
            $st = $conn->prepare("SELECT batch_id, batch_number, assigned_to, status, due_date FROM inventory_count_batches WHERE batch_id = ? AND assigned_by = ?");
            $st->bind_param("ii", $batchId, $pharmacistId);
            $st->execute();
            $batch = $st->get_result()->fetch_assoc();
            $st->close();
            if (!$batch) respond(['success' => false, 'error' => 'Batch not found.'], 404);
            if ($batch['status'] !== 'pending') {
                respond(['success' => false, 'error' => 'Only a count that is still being counted can get a new due date.'], 409);
            }
            $d = DateTime::createFromFormat('!Y-m-d', $newDue);
            if (!$d || $d->format('Y-m-d') !== $newDue || $newDue < date('Y-m-d') || $newDue > date('Y-m-d', strtotime('+1 year'))) {
                respond(['success' => false, 'error' => 'Choose a new due date from today up to one year ahead.'], 422);
            }
            $up = $conn->prepare("UPDATE inventory_count_batches SET due_date = ? WHERE batch_id = ?");
            $up->bind_param("si", $newDue, $batchId);
            $up->execute();
            $up->close();
            $when = date('M j, Y', strtotime($newDue));
            create_notification($conn, (int) $batch['assigned_to'], "{$batch['batch_number']} is now due on {$when}.", 'inventory-count.php', 'info');
            write_audit_log($conn, $pharmacistId, 'pharmacist', 'count_due_extended', 'inventory', "Due date of {$batch['batch_number']} changed" . ($batch['due_date'] ? ' from ' . date('M j, Y', strtotime($batch['due_date'])) : '') . " to {$when}.");
            respond(['success' => true, 'message' => "Due date changed to {$when}."]);
            break;
        }

        // ------------------------------------------------------------
        // Cancel a count that hasn't been submitted yet (2026-10-17) - e.g.
        // an overdue one to be reassigned. Nothing in stock changes; the
        // medicines become free to be put in another count.
        // ------------------------------------------------------------
    case 'cancel_batch': {
            $batchId = (int) ($_POST['batch_id'] ?? 0);
            $st = $conn->prepare("SELECT batch_id, batch_number, assigned_to, status FROM inventory_count_batches WHERE batch_id = ? AND assigned_by = ?");
            $st->bind_param("ii", $batchId, $pharmacistId);
            $st->execute();
            $batch = $st->get_result()->fetch_assoc();
            $st->close();
            if (!$batch) respond(['success' => false, 'error' => 'Batch not found.'], 404);
            if ($batch['status'] !== 'pending') {
                respond(['success' => false, 'error' => 'Only a count that hasn\'t been submitted yet can be cancelled.'], 409);
            }
            $conn->begin_transaction();
            try {
                $del = $conn->prepare("DELETE FROM inventory_count_items WHERE batch_id = ?");
                $del->bind_param("i", $batchId);
                $del->execute();
                $del->close();
                $del = $conn->prepare("DELETE FROM inventory_count_batches WHERE batch_id = ? AND status = 'pending'");
                $del->bind_param("i", $batchId);
                $del->execute();
                $del->close();
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                respond(['success' => false, 'error' => 'Could not cancel this count. Please try again.'], 500);
            }
            create_notification($conn, (int) $batch['assigned_to'], "{$batch['batch_number']} was cancelled by the Head Pharmacist - you don't need to count it.", 'inventory-count.php', 'info');
            write_audit_log($conn, $pharmacistId, 'pharmacist', 'count_cancelled', 'inventory', "Cancelled {$batch['batch_number']} before it was submitted.");
            respond(['success' => true, 'message' => "{$batch['batch_number']} cancelled."]);
            break;
        }

    default:
        respond(['success' => false, 'error' => 'Unknown action.'], 400);
}
