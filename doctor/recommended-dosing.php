<?php
// doctor/recommended-dosing.php
// Recommended Dosing (moved here 2026-10-06 - doctors only; it used to be a
// tab of the pharmacist's Medicine Catalog). The usual dose pre-filled in the
// dosage dropdowns when a doctor prescribes a medicine
// (assets/js/dosage-builder.js; data: 048_medicine_dosing.sql). Saving marks
// it reviewed by this doctor. Saves: doctor/recommended-dosing-actions.php.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/surgery.php';
redirect_surgeon_to_surgery_schedule($conn); // surgeons: Surgery Schedule instead (2026-10-16)
require_once '../includes/csrf.php';

$csrfToken = csrf_token();

// Recommended dosing (2026-10-04, 048_medicine_dosing.sql).
$doseRows = $conn->query(
    "SELECT im.medicine_id, im.name, md.dose, md.frequency, md.food, md.days, md.max_per_day, md.note, md.peds_hint, md.reviewed_at,
            IF(md.medicine_id IS NULL, '0', '1') AS has_rec,
            CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) AS reviewer
     FROM inventory_medicines im
     LEFT JOIN medicine_dosing md ON md.medicine_id = im.medicine_id
     LEFT JOIN users u ON u.user_id = md.reviewed_by
     ORDER BY (md.medicine_id IS NULL), (md.reviewed_at IS NOT NULL), im.name ASC"
)->fetch_all(MYSQLI_ASSOC);
$doseCounts = ['has' => 0, 'none' => 0, 'unreviewed' => 0];
foreach ($doseRows as $d) {
    $doseCounts[$d['has_rec'] === '1' ? 'has' : 'none']++;
    if ($d['has_rec'] === '1' && $d['reviewed_at'] === null) {
        $doseCounts['unreviewed']++;
    }
}

$current_page = 'recommended-dosing';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Recommended Dosing - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/medicine-catalog.css">
    <style>
        /* Prescription classification (2026-10-01) */
        .rx-class-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            padding: 14px 20px;
        }

        .rx-class-bar input[type=search] {
            flex: 1 1 240px;
            max-width: 360px;
            height: 38px;
            padding: 0 12px;
            border: 1px solid var(--border);
            border-radius: 10px;
            font: inherit;
        }

        .rx-class-filter {
            display: inline-flex;
            flex-wrap: wrap;
            /* 2026-10-18: wraps on small phones instead of cutting off */
            max-width: 100%;
            border: 1px solid var(--border);
            border-radius: 10px;
            overflow: hidden;
        }

        .rx-class-filter button {
            padding: 8px 12px;
            border: 0;
            background: #fff;
            font: inherit;
            font-size: 13px;
            font-weight: 600;
            color: var(--text-secondary);
            cursor: pointer;
        }

        .rx-class-filter button+button {
            border-left: 1px solid var(--border);
        }

        .rx-class-filter button.active {
            background: var(--teal);
            color: #fff;
        }

        .rx-class-wrap {
            max-height: 520px;
            overflow: auto;
            padding: 0 20px 16px;
        }

        .rx-toggle {
            display: inline-flex;
            border: 1px solid var(--border);
            border-radius: 999px;
            overflow: hidden;
        }

        .rx-toggle button {
            padding: 5px 12px;
            border: 0;
            background: #fff;
            font: inherit;
            font-size: 12.5px;
            font-weight: 700;
            color: var(--text-muted);
            cursor: pointer;
        }

        .rx-toggle button.on[data-set='1'] {
            background: #FDECEC;
            color: #A32A21;
        }

        .rx-toggle button.on[data-set='0'] {
            background: #E8F7F1;
            color: #14532d;
        }

        #rxClassTable td.rx-note {
            font-size: 12px;
            color: var(--text-muted);
        }

        #rxClassTable tr[data-confirm='1'] td.rx-note {
            color: #92400E;
            font-weight: 600;
        }

        /* Recommended dosing (2026-10-04) */
        .dose-pending {
            color: #92400E;
            font-weight: 600;
            font-size: 12px;
        }

        #doseTable td.dose-summary {
            font-size: 12.5px;
            max-width: 520px;
        }

        #doseTable td.dose-reviewed {
            font-size: 12px;
            color: var(--text-muted);
            white-space: nowrap;
        }

        .dose-form {
            padding: 18px 20px 20px;
            display: grid;
            gap: 12px;
        }

        .dose-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 10px 12px;
        }

        .dose-form label {
            display: grid;
            gap: 5px;
            font-size: 12.5px;
            font-weight: 600;
            color: var(--text-secondary);
        }

        .dose-form input,
        .dose-form select {
            width: 100%;
            min-width: 0;
            box-sizing: border-box;
            height: 38px;
            padding: 0 10px;
            border: 1px solid var(--border);
            border-radius: 8px;
            font: inherit;
            font-size: 13.5px;
        }

        .dose-help {
            margin: 0;
            font-size: 12px;
            color: var(--text-muted);
        }

        .dose-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
        }

        #doseModal.active {
            display: flex;
        }
    </style>
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Recommended Dosing</h1>
                    <p class="page-subtitle">The usual dose pre-filled when you prescribe a medicine. Changes apply to every doctor.</p>
                </div>
            </header>

            <!-- Recommended dosing (2026-10-04, 048_medicine_dosing.sql): what the
                 doctor's dosage dropdowns pre-fill. Reviewed / edited here. -->
            <section class="card" id="doseCard">
                <div class="card-header">
                    <div>
                        <h2>Recommended Dosing</h2>
                        <span class="card-subtitle">The usual adult dose pre-filled when a doctor prescribes the medicine (the doctor can change it). Please review each one; saving marks it reviewed by you.</span>
                    </div>
                </div>
                <div class="rx-class-bar">
                    <input type="search" id="doseSearch" placeholder="Search medicine..." aria-label="Search medicine">
                    <div class="rx-class-filter" role="group" aria-label="Show">
                        <button type="button" class="active" data-show="all">All</button>
                        <button type="button" data-show="unreviewed">Not reviewed (<span id="doseUnreviewedCount"><?php echo $doseCounts['unreviewed']; ?></span>)</button>
                        <button type="button" data-show="has">Has recommendation (<?php echo $doseCounts['has']; ?>)</button>
                        <button type="button" data-show="none">None (<?php echo $doseCounts['none']; ?>)</button>
                    </div>
                </div>
                <div class="rx-class-wrap">
                    <table class="data-table" id="doseTable">
                        <thead>
                            <tr>
                                <th>Medicine</th>
                                <th>Recommendation</th>
                                <th>Reviewed</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($doseRows as $d):
                                $has = $d['has_rec'] === '1';
                            ?>
                                <tr data-id="<?php echo (int) $d['medicine_id']; ?>" data-has="<?php echo $has ? '1' : '0'; ?>" data-reviewed="<?php echo $d['reviewed_at'] ? '1' : '0'; ?>"
                                    data-rec="<?php echo htmlspecialchars(json_encode([
                                                    'dose' => $d['dose'] !== null ? (float) $d['dose'] : null,
                                                    'freq' => $d['frequency'],
                                                    'food' => (string) $d['food'],
                                                    'days' => $d['days'] !== null ? (int) $d['days'] : null,
                                                    'max' => $d['max_per_day'] !== null ? (float) $d['max_per_day'] : null,
                                                    'note' => (string) $d['note'],
                                                    'peds' => (string) $d['peds_hint'],
                                                ])); ?>">
                                    <td><?php echo htmlspecialchars($d['name']); ?></td>
                                    <td class="dose-summary"><?php echo $has ? htmlspecialchars($d['note'] !== '' ? $d['note'] : $d['peds_hint']) : '<span style="color:var(--text-muted)">None - the doctor sets the dose</span>'; ?></td>
                                    <td class="dose-reviewed"><?php echo $d['reviewed_at'] ? htmlspecialchars(trim(($d['reviewer'] ?? '') . ', ' . date('M j, Y', strtotime($d['reviewed_at'])), ', ')) : ($has ? '<span class="dose-pending">Not yet</span>' : ''); ?></td>
                                    <td><button type="button" class="btn btn-secondary dose-edit" style="padding:5px 12px;font-size:12.5px;">Edit</button></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Edit one recommendation -->
            <div class="mc-modal-backdrop" id="doseModal" aria-hidden="true">
                <div class="mc-modal" role="dialog" aria-modal="true" aria-labelledby="doseModalTitle" style="max-width:640px;">
                    <div class="mc-modal-header">
                        <h3 id="doseModalTitle">Recommended dose</h3>
                        <button class="mc-modal-close" type="button" id="doseModalClose" aria-label="Close">&times;</button>
                    </div>
                    <form id="doseForm" class="dose-form">
                        <input type="hidden" name="medicine_id">
                        <div class="dose-grid">
                            <label>Dose (units)<input type="number" name="dose" min="0.25" max="1000" step="0.25" placeholder="e.g. 1"></label>
                            <label>How often<select name="frequency">
                                    <option value="">— no pre-fill —</option>
                                    <option value="1x">Once a day</option>
                                    <option value="2x">Twice a day</option>
                                    <option value="3x">3 times a day</option>
                                    <option value="4x">4 times a day</option>
                                    <option value="hs">At bedtime only</option>
                                    <option value="q4">Every 4 hours</option>
                                    <option value="q6">Every 6 hours</option>
                                    <option value="q8">Every 8 hours</option>
                                    <option value="q12">Every 12 hours</option>
                                    <option value="prn">As needed</option>
                                    <option value="once">Single dose (once only)</option>
                                </select></label>
                            <label>With food<select name="food">
                                    <option value="">—</option>
                                    <option value="before meals">Before meals</option>
                                    <option value="after meals">After meals</option>
                                    <option value="with meals">With meals</option>
                                    <option value="on an empty stomach">Empty stomach</option>
                                </select></label>
                            <label>Usual days<input type="number" name="days" min="1" max="365" placeholder="blank = maintenance"></label>
                            <label>Max units a day<input type="number" name="max_per_day" min="0.25" max="1000" step="0.25" placeholder="blank = no check"></label>
                        </div>
                        <label class="dose-wide">Recommendation shown to the doctor<input type="text" name="note" maxlength="255" placeholder="e.g. Usual adult dose: 1 tablet every 8 hours for 7 days."></label>
                        <label class="dose-wide">Children (weight / age)<input type="text" name="peds_hint" maxlength="255" placeholder="e.g. Children: 10-15 mg/kg every 4-6 hours."></label>
                        <p class="dose-help">Leave "How often" empty to show only the text (no pre-fill). Clear everything to remove the recommendation.</p>
                        <p class="form-error" id="doseError" hidden></p>
                        <div class="dose-actions">
                            <button type="button" class="btn btn-secondary" id="doseCancel">Cancel</button>
                            <button type="submit" class="btn btn-primary">Save &amp; mark reviewed</button>
                        </div>
                    </form>
                </div>
            </div>
        </main>
    </div>

    <script>
        (function() {
            'use strict';
            const csrfToken = <?php echo json_encode($csrfToken); ?>;
            // ---- Recommended dosing (2026-10-04) ----
            (function() {
                const table = document.getElementById('doseTable');
                if (!table) return;
                const search = document.getElementById('doseSearch');
                const buttons = document.querySelectorAll('#doseCard .rx-class-filter button');
                const modal = document.getElementById('doseModal');
                const form = document.getElementById('doseForm');
                const err = document.getElementById('doseError');
                let show = 'all',
                    editingRow = null;

                function apply() {
                    const q = search.value.trim().toLowerCase();
                    table.querySelectorAll('tbody tr').forEach(function(tr) {
                        const ok = show === 'all' || (show === 'unreviewed' && tr.dataset.has === '1' && tr.dataset.reviewed === '0') ||
                            (show === 'has' && tr.dataset.has === '1') || (show === 'none' && tr.dataset.has === '0');
                        tr.hidden = !(ok && tr.textContent.toLowerCase().includes(q));
                    });
                }
                search.addEventListener('input', apply);
                buttons.forEach(function(b) {
                    b.addEventListener('click', function() {
                        show = b.dataset.show;
                        buttons.forEach(x => x.classList.toggle('active', x === b));
                        apply();
                    });
                });

                function close() {
                    modal.classList.remove('active');
                    document.body.classList.remove('modal-open');
                    editingRow = null;
                }
                document.getElementById('doseModalClose').addEventListener('click', close);
                document.getElementById('doseCancel').addEventListener('click', close);
                modal.addEventListener('click', function(e) {
                    if (e.target === modal) close();
                });
                table.addEventListener('click', function(e) {
                    const btn = e.target.closest('.dose-edit');
                    if (!btn) return;
                    editingRow = btn.closest('tr');
                    const rec = JSON.parse(editingRow.dataset.rec || '{}');
                    form.medicine_id.value = editingRow.dataset.id;
                    form.dose.value = rec.dose ?? '';
                    form.frequency.value = rec.freq || '';
                    form.food.value = rec.food || '';
                    form.days.value = rec.days ?? '';
                    form.max_per_day.value = rec.max ?? '';
                    form.note.value = rec.note || '';
                    form.peds_hint.value = rec.peds || '';
                    document.getElementById('doseModalTitle').textContent = editingRow.cells[0].textContent.trim();
                    err.hidden = true;
                    modal.classList.add('active');
                    document.body.classList.add('modal-open');
                });
                form.addEventListener('submit', async function(e) {
                    e.preventDefault();
                    const body = new FormData(form);
                    body.append('action', 'set_dosing');
                    body.append('csrf_token', <?php echo json_encode($csrfToken); ?>);
                    try {
                        const res = await fetch('recommended-dosing-actions.php', {
                            method: 'POST',
                            body: body
                        });
                        const data = await res.json();
                        if (!data.success) throw new Error(data.error || 'Could not save.');
                        const tr = editingRow;
                        tr.dataset.rec = JSON.stringify(data.rec || {});
                        tr.dataset.has = data.removed ? '0' : '1';
                        tr.dataset.reviewed = data.removed ? '0' : '1';
                        tr.querySelector('.dose-summary').textContent = data.removed ? 'None - the doctor sets the dose' : (data.rec.note || data.rec.peds || '');
                        tr.querySelector('.dose-reviewed').textContent = data.removed ? '' : data.reviewed;
                        document.getElementById('doseUnreviewedCount').textContent = table.querySelectorAll('tbody tr[data-has="1"][data-reviewed="0"]').length;
                        close();
                    } catch (e2) {
                        err.textContent = e2.message;
                        err.hidden = false;
                    }
                });
            })();

        })();
    </script>
</body>

</html>