<?php
// pharmacist/audit-trail.php
// Pharmacist-scoped operational audit history.
//
// TABBED LAYOUT (2026-09-06): previously a single flat table with a
// <select> to filter by module. Restructured to tab navigation matching
// reports.php's .rp-tabs/.rp-tab pattern, since that page already
// established the visual convention for "one hub, several distinct
// views" in this portal. "All Activity" is kept as a first tab
// (reports.php has no equivalent) because an audit trail's common case
// really is "show me everything for this user/date range", not just one
// module at a time.
//
// STOCK BEFORE / AFTER (2026-09-29, panel revision; columns from
// 046_dispense_stock_before_after.sql): the Dispensing tab shows the
// medicine's total stock before and after each row, e.g. 101 -> 89 for 12
// PCS. Recorded from that migration on; older rows show "-". Batch shows
// the system's STK-##### reference, and PCS is never written "PCSs".
//
// DISPENSE LOG MERGED IN (2026-09-06): the Dispensing tab now reads from
// medicine_exit_log directly instead of audit_log, absorbing what used
// to be the separate pharmacist/dispense-log.php page (that file and its
// sidebar entry have been removed - this tab replaces it entirely).
// Reasoning: medicine_exit_log is strictly richer for this purpose - one
// row per FEFO batch actually drawn from (batch number, expiry date),
// which audit_log's one-row-per-dispense-action summary can't show - and,
// since 022/023's migrations, it already carries prescription_id /
// confinement_discharge_medication_id, which is enough to join back to a
// patient without needing audit_log at all. This closes a real
// duplication: a pharmacist previously had to check two separate pages
// to see the same underlying dispensing activity, one with batch/expiry
// detail and no patient name, one with a summary and a patient name but
// no batch detail. Now there's one page for it.
//
// The other four tabs (and "All Activity") are untouched and still read
// audit_log as before - a dispense action still writes a summary row
// there too (see staff/dispense-actions.php), so it still surfaces under
// "All Activity" alongside every other module; this tab is just the
// specialized, detailed operational view for dispensing specifically.
//
// pharmacist/reports.php's own "Dispensing" tab (monthly aggregate
// stats/trends across a 6-month window) is a deliberately separate,
// different report - trends over time, not a browsable transaction list
// - and is untouched by this change.
require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';

$allowedModules = [
    'inventory' => 'Inventory',
    'medicine_catalog' => 'Medicine Catalog',
    'medicine_pricing' => 'Medicine Pricing',
    'prescribing' => 'Prescribing',
    'dispensing' => 'Dispensing',
    'restocks' => 'Restocks',
    'reports' => 'Reports',
];

$tab = $_GET['tab'] ?? 'all';
if ($tab !== 'all' && !array_key_exists($tab, $allowedModules)) {
    $tab = 'all';
}

$fromDate = trim($_GET['from'] ?? '');
$toDate = trim($_GET['to'] ?? '');
$search = trim($_GET['search'] ?? '');

// "Void" wording (2026-10-05, panel revision): what each stored action is
// CALLED on this page. A prescription line the pharmacy couldn't give reads
// "Not Available" when the medicine isn't in the catalog
// (prescription_line_voided) and "Out of Stock" when it is in the catalog but
// none is left or only expired stock remains (prescription_line_out_of_stock,
// includes/rx_stock_log.php). Display only - stored audit records are never
// edited. Anything not listed reads as its name with spaces.
const AUDIT_ACTION_LABELS = [
    'prescription_line_voided' => 'Not Available',
    'prescription_line_out_of_stock' => 'Out of Stock',
    // 2026-10-15: the pharmacy closed the line as Out of Stock (060_rx_out_of_stock.sql).
    'prescription_line_marked_out_of_stock' => 'Marked Out of Stock',
];
function audit_action_label(string $action): string
{
    return AUDIT_ACTION_LABELS[$action] ?? ucwords(str_replace('_', ' ', $action));
}
/** Older entries said "voided" (and showed "\u2014" for the dash). */
function audit_details_display(string $action, string $details): string
{
    $details = str_replace(['\\u2014', '\u2014'], '—', $details);
    if ($action === 'prescription_line_voided') {
        $details = preg_replace('/\bvoided\b/i', 'marked Not Available', $details);
    }
    // Readable wording for older entries (2026-10-16, pharmacy portal fixes):
    //   "to staff user 36"  -> "to Juan Rogers" (the count batch log only kept the id)
    //   "6 line(s)", "1 item(s)", "2 unit(s)" -> "6 lines", "1 item", "2 units"
    //   "12 Piece"          -> "12 PCS" (the pharmacy's unit word)
    $details = preg_replace_callback('/\bstaff user (\d+)\b/', function ($m) {
        return audit_user_name((int) $m[1]) ?? 'a staff account that was since removed (#' . $m[1] . ')';
    }, $details);
    $details = preg_replace_callback('/\b(\d[\d,]*) (\w+)\(s\)/', function ($m) {
        return $m[1] . ' ' . ($m[1] === '1' ? $m[2] : $m[2] . 's');
    }, $details);
    $details = preg_replace('/\b(\d[\d,]*) Pieces?\b/', '$1 PCS', $details);
    return $details;
}
/** "Juan Rogers" for a user id, cached per request; null if not found. */
function audit_user_name(int $userId): ?string
{
    global $conn;
    static $cache = [];
    if (!array_key_exists($userId, $cache)) {
        $st = $conn->prepare("SELECT CONCAT(first_name, ' ', last_name) AS n FROM users WHERE user_id = ?");
        $st->bind_param('i', $userId);
        $st->execute();
        $cache[$userId] = $st->get_result()->fetch_assoc()['n'] ?? null;
        $st->close();
    }
    return $cache[$userId];
}
/** Actions whose LABEL matches the search ("not available", "out of stock"). */
function audit_actions_matching_label(string $search): array
{
    $hits = [];
    foreach (AUDIT_ACTION_LABELS as $action => $label) {
        if ($search !== '' && stripos($label, $search) !== false) {
            $hits[] = $action;
        }
    }
    return $hits;
}
$datePattern = '/^\d{4}-\d{2}-\d{2}$/';
if ($fromDate !== '' && !preg_match($datePattern, $fromDate)) $fromDate = '';
if ($toDate !== '' && !preg_match($datePattern, $toDate)) $toDate = '';

$rows = [];
$dispenseRows = [];
$batchRows = [];

if ($tab === 'restocks') {
    // One row per restock EVENT (Record Stock Batch submit, PR/PO
    // receive-confirm, or bulk import confirm), not one row per medicine
    // lot -- that's what distinguishes this from the per-lot detail
    // medicine_batches already gives on the Dispensing tab's FEFO column.
    // Approver is read live from purchase_requests via source_ref_id,
    // never duplicated onto restock_batches -- see migrations/
    // 033_restock_batches.sql's header comment.
    $sql = "SELECT rb.restock_batch_id, rb.restock_no, rb.source_type, rb.source_ref_id, rb.restocked_at,
                   COALESCE(CONCAT(u.first_name, ' ', u.last_name), '(legacy staff record)') AS added_by_name,
                   COUNT(mb.batch_id) AS item_count,
                   COALESCE(SUM(mb.units_received), 0) AS total_units,
                   pr.pr_no, pr.approved_by_name AS pr_approved_by_name, pr.approved_at AS pr_approved_at,
                   po.po_no
            FROM restock_batches rb
            LEFT JOIN users u ON u.user_id = rb.added_by
            LEFT JOIN medicine_batches mb ON mb.restock_batch_id = rb.restock_batch_id
            LEFT JOIN purchase_requests pr ON rb.source_type = 'pr' AND pr.pr_id = rb.source_ref_id
            LEFT JOIN purchase_orders po ON rb.source_type = 'po' AND po.po_id = rb.source_ref_id
            WHERE 1=1";
    $types = '';
    $params = [];
    if ($search !== '') {
        $sql .= " AND (CONCAT(u.first_name,' ',u.last_name) LIKE ? OR rb.restock_no LIKE ?
                        OR pr.pr_no LIKE ? OR po.po_no LIKE ? OR pr.approved_by_name LIKE ?)";
        $like = '%' . $search . '%';
        $types .= 'sssss';
        array_push($params, $like, $like, $like, $like, $like);
    }
    if ($fromDate !== '') {
        $sql .= ' AND rb.restocked_at >= ?';
        $types .= 's';
        $params[] = $fromDate . ' 00:00:00';
    }
    if ($toDate !== '') {
        $sql .= ' AND rb.restocked_at <= ?';
        $types .= 's';
        $params[] = $toDate . ' 23:59:59';
    }
    $sql .= ' GROUP BY rb.restock_batch_id ORDER BY rb.restocked_at DESC, rb.restock_batch_id DESC LIMIT 500';

    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $batchRows[] = $row;
    }
    $stmt->close();
} elseif ($tab === 'dispensing') {
    // Per-batch dispensing detail, absorbed from the former
    // pharmacist/dispense-log.php. LEFT JOINs both possible sources
    // (outpatient prescription / confinement discharge medication) to
    // resolve a patient name - a row only ever matches one of the two
    // (or neither, for a pre-migration legacy row), never both, so the
    // COALESCE below is safe rather than a real ambiguity.
    // STAFF ATTRIBUTION GUARD (see 025_cleanup_legacy_dispense_test_rows.sql):
    // joined ON u.role = 'staff' AND u.staff_type = 'inventory', not just
    // user_id, so a leftover/legacy medicine_exit_log row can never again
    // display a pharmacist (or any non-inventory-staff account) as the
    // dispensing staff here - dispense-actions.php already guarantees only
    // inventory staff can write these rows going forward, so this join is
    // just making the audit trail enforce the same rule defensively. A
    // row whose staff_id doesn't currently satisfy that (only possible for
    // old/legacy data, or a staff account since reassigned) shows
    // "(legacy staff record)" via the COALESCE below instead of silently
    // dropping the row or misattributing it.
    $sql = "SELECT mel.scanned_at, im.name AS medicine, im.unit, mel.units_deducted AS quantity,
                   mel.stock_before, mel.stock_after,
                   COALESCE(CONCAT(u.first_name, ' ', u.last_name), '(legacy staff record)') AS staff_name,
                   mel.batch_id, mb.batch_no, mb.expiry_date,
                   mel.prescription_id, mel.confinement_discharge_medication_id,
                   COALESCE(pat1.first_name, pat2.first_name) AS patient_first,
                   COALESCE(pat1.last_name, pat2.last_name) AS patient_last
            FROM medicine_exit_log mel
            JOIN inventory_medicines im ON im.medicine_id = mel.medicine_id
            LEFT JOIN users u ON u.user_id = mel.staff_id AND u.role = 'staff' AND u.staff_type = 'inventory'
            LEFT JOIN medicine_batches mb ON mb.batch_id = mel.batch_id
            LEFT JOIN prescriptions p ON p.prescription_id = mel.prescription_id
            LEFT JOIN users pat1 ON pat1.user_id = p.patient_id
            LEFT JOIN confinement_discharge_medications cdm ON cdm.discharge_medication_id = mel.confinement_discharge_medication_id
            LEFT JOIN confinements cf ON cf.confinement_id = cdm.confinement_id
            LEFT JOIN users pat2 ON pat2.user_id = cf.patient_id
            WHERE 1=1";
    $types = '';
    $params = [];
    if ($search !== '') {
        $sql .= " AND (im.name LIKE ? OR CONCAT(u.first_name,' ',u.last_name) LIKE ?
                        OR CONCAT(pat1.first_name,' ',pat1.last_name) LIKE ?
                        OR CONCAT(pat2.first_name,' ',pat2.last_name) LIKE ?)";
        $like = '%' . $search . '%';
        $types .= 'ssss';
        array_push($params, $like, $like, $like, $like);
    }
    if ($fromDate !== '') {
        $sql .= " AND mel.scanned_at >= ?";
        $types .= 's';
        $params[] = $fromDate . ' 00:00:00';
    }
    if ($toDate !== '') {
        $sql .= " AND mel.scanned_at <= ?";
        $types .= 's';
        $params[] = $toDate . ' 23:59:59';
    }
    $sql .= " ORDER BY mel.scanned_at DESC, mel.log_id DESC LIMIT 500";

    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $dispenseRows[] = $row;
    }
    $stmt->close();
} else {
    $sql = "SELECT a.logged_at, a.user_id, a.user_role, a.action, a.module, a.details,
                   CONCAT(u.first_name, ' ', u.last_name) AS user_name,
                   CONCAT(pat.first_name, ' ', pat.last_name) AS patient_name
            FROM audit_log a
            LEFT JOIN users u ON u.user_id = a.user_id
            LEFT JOIN users pat ON pat.user_id = a.patient_id
            WHERE a.module IN ('inventory', 'medicine_catalog', 'medicine_pricing', 'prescribing', 'dispensing', 'reports')";
    $types = '';
    $params = [];
    if ($tab !== 'all') {
        $sql .= ' AND a.module = ?';
        $types .= 's';
        $params[] = $tab;
    }
    if ($fromDate !== '') {
        $sql .= ' AND a.logged_at >= ?';
        $types .= 's';
        $params[] = $fromDate . ' 00:00:00';
    }
    if ($toDate !== '') {
        $sql .= ' AND a.logged_at <= ?';
        $types .= 's';
        $params[] = $toDate . ' 23:59:59';
    }
    if ($search !== '') {
        $labelHits = audit_actions_matching_label($search);
        $sql .= " AND (a.action LIKE ? OR a.details LIKE ? OR a.module LIKE ?"
            . ($labelHits ? " OR a.action IN ('" . implode("','", array_map(fn($a) => preg_replace('/[^a-z_]/', '', $a), $labelHits)) . "')" : '') . "
                        OR CONCAT(u.first_name, ' ', u.last_name) LIKE ?
                        OR CONCAT(pat.first_name, ' ', pat.last_name) LIKE ?)";
        $like = '%' . $search . '%';
        $types .= 'sssss';
        array_push($params, $like, $like, $like, $like, $like);
    }
    $sql .= ' ORDER BY a.logged_at DESC, a.audit_id DESC LIMIT 500';

    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $stmt->close();
}

$current_page = 'audit-trail';

// Query-string helper for building tab/filter links that preserve the
// other current filters - same idea as reports.php's own link building.
function auditTrailUrl($overrides = [])
{
    global $tab, $fromDate, $toDate, $search;
    $params = array_merge([
        'tab' => $tab,
        'from' => $fromDate,
        'to' => $toDate,
        'search' => $search,
    ], $overrides);
    $params = array_filter($params, static fn($v) => $v !== '');
    return 'audit-trail.php' . (empty($params) ? '' : '?' . http_build_query($params));
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Audit Trail - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/pharmacist-dashboard.css">
    <style>
        .rp-tabs {
            display: flex;
            gap: 4px;
            margin-bottom: 20px;
            border-bottom: 1px solid var(--border);
            /* 2026-10-18: on smaller screens the tabs scroll sideways
               instead of running off the page. */
            overflow-x: auto;
            scrollbar-width: none;
            -webkit-overflow-scrolling: touch;
        }

        .rp-tabs::-webkit-scrollbar {
            display: none;
        }

        .rp-tab {
            padding: 10px 4px;
            margin-right: 22px;
            margin-bottom: -1px;
            border: none;
            background: none;
            font: inherit;
            font-weight: 700;
            font-size: 14px;
            color: var(--text-secondary);
            cursor: pointer;
            border-bottom: 2px solid transparent;
            text-decoration: none;
            display: inline-block;
            flex: none;
            white-space: nowrap;
        }

        .rp-tab.is-active {
            color: var(--teal);
            border-bottom-color: var(--teal);
        }
    </style>
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Audit Trail</h1>
                    <p class="page-subtitle">Operational activity across inventory, medicines, prescribing, dispensing, and reports.</p>
                </div>
            </header>

            <nav class="rp-tabs">
                <a class="rp-tab <?php echo $tab === 'all' ? 'is-active' : ''; ?>" href="<?php echo htmlspecialchars(auditTrailUrl(['tab' => 'all'])); ?>">All Activity</a>
                <?php foreach ($allowedModules as $key => $label): ?>
                    <a class="rp-tab <?php echo $tab === $key ? 'is-active' : ''; ?>" href="<?php echo htmlspecialchars(auditTrailUrl(['tab' => $key])); ?>"><?php echo htmlspecialchars($label); ?></a>
                <?php endforeach; ?>
            </nav>

            <section class="card">
                <form method="get" class="toolbar-filters audit-toolbar">
                    <input type="hidden" name="tab" value="<?php echo htmlspecialchars($tab); ?>">
                    <input class="filter-select" type="search" name="search" value="<?php echo htmlspecialchars($search); ?>" placeholder="<?php echo $tab === 'dispensing' ? 'Search medicine, staff, or patient' : ($tab === 'restocks' ? 'Search staff, restock #, PR #, or PO #' : 'Search user, patient, action, or details'); ?>">
                    <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 13.5px; color: var(--text-muted);">
                        From
                        <input class="filter-select" type="date" name="from" value="<?php echo htmlspecialchars($fromDate); ?>" aria-label="From date">
                    </label>
                    <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 13.5px; color: var(--text-muted);">
                        To
                        <input class="filter-select" type="date" name="to" value="<?php echo htmlspecialchars($toDate); ?>" aria-label="To date">
                    </label>
                    <button class="btn btn-secondary btn-sm" type="submit">Filter</button>
                    <?php if ($fromDate !== '' || $toDate !== '' || $search !== ''): ?><a class="btn btn-secondary btn-sm" href="<?php echo htmlspecialchars(auditTrailUrl(['from' => '', 'to' => '', 'search' => ''])); ?>">Clear</a><?php endif; ?>
                </form>
            </section>

            <?php if ($tab === 'restocks'): ?>
                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Restock Batches</h2><span class="card-subtitle"><?php echo count($batchRows); ?> batch<?php echo count($batchRows) === 1 ? '' : 'es'; ?>, newest first</span>
                        </div>
                    </div>
                    <?php if (empty($batchRows)): ?>
                        <div class="empty-state">
                            <p>No restock batches match the current filters.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="data-table audit-table">
                                <thead>
                                    <tr>
                                        <th>Date / Time</th>
                                        <th>Restock #</th>
                                        <th>Added By</th>
                                        <th>Source</th>
                                        <th>Items</th>
                                        <th>Total Units</th>
                                        <th>Approved By</th>
                                        <th>Report</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($batchRows as $row): ?>
                                        <?php
                                        switch ($row['source_type']) {
                                            case 'pr':
                                                $sourceLabel = $row['pr_no'] ?: ('PR #' . $row['source_ref_id']);
                                                $reportUrl = 'print-purchase-request.php?pr_id=' . (int) $row['source_ref_id'];
                                                break;
                                            case 'po':
                                                $sourceLabel = $row['po_no'] ?: ('PO #' . $row['source_ref_id']);
                                                $reportUrl = 'print-purchase-order.php?po_id=' . (int) $row['source_ref_id'];
                                                break;
                                            case 'import':
                                                $sourceLabel = 'Bulk Import';
                                                $reportUrl = 'print-restock-batch.php?restock_batch_id=' . (int) $row['restock_batch_id'];
                                                break;
                                            default:
                                                $sourceLabel = 'Manual';
                                                $reportUrl = 'print-restock-batch.php?restock_batch_id=' . (int) $row['restock_batch_id'];
                                        }
                                        // Approved By only means anything for a PR-sourced batch -
                                        // hidden entirely (not just blank) for manual/import/PO, per
                                        // the earlier design decision to not show an empty column.
                                        ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($row['restocked_at']))); ?></td>
                                            <td><?php echo htmlspecialchars($row['restock_no']); ?></td>
                                            <td><?php echo htmlspecialchars($row['added_by_name']); ?></td>
                                            <td><?php echo htmlspecialchars($sourceLabel); ?></td>
                                            <td><?php echo (int) $row['item_count']; ?></td>
                                            <td><?php echo (int) $row['total_units']; ?></td>
                                            <td>
                                                <?php if ($row['source_type'] === 'pr' && $row['pr_approved_by_name']): ?>
                                                    <?php echo htmlspecialchars($row['pr_approved_by_name']); ?>
                                                    <?php if ($row['pr_approved_at']): ?>
                                                        <small>(<?php echo htmlspecialchars(date('M j, Y', strtotime($row['pr_approved_at']))); ?>)</small>
                                                    <?php endif; ?>
                                                <?php else: ?>
                                                    &mdash;
                                                <?php endif; ?>
                                            </td>
                                            <td><a class="btn btn-secondary btn-sm" href="<?php echo htmlspecialchars($reportUrl); ?>" target="_blank" rel="noopener">View</a></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            <?php elseif ($tab === 'dispensing'): ?>
                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Dispensing Activity</h2><span class="card-subtitle"><?php echo count($dispenseRows); ?> entr<?php echo count($dispenseRows) === 1 ? 'y' : 'ies'; ?>, newest first</span>
                        </div>
                    </div>
                    <?php if (empty($dispenseRows)): ?>
                        <div class="empty-state">
                            <p>No dispense records match the current filters.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="data-table audit-table">
                                <thead>
                                    <tr>
                                        <th>Date / Time</th>
                                        <th>Medicine</th>
                                        <th>Stock Before</th>
                                        <th>Quantity</th>
                                        <th>Stock After</th>
                                        <th>Patient</th>
                                        <th>Dispensed By</th>
                                        <th>Source</th>
                                        <th>FEFO Batch</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($dispenseRows as $row): ?>
                                        <?php
                                        if ($row['prescription_id'] !== null) {
                                            $source = 'Prescription';
                                        } elseif ($row['confinement_discharge_medication_id'] !== null) {
                                            $source = 'Discharge Meds';
                                        } else {
                                            $source = 'Legacy';
                                        }
                                        $patientName = trim(($row['patient_first'] ?? '') . ' ' . ($row['patient_last'] ?? ''));
                                        ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($row['scanned_at']))); ?></td>
                                            <td><?php echo htmlspecialchars($row['medicine']); ?></td>
                                            <td><?php echo $row['stock_before'] !== null ? number_format((int) $row['stock_before']) : '—'; ?></td>
                                            <td>&minus;<?php echo (int) $row['quantity']; ?> <?php echo htmlspecialchars($row['unit']); ?><?php echo ((int) $row['quantity'] === 1 || strcasecmp((string) $row['unit'], 'PCS') === 0) ? '' : 's'; ?></td>
                                            <td><?php echo $row['stock_after'] !== null ? '<strong>' . number_format((int) $row['stock_after']) . '</strong>' : '—'; ?></td>
                                            <td><?php echo $patientName !== '' ? htmlspecialchars($patientName) : '—'; ?></td>
                                            <td><?php echo htmlspecialchars($row['staff_name']); ?></td>
                                            <td><?php echo htmlspecialchars($source); ?></td>
                                            <td>
                                                <?php if ($row['batch_id'] !== null): ?>
                                                    <?php echo htmlspecialchars('STK-' . str_pad((string) $row['batch_id'], 5, '0', STR_PAD_LEFT)); ?>
                                                    <?php if ($row['expiry_date']): ?>
                                                        <small>(expires <?php echo htmlspecialchars(date('M j, Y', strtotime($row['expiry_date']))); ?>)</small>
                                                    <?php endif; ?>
                                                <?php else: ?>
                                                    Not recorded
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            <?php else: ?>
                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Activity Log</h2><span class="card-subtitle"><?php echo count($rows); ?> entr<?php echo count($rows) === 1 ? 'y' : 'ies'; ?>, newest first</span>
                        </div>
                    </div>
                    <?php if (empty($rows)): ?>
                        <div class="empty-state">
                            <p>No audit entries match the current filters.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="data-table audit-table">
                                <thead>
                                    <tr>
                                        <th>Date &amp; Time</th>
                                        <th>User</th>
                                        <th>Action</th>
                                        <?php if ($tab === 'all'): ?><th>Module</th><?php endif; ?>
                                        <th>Details</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($rows as $row): ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($row['logged_at']))); ?></td>
                                            <td><?php echo htmlspecialchars($row['user_name'] ?: ('User #' . $row['user_id'])); ?><small><?php echo htmlspecialchars(ucfirst($row['user_role'])); ?></small></td>
                                            <td><?php echo htmlspecialchars(audit_action_label($row['action'])); ?></td>
                                            <?php if ($tab === 'all'): ?>
                                                <td><span class="audit-module-pill"><?php echo htmlspecialchars($allowedModules[$row['module']] ?? $row['module']); ?></span></td>
                                            <?php endif; ?>
                                            <td><?php echo htmlspecialchars(audit_details_display($row['action'], (string) ($row['details'] ?? ''))); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </main>
    </div>
</body>

</html>