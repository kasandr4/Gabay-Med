<?php
// staff/packaging.php
// Packaging (boxes / pieces per medicine) - moved from the
// pharmacist's Medicine Catalog to the Storage Inspector (2026-10-10): the
// inspector has the boxes in hand when deliveries and donations arrive, so
// they set how many pieces are in a box. Strips were removed 2026-12-03. Same table and
// rules as before (051_packaging_boxes_strips.sql); saved through
// staff/packaging-actions.php. Stock itself is still saved in pieces.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('storage_inspector');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/pack_units.php';

$packMedicines = $conn->query(
    "SELECT medicine_id, name, unit, units_per_box, box_label FROM inventory_medicines ORDER BY name ASC"
)->fetch_all(MYSQLI_ASSOC);
$packNone = count(array_filter($packMedicines, fn($m) => !pack_of($m)['box']));

$current_page = 'packaging';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Packaging - Storage Inspector - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <link rel="stylesheet" href="../assets/css/medicine-catalog.css">
    <link rel="stylesheet" href="../assets/css/inspector.css">
    <style>
        .rx-class-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            padding: 14px 20px;
        }

        .rx-class-bar input[type=search],
        .rx-class-bar input[data-search-box] {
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
            border: 1px solid var(--border);
            border-radius: 10px;
            overflow: hidden;
        }

        .rx-class-filter button {
            padding: 8px 12px;
            border: 0;
            background: var(--gm-white);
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
            color: var(--gm-white);
        }

        @media (max-width: 560px) {
            .rx-class-bar { padding: 12px 14px; }
            .rx-class-filter { display: flex; width: 100%; }
            .rx-class-filter button { flex: 1 1 0; padding: 8px 6px; line-height: 1.25; }
        }

        .rx-class-wrap {
            max-height: 640px;
            overflow: auto;
            padding: 0 20px 16px;
        }

        #packTable input {
            width: 72px;
            height: 34px;
            padding: 0 8px;
            border: 1px solid var(--border);
            border-radius: 8px;
            font: inherit;
        }

        #packTable select {
            height: 34px;
            padding: 0 6px;
            border: 1px solid var(--border);
            border-radius: 8px;
            font: inherit;
            background: var(--gm-white);
        }

        #packTable td.pk-means {
            font-size: 14px; /* was 12.5px - body text min 14px (WCAG, 2026-12-06) */
            color: var(--text-secondary);
            min-width: 170px;
        }

        #packTable tr[hidden] {
            display: none;
        }

        .pk-per-box span {
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        .pk-per-box span[hidden] {
            display: none;
        }

        .pk-per-box small {
            font-size:12px;
            color: var(--text-muted);
            white-space: nowrap;
            font-weight: 500;
        }
    </style>
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Packaging</h1>
                    <p class="page-subtitle">Set how each medicine is packed, from the box in hand, so deliveries and donations can be counted in boxes + pieces.</p>
                </div>
            </header>

            <section class="card" id="packCard">
                <div class="card-header">
                    <div>
                        <h2>Packaging</h2>
                        <span class="card-subtitle">How many pieces are in a box. Stock is still saved in pieces. Leave the box size empty for medicines not bought in boxes.</span>
                    </div>
                </div>
                <div class="rx-class-bar">
                    <input type="text" data-search-box id="packSearch" placeholder="Search medicine..." aria-label="Search medicine">
                    <div class="rx-class-filter" role="group" aria-label="Show">
                        <button type="button" class="active" data-show="all">All (<?php echo count($packMedicines); ?>)</button>
                        <button type="button" data-show="none">No box size yet (<span id="packNoneCount"><?php echo $packNone; ?></span>)</button>
                        <button type="button" data-show="set">Has packaging (<span id="packSetCount"><?php echo count($packMedicines) - $packNone; ?></span>)</button>
                    </div>
                </div>
                <div class="rx-class-wrap">
                    <table class="data-table" id="packTable">
                        <thead>
                            <tr>
                                <th>Medicine</th>
                                <th>Unit</th>
                                <th>Per box</th>
                                <th>Box name</th>
                                <th>Means</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($packMedicines as $m):
                                $pk = pack_of($m);
                            ?>
                                <tr data-id="<?php echo (int) $m['medicine_id']; ?>" data-set="<?php echo $pk['box'] ? '1' : '0'; ?>" data-unit="<?php echo htmlspecialchars($pk['unit']); ?>">
                                    <td><?php echo htmlspecialchars($m['name']); ?></td>
                                    <td><?php echo htmlspecialchars($pk['unit']); ?></td>
                                    <td class="pk-per-box">
                                        <span class="pk-pcs-wrap"><input type="number" class="pk-box" min="0" step="1" value="<?php echo $pk['box'] ?: ''; ?>" placeholder="—" aria-label="Pieces per box"><small class="pk-unit-word"><?php echo htmlspecialchars(pack_unit_word(2, $pk['unit'])); ?></small></span>
                                    </td>
                                    <td><select class="pk-box-label" aria-label="Box name"><?php foreach (['Box', 'Case', 'Pack', 'Carton'] as $o): ?><option<?php echo $pk['box_label'] === $o ? ' selected' : ''; ?>><?php echo $o; ?></option><?php endforeach; ?></select></td>
                                    <td class="pk-means"><?php echo htmlspecialchars(pack_description($pk) ?: 'Pieces only'); ?></td>
                                    <td><button type="button" class="btn btn-secondary btn-sm pk-save" disabled>Save</button></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>

    <script>
        (function() {
            'use strict';
            // ---- Packaging (2026-10-06) ----
            (function() {
                const table = document.getElementById('packTable');
                if (!table) return;
                const search = document.getElementById('packSearch');
                const filterButtons = document.querySelectorAll('#packCard .rx-class-filter button');
                let show = 'all';

                function apply() {
                    const q = search.value.trim().toLowerCase();
                    table.querySelectorAll('tbody tr').forEach(function(tr) {
                        const ok = show === 'all' || (show === 'none' && tr.dataset.set === '0') || (show === 'set' && tr.dataset.set === '1');
                        tr.hidden = !(ok && tr.cells[0].textContent.toLowerCase().includes(q));
                    });
                }
                // Box size is pcs per box; empty = pieces only.
                function means(tr) {
                    const box = parseInt(tr.querySelector('.pk-box').value, 10) || 0;
                    const bl = tr.querySelector('.pk-box-label').value,
                        u = tr.dataset.unit;
                    if (box === 1) return {
                        ok: false,
                        text: 'A box of 1 is just a piece - leave it empty'
                    };
                    if (!box) return {
                        ok: true,
                        text: 'Pieces only'
                    };
                    return {
                        ok: true,
                        text: '1 ' + bl.toLowerCase() + ' = ' + box.toLocaleString() + ' ' + u
                    };
                }
                table.addEventListener('input', function(e) {
                    const tr = e.target.closest('tr');
                    if (!tr) return;
                    const m = means(tr);
                    const cell = tr.querySelector('.pk-means');
                    cell.textContent = m.text;
                    cell.style.color = m.ok ? '' : 'var(--gm-red-700)';
                    tr.querySelector('.pk-save').disabled = !m.ok;
                });
                table.addEventListener('change', function(e) {
                    if (e.target.matches('select')) table.dispatchEvent(new Event('input')) || e.target.dispatchEvent(new Event('input', {
                        bubbles: true
                    }));
                });
                table.addEventListener('click', async function(e) {
                    const btn = e.target.closest('.pk-save');
                    if (!btn) return;
                    const tr = btn.closest('tr');
                    const body = new FormData();
                    body.append('action', 'set_packaging');
                    body.append('csrf_token', <?php echo json_encode(csrf_token()); ?>);
                    body.append('medicine_id', tr.dataset.id);
                    body.append('units_per_box', tr.querySelector('.pk-box').value);
                    body.append('box_label', tr.querySelector('.pk-box-label').value);
                    btn.disabled = true;
                    try {
                        const res = await fetch('packaging-actions.php', {
                            method: 'POST',
                            body: body
                        });
                        const data = await res.json();
                        if (!data.success) throw new Error(data.error || 'Could not save.');
                        tr.dataset.set = data.has_box ? '1' : '0';
                        tr.querySelector('.pk-means').textContent = data.means;
                        btn.textContent = 'Saved';
                        setTimeout(function() {
                            btn.textContent = 'Save';
                        }, 1500);
                        const rows = Array.from(table.querySelectorAll('tbody tr'));
                        document.getElementById('packNoneCount').textContent = rows.filter(r => r.dataset.set === '0').length;
                        document.getElementById('packSetCount').textContent = rows.filter(r => r.dataset.set === '1').length;
                    } catch (err) {
                        alert(err.message);
                        btn.disabled = false;
                    }
                });
                search.addEventListener('input', apply);
                filterButtons.forEach(function(b) {
                    b.addEventListener('click', function() {
                        show = b.dataset.show;
                        filterButtons.forEach(x => x.classList.toggle('active', x === b));
                        apply();
                    });
                });
            })();

        })();
    </script>
</body>

</html>