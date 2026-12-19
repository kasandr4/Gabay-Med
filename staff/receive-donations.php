<?php
// staff/receive-donations.php
// Storage Inspector (2026-10-07): receive and inspect DONATED medicines (no
// PO). Same inspection as a delivery; saved through
// staff/inspection-actions.php (save_donation); the pharmacist confirms
// before anything goes into stock.
//
// BULK, LIKE THE OLD MANUAL STOCK (2026-10-10): the page is two cards side
// by side (widened to 1600px like Record Stock Batch / Restock Management):
//   left  - "Select medicines": search + the medicine catalog with
//           checkboxes; it stays in view (sticky) while the rows scroll.
//   right - "Donation & batch details": Donor / Deed of donation / Date
//           received shared by every line, then one row per ticked medicine:
//           Medicine | Received (boxes + loose = total) | Expiry |
//           Condition | remove. No lot no., rejected or problem - same as
//           Inspect Deliveries: the condition decides what goes into stock
//           (INSPECTION_CONDITIONS). The whole donation shares ONE batch
//           number (STK-#####), given when the pharmacist confirms
//           (inspection_confirm) - decided 2026-10-10.
// 2026-10-14 (057_expiry_from_box.sql): expiry from the box, like Inspect
// Deliveries - "Scan a box" fills Lot no. + Expiry (and adds the medicine's
// row if it isn't there yet); no 2D code -> Month + Year from the label.
// Boxes of one medicine from different lots get one row per lot. Send is
// blocked while a line has no expiry, one longer than its shelf life, or a
// lot already in stock with another expiry (assets/js/expiry-scan.js).
// 2026-12-07 (sql/donation_new_medicine_2026-12-07.sql): scanning works for
// ANY medicine without ticking it first. A product code not linked yet opens
// a search over the WHOLE catalog in the scan message (2+ letters, up to 8
// matches, arrow keys + Enter); ticked medicines with no code stay listed
// first as quick buttons. Only medicines with NO product code can be picked
// (one that has another code is shown but blocked - stops wrong links). The
// code is saved with the inspection and written to the catalog when the
// pharmacist confirms. "Not in the catalog? Add as new medicine" (or the
// "+ New medicine" button in Batch details, without scanning) adds a row
// marked "New medicine" with Generic name / Strength / Form / Unit / pcs per
// box; it has no shelf life yet, so only the expiry is checked. The
// pharmacist adds it to the catalog (or matches it) before confirming
// (includes/new_medicine.php). Inspect Deliveries is unchanged.
// 2026-12-08: an unlinked code offers two choices: pick the catalog medicine,
// or "+ Add as new medicine", which opens the New medicine form with the
// box's product code, lot and expiry locked in ("From the box's 2D code: ...");
// the row gets the New medicine tag and the Scanned expiry, and the next box
// with the same code goes to it by itself (same lot = same row). "Read label
// with camera" (assets/js/label-ocr.js, Tesseract.js kept locally in
// assets/js/vendor/tesseract/) suggests the generic name, strength and form
// for the inspector to check - nothing is added by itself - and "This looks
// like <catalog medicine>. Use it instead?" switches to an existing medicine.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('storage_inspector');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/inspections.php';
require_once '../includes/pack_units.php';
require_once '../includes/expiry_scan.php';
require_once '../includes/new_medicine.php';
require_once '../includes/unit_label.php';

$flash = $_SESSION['inspection_flash'] ?? null;
unset($_SESSION['inspection_flash']);

$existing = null;
if (isset($_GET['inspection_id'])) {
    $existing = inspection_load($conn, (int) $_GET['inspection_id']);
    if (!$existing || $existing['type'] !== 'donation' || !in_array($existing['status'], ['draft', 'returned'], true)) {
        $existing = null;
    }
}
$open = $conn->query(
    "SELECT inspection_id, iar_no, donor_name, donation_ref, status, return_note FROM inspections
     WHERE type = 'donation' AND status IN ('draft','returned') ORDER BY created_at DESC"
)->fetch_all(MYSQLI_ASSOC);

// Catalog for the checklist and the scan search, with packaging and what is
// in stock now (the stock count is only shown in the checklist, as before).
$medicines = [];
$res = $conn->query("SELECT medicine_id, name, strength, unit, current_stock, units_per_box, box_label, barcode, shelf_life_months FROM inventory_medicines ORDER BY name ASC");
while ($res && ($m = $res->fetch_assoc())) {
    $pk = pack_of($m);
    $medicines[] = [
        'id' => (int) $m['medicine_id'],
        'name' => $m['name'],
        'form' => preg_match('/\(([A-Za-z][A-Za-z \/-]{2,38})\)[^()]*$/', $m['name'], $fm) ? $fm[1] : '',
        'unit' => $pk['unit'],
        'stock' => (int) $m['current_stock'],
        'box' => $pk['box'],
        'box_label' => $pk['box_label'],
        'pack' => $pk['box'] ? pack_description($pk) : '',
        'gtin' => (string) expiry_gtin14($m['barcode']), // GTIN-14, as ExpiryScan.gtinKey()
        'shelf' => $m['shelf_life_months'] !== null ? (int) $m['shelf_life_months'] : null,
    ];
}
// Lists for the "New medicine" form: forms already used in the catalog
// names, units from the catalog's controlled list.
$forms = catalog_forms($conn);
$units = array_map(fn($u) => [$u, unit_label($u)], catalog_units($conn));

$prefill = [];
foreach ($existing['items'] ?? [] as $it) {
    $row = [
        'medicine_id' => $it['medicine_id'] !== null ? (int) $it['medicine_id'] : 0,
        'received' => (int) $it['qty_delivered'],
        'condition' => $it['item_condition'],
        'initial' => ['expiry' => $it['expiry_date'], 'source' => $it['expiry_source'], 'lot' => $it['mfr_lot_no'], 'gtin' => $it['gtin']]
    ];
    if ($it['medicine_id'] === null) {
        $row['new'] = [
            'generic' => $it['new_medicine_name'],
            'strength' => $it['new_strength'],
            'form' => $it['new_form'],
            'unit' => $it['new_unit'],
            'units_per_box' => $it['new_units_per_box'] !== null ? (int) $it['new_units_per_box'] : null,
        ];
    }
    $prefill[] = $row;
}
$knownLots = expiry_known_lots($conn);
$checked = array_filter(explode(',', $existing['checklist'] ?? ''));
$addsKeys = array_keys(array_filter(INSPECTION_CONDITIONS, fn($c) => $c[1]));

$current_page = 'receive-donations';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Receive Donations - Storage Inspector - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inspector.css?v=<?= @filemtime(__DIR__ . '/../assets/css/inspector.css') ?>">
    <style>
        /* Wider page for the two cards, like Record Stock Batch. */
        .main-content {
            max-width: 1600px;
        }
    </style>
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Receive Donations</h1>
                    <p class="page-subtitle">Donated medicines get the same inspection as purchases, then the pharmacist confirms before they go into stock.</p>
                </div>
            </header>

            <?php if ($flash): ?>
                <div class="insp-flash <?php echo $flash['type'] === 'success' ? 'ok' : 'bad'; ?>"><?php echo htmlspecialchars($flash['message']); ?></div>
            <?php endif; ?>

            <?php if ($open): ?>
                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Unfinished donations</h2><span class="card-subtitle">Drafts, and donations the pharmacist returned to fix.</span>
                        </div>
                    </div>
                    <table class="insp-table">
                        <thead>
                            <tr>
                                <th>IAR</th>
                                <th>Donor</th>
                                <th>Reference</th>
                                <th>Status</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($open as $o): [$label, $tone] = INSPECTION_STATUS[$o['status']]; ?>
                                <tr>
                                    <td><strong><span class="num"><?php echo htmlspecialchars($o['iar_no']); ?></span></strong></td>
                                    <td><?php echo htmlspecialchars($o['donor_name'] ?? ''); ?></td>
                                    <td><?php echo htmlspecialchars($o['donation_ref'] ?: '—'); ?></td>
                                    <td><span class="insp-pill <?php echo $tone; ?>"><?php echo $label; ?></span><?php if ($o['return_note']): ?><small>"<?php echo htmlspecialchars($o['return_note']); ?>"</small><?php endif; ?></td>
                                    <td class="insp-act"><a class="btn btn-primary btn-sm" href="?inspection_id=<?php echo (int) $o['inspection_id']; ?>#donationForm"><?php echo $o['status'] === 'returned' ? 'Fix' : 'Continue'; ?></a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </section>
            <?php endif; ?>

            <div class="don-grid" id="donationForm">
                <!-- LEFT: medicine checklist -->
                <section class="card don-pick">
                    <div class="card-header">
                        <div>
                            <h2>Select medicines</h2><span class="card-subtitle">Tick everything in this donation, or just scan the boxes.</span>
                        </div>
                    </div>
                    <div class="don-pick-head"><span>Medicine catalog</span><span class="don-count" id="selCount">0 selected</span></div>
                    <input aria-label="Search medicine name" type="text" data-search-box class="don-search" id="medSearch" placeholder="Search medicine name...">
                    <div class="don-list" id="medList">
                        <?php foreach ($medicines as $m): ?>
                            <label class="don-med" data-name="<?php echo htmlspecialchars(mb_strtolower($m['name'])); ?>">
                                <input type="checkbox" class="don-check" value="<?php echo $m['id']; ?>">
                                <span><b><?php echo htmlspecialchars($m['name']); ?></b>
                                    <small><?php echo htmlspecialchars($m['unit']); ?><?php echo $m['pack'] ? ' · ' . htmlspecialchars($m['pack']) : ''; ?> · <?php echo number_format($m['stock']); ?> in stock</small></span>
                            </label>
                        <?php endforeach; ?>
                        <p class="don-none" id="noMatch" hidden>No medicine matches.</p>
                    </div>
                    <button type="button" class="don-clear" id="clearAll">Clear all</button>
                </section>

                <!-- RIGHT: shared details + one row per ticked medicine -->
                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2><?php echo $existing ? 'Donation ' . htmlspecialchars($existing['iar_no']) : 'Donation &amp; batch details'; ?></h2><span class="card-subtitle">Shared by every medicine below.</span>
                        </div>
                        <?php if ($existing): ?><a class="btn btn-secondary btn-sm" href="receive-donations.php">Start a new one</a><?php endif; ?>
                    </div>
                    <?php if ($existing && $existing['status'] === 'returned'): ?>
                        <div class="insp-alert">&#8617; Returned by the pharmacist<?php echo $existing['return_note'] ? ': "' . htmlspecialchars($existing['return_note']) . '"' : ''; ?> — fix and send again.</div>
                    <?php endif; ?>
                    <div class="insp-head-fields don-head">
                        <label><span>Donor <span class="req">*</span></span><input type="text" id="donor" maxlength="150" placeholder="e.g. PHO Oriental Mindoro" value="<?php echo htmlspecialchars($existing['donor_name'] ?? ''); ?>"></label>
                        <label><span>Deed of donation / ref. no. <span class="req">*</span></span><input type="text" id="donationRef" maxlength="60" value="<?php echo htmlspecialchars($existing['donation_ref'] ?? ''); ?>"></label>
                        <label><span>Date received <span class="req">*</span></span><input type="date" id="receivedDate" min="<?php echo date('Y'); ?>-01-01" max="<?php echo date('Y-m-d'); ?>" value="<?php echo htmlspecialchars($existing['delivered_date'] ?? date('Y-m-d')); ?>"></label>
                        <label><span>Batch number</span><input type="text" class="don-ro" value="Assigned on confirm" readonly tabindex="-1"><span class="don-hint">One STK-##### shared by every medicine</span></label>
                    </div>

                    <!-- 2026-10-14: scan the box instead of typing the expiry. -->
                    <div class="exp-scanbar">
                        <span class="exp-ico" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                                <path d="M3 7V5a2 2 0 0 1 2-2h2M17 3h2a2 2 0 0 1 2 2v2M21 17v2a2 2 0 0 1-2 2h-2M7 21H5a2 2 0 0 1-2-2v-2" />
                                <path d="M7 8v8M10 8v8M13 8v8M16 8v8" />
                            </svg></span>
                        <div class="exp-scan-main">
                            <b>Scan a box</b><small>Scan the barcode or the square 2D code on each box with the USB scanner (or <b>Use camera</b>): its medicine row is added (or filled). A 2D code also fills the lot no. and expiry; for a plain barcode, pick the month and year printed on the box. A box the catalog doesn't know yet asks which medicine it is. Nothing to scan? Tick the medicine on the left.</small>
                            <!-- 2026-12-09: a form, so Enter, a phone keyboard's Go / Done and the Add button all submit it (expiry-scan.js). -->
                            <form class="exp-scan-row" id="scanForm" method="post" action="#" novalidate data-no-validate autocomplete="off" role="search" aria-label="Scan or type a barcode"><input type="text" id="scanIn" name="scan" inputmode="numeric" enterkeyhint="go" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" placeholder="Scan here… or type the number under the barcode" aria-label="Scan a box, or type the number under the barcode"><button type="submit" class="btn btn-tint" id="scanAdd">Add</button><button type="button" class="btn btn-secondary" id="camBtn">Use camera</button></form>
                        </div>
                    </div>
                    <div id="scanMsg" class="exp-toast" hidden aria-live="polite"></div>

                    <!-- 2026-12-07: "+ New medicine" sits here, where the rows are worked on. -->
                    <div class="don-pick-head don-batch-head"><span class="don-batch-title">Batch details</span>
                        <span class="don-batch-acts"><span class="don-count" id="rowCount">0 medicines</span><button type="button" class="btn don-nm-btn" id="newMedBtn" data-new-med>+ New medicine</button></span>
                    </div>
                    <div class="don-empty" id="donEmpty">Scan a box, or tick medicines on the left to add their rows here.
                        <div class="don-empty-new">Not in the catalog? <button type="button" class="btn don-nm-btn" data-new-med>+ New medicine</button></div>
                    </div>
                    <div class="insp-items-wrap" id="donWrap" hidden>
                        <table class="insp-table insp-items don-items">
                            <thead>
                                <tr>
                                    <th>Medicine</th>
                                    <th>Quantity received <span class="req">*</span></th>
                                    <th>Lot no. <small class="th-sub">(manufacturer)</small></th>
                                    <th>Expiry <span class="req">*</span></th>
                                    <th>Condition</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody id="donRows"></tbody>
                        </table>
                    </div>
                    <div class="insp-legend" id="donLegend" hidden>
                        <span><i class="exp-src src-scan">Scanned</i> read from the box's 2D code</span>
                        <span><i class="exp-src src-pick">Picked from label</i> month / year chosen from the box (saved as the month's last day)</span>
                        <span><i class="exp-src src-none">Not set</i> scan or pick before sending</span>
                        <span><i class="nm-tag">New medicine</i> not in the catalog yet: the pharmacist adds it when confirming</span>
                        <span>Boxes of one medicine from different lots each get their own row.</span>
                    </div>
                    <div class="exp-block" id="expBlock" hidden></div>

                    <div class="insp-bottom">
                        <div class="insp-check"><strong>Inspection checklist</strong>
                            <?php foreach (DONATION_CHECKLIST as $k => $l): ?>
                                <label><input type="checkbox" class="ii-check" value="<?php echo $k; ?>" <?php echo in_array($k, $checked, true) ? ' checked' : ''; ?>> <?php echo htmlspecialchars($l); ?></label>
                            <?php endforeach; ?>
                        </div>
                        <div class="insp-result">
                            <p id="insMsg" class="insp-msg" hidden></p>
                            <div class="insp-actions">
                                <button type="button" class="btn btn-secondary" id="saveDraftBtn">Save draft</button>
                                <button type="button" class="btn btn-primary" id="submitBtn">Send to pharmacist for confirmation</button>
                            </div>
                            <p class="don-sum" id="donSum"></p>
                        </div>
                    </div>
                </section>
            </div>
            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>

    <template id="condTpl">
        <select class="ii-condition" aria-label="Condition">
            <optgroup label="Adds to stock">
                <?php foreach (INSPECTION_CONDITIONS as $k => [$l, $adds]): if (!$adds) continue; ?><option value="<?php echo $k; ?>"><?php echo htmlspecialchars($l); ?></option><?php endforeach; ?>
            </optgroup>
            <optgroup label="Not added to stock">
                <?php foreach (INSPECTION_CONDITIONS as $k => [$l, $adds]): if ($adds) continue; ?><option value="<?php echo $k; ?>"><?php echo htmlspecialchars($l); ?></option><?php endforeach; ?>
            </optgroup>
        </select>
    </template>

    <script src="../assets/js/html5-qrcode.min.js"></script>
    <script src="../assets/js/zbar-wasm.min.js"></script>
    <script src="../assets/js/expiry-scan.js?v=<?= @filemtime(__DIR__ . '/../assets/js/expiry-scan.js') ?>"></script>
    <script src="../assets/js/label-ocr.js?v=<?= @filemtime(__DIR__ . '/../assets/js/label-ocr.js') ?>"></script>
    <script>
        (function() {
            'use strict';
            const csrf = <?php echo json_encode(csrf_token()); ?>;
            const inspectionId = <?php echo (int) ($existing['inspection_id'] ?? 0); ?>;
            const MEDS = <?php echo json_encode($medicines); ?>;
            const FORMS = <?php echo json_encode($forms); ?>;
            const UNITS = <?php echo json_encode($units); ?>;
            const ADDS = <?php echo json_encode($addsKeys); ?>;
            const LABELS = <?php echo json_encode(array_map(fn($c) => $c[0], INSPECTION_CONDITIONS)); ?>;
            const LOTS = <?php echo json_encode((object) $knownLots); ?>;
            const ES = window.ExpiryScan;
            const byId = {},
                byGtin = {},
                byName = {};
            const squash = function(s) {
                return String(s || '').toLowerCase().replace(/\s+/g, '');
            };
            MEDS.forEach(function(m) {
                m.id = String(m.id);
                byId[m.id] = m;
                byName[squash(m.name)] = m;
                if (m.gtin) byGtin[m.gtin] = m;
            });
            const NEWS = []; // new medicines (not in the catalog) added on this page
            let newSeq = 0;
            const body = document.getElementById('donRows');
            const rows = []; // <tr>s, in order; one medicine may have several (one per lot)
            let ready = false;
            const n = function(v) {
                return Math.max(0, parseInt(v, 10) || 0);
            };
            const esc = ES.esc;
            const unitLabel = function(u) {
                return /^(pcs|piece)$/i.test(String(u || '').trim()) ? 'pcs' : String(u || '');
            };
            const unitWord = function(k, unit) {
                return (String(unit).toUpperCase() === 'PCS' || k === 1) ? unit : unit + 's';
            };
            // The unit after the Quantity box: "pcs", "capsules", "bottle"...
            const qtyUnit = function(k, unit) {
                return unitLabel(unitWord(n(k) === 1 ? 1 : 2, unit));
            };
            // Whole numbers only, 0 and up; the unit word follows the count.
            function wholeQty(input, unitEl, unit) {
                input.addEventListener('keydown', function(e) {
                    if (['.', ',', 'e', 'E', '-', '+'].indexOf(e.key) !== -1) e.preventDefault();
                });
                input.addEventListener('input', function() {
                    if (input.value !== '' && !/^\d+$/.test(input.value)) input.value = String(n(input.value));
                    unitEl.textContent = qtyUnit(input.value, unit);
                });
            }
            const checkFor = function(id) {
                return document.querySelector('.don-check[value="' + id + '"]');
            };
            const rowsOf = function(id) {
                return rows.filter(function(tr) {
                    return tr.dataset.med === String(id);
                });
            };

            function tick(id, on) {
                const c = checkFor(id);
                if (c) {
                    c.checked = on;
                    c.closest('.don-med').classList.toggle('on', on);
                }
            }

            // A new medicine typed by the inspector: {generic, strength, form, unit, units_per_box}.
            // One per name; a second lot of it reuses the same one.
            function newMed(d, gtin) {
                const name = d.generic + ' ' + d.strength + ' (' + d.form + ')';
                const same = NEWS.find(function(x) {
                    return squash(x.name) === squash(name);
                });
                if (same) return same;
                const box = d.units_per_box && +d.units_per_box > 1 ? +d.units_per_box : 0;
                const m = {
                    id: 'n' + (++newSeq),
                    isNew: true,
                    name: name,
                    form: d.form,
                    data: {
                        generic: d.generic,
                        strength: d.strength,
                        form: d.form,
                        unit: d.unit,
                        units_per_box: d.units_per_box ? +d.units_per_box : null
                    },
                    unit: unitLabel(d.unit),
                    box: box,
                    box_label: 'Box',
                    pack: box ? '1 box = ' + box.toLocaleString() + ' ' + unitWord(box, unitLabel(d.unit)) : '',
                    shelf: null,
                    gtin: gtin || ''
                };
                byId[m.id] = m;
                NEWS.push(m);
                if (m.gtin) byGtin[m.gtin] = m;
                return m;
            }

            function addRow(med, d) {
                d = d || {};
                const tr = document.createElement('tr');
                tr.className = 'insp-item' + (med.isNew ? ' is-new' : '');
                tr.dataset.med = med.id;
                const medCell = med.isNew ?
                    '<td class="don-med-cell"><strong>' + esc(med.name) + '</strong><span class="nm-tag">New medicine</span><small>' + esc(med.unit) + (med.pack ? ' · ' + esc(med.pack) : '') + ' · not in the catalog yet</small></td>' :
                    '<td class="don-med-cell"><strong>' + esc(med.name) + '</strong><small>' + med.stock.toLocaleString() + ' ' + esc(unitWord(med.stock, med.unit)) + ' in stock now</small></td>';
                tr.innerHTML = medCell +
                    '<td class="ii-received-cell"><div class="ii-qty"><input type="number" class="ii-received" min="0" step="1" inputmode="numeric" placeholder="Qty" value="' + (d.received ? d.received : '') + '" aria-label="Quantity received (' + esc(qtyUnit(2, med.unit)) + ')">' +
                    '<span class="ii-unit">' + esc(qtyUnit(d.received, med.unit)) + '</span></div></td>' +
                    '<td class="ii-lot-cell"></td><td class="ii-exp-cell"><div class="ii-src-box"></div><div class="ii-exp-box"></div></td>' +
                    '<td class="don-cond"></td>' +
                    '<td><button type="button" class="insp-rm" aria-label="Remove ' + esc(med.name) + '">&times;</button></td>';
                const sel = document.getElementById('condTpl').content.firstElementChild.cloneNode(true);
                sel.value = LABELS[d.condition] ? d.condition : 'good';
                const note = document.createElement('small');
                note.className = 'ii-cond-note';
                tr.querySelector('.don-cond').append(sel, note);
                // A second row of the same medicine (another lot) goes right under the first.
                const same = rowsOf(med.id);
                if (same.length) {
                    same[same.length - 1].after(tr);
                    rows.splice(rows.indexOf(same[same.length - 1]) + 1, 0, tr);
                } else {
                    body.appendChild(tr);
                    rows.push(tr);
                }

                // Quantity received: one plain count with its unit (2026-12-08;
                // was boxes + loose pieces = total). Saved as before.
                wholeQty(tr.querySelector('.ii-received'), tr.querySelector('.ii-unit'), med.unit);
                // Lot no. / Expiry / Source (2026-10-14): scanned or picked, never
                // typed. A new expiry picks the condition (same as Inspect Deliveries).
                // A new medicine has no shelf life yet: only the expiry is checked.
                tr.expLine = new ES.Line(tr, {
                    lotCell: tr.querySelector('.ii-lot-cell'),
                    expCell: tr.querySelector('.ii-exp-box'),
                    srcCell: tr.querySelector('.ii-src-box'),
                    shelf: med.shelf,
                    knownLots: med.isNew ? null : (LOTS[med.id] || null),
                    initial: d.initial || {},
                    onChange: function(line, dateChanged) {
                        if (!ready || !tr.expLine) return; // still being built
                        if (dateChanged) sel.value = line.conditionFor(sel.value);
                        update();
                    }
                });
                tr.querySelectorAll('.ii-received, .ii-condition').forEach(function(el) {
                    el.addEventListener('input', update);
                    el.addEventListener('change', update);
                });
                tr.querySelector('.insp-rm').addEventListener('click', function() {
                    removeRow(tr);
                });
                tick(med.id, true);
                refresh();
                return tr;
            }

            function removeRow(tr) {
                const i = rows.indexOf(tr);
                if (i !== -1) rows.splice(i, 1);
                tr.remove();
                if (!rowsOf(tr.dataset.med).length) {
                    tick(tr.dataset.med, false);
                    // A new medicine with no rows left is forgotten (and its code with it).
                    const m = byId[tr.dataset.med];
                    if (m && m.isNew) {
                        NEWS.splice(NEWS.indexOf(m), 1);
                        delete byId[m.id];
                        if (m.gtin && byGtin[m.gtin] === m) delete byGtin[m.gtin];
                    }
                }
                refresh();
            }

            function refresh() {
                const meds = new Set(rows.map(function(tr) {
                    return tr.dataset.med;
                })).size;
                document.getElementById('selCount').textContent = meds + ' selected';
                document.getElementById('rowCount').textContent = meds + ' medicine' + (meds === 1 ? '' : 's') + (rows.length > meds ? ' · ' + rows.length + ' lots' : '');
                document.getElementById('donEmpty').hidden = rows.length > 0;
                document.getElementById('donWrap').hidden = rows.length === 0;
                document.getElementById('donLegend').hidden = rows.length === 0;
                update();
            }

            function update() {
                let add = 0,
                    out = 0;
                const problems = [];
                rows.forEach(function(tr) {
                    const sel = tr.querySelector('.ii-condition'),
                        note = tr.querySelector('.ii-cond-note');
                    const adds = ADDS.indexOf(sel.value) !== -1;
                    note.className = 'ii-cond-note ' + (adds ? (sel.value === 'good' ? 'ok-t' : 'warn-t') : 'bad-t');
                    note.textContent = adds ? (sel.value === 'good' ? 'Adds to stock' : 'Adds to stock · flagged') : 'Not added to stock';
                    tr.classList.toggle('row-out', !adds);
                    if (adds) add++;
                    else out++;
                    if (!tr.expLine) return;
                    const problem = tr.expLine.check();
                    // A new medicine has no shelf life yet: say so instead of "Within shelf life".
                    const flag = tr.querySelector('.exp-flag .g');
                    if (flag && byId[tr.dataset.med] && byId[tr.dataset.med].isNew) flag.textContent = '\u2713 Expiry OK \u00b7 no shelf life yet (new medicine)';
                    if (problem && adds) problems.push(byId[tr.dataset.med].name + ': ' + problem);
                });
                document.getElementById('donSum').textContent = rows.length ?
                    add + ' line' + (add === 1 ? '' : 's') + ' will go into stock after the pharmacist confirms' + (out ? ' · ' + out + ' not added (condition)' : '') + '.' :
                    '';
                showBlock(problems);
            }

            function showBlock(problems) {
                const blk = document.getElementById('expBlock'),
                    btn = document.getElementById('submitBtn');
                blk.hidden = !problems.length;
                blk.innerHTML = '<b>Can\'t send to the pharmacist yet.</b><ul>' + problems.map(function(x) {
                        return '<li>' + esc(x) + '</li>';
                    }).join('') +
                    '</ul><div style="margin-top:6px">If the box is right and the medicine really lasts longer, ask the pharmacist to update its shelf life in the Medicine Catalog. You can still <b>Save draft</b>.</div>';
                btn.disabled = problems.length > 0;
                btn.title = problems.length ? 'Fix the lines listed above first' : '';
            }

            document.querySelectorAll('.don-check').forEach(function(c) {
                c.addEventListener('change', function() {
                    const med = byId[c.value];
                    c.closest('.don-med').classList.toggle('on', c.checked);
                    if (c.checked) {
                        if (!rowsOf(med.id).length) addRow(med);
                    } else {
                        const mine = rowsOf(med.id);
                        if (mine.length > 1 && !window.confirm('Remove all ' + mine.length + ' lots of ' + med.name + '?')) {
                            tick(med.id, true);
                            return;
                        }
                        mine.forEach(removeRow);
                    }
                });
            });
            document.getElementById('medSearch').addEventListener('input', function() {
                const q = this.value.trim().toLowerCase();
                let shown = 0;
                document.querySelectorAll('.don-med').forEach(function(l) {
                    const hit = l.dataset.name.indexOf(q) !== -1;
                    l.hidden = !hit;
                    if (hit) shown++;
                });
                document.getElementById('noMatch').hidden = shown > 0;
            });
            document.getElementById('clearAll').addEventListener('click', function() {
                if (rows.length && !window.confirm('Remove every medicine from this donation?')) return;
                rows.slice().forEach(removeRow);
            });
            (<?php echo json_encode($prefill); ?>).forEach(function(d) {
                let med = null;
                if (d.new) med = newMed(d.new, '');
                else med = byId[String(d.medicine_id)];
                if (!med) return;
                addRow(med, d);
                // A code linked in this draft is known again (it reaches the catalog on confirm).
                const key = ES.gtinKey(d.initial && d.initial.gtin);
                if (key && !byGtin[key] && !med.gtin) {
                    med.gtin = key;
                    byGtin[key] = med;
                }
            });
            ready = true;
            refresh();

            // ---- Scanning (2026-10-14; any medicine 2026-12-07) ----
            const scanIn = document.getElementById('scanIn');
            const toast = document.getElementById('scanMsg');

            function say(kind, html) {
                toast.className = 'exp-toast ' + kind;
                toast.innerHTML = html;
                toast.hidden = false;
            }
            // An ordinary barcode filled a row: the Quantity box first, then
            // Enter there moves on to the expiry Month picker (straight to the
            // Month picker when the quantity is already in).
            function focusQtyThenMonth(tr) {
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
                setTimeout(rec.value ? toMonth : function() {
                    rec.focus();
                }, 0);
            }
            // A box of a known medicine: fill its row with no expiry yet, or the
            // row of the same lot; another lot gets a row of its own.
            // 2026-12-09: an ordinary barcode (no expiry, no lot) fills a row
            // with no expiry yet, else adds one; the expiry is then picked.
            function place(med, g) {
                const mine = rowsOf(med.id);
                const lotOf = function(tr) {
                    return (tr.expLine.lot() || '').toUpperCase();
                };
                if (!g.expiry) {
                    let row = mine.find(function(r) {
                        return !r.expLine.value().expiry_date;
                    });
                    let more = '';
                    if (!row) {
                        row = addRow(med);
                        if (mine.length) more = ' Its other row already has an expiry, so this box has a row of its own.';
                    }
                    row.expLine.setProduct(g.gtin);
                    // 2026-12-09: a camera read - the same frame is read in the
                    // background for EXP / LOT text (a suggestion only).
                    if (g.frame && g.oneD) row.expLine.autoReadLabel(g.frame);
                    say('ok', '&#10003; Barcode found: <b>' + esc(med.name) + '</b>' + (med.isNew ? ' <span class="nm-tag">New medicine</span>' : '') + '. This barcode has no expiry. Pick the month and year printed on the box.' + more);
                    focusQtyThenMonth(row);
                    return;
                }
                let tr = mine.find(function(r) {
                        return g.lot && lotOf(r) === g.lot.toUpperCase();
                    }) ||
                    mine.find(function(r) {
                        return !r.expLine.value().expiry_date;
                    });
                let extra = '';
                if (!tr) {
                    tr = addRow(med);
                    if (mine.length) extra = ' Another lot of the same medicine, so it has its own row.';
                }
                tr.expLine.setScanned(g.expiry, g.lot, g.gtin);
                say('ok', '&#10003; <b>' + esc(med.name) + '</b>' + (med.isNew ? ' <span class="nm-tag">New medicine</span>' : '') + ': lot ' + esc(g.lot || '—') + ', expiry ' + esc(ES.fmt(g.expiry)) + ' filled in from the box. Enter how many were received.' + extra);
                const rec = tr.querySelector('.ii-received');
                if (!rec.value) setTimeout(function() {
                    rec.focus();
                }, 0);
            }

            // Links this box's product code to a medicine with no code yet, then fills its row.
            function linkAndPlace(m, g) {
                const key = ES.gtinKey(g.gtin);
                if (key && m.gtin && m.gtin !== key) return; // has another product code: blocked
                if (key && !m.gtin) {
                    m.gtin = key;
                    byGtin[key] = m;
                }
                place(m, g);
            }

            // Search over the WHOLE catalog (and new medicines added here): every
            // word must be in the name, form or unit; names starting with the
            // first word come first. Up to 8.
            function searchMeds(q) {
                const words = q.toLowerCase().split(/\s+/).filter(Boolean);
                if (!words.length || q.replace(/\s/g, '').length < 2) return [];
                const hits = NEWS.concat(MEDS).filter(function(m) {
                    const hay = (m.name + ' ' + (m.form || '') + ' ' + (m.unit || '')).toLowerCase();
                    return words.every(function(w) {
                        return hay.indexOf(w) !== -1;
                    });
                });
                hits.sort(function(a, b) {
                    const sa = a.name.toLowerCase().indexOf(words[0]) === 0 ? 0 : 1,
                        sb = b.name.toLowerCase().indexOf(words[0]) === 0 ? 0 : 1;
                    return sa - sb || a.name.localeCompare(b.name);
                });
                return hits.slice(0, 8);
            }

            function medFacts(m) {
                return [m.form, m.unit, m.pack].filter(Boolean).map(esc).join(' · ');
            }

            // The box's code isn't linked yet: (a) which catalog medicine is it,
            // or (b) a new medicine (2026-12-08: a choice of its own, with the
            // box's code, lot and expiry carried into the New medicine form).
            function askFor(g) {
                const seen = {};
                const quick = rows.map(function(tr) {
                    return byId[tr.dataset.med];
                }).filter(function(m) {
                    if (!m || m.gtin || seen[m.id]) return false;
                    seen[m.id] = 1;
                    return true;
                });
                say('ask', (g.expiry ?
                        'Product code <b>' + esc(g.gtin || '?') + '</b> (lot ' + esc(g.lot || '—') + ', expiry ' + esc(ES.fmt(g.expiry)) + ')' :
                        'Barcode <b>' + esc(g.code || g.gtin || '?') + '</b> (no expiry in it: you pick the month and year from the box)') +
                    ' isn\'t linked to a medicine in the catalog yet. Which medicine is this box?' +
                    '<div class="nm-choice"><div class="nm-choice-h">In the catalog? Pick it:</div>' +
                    (quick.length ? '<div class="exp-link-row">' + quick.map(function(m) {
                        return '<button type="button" data-med="' + esc(m.id) + '">' + esc(m.name) + '</button>';
                    }).join('') + '</div>' : '') +
                    '<div class="nm-search"><input type="text" class="nm-q" role="combobox" aria-expanded="false" aria-autocomplete="list" aria-controls="nmResults" autocomplete="off" spellcheck="false" placeholder="' + (quick.length ? 'Not listed? ' : '') + 'Search the catalog: type 2+ letters, e.g. amox" aria-label="Search the medicine catalog">' +
                    '<ul class="nm-results" id="nmResults" role="listbox" hidden></ul></div>' +
                    '<div class="nm-foot">The code is saved to the medicine you pick, so the next box is found by itself. Medicines that already have another product code can\'t be picked.</div></div>' +
                    '<div class="nm-choice nm-choice-new"><div class="nm-choice-h">Not in the catalog?</div>' +
                    '<button type="button" class="btn don-nm-btn nm-addnew">+ Add as new medicine</button>' +
                    '<small>' + (g.expiry ? 'The product code, lot and expiry are filled in from this box.' : 'The product code is filled in from this box.') + '</small></div>');
                toast.querySelectorAll('[data-med]').forEach(function(b) {
                    b.addEventListener('click', function() {
                        linkAndPlace(byId[b.dataset.med], g);
                    });
                });
                toast.querySelector('.nm-addnew').addEventListener('click', function() {
                    newMedForm(g);
                });
                wireSearch(toast.querySelector('.nm-q'), toast.querySelector('.nm-results'), g);
                if (!quick.length) toast.querySelector('.nm-q').focus();
            }

            function wireSearch(input, list, g) {
                let hits = [],
                    active = -1;
                const pickable = function(m) {
                    return !m.gtin;
                };
                const setActive = function(i) {
                    active = i;
                    list.querySelectorAll('[role=option]').forEach(function(li, k) {
                        li.classList.toggle('on', k === i);
                        li.setAttribute('aria-selected', k === i ? 'true' : 'false');
                        if (k === i) {
                            input.setAttribute('aria-activedescendant', li.id);
                            li.scrollIntoView({
                                block: 'nearest'
                            });
                        }
                    });
                    if (i < 0) input.removeAttribute('aria-activedescendant');
                };
                const choose = function(i) {
                    const m = hits[i];
                    if (!m || !pickable(m)) return;
                    linkAndPlace(m, g);
                };
                const render = function() {
                    const q = input.value.trim();
                    hits = searchMeds(q);
                    active = -1;
                    if (q.replace(/\s/g, '').length < 2) {
                        list.hidden = true;
                        input.setAttribute('aria-expanded', 'false');
                        return;
                    }
                    list.innerHTML = hits.length ? hits.map(function(m, k) {
                        const ok = pickable(m);
                        return '<li role="option" id="nmOpt' + k + '" data-k="' + k + '" aria-selected="false"' + (ok ? '' : ' aria-disabled="true" class="off"') + '>' +
                            '<b>' + esc(m.name) + '</b>' + (m.isNew ? '<span class="nm-tag">New medicine</span>' : '') +
                            '<small>' + medFacts(m) + '</small>' +
                            (ok ? '' : '<em>Has another product code</em>') + '</li>';
                    }).join('') : '<li class="nm-none">No medicine matches "' + esc(q) + '". <a href="#" class="nm-addnew2">Add as new medicine</a></li>';
                    list.hidden = false;
                    input.setAttribute('aria-expanded', 'true');
                    const first = hits.findIndex(pickable);
                    if (first !== -1) setActive(first);
                    const add2 = list.querySelector('.nm-addnew2');
                    if (add2) add2.addEventListener('click', function(e) {
                        e.preventDefault();
                        newMedForm(g, q);
                    });
                };
                input.addEventListener('input', render);
                input.addEventListener('keydown', function(e) {
                    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                        e.preventDefault();
                        if (!hits.length) return;
                        const step = e.key === 'ArrowDown' ? 1 : -1;
                        let i = active;
                        for (let t = 0; t < hits.length; t++) {
                            i = (i + step + hits.length) % hits.length;
                            if (pickable(hits[i])) {
                                setActive(i);
                                break;
                            }
                        }
                    } else if (e.key === 'Enter') {
                        e.preventDefault();
                        if (active >= 0) choose(active);
                    } else if (e.key === 'Escape') {
                        input.value = '';
                        render();
                    }
                });
                list.addEventListener('mousedown', function(e) {
                    const li = e.target.closest('[role=option]');
                    if (!li) return;
                    e.preventDefault();
                    choose(+li.dataset.k);
                });
            }

            // "New medicine" form, inside the scan message. g = the scanned box
            // (product code, lot, expiry) or null for "+ New medicine" without scanning.
            function newMedForm(g, typed) {
                const opt = function(v, l) {
                    return '<option value="' + esc(v) + '">' + esc(l) + '</option>';
                };
                // 2026-12-08: the five fields on one row; "Read label with camera" (optional,
                // assets/js/label-ocr.js) at the right end of the title line.
                say('ask nm-box', '<div class="nm-title"><span><b>New medicine</b> &mdash; not in the catalog yet. The pharmacist adds it to the catalog when confirming this donation.</span>' +
                    '<button type="button" class="btn don-nm-btn" data-act="ocr" title="Optional: suggests the name, strength and form for you to check">&#128247; Read label with camera</button></div>' +
                    '<div class="nm-form">' +
                    '<label class="nm-wide"><span>Generic name <span class="req">*</span></span><input type="text" data-f="generic" maxlength="120" placeholder="e.g. Amoxicillin"></label>' +
                    '<label><span>Strength <span class="req">*</span></span><input type="text" data-f="strength" maxlength="50" placeholder="e.g. 500mg"></label>' +
                    '<label><span>Form <span class="req">*</span></span><select data-f="form"><option value="">Choose…</option>' + FORMS.map(function(f) {
                        return opt(f, f);
                    }).join('') + '</select></label>' +
                    '<label><span>Unit <span class="req">*</span></span><select data-f="unit"><option value="">Choose…</option>' + UNITS.map(function(u) {
                        return opt(u[0], u[1]);
                    }).join('') + '</select></label>' +
                    '<label><span>pcs per box <small>(optional)</small></span><input type="number" data-f="units_per_box" min="1" max="99999" step="1" placeholder="e.g. 100"></label>' +
                    '</div>' +
                    (g && g.expiry ? '<div class="nm-from nm-locked" title="Read from the box\'s 2D code: can\'t be changed here"><span aria-hidden="true">&#128274;</span> From the box\'s 2D code: Product code <b>' + esc(g.gtin || '—') + '</b> · Lot <b>' + esc(g.lot || '—') + '</b> · Expiry <b>' + esc(ES.fmt(g.expiry)) + '</b></div>' :
                    g ? '<div class="nm-from nm-locked" title="Read from the box\'s barcode: can\'t be changed here"><span aria-hidden="true">&#128274;</span> From the box\'s barcode: Product code <b>' + esc(g.code || g.gtin || '—') + '</b> · the expiry and lot are picked from the label on its row</div>' :
                        '<div class="nm-from">No box scanned: pick the expiry month and year from the label in its row.</div>') +
                    '<div class="nm-ocr-out" hidden></div>' +
                    '<div class="nm-match" hidden></div>' +
                    '<p class="nm-err" hidden></p>' +
                    '<div class="nm-acts"><button type="button" class="btn btn-primary btn-sm" data-act="add">Add row</button><button type="button" class="btn btn-secondary btn-sm" data-act="cancel">' + (g ? 'Back' : 'Cancel') + '</button></div>');
                const f = function(k) {
                    return toast.querySelector('[data-f="' + k + '"]');
                };
                const err = toast.querySelector('.nm-err');
                const ocrOut = toast.querySelector('.nm-ocr-out');
                const matchBox = toast.querySelector('.nm-match');
                const key = g ? ES.gtinKey(g.gtin) : '';
                const clean = function(v) {
                    return String(v || '').trim().replace(/\s+/g, ' ');
                };
                if (typed && !/^\d+$/.test(typed)) f('generic').value = typed;
                f('generic').focus();

                // Switch to a medicine already in the catalog (linking this
                // box's product code to it, as the "pick it" choice does).
                const useCatalog = function(inCat) {
                    if (g) linkAndPlace(inCat, g);
                    else {
                        if (!rowsOf(inCat.id).length) addRow(inCat);
                        say('ok', '&#10003; <b>' + esc(inCat.name) + '</b> from the catalog added. Enter how many were received and pick the expiry month and year from the label.');
                    }
                };

                // A catalog medicine with this generic name + strength (any form;
                // the same form first). Stops the same medicine being added twice.
                const catalogLike = function(d) {
                    if (d.generic.length < 2 || !d.strength) return null;
                    const base = squash(d.generic + d.strength);
                    let hit = null;
                    MEDS.forEach(function(m) {
                        const b = squash(m.name.replace(/\([^)]*\)\s*$/, ''));
                        if (b !== base && !(b.indexOf(base) === 0 && !/[\d.\/]/.test(b.charAt(base.length)))) return;
                        const score = (b === base ? 2 : 0) + (d.form && m.form && m.form.toLowerCase() === d.form.toLowerCase() ? 1 : 0);
                        if (!hit || score > hit.score) hit = {
                            m: m,
                            score: score
                        };
                    });
                    return hit ? hit.m : null;
                };
                const checkMatch = function() {
                    const m = catalogLike({
                        generic: clean(f('generic').value),
                        strength: clean(f('strength').value),
                        form: f('form').value
                    });
                    matchBox.hidden = !m;
                    if (!m) {
                        matchBox.innerHTML = '';
                        return;
                    }
                    const blocked = key && m.gtin && m.gtin !== key;
                    matchBox.innerHTML = '<span>This looks like <b>' + esc(m.name) + '</b>, already in the catalog. ' +
                        (blocked ? 'It has another product code, so this box can\'t be it &mdash; check the box.</span>' :
                            'Use it instead?</span><button type="button" class="btn btn-primary btn-sm nm-use2">Use it instead</button>');
                    const b = matchBox.querySelector('.nm-use2');
                    if (b) b.addEventListener('click', function() {
                        useCatalog(m);
                    });
                };

                // "Read from label · please check" until the field is edited (or Add row).
                const markOcr = function(el, on) {
                    el.classList.toggle('is-ocr', on);
                    const lab = el.closest('label');
                    let tag = lab.querySelector('.nm-ocr-tag');
                    if (on && !tag) {
                        tag = document.createElement('em');
                        tag.className = 'nm-ocr-tag';
                        tag.textContent = 'Read from label · please check';
                        lab.appendChild(tag);
                    } else if (!on && tag) tag.remove();
                };
                ['generic', 'strength', 'form'].forEach(function(k) {
                    ['input', 'change'].forEach(function(ev) {
                        f(k).addEventListener(ev, function(e) {
                            if (e.isTrusted) markOcr(f(k), false);
                            checkMatch();
                        });
                    });
                });
                const applyOcr = function(text) {
                    if (!document.body.contains(f('generic'))) return; // the form was closed meanwhile
                    const s = window.LabelOCR.suggest(text, {
                        names: MEDS.map(function(m) {
                            return m.name;
                        }),
                        forms: FORMS
                    });
                    const got = [];
                    if (s.generic) {
                        f('generic').value = s.generic.slice(0, 120);
                        markOcr(f('generic'), true);
                        got.push('name');
                    }
                    if (s.strength) {
                        f('strength').value = s.strength.slice(0, 50);
                        markOcr(f('strength'), true);
                        got.push('strength');
                    }
                    if (s.form) {
                        f('form').value = s.form;
                        markOcr(f('form'), true);
                        got.push('form');
                    }
                    const raw = String(text || '').trim();
                    ocrOut.innerHTML = (s.generic ?
                            '<p class="nm-ocr-msg ok">&#10003; Read from the label: ' + got.join(', ') + '. Check each one against the box, then press <b>Add row</b>.</p>' :
                            '<p class="nm-ocr-msg bad">Couldn\'t read the name. Type it from the box.' + (got.length ? ' (The ' + got.join(' and ') + ' ' + (got.length > 1 ? 'were' : 'was') + ' filled in: please check.)' : '') + '</p>') +
                        (raw ? '<details class="nm-raw"><summary>What the camera read</summary><pre>' + esc(raw) + '</pre></details>' : '');
                    ocrOut.hidden = false;
                    checkMatch();
                    f(s.generic && !s.strength ? 'strength' : 'generic').focus();
                };
                toast.querySelector('[data-act="ocr"]').addEventListener('click', function() {
                    if (!window.LabelOCR) {
                        ocrOut.innerHTML = '<p class="nm-ocr-msg bad">The label reader did not load. Type the name from the box.</p>';
                        ocrOut.hidden = false;
                        return;
                    }
                    window.LabelOCR.open({
                        onText: applyOcr
                    });
                });
                toast.querySelector('[data-act="cancel"]').addEventListener('click', function() {
                    if (g) askFor(g);
                    else {
                        toast.hidden = true;
                        (nmOpener && document.body.contains(nmOpener) && nmOpener.offsetParent ? nmOpener : document.getElementById('newMedBtn')).focus();
                    }
                });
                const add = function() {
                    const d = {
                        generic: f('generic').value.trim().replace(/\s+/g, ' '),
                        strength: f('strength').value.trim().replace(/\s+/g, ' '),
                        form: f('form').value,
                        unit: f('unit').value,
                        units_per_box: f('units_per_box').value.trim()
                    };
                    const fail = function(msg, el) {
                        err.innerHTML = msg;
                        err.hidden = false;
                        if (el) el.focus();
                    };
                    if (d.generic.length < 2) return fail('Enter the generic name.', f('generic'));
                    if (!d.strength) return fail('Enter the strength (e.g. 500mg).', f('strength'));
                    if (!d.form) return fail('Choose the form.', f('form'));
                    if (!d.unit) return fail('Choose the unit.', f('unit'));
                    if (d.units_per_box !== '' && (!/^\d{1,5}$/.test(d.units_per_box) || +d.units_per_box < 1)) return fail('Pcs per box: a whole number (or leave it blank).', f('units_per_box'));
                    // Already in the catalog under this exact name: pick that one instead.
                    const name = d.generic + ' ' + d.strength + ' (' + d.form + ')';
                    const inCat = byName[squash(name)];
                    if (inCat) {
                        const ok = !key || !inCat.gtin || inCat.gtin === key;
                        fail('<b>' + esc(inCat.name) + '</b> is already in the catalog. ' + (ok ? '<a href="#" class="nm-use">Use it instead</a>' : 'It has another product code, so this box can\'t be it &mdash; check the box.'));
                        const use = err.querySelector('.nm-use');
                        if (use) use.addEventListener('click', function(e) {
                            e.preventDefault();
                            useCatalog(inCat);
                        });
                        return;
                    }
                    const m = newMed(d, key);
                    if (g) {
                        if (key && m.gtin && m.gtin !== key) return fail('This new medicine already has another product code (' + esc(m.gtin) + ') on this page &mdash; check the box.');
                        linkAndPlace(m, g);
                    } else {
                        const tr = addRow(m);
                        say('ok', '&#10003; <b>' + esc(m.name) + '</b> <span class="nm-tag">New medicine</span> added. Enter how many were received and pick the expiry month and year from the label.');
                        setTimeout(function() {
                            tr.querySelector('.ii-received').focus();
                        }, 0);
                    }
                };
                toast.querySelector('[data-act="add"]').addEventListener('click', add);
                toast.querySelector('.nm-form').addEventListener('keydown', function(e) {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        add();
                    }
                });
            }
            // Both "+ New medicine" buttons (header + empty box) open the same form.
            let nmOpener = null;
            document.querySelectorAll('[data-new-med]').forEach(function(b) {
                b.addEventListener('click', function() {
                    nmOpener = b;
                    newMedForm(null);
                    toast.scrollIntoView({
                        block: 'nearest',
                        behavior: 'smooth'
                    });
                });
            });

            function handleCode(code, via, info) {
                const g = ES.parse(code);
                if (g && via === 'camera' && info && info.frame) g.frame = info.frame; // for the label read (place())
                if (!g) {
                    if (!/\bask\b/.test(toast.className)) toast.hidden = true; // the red line under the Scan box says why; an open question / form stays
                    return false;
                }
                // 2026-12-09: an ordinary barcode (EAN-13 / UPC-A / EAN-8, check
                // digit OK) is the product code only - found like a 2D code, the
                // expiry is then picked from the label (place() / askFor()).
                const key = ES.gtinKey(g.gtin);
                if (!g.expiry && !key) {
                    if (!/\bask\b/.test(toast.className)) toast.hidden = true; // the red line under the Scan box says why; an open question / form stays
                    return false;
                }
                if (key && byGtin[key]) {
                    place(byGtin[key], g);
                    return true;
                }
                askFor(g);
                return 'asked';
            }
            // 2026-12-09: the Scan box (Enter, or a scanner-speed burst of digits),
            // with a Read / Couldn't read line, beep and Last scans under it.
            // A JS error while handling a scan shows "Scanner error" there.
            // Short expiry = under EXPIRY_SHORT_MONTHS (the server's rule), for
            // the Expired / Expires in N days / OK badge on each line.
            ES.setRules({
                shortMonths: <?= (int) EXPIRY_SHORT_MONTHS ?>
            });
            const bar = ES.scanBar(scanIn, handleCode, {
                result: toast,
                failHint: 'pick the medicine on the left',
                // Camera reads of a code not linked yet are checked first.
                isKnown: function(key) {
                    return !!byGtin[key];
                }
            });
            document.getElementById('camBtn').addEventListener('click', function() {
                bar.camera();
            });
            // Ready for the USB scanner as soon as the page opens (a scan
            // typed into nothing gave no feedback at all).
            if (!document.activeElement || document.activeElement === document.body) scanIn.focus({
                preventScroll: true
            });

            async function send(mode, btn) {
                const msg = document.getElementById('insMsg');
                btn.disabled = true;
                msg.hidden = true;
                const payload = {
                    mode: mode,
                    inspection_id: inspectionId,
                    donor: document.getElementById('donor').value.trim(),
                    donation_ref: document.getElementById('donationRef').value.trim(),
                    received_date: document.getElementById('receivedDate').value,
                    checklist: Array.from(document.querySelectorAll('.ii-check:checked')).map(function(c) {
                        return c.value;
                    }),
                    items: rows.map(function(tr) {
                        const m = byId[tr.dataset.med];
                        return Object.assign({
                            medicine_id: m.isNew ? 0 : n(m.id),
                            received: tr.querySelector('.ii-received').value,
                            condition: tr.querySelector('.ii-condition').value
                        }, m.isNew ? {
                            new: m.data
                        } : {}, tr.expLine.value());
                    })
                };
                const fd = new FormData();
                fd.append('action', 'save_donation');
                fd.append('csrf_token', csrf);
                fd.append('payload', JSON.stringify(payload));
                try {
                    const res = await fetch('inspection-actions.php', {
                        method: 'POST',
                        body: fd
                    });
                    const data = await res.json();
                    if (!data.success) {
                        if (data.blocked) showBlock(data.blocked);
                        if (data.fields && window.FormValidate && FormValidate.showErrors) FormValidate.showErrors(data.fields);
                        throw new Error(data.blocked ? 'Can\'t send yet — see the list above.' : (data.error || 'Could not save.'));
                    }
                    window.location.href = data.redirect || 'receive-donations.php';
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
        })();
    </script>
</body>

</html>
