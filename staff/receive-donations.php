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

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('storage_inspector');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/inspections.php';
require_once '../includes/pack_units.php';
require_once '../includes/expiry_scan.php';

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

// Catalog for the checklist, with packaging and what is in stock now.
$medicines = [];
$res = $conn->query("SELECT medicine_id, name, unit, current_stock, units_per_box, box_label, barcode, shelf_life_months FROM inventory_medicines ORDER BY name ASC");
while ($res && ($m = $res->fetch_assoc())) {
    $pk = pack_of($m);
    $medicines[] = [
        'id' => (int) $m['medicine_id'],
        'name' => $m['name'],
        'unit' => $pk['unit'],
        'stock' => (int) $m['current_stock'],
        'box' => $pk['box'],
        'box_label' => $pk['box_label'],
        'pack' => $pk['box'] ? pack_description($pk) : '',
        'gtin' => (string) expiry_clean_gtin($m['barcode']),
        'shelf' => $m['shelf_life_months'] !== null ? (int) $m['shelf_life_months'] : null,
    ];
}
$prefill = [];
foreach ($existing['items'] ?? [] as $it) {
    $prefill[] = [
        'medicine_id' => (int) $it['medicine_id'],
        'received' => (int) $it['qty_delivered'],
        'condition' => $it['item_condition'],
        'initial' => ['expiry' => $it['expiry_date'], 'source' => $it['expiry_source'], 'lot' => $it['mfr_lot_no'], 'gtin' => $it['gtin']]
    ];
}
$knownLots = expiry_known_lots($conn);
$checked = array_filter(explode(',', $existing['checklist'] ?? ''));
$addsKeys = array_keys(array_filter(INSPECTION_CONDITIONS, fn($c) => $c[1]));

$current_page = 'receive-donations';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receive Donations - Storage Inspector - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inspector.css">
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
                                    <td><strong><?php echo htmlspecialchars($o['iar_no']); ?></strong></td>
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
                            <h2>Select medicines</h2><span class="card-subtitle">Tick everything in this donation.</span>
                        </div>
                    </div>
                    <div class="don-pick-head"><span>Medicine catalog</span><span class="don-count" id="selCount">0 selected</span></div>
                    <input type="search" class="don-search" id="medSearch" placeholder="Search medicine name...">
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
                            <b>Scan a box</b><small>Scan the square 2D code on each box with the USB scanner: its medicine row is added (or filled) with the lot no. and expiry. No 2D code? Tick the medicine on the left and pick the month and year printed on the box.</small>
                            <div class="exp-scan-row"><input type="text" id="scanIn" autocomplete="off" spellcheck="false" placeholder="Scan here…" aria-label="Scan a box"><button type="button" class="btn btn-secondary" id="camBtn">Use camera</button></div>
                        </div>
                    </div>
                    <div id="scanMsg" class="exp-toast" hidden></div>

                    <div class="don-pick-head"><span>Batch details</span><span class="don-count" id="rowCount">0 medicines</span></div>
                    <div class="don-empty" id="donEmpty">Scan a box, or tick medicines in the list on the left to add their rows here.</div>
                    <div class="insp-items-wrap" id="donWrap" hidden>
                        <table class="insp-table insp-items don-items">
                            <thead>
                                <tr>
                                    <th>Medicine</th>
                                    <th>Received <span class="req">*</span></th>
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

    <script src="../assets/js/pack-qty.js"></script>
    <script src="../assets/js/html5-qrcode.min.js"></script>
    <script src="../assets/js/expiry-scan.js?v=<?= @filemtime(__DIR__ . '/../assets/js/expiry-scan.js') ?>"></script>
    <script>
        (function() {
            'use strict';
            const csrf = <?php echo json_encode(csrf_token()); ?>;
            const inspectionId = <?php echo (int) ($existing['inspection_id'] ?? 0); ?>;
            const MEDS = <?php echo json_encode($medicines); ?>;
            const ADDS = <?php echo json_encode($addsKeys); ?>;
            const LABELS = <?php echo json_encode(array_map(fn($c) => $c[0], INSPECTION_CONDITIONS)); ?>;
            const LOTS = <?php echo json_encode((object) $knownLots); ?>;
            const ES = window.ExpiryScan;
            const byId = {},
                byGtin = {};
            MEDS.forEach(function(m) {
                byId[m.id] = m;
                if (m.gtin) byGtin[m.gtin] = m;
            });
            const body = document.getElementById('donRows');
            const rows = []; // <tr>s, in order; one medicine may have several (one per lot)
            let ready = false;
            const n = function(v) {
                return Math.max(0, parseInt(v, 10) || 0);
            };
            const esc = ES.esc;
            const unitWord = function(k, unit) {
                return (String(unit).toUpperCase() === 'PCS' || k === 1) ? unit : unit + 's';
            };
            const checkFor = function(id) {
                return document.querySelector('.don-check[value="' + id + '"]');
            };
            const rowsOf = function(id) {
                return rows.filter(function(tr) {
                    return +tr.dataset.med === +id;
                });
            };

            function tick(id, on) {
                const c = checkFor(id);
                if (c) {
                    c.checked = on;
                    c.closest('.don-med').classList.toggle('on', on);
                }
            }

            function addRow(med, d) {
                d = d || {};
                const tr = document.createElement('tr');
                tr.className = 'insp-item';
                tr.dataset.med = med.id;
                tr.innerHTML =
                    '<td class="don-med-cell"><strong>' + esc(med.name) + '</strong><small>' + med.stock.toLocaleString() + ' ' + esc(unitWord(med.stock, med.unit)) + ' in stock now</small></td>' +
                    '<td class="ii-received-cell"><input type="number" class="ii-received" min="0" step="1" placeholder="count" value="' + (d.received ? d.received : '') + '" aria-label="Received">' +
                    '<span class="don-unit">' + esc(unitWord(2, med.unit)) + '</span><div class="ii-pack"></div></td>' +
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

                // Received as boxes + loose pieces = total, on one line.
                const received = tr.querySelector('.ii-received');
                if (med.box && window.GabayPack) {
                    const holder = tr.querySelector('.ii-pack');
                    window.GabayPack.breakdown(holder, received, {
                        box: med.box,
                        boxLabel: med.box_label,
                        unit: med.unit
                    }, {
                        into: holder,
                        totalOnly: true
                    });
                    received.classList.add('pq-hidden-pieces');
                    tr.querySelector('.don-unit').remove();
                    tr.querySelector('.ii-received-cell').classList.add('has-pack');
                } else {
                    tr.querySelector('.ii-pack').remove();
                }
                // Lot no. / Expiry / Source (2026-10-14): scanned or picked, never
                // typed. A new expiry picks the condition (same as Inspect Deliveries).
                tr.expLine = new ES.Line(tr, {
                    lotCell: tr.querySelector('.ii-lot-cell'),
                    expCell: tr.querySelector('.ii-exp-box'),
                    srcCell: tr.querySelector('.ii-src-box'),
                    shelf: med.shelf,
                    knownLots: LOTS[med.id] || null,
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
                if (!rowsOf(tr.dataset.med).length) tick(tr.dataset.med, false);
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
                    const med = byId[parseInt(c.value, 10)];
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
                if (byId[d.medicine_id]) addRow(byId[d.medicine_id], d);
            });
            ready = true;
            refresh();

            // ---- Scanning (2026-10-14) ----
            const scanIn = document.getElementById('scanIn');
            const toast = document.getElementById('scanMsg');

            function say(kind, html) {
                toast.className = 'exp-toast ' + kind;
                toast.innerHTML = html;
                toast.hidden = false;
            }
            // A box of a known medicine: fill its row with no expiry yet, or the
            // row of the same lot; another lot gets a row of its own.
            function place(med, g) {
                const mine = rowsOf(med.id);
                const lotOf = function(tr) {
                    return (tr.expLine.lot() || '').toUpperCase();
                };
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
                say('ok', '&#10003; <b>' + esc(med.name) + '</b>: lot ' + esc(g.lot || '—') + ', expiry ' + esc(ES.fmt(g.expiry)) + ' filled in from the box. Enter how many were received.' + extra);
                const rec = tr.querySelector('.ii-received');
                if (!rec.value) setTimeout(function() {
                    (tr.querySelector('.ii-pack input') || rec).focus();
                }, 0);
            }

            function handleCode(code) {
                const g = ES.parse(code);
                if (!g) {
                    say('err', 'Couldn\'t read that code. Scan the square 2D code on the box, or pick the month / year.');
                    return false;
                }
                if (!g.expiry) {
                    say('err', 'That is an ordinary barcode (product code only) &mdash; it has no expiry in it. Scan the square <b>2D</b> code, or pick the month / year from the label.');
                    return false;
                }
                const key = ES.gtinKey(g.gtin);
                if (key && byGtin[key]) {
                    place(byGtin[key], g);
                    return true;
                }
                // Product code not known yet: which medicine is it? (once - saved on Save)
                const seen = {};
                const choices = rows.map(function(tr) {
                    return byId[tr.dataset.med];
                }).filter(function(m) {
                    if (m.gtin || seen[m.id]) return false;
                    seen[m.id] = 1;
                    return true;
                });
                say('ask', 'Product code <b>' + esc(g.gtin || '?') + '</b> (lot ' + esc(g.lot || '—') + ', expiry ' + esc(ES.fmt(g.expiry)) + ') isn\'t linked to a medicine in the catalog yet. ' +
                    (choices.length ? 'Which one is this box?<div class="exp-link-row">' + choices.map(function(m) {
                        return '<button type="button" data-med="' + m.id + '">' + esc(m.name) + '</button>';
                    }).join('') + '</div>' : '') +
                    '<div style="margin-top:6px;font-size:12px">' + (choices.length ? 'Not listed? ' : '') + 'Tick the medicine on the left first, then scan the box again. The code is saved to that medicine, so the next box is found by itself. Not in the catalog at all? Ask the pharmacist to add it.</div>');
                toast.querySelectorAll('[data-med]').forEach(function(b) {
                    b.addEventListener('click', function() {
                        const m = byId[+b.dataset.med];
                        if (key && !m.gtin) {
                            m.gtin = key;
                            byGtin[key] = m;
                        }
                        place(m, g);
                    });
                });
                return false;
            }
            ES.scanBar(scanIn, function(code) {
                if (!handleCode(code)) scanIn.focus();
            });
            document.getElementById('camBtn').addEventListener('click', function() {
                ES.camera(function(code) {
                    if (!handleCode(code)) scanIn.focus();
                });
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
                        return Object.assign({
                            medicine_id: n(tr.dataset.med),
                            received: tr.querySelector('.ii-received').value,
                            condition: tr.querySelector('.ii-condition').value
                        }, tr.expLine.value());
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