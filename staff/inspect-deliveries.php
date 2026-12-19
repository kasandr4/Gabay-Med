<?php
// staff/inspect-deliveries.php
// Storage Inspector (2026-10-07, 052_storage_inspector.sql).
//   1. Tracker: approved PRs -> PO -> delivery (includes/inspections.php).
//   2. Inspection form (?pr_id= for a new one, ?inspection_id= to continue a
//      draft or fix a returned one): what really arrived, item by item.
//      Saves through staff/inspection-actions.php. Stock does NOT go in
//      here - the pharmacist confirms first.
//      2026-10-09: Requested / Received / Variance like the old "From
//      Approved PO" receiving, + Expiry and Condition. No lot no., rejected,
//      problem or accept columns (053_inspection_variance_conditions.sql).
//      2026-10-10: boxes + loose pieces = total (strips removed 2026-12-03) sit together in the
//      Received cell (no separate line under the row). Received starts at
//      the requested quantity.
//      2026-10-14 (057_expiry_from_box.sql): the expiry is no longer typed.
//      "Scan a box" (USB 2D scanner or webcam) fills the line's Lot no. and
//      Expiry from the box's GS1 code, found by its product code; a box with
//      no 2D code gets Month + Year picked from its label. Send is blocked
//      while a line has no expiry, one longer than its shelf life, or a lot
//      already in stock with another expiry (assets/js/expiry-scan.js,
//      includes/expiry_scan.php). Save draft is always allowed.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('storage_inspector');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/inspections.php';
require_once '../includes/pack_units.php';
require_once '../includes/expiry_scan.php';

$tracker = inspection_tracker_rows($conn);
$flash = $_SESSION['inspection_flash'] ?? null;
unset($_SESSION['inspection_flash']);

// ---- Which inspection form, if any ----
// Deliveries are inspected against the approved PR (?pr_id=); the PO is
// paper, so its number and the supplier are typed on the form.
$form = null;
$prId = isset($_GET['pr_id']) ? (int) $_GET['pr_id'] : 0;
$inspectionId = isset($_GET['inspection_id']) ? (int) $_GET['inspection_id'] : 0;
$existing = null;
if ($inspectionId > 0) {
    $existing = inspection_load($conn, $inspectionId);
    if ($existing && $existing['type'] === 'po' && $existing['pr_id'] && in_array($existing['status'], ['draft', 'returned'], true)) {
        $prId = (int) $existing['pr_id'];
    } else {
        $existing = null;
        $prId = 0;
    }
} elseif ($prId > 0) {
    // An unfinished inspection of this PR is continued, not duplicated.
    $stmt = $conn->prepare("SELECT inspection_id FROM inspections WHERE pr_id = ? AND type = 'po' AND status IN ('draft','returned') ORDER BY inspection_id DESC LIMIT 1");
    $stmt->bind_param('i', $prId);
    $stmt->execute();
    $open = $stmt->get_result()->fetch_row();
    $stmt->close();
    if ($open) {
        $existing = inspection_load($conn, (int) $open[0]);
    }
}
if ($prId > 0) {
    $stmt = $conn->prepare(
        "SELECT pr.pr_id, pr.pr_no, pr.status, pr.received_at, rq.first_name, rq.last_name
         FROM purchase_requests pr LEFT JOIN users rq ON rq.user_id = pr.requested_by WHERE pr.pr_id = ?"
    );
    $stmt->bind_param('i', $prId);
    $stmt->execute();
    $po = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $waitingStmt = $conn->prepare("SELECT 1 FROM inspections WHERE pr_id = ? AND type = 'po' AND status = 'waiting' LIMIT 1");
    $waitingStmt->bind_param('i', $prId);
    $waitingStmt->execute();
    $isWaiting = (bool) $waitingStmt->get_result()->fetch_row();
    $waitingStmt->close();
    if ($po && $po['status'] === 'approved' && $po['received_at'] === null && !$isWaiting) {
        // Earlier PO no. / supplier for this PR (a partial delivery's rest).
        $last = $conn->query("SELECT po_no, supplier_name FROM inspections WHERE pr_id = " . (int) $prId . " AND type = 'po' ORDER BY inspection_id DESC LIMIT 1")->fetch_assoc();
        $prev = [];
        foreach ($existing['items'] ?? [] as $it) {
            $prev[(int) $it['pri_id']] = $it;
        }
        $items = [];
        foreach (inspection_pr_items($conn, $prId) as $it) {
            if ($it['outstanding'] <= 0) {
                continue; // already fully received
            }
            $it['prev'] = $prev[(int) $it['pri_id']] ?? null;
            $it['pack'] = pack_of([
                'unit' => $it['med_unit'] ?: ($it['unit'] ?: 'PCS'),
                'units_per_box' => $it['units_per_box'],
                'box_label' => $it['box_label'] ?: 'Box',
            ]);
            $items[] = $it;
        }
        $form = [
            'po' => $po,
            'items' => $items,
            'existing' => $existing,
            'last' => $last ?: [],
            'lots' => expiry_known_lots($conn, array_column($items, 'medicine_id'))
        ];
        // Product codes of catalog medicines NOT on this delivery (2026-12-18):
        // a box of one of them is named ("This box is Diphenhydramine 50mg -
        // not on this delivery") instead of being offered to the delivery's
        // lines, where it would be linked to the wrong medicine.
        $onDelivery = array_flip(array_map('intval', array_column($items, 'medicine_id')));
        $form['catalog'] = [];
        $codeRes = $conn->query("SELECT medicine_id, name, barcode FROM inventory_medicines WHERE barcode IS NOT NULL AND barcode <> ''");
        while ($cm = $codeRes->fetch_assoc()) {
            $ck = expiry_gtin14($cm['barcode']);
            if ($ck !== null && !isset($onDelivery[(int) $cm['medicine_id']])) {
                $form['catalog'][(string) $ck] = $cm['name'];
            }
        }
    }
}

$current_page = 'inspect-deliveries';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Inspect Deliveries - Storage Inspector - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inspector.css?v=<?= @filemtime(__DIR__ . '/../assets/css/inspector.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Inspect Deliveries</h1>
                    <p class="page-subtitle">Check each delivery against its purchase order and delivery receipt. Stock goes in after the pharmacist confirms.</p>
                </div>
            </header>

            <?php if ($flash): ?>
                <div class="insp-flash <?php echo $flash['type'] === 'success' ? 'ok' : 'bad'; ?>"><?php echo htmlspecialchars($flash['message']); ?></div>
            <?php endif; ?>

            <?php if ($form): $po = $form['po'];
                $ex = $form['existing']; ?>
                <section class="card" id="inspectForm">
                    <div class="card-header">
                        <div>
                            <h2>Inspecting the delivery of <span class="num"><?php echo htmlspecialchars($po['pr_no']); ?></span></h2>
                            <span class="card-subtitle">Requested by <?php echo htmlspecialchars(inspection_person($po['first_name'], $po['last_name'])); ?>. Count what arrived against the hardcopy PO and the delivery receipt. Lines in good condition go into stock once the pharmacist confirms.</span>
                        </div>
                        <a class="btn btn-secondary btn-sm" href="inspect-deliveries.php">Back to list</a>
                    </div>
                    <?php if ($ex && $ex['status'] === 'returned'): ?>
                        <div class="insp-alert">&#8617; Returned by the pharmacist<?php echo $ex['return_note'] ? ': "' . htmlspecialchars($ex['return_note']) . '"' : ''; ?> — fix and send again.</div>
                    <?php endif; ?>
                    <?php if (!$form['items']): ?>
                        <p class="insp-empty">Every item of this purchase request has already been received.</p>
                    <?php else: ?>
                        <div class="insp-head-fields insp-head-5">
                            <label>PO no. (hardcopy) <span class="req">*</span><input type="text" id="poNo" maxlength="40" placeholder="e.g. PO-2026-0012" value="<?php echo htmlspecialchars($ex['po_no'] ?? ($form['last']['po_no'] ?? '')); ?>"></label>
                            <label>Supplier <span class="req">*</span><input type="text" id="supplier" maxlength="150" value="<?php echo htmlspecialchars($ex['supplier_name'] ?? ($form['last']['supplier_name'] ?? '')); ?>"></label>
                            <label>Delivery Receipt (DR) no. <span class="req">*</span><input type="text" id="drNo" maxlength="60" value="<?php echo htmlspecialchars($ex['dr_no'] ?? ''); ?>"></label>
                            <label>Sales Invoice no.<input type="text" id="invoiceNo" maxlength="60" value="<?php echo htmlspecialchars($ex['invoice_no'] ?? ''); ?>"></label>
                            <label>Date delivered <span class="req">*</span><input type="date" id="deliveredDate" min="<?php echo date('Y'); ?>-01-01" max="<?php echo date('Y-m-d'); ?>" value="<?php echo htmlspecialchars($ex['delivered_date'] ?? date('Y-m-d')); ?>"></label>
                        </div>
                        <!-- 2026-10-14: scan the box instead of typing the expiry. -->
                        <div class="exp-scanbar">
                            <span class="exp-ico" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                                    <path d="M3 7V5a2 2 0 0 1 2-2h2M17 3h2a2 2 0 0 1 2 2v2M21 17v2a2 2 0 0 1-2 2h-2M7 21H5a2 2 0 0 1-2-2v-2" />
                                    <path d="M7 8v8M10 8v8M13 8v8M16 8v8" />
                                </svg></span>
                            <div class="exp-scan-main">
                                <b>Scan a box</b><small>Click the box below and scan the barcode or the square 2D code on the medicine box with the USB scanner (or <b>Use camera</b>). A 2D code fills the lot no. and expiry by itself; for a plain barcode, pick the month and year printed on the box.</small>
                                <!-- 2026-12-09: a form, so Enter, a phone keyboard's Go / Done and the Add button all submit it (expiry-scan.js). -->
                                <form class="exp-scan-row" id="scanForm" method="post" action="#" novalidate data-no-validate autocomplete="off" role="search" aria-label="Scan or type a barcode"><input type="text" id="scanIn" name="scan" inputmode="numeric" enterkeyhint="go" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" placeholder="Scan here… or type the number under the barcode" aria-label="Scan a box, or type the number under the barcode"><button type="submit" class="btn btn-primary" id="scanAdd">Add</button><button type="button" class="btn btn-secondary" id="camBtn">Use camera</button></form>
                            </div>
                        </div>
                        <div id="scanMsg" class="exp-toast" hidden aria-live="polite"></div>
                        <div class="insp-items-wrap">
                            <table class="insp-table insp-items">
                                <thead>
                                    <tr>
                                        <th>Medicine</th>
                                        <th class="insp-cmp first">Requested</th>
                                        <th class="insp-cmp">Quantity received <span class="req">*</span></th>
                                        <th class="insp-cmp last">Variance</th>
                                        <th>Lot no. <small class="th-sub">(manufacturer)</small></th>
                                        <th>Expiry <span class="req">*</span></th>
                                        <th>Condition</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($form['items'] as $it): $p = $it['prev'];
                                        $pk = $it['pack'];
                                        $cond = $p['item_condition'] ?? 'good';
                                        // Received starts at the requested quantity (2026-10-10); the
                                        // inspector changes it only when the count is different. A
                                        // draft line still at 0 with no expiry was never counted, so it
                                        // starts at the requested quantity too.
                                        $counted = $p && ((int) $p['qty_delivered'] > 0 || !empty($p['expiry_date']));
                                        $receivedStart = $counted ? (int) $p['qty_delivered'] : (int) $it['outstanding'];
                                        $gtinKey = (string) expiry_gtin14($it['barcode']); // GTIN-14, as ExpiryScan.gtinKey()
                                        // Not in the catalog yet (it's written there when the pharmacist
                                        // confirms): the code this draft linked, so the next box is found.
                                        if ($gtinKey === '' && $p && !empty($p['gtin']) && (INSPECTION_CONDITIONS[$p['item_condition'] ?? 'good'][2] ?? null) !== 'wrong') {
                                            $gtinKey = (string) expiry_gtin14($p['gtin']);
                                        }
                                        $initial = ['expiry' => $p['expiry_date'] ?? null, 'source' => $p['expiry_source'] ?? null, 'lot' => $p['mfr_lot_no'] ?? null, 'gtin' => $p['gtin'] ?? null]; ?>
                                        <tr class="insp-item" data-poi="<?php echo (int) $it['pri_id']; ?>" data-out="<?php echo (int) $it['outstanding']; ?>" data-unit="<?php echo htmlspecialchars($pk['unit']); ?>"
                                            data-per-box="<?php echo (int) $pk['box']; ?>" data-box-label="<?php echo htmlspecialchars($pk['box_label']); ?>"
                                            data-med="<?php echo (int) $it['medicine_id']; ?>" data-name="<?php echo htmlspecialchars($it['label']); ?>" data-gtin="<?php echo htmlspecialchars($gtinKey); ?>" data-shelf="<?php echo (int) $it['shelf_life_months']; ?>"
                                            data-initial="<?php echo htmlspecialchars(json_encode($initial)); ?>">
                                            <td><strong><?php echo htmlspecialchars($it['label']); ?></strong><?php if ($pk['box']): ?><small><?php echo htmlspecialchars(pack_description($pk)); ?></small><?php endif; ?></td>
                                            <td class="insp-cmp first"><strong class="insp-req"><?php echo number_format($it['outstanding']); ?> <?php echo htmlspecialchars(pack_unit_word($it['outstanding'], $pk['unit'])); ?></strong>
                                                <?php if ($pk['box']): ?><small><?php echo htmlspecialchars(pack_breakdown($it['outstanding'], $pk)); ?></small><?php endif; ?>
                                                <?php if ((int) $it['already_accepted'] > 0): ?><small><?php echo number_format((int) $it['qty_ordered']); ?> requested, <?php echo number_format((int) $it['already_accepted']); ?> already received</small><?php endif; ?></td>
                                            <td class="insp-cmp ii-received-cell"><div class="ii-qty"><input type="number" class="ii-received" min="0" step="1" inputmode="numeric" placeholder="Qty" value="<?php echo (int) $receivedStart; ?>" aria-label="Quantity received (<?php echo htmlspecialchars(pack_unit_word(2, $pk['unit'])); ?>)">
                                                    <span class="ii-unit"><?php echo htmlspecialchars(pack_unit_word((int) $receivedStart, $pk['unit'])); ?></span></div>
                                            </td>
                                            <td class="insp-cmp last"><span class="insp-var none">—</span></td>
                                            <td class="ii-lot-cell"></td>
                                            <td class="ii-exp-cell">
                                                <div class="ii-src-box"></div>
                                                <div class="ii-exp-box"></div>
                                            </td>
                                            <td><select class="ii-condition" aria-label="Condition">
                                                    <optgroup label="Adds to stock">
                                                        <?php foreach (INSPECTION_CONDITIONS as $k => [$l, $adds]): if (!$adds) continue; ?><option value="<?php echo $k; ?>" <?php echo $cond === $k ? ' selected' : ''; ?>><?php echo htmlspecialchars($l); ?></option><?php endforeach; ?>
                                                    </optgroup>
                                                    <optgroup label="Not added to stock">
                                                        <?php foreach (INSPECTION_CONDITIONS as $k => [$l, $adds]): if ($adds) continue; ?><option value="<?php echo $k; ?>" <?php echo $cond === $k ? ' selected' : ''; ?>><?php echo htmlspecialchars($l); ?></option><?php endforeach; ?>
                                                    </optgroup>
                                                </select><small class="ii-cond-note"></small></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="insp-legend">
                            <span><i class="insp-var none">—</i> not counted yet</span>
                            <span><i class="insp-var ok">Matches</i> received = requested</span>
                            <span><i class="insp-var bad">Short</i> less than requested</span>
                            <span><i class="insp-var warn">Excess</i> more than requested (goes into stock too)</span>
                            <span>A condition under "Not added to stock" keeps that line out of stock.</span>
                        </div>
                        <div class="insp-legend">
                            <span><i class="exp-src src-scan">Scanned</i> read from the box's 2D code</span>
                            <span><i class="exp-src src-pick">Picked from label</i> month / year chosen from the box (saved as the month's last day)</span>
                            <span><i class="exp-src src-none">Not set</i> scan or pick before sending</span>
                            <span>The <b>Batch no.</b> (<span class="num"><?php echo htmlspecialchars($po['pr_no']); ?></span>-01&hellip;) is given by GabayMed when the pharmacist confirms; the <b>Lot no.</b> is the manufacturer's.</span>
                        </div>
                        <div class="exp-block" id="expBlock" hidden></div>
                        <div class="insp-bottom">
                            <div class="insp-check"><strong>Inspection checklist</strong>
                                <?php $checked = array_filter(explode(',', $ex['checklist'] ?? ''));
                                foreach (INSPECTION_CHECKLIST as $k => $l): ?>
                                    <label><input type="checkbox" class="ii-check" value="<?php echo $k; ?>" <?php echo in_array($k, $checked, true) ? ' checked' : ''; ?>> <?php echo htmlspecialchars($l); ?></label>
                                <?php endforeach; ?>
                            </div>
                            <div class="insp-result">
                                <div><strong>Result:</strong> <span id="insResult" class="insp-pill gray">—</span></div>
                                <p id="insMsg" class="insp-msg" hidden></p>
                                <div class="insp-actions">
                                    <button type="button" class="btn btn-secondary" id="saveDraftBtn">Save draft</button>
                                    <button type="button" class="btn btn-primary" id="submitBtn">Send to pharmacist for confirmation</button>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </section>
            <?php elseif ($prId > 0): ?>
                <div class="insp-flash bad">That purchase request can't be inspected right now (not approved, already received, or waiting for the pharmacist).</div>
            <?php endif; ?>

            <section class="card">
                <div class="card-header">
                    <div>
                        <h2>Purchase requests &rarr; POs &rarr; deliveries</h2><span class="card-subtitle">Every PR the pharmacist approved, followed until its medicines arrive. Oldest first.</span>
                    </div>
                </div>
                <?php if (!$tracker): ?>
                    <p class="insp-empty">No approved purchase requests are waiting for delivery.</p>
                <?php else: ?>
                    <table class="insp-table insp-pr-list">
                        <thead>
                            <tr>
                                <th>PR</th>
                                <th>Requested by</th>
                                <th>Approved by</th>
                                <th>PO</th>
                                <th>Supplier</th>
                                <th>Stage</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tracker as $r): [$label, $tone] = INSPECTION_STAGE[$r['stage']]; ?>
                                <tr>
                                    <td><strong><span class="num"><?php echo htmlspecialchars($r['pr_no']); ?></span></strong><small><?php echo $r['items']; ?> item<?php echo $r['items'] === 1 ? '' : 's'; ?></small></td>
                                    <td data-label="Requested by"><?php echo htmlspecialchars($r['requested_by']); ?></td>
                                    <td data-label="Approved by"><?php echo htmlspecialchars($r['approved_by']); ?><?php if ($r['approved_at']): ?><small><span class="num"><?php echo date('M j, Y', strtotime($r['approved_at'])); ?></span></small><?php endif; ?></td>
                                    <td data-label="PO"><?php echo htmlspecialchars($r['po_no'] ?? '—'); ?><?php if (!$r['po_no']): ?><small>typed when inspected</small><?php endif; ?></td>
                                    <td data-label="Supplier"><?php echo htmlspecialchars($r['supplier'] ?? '—'); ?></td>
                                    <td data-label="Stage"><span class="insp-pill <?php echo $tone; ?>"><?php echo $label; ?></span></td>
                                    <td class="insp-act">
                                        <?php if ($r['stage'] === 'awaiting'): ?><a class="btn btn-primary btn-sm" href="?pr_id=<?php echo $r['pr_id']; ?>#inspectForm">Inspect delivery</a>
                                        <?php elseif ($r['stage'] === 'partial'): ?><a class="btn btn-primary btn-sm" href="?pr_id=<?php echo $r['pr_id']; ?>#inspectForm">Inspect rest</a>
                                        <?php elseif ($r['stage'] === 'returned'): ?><a class="btn btn-primary btn-sm" href="?inspection_id=<?php echo $r['open_inspection_id']; ?>#inspectForm">Fix</a>
                                        <?php elseif ($r['stage'] === 'waiting_po'): ?><small>Can be inspected once a PO is issued</small>
                                        <?php else: ?><small>With the pharmacist</small><?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="insp-note">Stages: Approved by pharmacist &rarr; delivered against the hardcopy PO &rarr; inspected &rarr; confirmed by pharmacist (in stock).</p>
                <?php endif; ?>
            </section>
            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>

    <?php if ($form && $form['items']): ?>
        <script src="../assets/js/html5-qrcode.min.js"></script>
        <script src="../assets/js/zbar-wasm.min.js"></script>
        <script src="../assets/js/expiry-scan.js?v=<?= @filemtime(__DIR__ . '/../assets/js/expiry-scan.js') ?>"></script>
        <!-- "Read expiry from label" on lines with no expiry (2026-12-09) -->
        <script src="../assets/js/label-ocr.js?v=<?= @filemtime(__DIR__ . '/../assets/js/label-ocr.js') ?>"></script>
        <script>
            (function() {
                'use strict';
                const csrf = <?php echo json_encode(csrf_token()); ?>;
                const prId = <?php echo (int) $form['po']['pr_id']; ?>;
                const inspectionId = <?php echo (int) ($form['existing']['inspection_id'] ?? 0); ?>;
                const LOTS = <?php echo json_encode((object) $form['lots']); ?>;
                const CATALOG = <?php echo json_encode((object) $form['catalog']); ?>; // product code -> medicine not on this delivery
                const rows = Array.from(document.querySelectorAll('.insp-item'));
                const n = function(v) {
                    return Math.max(0, parseInt(v, 10) || 0);
                };
                const ES = window.ExpiryScan;
                // Same as pack_unit_word(): "pcs" for PCS, otherwise plural unless 1.
                const unitWord = function(k, unit) {
                    unit = String(unit || '').trim();
                    const label = /^(pcs|piece)$/i.test(unit) ? 'pcs' : unit;
                    return (/^pcs$/i.test(unit) || k === 1) ? label : unit + 's';
                };

                const ADDS = <?php echo json_encode(array_keys(array_filter(INSPECTION_CONDITIONS, fn($c) => $c[1]))); ?>;
                let ready = false;

                rows.forEach(function(tr) {
                    // Quantity received: one plain count with its unit (2026-12-08;
                    // was boxes + loose pieces = total). Whole numbers only; saved as before.
                    const received = tr.querySelector('.ii-received');
                    const unitEl = tr.querySelector('.ii-unit');
                    received.addEventListener('keydown', function(e) {
                        if (['.', ',', 'e', 'E', '-', '+'].indexOf(e.key) !== -1) e.preventDefault();
                    });
                    received.addEventListener('input', function() {
                        if (received.value !== '' && !/^\d+$/.test(received.value)) received.value = String(n(received.value));
                        unitEl.textContent = unitWord(n(received.value), tr.dataset.unit);
                    });
                    // Lot no. / Expiry / Source (2026-10-14): scanned or picked, never typed.
                    // A new expiry picks the condition: past -> Expired / Near expiry,
                    // under 12 months -> Short expiry, back to Good otherwise.
                    const cond = tr.querySelector('.ii-condition');
                    tr.expLine = new ES.Line(tr, {
                        lotCell: tr.querySelector('.ii-lot-cell'),
                        expCell: tr.querySelector('.ii-exp-box'),
                        srcCell: tr.querySelector('.ii-src-box'),
                        shelf: n(tr.dataset.shelf) || null,
                        knownLots: LOTS[tr.dataset.med] || null,
                        initial: JSON.parse(tr.dataset.initial || '{}'),
                        onChange: function(line, dateChanged) {
                            if (!ready) return;
                            if (dateChanged) cond.value = line.conditionFor(cond.value);
                            update();
                        }
                    });
                    tr.querySelectorAll('.ii-received, .ii-condition').forEach(function(el) {
                        el.addEventListener('input', update);
                        el.addEventListener('change', update);
                    });
                });
                document.querySelectorAll('.ii-check').forEach(function(c) {
                    c.addEventListener('change', update);
                });

                // Variance = received - requested (Matches / Short N / Excess N), like
                // the old receiving screen. Lines whose condition is not added to
                // stock make the delivery partial. Lines going into stock must have a
                // good expiry before Send works (the server checks the same).
                function update() {
                    let partial = false,
                        any = false;
                    const problems = [];
                    rows.forEach(function(tr) {
                        const out = n(tr.dataset.out),
                            recEl = tr.querySelector('.ii-received');
                        const v = tr.querySelector('.insp-var'),
                            cond = tr.querySelector('.ii-condition'),
                            note = tr.querySelector('.ii-cond-note');
                        const adds = ADDS.indexOf(cond.value) !== -1;
                        note.className = 'ii-cond-note ' + (adds ? (cond.value === 'good' ? 'ok-t' : 'warn-t') : 'bad-t');
                        note.textContent = adds ? (cond.value === 'good' ? 'Adds to stock' : 'Adds to stock · flagged') : 'Not added to stock';
                        tr.classList.toggle('row-out', !adds);
                        const problem = tr.expLine.check();
                        if (problem && adds && n(recEl.value) > 0) problems.push(tr.dataset.name + ': ' + problem);
                        if (recEl.value === '') {
                            v.className = 'insp-var none';
                            v.textContent = '—';
                            partial = true;
                            return;
                        }
                        any = true;
                        const rec = n(recEl.value),
                            diff = rec - out;
                        if (diff === 0) {
                            v.className = 'insp-var ok';
                            v.textContent = 'Matches';
                        } else if (diff < 0) {
                            v.className = 'insp-var bad';
                            v.textContent = 'Short ' + (-diff).toLocaleString();
                            partial = true;
                        } else {
                            v.className = 'insp-var warn';
                            v.textContent = 'Excess ' + diff.toLocaleString();
                        }
                        if (!adds && rec > 0) partial = true;
                    });
                    const res = document.getElementById('insResult');
                    res.className = 'insp-pill ' + (!any ? 'gray' : partial ? 'warn' : 'ok');
                    res.textContent = !any ? '—' : partial ? 'Partial delivery — the PR stays open for the rest' : 'Complete delivery';
                    showBlock(problems);
                }

                function showBlock(problems) {
                    const blk = document.getElementById('expBlock'),
                        btn = document.getElementById('submitBtn');
                    blk.hidden = !problems.length;
                    blk.innerHTML = '<b>Can\'t send to the pharmacist yet.</b><ul>' + problems.map(function(x) {
                            return '<li>' + ES.esc(x) + '</li>';
                        }).join('') +
                        '</ul><div style="margin-top:6px">If the box is right and the medicine really lasts longer, ask the pharmacist to update its shelf life in the Medicine Catalog. You can still <b>Save draft</b>.</div>';
                    btn.disabled = problems.length > 0;
                    btn.title = problems.length ? 'Fix the lines listed above first' : '';
                }
                ready = true;
                update();

                // ---- Scanning (2026-10-14) ----
                const scanIn = document.getElementById('scanIn');
                const toast = document.getElementById('scanMsg');

                function say(kind, html) {
                    toast.className = 'exp-toast ' + kind;
                    toast.innerHTML = html;
                    toast.hidden = false;
                }

                function fill(tr, g) {
                    const before = tr.expLine.value();
                    tr.expLine.setScanned(g.expiry, g.lot, g.gtin);
                    const replaced = before.expiry_source === 'scanned' && before.lot_no && g.lot && before.lot_no.toUpperCase() !== g.lot.toUpperCase();
                    say('ok', '&#10003; <b>' + ES.esc(tr.dataset.name) + '</b>: lot ' + ES.esc(g.lot || '—') + ', expiry ' + ES.esc(ES.fmt(g.expiry)) + ' filled in from the box.' +
                        (replaced ? ' (Replaced the earlier scan, lot ' + ES.esc(before.lot_no) + '.)' : ''));
                }

                // 2026-12-09: an ordinary barcode (EAN-13 / UPC-A / EAN-8) gives the
                // product code only: the line keeps the code and its expiry stays
                // "Not set" for the Month / Year pickers (or "Read expiry from
                // label"). A line that already has an expiry is left as it is.
                // Returns true when the focus went to the line (not back to Scan).
                // 2026-12-09: g (optional) - after a camera read, the same frame
                // is read in the background for EXP / LOT text (a suggestion only).
                function product(tr, g) {
                    const before = tr.expLine.value();
                    if (before.expiry_date) {
                        say('ok', '&#10003; Barcode found: <b>' + ES.esc(tr.dataset.name) + '</b>. Its line already has an expiry (' + ES.esc(ES.fmt(before.expiry_date)) + ', ' + (before.expiry_source === 'scanned' ? 'scanned' : 'picked from the label') + '), so nothing was changed. This barcode has no expiry in it.');
                        return false;
                    }
                    tr.expLine.setProduct(ES.gtinKey(tr.dataset.gtin));
                    if (g && g.frame && g.oneD) tr.expLine.autoReadLabel(g.frame);
                    say('ok', '&#10003; Barcode found: <b>' + ES.esc(tr.dataset.name) + '</b>. This barcode has no expiry. Pick the month and year printed on the box.');
                    const rec = tr.querySelector('.ii-received');
                    const toMonth = function() {
                        const m = tr.expLine.monthSelect();
                        if (m) m.focus();
                    };
                    if (!rec.dataset.toMonth) {
                        rec.dataset.toMonth = '1';
                        rec.addEventListener('keydown', function(e) {
                            if (e.key === 'Enter' && rec.value && !tr.expLine.value().expiry_date) {
                                e.preventDefault();
                                toMonth();
                            }
                        });
                    }
                    setTimeout(function() {
                        rec.focus();
                        rec.select();
                    }, 0);
                    return true;
                }

                function handleCode(code, via, info) {
                    const g = ES.parse(code);
                    if (g && via === 'camera' && info && info.frame) g.frame = info.frame; // for the label read (product())
                    if (!g) {
                        if (!/\bask\b/.test(toast.className)) toast.hidden = true; // the red line under the Scan box says why; an open question / form stays
                        return false;
                    }
                    const key = ES.gtinKey(g.gtin);
                    if (!g.expiry && !key) {
                        if (!/\bask\b/.test(toast.className)) toast.hidden = true; // the red line under the Scan box says why; an open question / form stays
                        return false;
                    }
                    const hit = rows.filter(function(tr) {
                        return key && tr.dataset.gtin === key;
                    });
                    if (hit.length) {
                        if (!g.expiry) {
                            product(hit[0], g); // read either way (a line with an expiry is left as it is)
                            return true;
                        }
                        fill(hit[0], g);
                        return;
                    }
                    // A catalog medicine that isn't on this delivery (2026-12-18): named,
                    // not offered to the delivery's lines.
                    if (key && Object.prototype.hasOwnProperty.call(CATALOG, key)) {
                        say('err', '&#10007; This box is <b>' + ES.esc(CATALOG[key]) + '</b> (product code ' + ES.esc(g.code || g.gtin || key) + '). It isn\'t on this delivery, so nothing was filled in.' +
                            '<div style="margin-top:6px;font-size:12px;font-weight:500">If it came in this delivery instead of something ordered, set that line\'s condition to "Wrong item".</div>');
                        return true;
                    }
                    // Product code not known yet: the inspector says which line it is, once.
                    const choices = rows.filter(function(tr) {
                        return !tr.dataset.gtin;
                    });
                    const list = choices.length ? choices : rows;
                    say('ask', (g.expiry ?
                            'Product code <b>' + ES.esc(g.gtin || '?') + '</b> (lot ' + ES.esc(g.lot || '—') + ', expiry ' + ES.esc(ES.fmt(g.expiry)) + ')' :
                            'Barcode <b>' + ES.esc(g.code || g.gtin || '?') + '</b> (no expiry in it: you pick the month and year from the box)') +
                        ' isn\'t linked to a medicine on this delivery yet. Which one is this box?' +
                        '<div class="exp-link-row">' + list.map(function(tr) {
                            return '<button type="button" data-row="' + rows.indexOf(tr) + '">' + ES.esc(tr.dataset.name) + '</button>';
                        }).join('') + '</div>' +
                        '<div style="margin-top:6px;font-size:12px;font-weight:500">The code is saved to that medicine, so the next box is found by itself. Not on this delivery? Set its line\'s condition to "Wrong item".</div>');
                    toast.querySelectorAll('[data-row]').forEach(function(b) {
                        b.addEventListener('click', function() {
                            const tr = rows[+b.dataset.row];
                            if (!tr.dataset.gtin) tr.dataset.gtin = key;
                            if (!g.expiry) {
                                if (!product(tr, g)) scanIn.focus();
                                return;
                            }
                            fill(tr, g);
                            scanIn.focus();
                        });
                    });
                }
                // 2026-12-09: the Scan box (Enter, or a scanner-speed burst of
                // digits), with a Read / Couldn't read line, beep and Last scans
                // under it; focus returns to it unless a scan moved it to a line.
                // Short expiry = under EXPIRY_SHORT_MONTHS (the server's rule), for
                // the Expired / Expires in N days / OK badge on each line.
                ES.setRules({
                    shortMonths: <?= (int) EXPIRY_SHORT_MONTHS ?>
                });
                const bar = ES.scanBar(scanIn, handleCode, {
                    result: toast,
                    failHint: 'pick the month and year on its line',
                    // Camera reads of a code not linked yet are checked first.
                    isKnown: function(key) {
                        return Object.prototype.hasOwnProperty.call(CATALOG, key) || rows.some(function(tr) {
                            return tr.dataset.gtin === key;
                        });
                    }
                });
                document.getElementById('camBtn').addEventListener('click', function() {
                    bar.camera();
                });

                function payload(mode) {
                    return {
                        mode: mode,
                        pr_id: prId,
                        inspection_id: inspectionId,
                        po_no: document.getElementById('poNo').value.trim(),
                        supplier: document.getElementById('supplier').value.trim(),
                        dr_no: document.getElementById('drNo').value.trim(),
                        invoice_no: document.getElementById('invoiceNo').value.trim(),
                        delivered_date: document.getElementById('deliveredDate').value,
                        checklist: Array.from(document.querySelectorAll('.ii-check:checked')).map(function(c) {
                            return c.value;
                        }),
                        items: rows.map(function(tr) {
                            return Object.assign({
                                pri_id: n(tr.dataset.poi),
                                received: tr.querySelector('.ii-received').value,
                                condition: tr.querySelector('.ii-condition').value
                            }, tr.expLine.value());
                        })
                    };
                }
                async function send(mode, btn) {
                    const msg = document.getElementById('insMsg');
                    btn.disabled = true;
                    msg.hidden = true;
                    const body = new FormData();
                    body.append('action', 'save_po_inspection');
                    body.append('csrf_token', csrf);
                    body.append('payload', JSON.stringify(payload(mode)));
                    try {
                        const res = await fetch('inspection-actions.php', {
                            method: 'POST',
                            body: body
                        });
                        const data = await res.json();
                        if (!data.success) {
                            if (data.blocked) showBlock(data.blocked);
                            if (data.fields && window.FormValidate && FormValidate.showErrors) FormValidate.showErrors(data.fields);
                            throw new Error(data.blocked ? 'Can\'t send yet — see the list above the buttons.' : (data.error || 'Could not save.'));
                        }
                        window.location.href = data.redirect || 'inspect-deliveries.php';
                    } catch (err) {
                        msg.textContent = err.message;
                        msg.hidden = false;
                        btn.disabled = btn.id === 'submitBtn' && !document.getElementById('expBlock').hidden;
                    }
                }
                document.getElementById('saveDraftBtn').addEventListener('click', function() {
                    send('draft', this);
                });
                document.getElementById('submitBtn').addEventListener('click', function() {
                    send('submit', this);
                });
                scanIn.focus({
                    preventScroll: true
                });
            })();
        </script>
        <script>
            // ---- Phones: one medicine at a time (2026-12-19, approved draft
            // "Inspect: one item per screen"). Only on phones with the phone
            // layout on (html.gm-phone-ui, 640px and narrower): the lines stay
            // in the same table and are saved exactly as before; this only
            // shows one line at a time, with "Item 3 of 16", a progress bar and
            // Back / Next at the bottom. Scanning a box jumps to its line;
            // "Show all" goes back to the full list.
            (function() {
                const rows = Array.from(document.querySelectorAll('.insp-item'));
                const wrap = document.querySelector('.insp-items-wrap');
                if (!rows.length || !wrap) return;
                const mq = window.matchMedia('(max-width: 640px)');
                const onPhone = function() { return document.documentElement.classList.contains('gm-phone-ui') && mq.matches; };
                let cur = 0, all = false;

                const head = document.createElement('div');
                head.className = 'insp-step-head';
                head.innerHTML = '<div class="insp-step-top"><span id="inspStepNo" aria-live="polite"></span><span id="inspStepDone"></span></div>' +
                    '<div class="insp-step-bar" aria-hidden="true"><i id="inspStepFill"></i></div>' +
                    '<button type="button" class="insp-step-all" id="inspStepAll">Show all ' + rows.length + '</button>';
                wrap.parentNode.insertBefore(head, wrap);

                const foot = document.createElement('div');
                foot.className = 'insp-step-foot';
                foot.innerHTML = '<button type="button" class="btn btn-secondary" id="inspStepBack">&#8249; Back</button>' +
                    '<button type="button" class="btn btn-primary" id="inspStepNext">Next item &#8250;</button>';
                wrap.parentNode.insertBefore(foot, wrap.nextSibling);
                const back = document.getElementById('inspStepBack'), next = document.getElementById('inspStepNext');

                function done(tr) {
                    const cond = tr.querySelector('.ii-condition');
                    const opt = cond && cond.selectedOptions[0];
                    const adds = !opt || !opt.parentElement || opt.parentElement.label !== 'Not added to stock';
                    const exp = tr.expLine && tr.expLine.value ? tr.expLine.value().expiry_date : '';
                    return !adds || !!exp;
                }

                function draw() {
                    const phone = onPhone() && !all;
                    document.body.classList.toggle('insp-stepping', phone);
                    head.hidden = !onPhone();
                    foot.hidden = !phone;
                    rows.forEach(function(tr, i) { tr.classList.toggle('insp-step-off', phone && i !== cur); });
                    const n = rows.filter(done).length;
                    document.getElementById('inspStepNo').textContent = all ? 'All ' + rows.length + ' items' : 'Item ' + (cur + 1) + ' of ' + rows.length;
                    document.getElementById('inspStepDone').textContent = n + ' done';
                    document.getElementById('inspStepFill').style.transform = 'scaleX(' + (n / rows.length) + ')';
                    document.getElementById('inspStepAll').textContent = all ? 'One at a time' : 'Show all ' + rows.length;
                    back.disabled = cur === 0;
                    next.innerHTML = cur === rows.length - 1 ? 'Check &amp; send &#8250;' : 'Next item &#8250;';
                }

                function go(i, scroll) {
                    cur = Math.max(0, Math.min(rows.length - 1, i));
                    draw();
                    if (scroll && onPhone() && !all) head.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
                }

                back.addEventListener('click', function() { go(cur - 1, true); });
                next.addEventListener('click', function() {
                    if (cur < rows.length - 1) { go(cur + 1, true); return; }
                    const end = document.querySelector('.insp-bottom');
                    if (end) end.scrollIntoView({ block: 'start', behavior: 'smooth' });
                });
                document.getElementById('inspStepAll').addEventListener('click', function() { all = !all; draw(); });

                // a line being worked on (typed into, or filled by a scan) is the one shown
                document.querySelector('.insp-items').addEventListener('focusin', function(e) {
                    const tr = e.target.closest('.insp-item');
                    if (tr && rows.indexOf(tr) !== cur) go(rows.indexOf(tr), false);
                });
                document.querySelector('.insp-items').addEventListener('change', draw);
                document.querySelector('.insp-items').addEventListener('input', draw);
                const toast = document.getElementById('scanMsg');
                if (toast && 'MutationObserver' in window) {
                    new MutationObserver(function() {
                        const b = toast.querySelector('b');
                        const name = b ? b.textContent.trim() : '';
                        const i = rows.findIndex(function(tr) { return tr.dataset.name === name; });
                        if (i !== -1) go(i, false); else draw();
                    }).observe(toast, { childList: true, subtree: true, characterData: true });
                }
                if (mq.addEventListener) mq.addEventListener('change', draw);
                setTimeout(draw, 0);
            })();
        </script>
    <?php endif; ?>
</body>

</html>