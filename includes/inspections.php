<?php
// includes/inspections.php
//
// Storage Inspector (2026-10-07, 052_storage_inspector.sql) - shared helpers
// for the inspector's pages, the pharmacist's "Receipts to confirm" and the
// sidebar badge.
//
// Flow: inventory staff create the PR -> pharmacist approves -> the
// inspector inspects the delivery against the approved PR (or a donation) ->
// the pharmacist confirms -> stock goes in. (The Capitol PO step was removed
// on 2026-10-18; its leftover capitol/ folder was deleted on 2026-12-06.)
//
// 2026-10-09 (053_inspection_variance_conditions.sql): PO deliveries are
// checked as Requested / Received / Variance with a Condition per line
// (INSPECTION_CONDITIONS); no lot no. is typed - the batch is named from the
// PR on confirm (inspection_auto_batch_no).
// 2026-10-10: donations are bulk (one row per medicine, no lot no.) and share
// ONE batch number per donation - the STK-##### of its first batch.
// 2026-10-14 (057_expiry_from_box.sql): the expiry comes from the box
// (scanned, or month / year picked from the label - includes/expiry_scan.php)
// and the MANUFACTURER's lot no. is kept apart from GabayMed's batch no.:
//   inspection_items.lot_no     = GabayMed's batch no. (given on confirm)
//   inspection_items.mfr_lot_no = the manufacturer's lot no. (from the box)
// On confirm both go onto the stock batch (medicine_batches.batch_no / lot_no)
// with where the expiry came from (expiry_source).
// 2026-12-07 (sql/donation_new_medicine_2026-12-07.sql): a donation line can be
// a NEW medicine not in the catalog yet (medicine_id NULL + the typed name,
// includes/new_medicine.php). inspection_load() returns it with its typed
// name; inspection_confirm() refuses while one isn't added or matched, and
// saves each donation line's product code to its medicine on confirm.

const INSPECTION_STATUS = [
    'draft'     => ['Draft', 'gray'],
    'waiting'   => ['Waiting for pharmacist', 'warn'],
    'confirmed' => ['Confirmed · in stock', 'ok'],
    'returned'  => ['Returned — fix', 'bad'],
];

const INSPECTION_STAGE = [
    'waiting_po' => ['Approved — waiting for PO', 'gray'],
    'awaiting'   => ['Approved — awaiting delivery', 'blue'],
    'partial'    => ['Partial — items still to come', 'warn'],
    'inspecting' => ['Inspected — with pharmacist', 'warn'],
    'returned'   => ['Returned by pharmacist — fix', 'bad'],
];

function inspection_person(?string $first, ?string $last): string
{
    return trim(($first ?? '') . ' ' . ($last ?? '')) ?: '—';
}

/**
 * Approved PRs followed to delivery, oldest first (2026-10-07: POs are paper,
 * issued outside GabayMed, so deliveries are tracked by the approved PR).
 * Each row: pr_id, pr_no, items, requested_by, approved_by, approved_at,
 * po_no (typed on the latest inspection, if any), supplier, stage
 * (INSPECTION_STAGE key), open_inspection_id. $actionableOnly: the ones the
 * inspector can act on now (to inspect, or returned to fix).
 */
function inspection_tracker_rows(mysqli $conn, bool $actionableOnly = false): array
{
    $res = $conn->query(
        "SELECT pr.pr_id, pr.pr_no, pr.approved_at,
                (SELECT COUNT(*) FROM purchase_request_items i WHERE i.pr_id = pr.pr_id) AS items,
                rq.first_name AS rq_first, rq.last_name AS rq_last,
                ap.first_name AS ap_first, ap.last_name AS ap_last,
                (SELECT ins.inspection_id FROM inspections ins WHERE ins.pr_id = pr.pr_id AND ins.status IN ('draft','waiting','returned') ORDER BY ins.inspection_id DESC LIMIT 1) AS open_inspection_id,
                (SELECT ins.status FROM inspections ins WHERE ins.pr_id = pr.pr_id AND ins.status IN ('draft','waiting','returned') ORDER BY ins.inspection_id DESC LIMIT 1) AS open_status,
                (SELECT COUNT(*) FROM inspections ins WHERE ins.pr_id = pr.pr_id AND ins.status = 'confirmed') AS confirmed_count,
                (SELECT ins.po_no FROM inspections ins WHERE ins.pr_id = pr.pr_id AND ins.po_no IS NOT NULL ORDER BY ins.inspection_id DESC LIMIT 1) AS po_no,
                (SELECT ins.supplier_name FROM inspections ins WHERE ins.pr_id = pr.pr_id AND ins.supplier_name IS NOT NULL ORDER BY ins.inspection_id DESC LIMIT 1) AS supplier
         FROM purchase_requests pr
         LEFT JOIN users rq ON rq.user_id = pr.requested_by
         LEFT JOIN users ap ON ap.user_id = pr.approved_by
         WHERE pr.status = 'approved' AND pr.received_at IS NULL
         ORDER BY pr.approved_at ASC, pr.pr_id ASC"
    );
    $rows = [];
    while ($res && ($r = $res->fetch_assoc())) {
        if ($r['open_status'] === 'returned') {
            $stage = 'returned';
        } elseif ($r['open_status'] === 'waiting') {
            $stage = 'inspecting';
        } elseif ((int) $r['confirmed_count'] > 0) {
            $stage = 'partial';
        } else {
            $stage = 'awaiting';
        }
        if ($actionableOnly && !in_array($stage, ['awaiting', 'partial', 'returned'], true)) {
            continue;
        }
        $rows[] = [
            'pr_id' => (int) $r['pr_id'],
            'pr_no' => $r['pr_no'],
            'items' => (int) $r['items'],
            'requested_by' => inspection_person($r['rq_first'], $r['rq_last']),
            'approved_by' => inspection_person($r['ap_first'], $r['ap_last']),
            'approved_at' => $r['approved_at'],
            'po_no' => $r['po_no'],
            'supplier' => $r['supplier'],
            'stage' => $stage,
            'open_inspection_id' => $r['open_inspection_id'] !== null ? (int) $r['open_inspection_id'] : null,
        ];
    }
    return $rows;
}

/** Next IAR number: IAR-YYYY-NNNN (numbered within the year). */
function inspection_next_iar(mysqli $conn): string
{
    $year = date('Y');
    $like = 'IAR-' . $year . '-%';
    $stmt = $conn->prepare("SELECT MAX(CAST(SUBSTRING(iar_no, 10) AS UNSIGNED)) FROM inspections WHERE iar_no LIKE ?");
    $stmt->bind_param('s', $like);
    $stmt->execute();
    $n = (int) ($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    return 'IAR-' . $year . '-' . str_pad((string) ($n + 1), 4, '0', STR_PAD_LEFT);
}

/**
 * An approved PR's lines with what is still outstanding (requested minus what
 * earlier CONFIRMED inspections accepted), plus packaging for boxes
 * + pieces. Keys: pri_id, medicine_id, label, qty_ordered (= requested),
 * outstanding, unit_price_estimated, med_unit, units_per_box, box_label,
 * barcode (product code) and shelf_life_months (2026-10-14, expiry from the box).
 */
function inspection_pr_items(mysqli $conn, int $prId): array
{
    $stmt = $conn->prepare(
        "SELECT pri.pri_id, pri.medicine_id, pri.generic_name, pri.strength, pri.unit, pri.qty_requested AS qty_ordered,
                pri.unit_price_estimated,
                im.name AS medicine_name, im.unit AS med_unit, im.units_per_box, im.box_label,
                im.barcode, im.shelf_life_months,
                COALESCE((SELECT SUM(ii.qty_accepted) FROM inspection_items ii
                          JOIN inspections ins ON ins.inspection_id = ii.inspection_id
                          WHERE ii.pri_id = pri.pri_id AND ins.status = 'confirmed'), 0) AS already_accepted
         FROM purchase_request_items pri
         LEFT JOIN inventory_medicines im ON im.medicine_id = pri.medicine_id
         WHERE pri.pr_id = ? ORDER BY pri.pri_id ASC"
    );
    $stmt->bind_param('i', $prId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($rows as &$r) {
        $r['outstanding'] = max(0, (int) $r['qty_ordered'] - (int) $r['already_accepted']);
        $r['label'] = $r['medicine_name'] ?: trim($r['generic_name'] . ' ' . (string) $r['strength']);
    }
    unset($r);
    return $rows;
}

/** One inspection with its items (keyed by poi_id for PO inspections). */
function inspection_load(mysqli $conn, int $inspectionId): ?array
{
    $stmt = $conn->prepare("SELECT * FROM inspections WHERE inspection_id = ?");
    $stmt->bind_param('i', $inspectionId);
    $stmt->execute();
    $ins = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$ins) {
        return null;
    }
    $stmt = $conn->prepare(
        "SELECT ii.*, im.name AS medicine_name, im.unit AS med_unit FROM inspection_items ii
         LEFT JOIN inventory_medicines im ON im.medicine_id = ii.medicine_id
         WHERE ii.inspection_id = ? ORDER BY ii.item_id ASC"
    );
    $stmt->bind_param('i', $inspectionId);
    $stmt->execute();
    $ins['items'] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    // A new medicine (not in the catalog yet) shows what the inspector typed.
    require_once __DIR__ . '/new_medicine.php';
    foreach ($ins['items'] as &$it) {
        $it['is_new'] = trim((string) ($it['new_medicine_name'] ?? '')) !== '';
        $it['unresolved'] = inspection_item_unresolved($it);
        if ($it['medicine_name'] === null) {
            $it['medicine_name'] = inspection_item_name($it);
            $it['med_unit'] = $it['new_unit'] ?? '';
        }
    }
    unset($it);
    return $ins;
}

const INSPECTION_CHECKLIST = [
    'match'  => 'Items match the PO (name, strength, form)',
    'sealed' => 'Packaging sealed, labels readable, FDA registration no. on the box',
    'expiry' => 'Expiry at least 12 months away (shorter ones are flagged for the pharmacist)',
    'cold'   => 'Cold-chain items arrived cold (vaccines, insulin) - or none in this delivery',
];
const INSPECTION_PROBLEMS = ['damaged' => 'Damaged', 'short' => 'Short delivery', 'excess' => 'Excess delivery', 'expiry' => 'Short expiry', 'wrong' => 'Wrong item', 'other' => 'Other'];

/**
 * Condition of a delivered line (2026-10-09, 053_inspection_variance_conditions.sql).
 * key => [label, adds to stock?, problem_type it is filed under (null = none)].
 * "Adds to stock" conditions put the whole Received count into stock (the
 * non-Good ones are flagged for the pharmacist); the rest add nothing.
 * 'damaged' / 'wrong_item' are also what donations use.
 */
const INSPECTION_CONDITIONS = [
    'good'           => ['Good', true, null],
    'box_damaged'    => ['Outer box damaged, contents OK', true, 'damaged'],
    'short_expiry'   => ['Short expiry (under 12 months)', true, 'expiry'],
    'damaged'        => ['Damaged / broken', false, 'damaged'],
    'leaking'        => ['Leaking / spoiled', false, 'damaged'],
    'seal'           => ['Seal broken / tampered', false, 'damaged'],
    'expired'        => ['Expired / Near expiry', false, 'expiry'],
    'cold_chain'     => ['Cold chain broken', false, 'damaged'],
    'no_label'       => ['No label / unreadable', false, 'other'],
    'wrong_item'     => ['Wrong item', false, 'wrong'],
    'wrong_strength' => ['Wrong strength / form', false, 'wrong'],
];

function inspection_condition_label(?string $key): string
{
    return INSPECTION_CONDITIONS[$key ?? 'good'][0] ?? 'Good';
}

function inspection_condition_adds(?string $key): bool
{
    return INSPECTION_CONDITIONS[$key ?? 'good'][1] ?? true;
}

/**
 * Requested vs received, like the old receiving screen:
 * ['Matches', 'ok'] / ['Short 100', 'bad'] / ['Excess 20', 'warn'].
 */
function inspection_variance(int $requested, int $received): array
{
    $diff = $received - $requested;
    if ($diff === 0) {
        return ['Matches', 'ok'];
    }
    return $diff < 0 ? ['Short ' . number_format(-$diff), 'bad'] : ['Excess ' . number_format($diff), 'warn'];
}

/**
 * Batch name for a PO delivery line (no supplier lot no. is typed):
 * PR-2026-0009-01 for the first delivery of that PR, -02 for the next...
 * A letter is added if that name is already used for the medicine.
 */
function inspection_auto_batch_no(mysqli $conn, int $medicineId, string $base): string
{
    $find = $conn->prepare("SELECT 1 FROM medicine_batches WHERE medicine_id = ? AND batch_no = ? LIMIT 1");
    $name = $base;
    foreach (array_merge([''], range('B', 'Z')) as $suffix) {
        $name = $base . $suffix;
        $find->bind_param('is', $medicineId, $name);
        $find->execute();
        if (!$find->get_result()->fetch_row()) {
            break;
        }
    }
    $find->close();
    return $name;
}

const DONATION_CHECKLIST = [
    'sealed' => 'Packaging sealed, labels readable, FDA registration no. on the box',
    'shelf'  => 'At least 12 months of shelf life left (WHO donation guidance) - shorter ones are flagged',
    'deed'   => 'Deed of donation / donor letter received',
];

/**
 * Pharmacist confirms an inspection (2026-10-07): ONLY now does stock go in.
 * One transaction: re-check it's still waiting, open one restock record,
 * credit each accepted line as a batch (lot, expiry, source), and for a PO
 * update the received quantities and close the PO once nothing is left.
 * Returns ['ok' => bool, 'error' => string, 'iar_no' => string].
 */
function inspection_confirm(mysqli $conn, int $inspectionId, int $pharmacistId): array
{
    require_once __DIR__ . '/inventory_helpers.php';
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("SELECT * FROM inspections WHERE inspection_id = ? FOR UPDATE");
        $stmt->bind_param('i', $inspectionId);
        $stmt->execute();
        $ins = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$ins || $ins['status'] !== 'waiting') {
            throw new RuntimeException('This receipt is no longer waiting for confirmation.');
        }
        $isPo = $ins['type'] === 'po';
        $restockBatchId = create_restock_batch($conn, $isPo ? 'pr' : 'donation', $isPo ? ($ins['pr_id'] !== null ? (int) $ins['pr_id'] : null) : null, $pharmacistId);
        $donorNotes = $isPo ? null : trim(($ins['donor_name'] ?? '') . ($ins['donation_ref'] ? ' · ' . $ins['donation_ref'] : '') . ' · ' . $ins['iar_no']);

        $items = $conn->query("SELECT * FROM inspection_items WHERE inspection_id = " . (int) $inspectionId . " ORDER BY item_id")->fetch_all(MYSQLI_ASSOC);
        // 2026-12-07: every new medicine must be added to the catalog or matched first.
        foreach ($items as $it) {
            if ($it['medicine_id'] === null) {
                throw new RuntimeException('Add every "New medicine" line to the catalog (or match it to an existing medicine) before confirming.');
            }
        }
        $setBatch = $conn->prepare("UPDATE inspection_items SET batch_id = ? WHERE item_id = ?");
        // PO deliveries have no lot no. typed (2026-10-09): each line becomes
        // its own batch named from the PR and the delivery number.
        $autoBase = null;
        if ($isPo && $ins['pr_id'] !== null) {
            $prNo = (string) ($conn->query("SELECT pr_no FROM purchase_requests WHERE pr_id = " . (int) $ins['pr_id'])->fetch_row()[0] ?? $ins['iar_no']);
            $deliveryNo = 1 + (int) $conn->query("SELECT COUNT(*) FROM inspections WHERE pr_id = " . (int) $ins['pr_id'] . " AND status = 'confirmed'")->fetch_row()[0];
            $autoBase = $prNo . '-' . str_pad((string) $deliveryNo, 2, '0', STR_PAD_LEFT);
        }
        $setLot = $conn->prepare("UPDATE inspection_items SET lot_no = ? WHERE item_id = ?");
        $sharedNo = null; // donation: the shared STK-##### once the first batch is in
        // Received quantities go onto the PR lines, as the old receiving did.
        $priUpdate = $conn->prepare(
            "UPDATE purchase_request_items SET qty_received = COALESCE(qty_received, 0) + ?, received_batch_no = ?, received_expiry_date = ?,
                    received_unit_price = COALESCE(received_unit_price, unit_price_estimated), batch_id = ? WHERE pri_id = ?"
        );
        $credited = 0;
        foreach ($items as $it) {
            $acc = (int) $it['qty_accepted'];
            if ($acc <= 0) {
                continue;
            }
            if ($it['expiry_date'] !== null && $it['expiry_date'] < date('Y-m-d')) {
                throw new RuntimeException('A line has already expired' . ($it['lot_no'] ? " (lot {$it['lot_no']})" : '') . ' - return it to the inspector.');
            }
            if (($it['lot_no'] === null || $it['lot_no'] === '') && $autoBase !== null) {
                $it['lot_no'] = inspection_auto_batch_no($conn, (int) $it['medicine_id'], $autoBase);
                $setLot->bind_param('si', $it['lot_no'], $it['item_id']);
                $setLot->execute();
            }
            // Donations (2026-10-10): ONE batch number for the whole donation,
            // like the old Manual Stock - the STK-##### of its first batch,
            // given to every line once that first batch exists (below).
            $sharedLater = !$isPo && ($it['lot_no'] === null || $it['lot_no'] === '');
            if ($sharedLater && $sharedNo !== null) {
                $it['lot_no'] = inspection_auto_batch_no($conn, (int) $it['medicine_id'], $sharedNo);
                $setLot->bind_param('si', $it['lot_no'], $it['item_id']);
                $setLot->execute();
                $sharedLater = false;
            }
            // Same medicine + lot already on record (e.g. the rest of a partial
            // delivery from the same production lot): top that batch up -
            // one lot is one batch. A different expiry for the same lot means
            // something was misread, so it goes back to the inspector.
            $batchId = null;
            if ($it['lot_no'] !== null && $it['lot_no'] !== '') {
                $find = $conn->prepare("SELECT batch_id, expiry_date FROM medicine_batches WHERE medicine_id = ? AND batch_no = ? FOR UPDATE");
                $find->bind_param('is', $it['medicine_id'], $it['lot_no']);
                $find->execute();
                $same = $find->get_result()->fetch_assoc();
                $find->close();
                if ($same) {
                    if ((string) $same['expiry_date'] !== (string) $it['expiry_date']) {
                        throw new RuntimeException("Batch {$it['lot_no']} is already on record with a different expiry date - return it to the inspector to check the box.");
                    }
                    $batchId = (int) $same['batch_id'];
                    $top = $conn->prepare("UPDATE medicine_batches SET units_received = units_received + ?, units_remaining = units_remaining + ? WHERE batch_id = ?");
                    $top->bind_param('iii', $acc, $acc, $batchId);
                    $top->execute();
                    $top->close();
                    $stockUp = $conn->prepare("UPDATE inventory_medicines SET current_stock = current_stock + ? WHERE medicine_id = ?");
                    $stockUp->bind_param('ii', $acc, $it['medicine_id']);
                    $stockUp->execute();
                    $stockUp->close();
                }
            }
            // The manufacturer's lot (2026-10-14): one lot has one expiry. The
            // inspector can't send a clash, but stock may have changed since.
            $mfrLot = ($it['mfr_lot_no'] ?? '') !== '' ? $it['mfr_lot_no'] : null;
            if ($mfrLot !== null && $it['expiry_date'] !== null) {
                $lotExp = $conn->prepare("SELECT expiry_date FROM medicine_batches WHERE medicine_id = ? AND UPPER(lot_no) = UPPER(?) AND expiry_date IS NOT NULL LIMIT 1");
                $lotExp->bind_param('is', $it['medicine_id'], $mfrLot);
                $lotExp->execute();
                $known = $lotExp->get_result()->fetch_row();
                $lotExp->close();
                if ($known && (string) $known[0] !== (string) $it['expiry_date']) {
                    throw new RuntimeException("Lot {$mfrLot} is already in stock with a different expiry date - return it to the inspector to check the box.");
                }
            }
            if ($batchId === null) {
                $batchId = credit_medicine_batch(
                    $conn,
                    (int) $it['medicine_id'],
                    $isPo ? 'purchase_order' : 'donated',
                    null,
                    $it['lot_no'],
                    $acc,
                    $it['expiry_date'],
                    $it['unit_price'] !== null ? (float) $it['unit_price'] : null,
                    null,
                    $pharmacistId,
                    $donorNotes,
                    $restockBatchId
                );
                $src = in_array($it['expiry_source'] ?? '', ['scanned', 'label'], true) ? $it['expiry_source'] : null;
                $lotUp = $conn->prepare("UPDATE medicine_batches SET lot_no = ?, expiry_source = ? WHERE batch_id = ?");
                $lotUp->bind_param('ssi', $mfrLot, $src, $batchId);
                $lotUp->execute();
                $lotUp->close();
            }
            if ($sharedLater) {
                // First line of a donation: its batch id names the donation.
                $sharedNo = 'STK-' . str_pad((string) $batchId, 5, '0', STR_PAD_LEFT);
                $name = inspection_auto_batch_no($conn, (int) $it['medicine_id'], $sharedNo);
                $upd = $conn->prepare("UPDATE medicine_batches SET batch_no = ? WHERE batch_id = ?");
                $upd->bind_param('si', $name, $batchId);
                $upd->execute();
                $upd->close();
                $setLot->bind_param('si', $name, $it['item_id']);
                $setLot->execute();
            }
            $setBatch->bind_param('ii', $batchId, $it['item_id']);
            $setBatch->execute();
            if ($isPo && $it['pri_id'] !== null) {
                $priUpdate->bind_param('issii', $acc, $it['lot_no'], $it['expiry_date'], $batchId, $it['pri_id']);
                $priUpdate->execute();
            }
            $credited++;
        }
        // Donations (2026-12-07) and deliveries (2026-12-18): the product code
        // the inspector linked to a medicine is written to the catalog now,
        // once the pharmacist has confirmed (only if the medicine has none and
        // no other medicine uses it). A "Wrong item" / "Wrong strength" line's
        // box isn't that medicine, so its code is never learned.
        require_once __DIR__ . '/expiry_scan.php';
        foreach ($items as $it) {
            if ((INSPECTION_CONDITIONS[$it['item_condition'] ?? 'good'][2] ?? null) === 'wrong') {
                continue;
            }
            expiry_learn_gtin($conn, (int) $it['medicine_id'], $it['gtin']);
        }
        $setBatch->close();
        $setLot->close();
        $priUpdate->close();
        if ($credited === 0) {
            throw new RuntimeException('Nothing on this receipt was accepted.');
        }

        $poClosed = false;
        if ($isPo && $ins['pr_id'] !== null) {
            // The PR is received once every line has fully arrived.
            $left = (int) $conn->query(
                "SELECT COUNT(*) FROM purchase_request_items WHERE pr_id = " . (int) $ins['pr_id'] . " AND COALESCE(qty_received, 0) < qty_requested"
            )->fetch_row()[0];
            if ($left === 0) {
                $stmt = $conn->prepare("UPDATE purchase_requests SET received_at = NOW(), received_by = ? WHERE pr_id = ? AND received_at IS NULL");
                $stmt->bind_param('ii', $pharmacistId, $ins['pr_id']);
                $stmt->execute();
                $stmt->close();
                if ($ins['po_id'] !== null) { // legacy Capitol PO, if any
                    $stmt = $conn->prepare("UPDATE purchase_orders SET status = 'received', received_at = NOW(), received_by = ? WHERE po_id = ?");
                    $stmt->bind_param('ii', $pharmacistId, $ins['po_id']);
                    $stmt->execute();
                    $stmt->close();
                }
                $poClosed = true;
            }
        }
        $stmt = $conn->prepare("UPDATE inspections SET status = 'confirmed', confirmed_by = ?, confirmed_at = NOW(), restock_batch_id = ? WHERE inspection_id = ?");
        $stmt->bind_param('iii', $pharmacistId, $restockBatchId, $inspectionId);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        $msg = ($e instanceof RuntimeException && !($e instanceof mysqli_sql_exception)) ? $e->getMessage() : 'Could not confirm. Please try again.';
        return ['ok' => false, 'error' => $msg, 'iar_no' => ''];
    }
    require_once __DIR__ . '/audit_log.php';
    require_once __DIR__ . '/notifications.php';
    write_audit_log(
        $conn,
        $pharmacistId,
        'pharmacist',
        'receipt_confirmed',
        'inspection',
        "{$ins['iar_no']} confirmed - {$credited} item(s) added to stock" . ($poClosed ? '; the purchase request is fully received.' : '.')
    );
    create_notification($conn, (int) $ins['inspected_by'], "{$ins['iar_no']} was confirmed by the Head Pharmacist - the stock is in.", 'inspection-history.php', 'success');
    return ['ok' => true, 'error' => '', 'iar_no' => $ins['iar_no'], 'po_closed' => $poClosed];
}

/** Pharmacist sends an inspection back to the inspector with a note. */
function inspection_return(mysqli $conn, int $inspectionId, int $pharmacistId, string $note): array
{
    $note = mb_substr(trim($note), 0, 255);
    if ($note === '') {
        return ['ok' => false, 'error' => 'Say what needs fixing.'];
    }
    $stmt = $conn->prepare(
        "UPDATE inspections SET status = 'returned', return_note = ?, returned_by = ?, returned_at = NOW() WHERE inspection_id = ? AND status = 'waiting'"
    );
    $stmt->bind_param('sii', $note, $pharmacistId, $inspectionId);
    $stmt->execute();
    $changed = $stmt->affected_rows;
    $stmt->close();
    if ($changed !== 1) {
        return ['ok' => false, 'error' => 'This receipt is no longer waiting for confirmation.'];
    }
    $ins = $conn->query("SELECT iar_no, inspected_by FROM inspections WHERE inspection_id = " . (int) $inspectionId)->fetch_assoc();
    require_once __DIR__ . '/audit_log.php';
    require_once __DIR__ . '/notifications.php';
    write_audit_log($conn, $pharmacistId, 'pharmacist', 'receipt_returned', 'inspection', "{$ins['iar_no']} returned to the inspector: {$note}");
    create_notification($conn, (int) $ins['inspected_by'], "{$ins['iar_no']} was returned by the Head Pharmacist: \"{$note}\"", 'inspector-dashboard.php', 'warning');
    return ['ok' => true, 'error' => '', 'iar_no' => $ins['iar_no']];
}
