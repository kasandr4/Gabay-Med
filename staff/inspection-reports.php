<?php
// staff/inspection-reports.php
// Storage Inspector (2026-10-07): summaries of inspected PO deliveries and
// donations. Clickable panels on top, search + filters under them, then
// the summary and problems. Generate Report / Export PDF open
// inspection-report-print.php with exactly these filters (admin pattern).
require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('storage_inspector');
require_once '../config/db.php';
require_once '../includes/inspection_reports.php';
require_once '../includes/unit_label.php'; // 'PCS' shown as 'pcs' (2026-12-06)
require_once '../includes/stat_icons.php';

$f = insp_filters();
$rows = insp_find($conn, $f, 'report');
$problems = insp_problems($conn, $rows, $f);
// Panel numbers ignore the result / panel filter, so clicking one panel
// keeps the others' numbers.
$base = insp_find($conn, $f, 'report', ['result', 'quick']);
$panelProblems = insp_problems($conn, $base, $f);
$panel = [
    'all' => count($base),
    'complete' => count(array_filter($base, fn($r) => $r['result'] === 'complete')),
    'partial' => count(array_filter($base, fn($r) => $r['result'] === 'partial')),
    'qty' => array_sum(array_column($panelProblems, 'qty')),
];
$active = $f['quick'] !== '' ? $f['quick'] : ($f['result'] !== '' ? $f['result'] : 'all');
$parties = insp_parties($conn);
$current_page = 'inspection-reports';
$panelLink = fn(string $q) => 'inspection-reports.php?' . insp_query(array_merge($f, ['result' => '', 'quick' => ($q === 'all' || $q === $active) ? '' : $q]));
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Inspection Reports - Storage Inspector - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inspector.css">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Inspection Reports</h1>
                    <p class="page-subtitle">Summaries of the PO deliveries and donations you inspected. Generate Report / Export PDF use exactly what's filtered below.</p>
                </div>
            </header>
            <section class="stats-grid stats-4i">
                <?php echo stat_panel($panelLink('all'), 'teal', 'clipboard', $panel['all'], 'Inspections', $active === 'all'); ?>
                <?php echo stat_panel($panelLink('complete'), 'green', 'check', $panel['complete'], 'Complete', $active === 'complete'); ?>
                <?php echo stat_panel($panelLink('partial'), 'amber', 'split', $panel['partial'], 'Partial / with rejects', $active === 'partial'); ?>
                <span class="num"><?php echo stat_panel($panelLink('problems') . '#problemsCard', 'red', 'alert', number_format($panel['qty']), 'Not accepted, short or excess', $active === 'problems'); ?></span>
            </section>
            <section class="card">
                <form id="inspFilters" method="GET" class="insp-filters">
                    <input type="hidden" name="quick" value="<?php echo htmlspecialchars($f['quick']); ?>">
                    <label>Search<input type="text" data-search-box name="q" value="<?php echo htmlspecialchars($f['q']); ?>" placeholder="IAR, PO, supplier, medicine, lot or problem..."></label>
                    <label>From<input type="date" name="from" value="<?php echo htmlspecialchars($f['from']); ?>"></label>
                    <label>To<input type="date" name="to" value="<?php echo htmlspecialchars($f['to']); ?>"></label>
                    <label>Type<select name="type">
                            <option value="">POs &amp; donations</option>
                            <option value="po" <?php echo $f['type'] === 'po' ? ' selected' : ''; ?>>PO deliveries</option>
                            <option value="donation" <?php echo $f['type'] === 'donation' ? ' selected' : ''; ?>>Donations</option>
                        </select></label>
                    <label>Supplier / donor<select name="supplier">
                            <option value="">All</option><?php foreach ($parties as $p): ?><option<?php echo $f['supplier'] === $p ? ' selected' : ''; ?>><?php echo htmlspecialchars($p); ?></option><?php endforeach; ?>
                        </select></label>
                    <label>Result<select name="result">
                            <option value="">All results</option>
                            <option value="complete" <?php echo $f['result'] === 'complete' ? ' selected' : ''; ?>>Complete</option>
                            <option value="partial" <?php echo $f['result'] === 'partial' ? ' selected' : ''; ?>>Partial / with rejects</option>
                        </select></label>
                    <label>Problem<select name="problem">
                            <option value="">Any</option><?php foreach (INSPECTION_PROBLEMS as $k => $l): ?><option value="<?php echo $k; ?>" <?php echo $f['problem'] === $k ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?>
                        </select></label>
                </form>
                <div class="insp-filterbar">
                    <span><?php echo count($rows); ?> inspection<?php echo count($rows) === 1 ? '' : 's'; ?> · <?php echo count($problems); ?> problem<?php echo count($problems) === 1 ? '' : 's'; ?></span>
                    <span>
                        <a class="btn btn-secondary btn-sm" href="inspection-reports.php">Clear</a>
                        <a class="btn btn-secondary btn-sm" target="_blank" rel="noopener" href="inspection-report-print.php?<?php echo htmlspecialchars(insp_query($f)); ?>">&#128196; Generate Report</a>
                        <a class="btn btn-primary btn-sm" target="_blank" rel="noopener" href="inspection-report-print.php?<?php echo htmlspecialchars(insp_query($f, ['autoprint' => 1])); ?>">&#11015; Export PDF</a>
                    </span>
                </div>
            </section>
            <section class="card">
                <div class="card-header">
                    <div>
                        <h2>Inspection summary</h2><span class="card-subtitle">One line per inspection.</span>
                    </div>
                </div>
                <?php if (!$rows): ?><p class="insp-empty">No inspections match. Try a different word or filter.</p><?php else: ?>
                    <div class="insp-items-wrap">
                        <table class="insp-table">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>IAR</th>
                                    <th>PO / Deed no.</th>
                                    <th>Supplier / donor</th>
                                    <th>Delivered</th>
                                    <th>Accepted</th>
                                    <th>Rejected / short</th>
                                    <th>Result</th>
                                    <th>Confirmed by</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $r): ?>
                                    <tr>
                                        <td><?php echo $r['inspected_at'] ? date('M j, Y', strtotime($r['inspected_at'])) : '—'; ?></td>
                                        <td><strong><span class="num"><?php echo htmlspecialchars($r['iar_no']); ?></span></strong></td>
                                        <td><?php echo htmlspecialchars($r['type'] === 'po' ? ($r['po_no'] ?? '—') : ($r['donation_ref'] ?: '—')); ?><small><?php echo $r['type'] === 'po' ? 'PO delivery' : 'Donation'; ?></small></td>
                                        <td><?php echo htmlspecialchars($r['who'] ?? ''); ?></td>
                                        <td><?php echo number_format((int) $r['delivered']); ?></td>
                                        <td><?php echo number_format((int) $r['accepted']); ?></td>
                                        <td><?php if ((int) $r['rejected'] > 0): ?><span class="insp-pill bad"><?php echo number_format((int) $r['rejected']); ?> rejected</span> <?php endif; ?><?php if ($r['short'] > 0): ?><span class="insp-pill warn"><?php echo number_format($r['short']); ?> short</span><?php endif; ?><?php echo !(int) $r['rejected'] && !$r['short'] ? '—' : ''; ?></td>
                                        <td><span class="insp-pill <?php echo $r['result'] === 'complete' ? 'ok' : 'warn'; ?>"><?php echo $r['result'] === 'complete' ? 'Complete' : 'Partial'; ?></span></td>
                                        <td><?php echo $r['status'] === 'confirmed' ? htmlspecialchars($r['confirmed_name']) : '— waiting'; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
            <section class="card" id="problemsCard">
                <div class="card-header">
                    <div>
                        <h2>Problems found</h2><span class="card-subtitle">Item-level discrepancies — for follow-up with suppliers and donors.</span>
                    </div>
                </div>
                <?php if (!$problems): ?><p class="insp-empty">No problems match.</p><?php else: ?>
                    <div class="insp-items-wrap">
                        <table class="insp-table">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>IAR</th>
                                    <th>PO / Deed no.</th>
                                    <th>Supplier / donor</th>
                                    <th>Medicine</th>
                                    <th>Lot / batch</th>
                                    <th>Problem</th>
                                    <th>Qty</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($problems as $p): ?>
                                    <tr>
                                        <td><span class="num"><?php echo date('M j, Y', strtotime($p['day'])); ?></span></td>
                                        <td><span class="num"><?php echo htmlspecialchars($p['iar_no']); ?></span></td>
                                        <td><?php echo htmlspecialchars($p['is_po'] ? ($p['po_no'] ?? '—') : ($p['donation_ref'] ?: '—')); ?></td>
                                        <td><?php echo htmlspecialchars($p['who'] ?? ''); ?></td>
                                        <td><?php echo htmlspecialchars($p['medicine']); ?></td>
                                        <td><?php echo htmlspecialchars($p['lot_no'] ?: '—'); ?></td>
                                        <td><?php echo htmlspecialchars($p['problem_label']); ?><?php if ($p['problem_note'] && !$p['is_po']): ?><small><?php echo htmlspecialchars($p['problem_note']); ?></small><?php endif; ?></td>
                                        <td><span class="num"><?php echo number_format($p['qty']); ?></span> <?php echo htmlspecialchars(unit_label($p['unit'])); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>
    <script>
        // Filters apply as you type / pick (GET, like the admin portal); the
        // search box keeps its focus after the page reloads.
        (function() {
            const form = document.getElementById('inspFilters');
            if (!form) return;
            // Leave empty filters out of the address bar.
            form.addEventListener('submit', function() {
                form.querySelectorAll('input, select').forEach(function(el) {
                    if (!el.value) el.disabled = true;
                });
            });
            const submit = function() {
                form.requestSubmit ? form.requestSubmit() : (form.dispatchEvent(new Event('submit')), form.submit());
            };
            let t = null;
            form.querySelectorAll('select, input[type=date]').forEach(function(el) {
                el.addEventListener('change', submit);
            });
            const q = form.querySelector('input[name=q]');
            if (q) {
                q.addEventListener('input', function() {
                    clearTimeout(t);
                    t = setTimeout(submit, 450);
                });
                q.addEventListener('keydown', function(e) {
                    if (e.key === 'Escape') {
                        q.value = '';
                        submit();
                    }
                });
                if (new URLSearchParams(location.search).has('q')) {
                    q.focus();
                    const v = q.value;
                    q.value = '';
                    q.value = v;
                }
            }
        })();
    </script>
</body>

</html>