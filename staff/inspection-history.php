<?php
// staff/inspection-history.php
// Storage Inspector (2026-10-07): every inspected PO delivery and donation,
// with search + filters (includes/inspection_reports.php).
require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('storage_inspector');
require_once '../config/db.php';
require_once '../includes/inspection_reports.php';

$f = insp_filters();
$rows = insp_find($conn, $f, 'history');
$total = (int) $conn->query("SELECT COUNT(*) FROM inspections WHERE status <> 'draft'")->fetch_row()[0];
$current_page = 'inspection-history';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inspection History - Storage Inspector - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inspector.css">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Inspection History</h1>
                    <p class="page-subtitle">Every inspected PO delivery and donation, newest first. Print the IAR once the pharmacist confirms.</p>
                </div>
            </header>
            <section class="card">
                <form id="inspFilters" method="GET" class="insp-filters" style="grid-template-columns: 2.2fr 1fr 1.2fr 1fr 1fr;">
                    <label>Search<input type="search" name="q" value="<?php echo htmlspecialchars($f['q']); ?>" placeholder="IAR, PO / deed no., supplier, donor, medicine, lot..."></label>
                    <label>Type<select name="type">
                            <option value="">POs &amp; donations</option>
                            <option value="po" <?php echo $f['type'] === 'po' ? ' selected' : ''; ?>>PO deliveries</option>
                            <option value="donation" <?php echo $f['type'] === 'donation' ? ' selected' : ''; ?>>Donations</option>
                        </select></label>
                    <label>Status<select name="status">
                            <option value="">All statuses</option><?php foreach (['waiting', 'confirmed', 'returned'] as $s): ?><option value="<?php echo $s; ?>" <?php echo $f['status'] === $s ? ' selected' : ''; ?>><?php echo INSPECTION_STATUS[$s][0]; ?></option><?php endforeach; ?>
                        </select></label>
                    <label>From<input type="date" name="from" value="<?php echo htmlspecialchars($f['from']); ?>"></label>
                    <label>To<input type="date" name="to" value="<?php echo htmlspecialchars($f['to']); ?>"></label>
                </form>
                <div class="insp-filterbar"><span><?php echo count($rows); ?> of <?php echo $total; ?> inspections</span><a class="btn btn-secondary btn-sm" href="inspection-history.php">Clear</a></div>
            </section>
            <section class="card">
                <?php if (!$rows): ?>
                    <p class="insp-empty">No inspections match. Try a different word or filter.</p>
                <?php else: ?>
                    <div class="insp-items-wrap">
                        <table class="insp-table">
                            <thead>
                                <tr>
                                    <th>IAR</th>
                                    <th>Type</th>
                                    <th>PO / Deed no.</th>
                                    <th>Supplier / donor</th>
                                    <th>Items</th>
                                    <th>Inspected</th>
                                    <th>Confirmed by</th>
                                    <th>Status</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $r): [$label, $tone] = INSPECTION_STATUS[$r['status']]; ?>
                                    <tr>
                                        <td><strong><?php echo htmlspecialchars($r['iar_no']); ?></strong></td>
                                        <td><?php echo $r['type'] === 'po' ? 'PO delivery' : 'Donation'; ?></td>
                                        <td><?php echo htmlspecialchars($r['type'] === 'po' ? ($r['po_no'] ?? '—') : ($r['donation_ref'] ?: '—')); ?></td>
                                        <td><?php echo htmlspecialchars($r['who'] ?? ''); ?></td>
                                        <td><?php echo (int) $r['items']; ?> · <?php echo $r['result'] === 'complete' ? 'complete' : 'partial'; ?></td>
                                        <td><?php echo $r['inspected_at'] ? date('M j, Y', strtotime($r['inspected_at'])) : '—'; ?></td>
                                        <td><?php echo $r['status'] === 'confirmed' ? htmlspecialchars($r['confirmed_name']) . '<small>' . date('M j, Y', strtotime($r['confirmed_at'])) . '</small>' : '—'; ?></td>
                                        <td><span class="insp-pill <?php echo $tone; ?>"><?php echo $label; ?></span><?php if ($r['status'] === 'returned' && $r['return_note']): ?><small>"<?php echo htmlspecialchars($r['return_note']); ?>"</small><?php endif; ?></td>
                                        <td class="insp-act">
                                            <?php if ($r['status'] === 'confirmed'): ?><a class="btn btn-secondary btn-sm" target="_blank" rel="noopener" href="print-iar.php?id=<?php echo (int) $r['inspection_id']; ?>">Print IAR</a>
                                            <?php elseif ($r['status'] === 'returned'): ?><a class="btn btn-primary btn-sm" href="<?php echo $r['type'] === 'po' ? 'inspect-deliveries.php?inspection_id=' . (int) $r['inspection_id'] . '#inspectForm' : 'receive-donations.php?inspection_id=' . (int) $r['inspection_id'] . '#donationForm'; ?>">Fix</a>
                                            <?php else: ?><small>With the pharmacist</small><?php endif; ?>
                                        </td>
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