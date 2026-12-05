<?php
// pharmacist/reports.php
// Reports — Pharmacist Portal hub (redesigned 2026-09-24), modeled on the
// Doctor Portal's My Reports (doctor/reports.php): headline cards, then one
// section per kind of report, each with Open / Generate Report / Export PDF,
// a search box, metric cards and "By ..." breakdowns you can click into.
//
//   Inventory Reports       - every medicine (snapshot)        -> inventory.php
//   Expiry Reports          - batches in stock by expiry risk  -> expiry-tracking.php
//   Stock Movement          - stock issued in a PERIOD (the only section
//                             with a period picker; defaults to this month),
//                             plus a 6-month summary           -> dispense-log.php
//   Inventory Count Reports - counting activity + saved count snapshots
//                             (Excel / Word / PDF, report-export.php)
//
// EVERY linked number comes from the shared records engine through the
// PHARMACIST registry (pharmacist/includes/records/*.php) - al_count() with
// exactly the filters the link carries - so a number here is always the
// number of rows on the page it opens. Counts-only figures (batches received,
// counting activity) have no list page to open and are shown as plain text.
//
// REMOVED from this page (2026-09-24): the Monthly Inventory Report tab
// (and its Excel/print export), and the Backup & Archive / Archive tabs -
// those tools now live on their own page, backup-restore.php (in the
// sidebar; that page itself was removed on 2026-10-16). Old ?tab= links
// are redirected: backup/archive -> this page,
// inventory -> the count reports section here, monthly/overview -> here.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/admin_list_ui.php';
require_once '../includes/system_settings.php';

// ---- Old tab links -------------------------------------------------------
$legacyTab = (string) ($_GET['tab'] ?? '');
if ($legacyTab === 'backup' || $legacyTab === 'archive') {
    header('Location: reports.php'); // Backup & Archive was removed (2026-10-16)
    exit;
}
if ($legacyTab === 'inventory') {
    header('Location: reports.php#count-reports');
    exit;
}

$pharmacistId = (int) $_SESSION['user_id'];
$today = date('F j, Y');

$medicines = al_load_module('inventory', 'pharmacist');
$batches = al_load_module('stock-batches', 'pharmacist');
$issues = al_load_module('stock-issued', 'pharmacist');
if (!$medicines || !$batches || !$issues) {
    http_response_code(500);
    exit('Report modules are not installed.');
}

// ---- Period (Stock Movement only). No ?range -> the current month. -------
$rangeGet = isset($_GET['range']) ? $_GET : ['range' => 'month', 'month' => date('Y-m')];
$range = al_date_range($rangeGet);
$issueState = ['q' => '', 'filters' => [], 'range' => $range, 'sort' => '', 'page' => 1];
$snapshot = ['q' => '', 'filters' => [], 'range' => al_date_range([]), 'sort' => '', 'page' => 1];

// ---- Helpers (same shapes as doctor/reports.php) --------------------------
/** Link to a module's list page carrying the state's period + these filters. */
function pr_url(array $module, array $state, array $filters = []): string
{
    $state['filters'] = $filters;
    return al_url($module['page'], al_state_params($state));
}

/** Same markup as the engine's own metric cards (al_render_metrics). */
function pr_stat_card(string $href, int $count, string $label, string $accent, string $icon): string
{
    return '<a class="stat-card al-metric stat-' . al_h($accent) . '" href="' . al_h($href) . '"'
        . ' title="Show these ' . al_h(strtolower($label)) . '">'
        . '<div class="stat-icon">' . al_icon($icon) . '</div>'
        . '<div class="stat-info"><span class="stat-value">' . number_format($count) . '</span>'
        . '<span class="stat-label">' . al_h($label) . '</span></div></a>';
}

/** One of a module's own metric cards, picked by key. */
function pr_metric_card(mysqli $conn, array $module, string $key, ?string $label = null): string
{
    foreach ($module['metrics'] as $m) {
        if ($m['key'] === $key) {
            return pr_stat_card(
                al_metric_url($module, $m),
                al_metric_count($conn, $module, $m),
                $label ?? $m['label'],
                $m['accent'] ?? 'teal',
                $m['icon'] ?? 'box'
            );
        }
    }
    return '';
}

/** A card counting the state's records plus extra filters. */
function pr_count_card(mysqli $conn, array $module, array $state, string $label, string $accent, string $icon, array $filters = []): string
{
    return pr_stat_card(pr_url($module, $state, $filters), al_count($conn, $module, $state, $filters), $label, $accent, $icon);
}

/** Breakdown by one select filter: a row per option with records, each a link. */
function pr_breakdown(mysqli $conn, array $module, array $state, string $filterKey, array $skip = []): array
{
    $rows = [];
    if (!isset($module['filters'][$filterKey])) return $rows;
    foreach (al_filter_options($conn, $module['filters'][$filterKey]) as $val => $label) {
        if (in_array((string) $val, $skip, true)) continue;
        $count = al_count($conn, $module, $state, [$filterKey => (string) $val]);
        if ($count > 0) {
            $rows[] = ['label' => $label, 'count' => $count, 'url' => pr_url($module, $state, [$filterKey => (string) $val])];
        }
    }
    usort($rows, fn($a, $b) => $b['count'] <=> $a['count']);
    return $rows;
}

function pr_breakdown_html(string $title, array $rows): string
{
    $h = '<div class="dr-breakdown"><h3>' . al_h($title) . '</h3>';
    if (!$rows) {
        return $h . '<p class="dr-empty">No records.</p></div>';
    }
    $max = max(array_column($rows, 'count'));
    $h .= '<div class="dr-bar-list">';
    foreach ($rows as $r) {
        $h .= '<a class="dr-bar-row" href="' . al_h($r['url']) . '" title="Show these records">'
            . '<span class="dr-bar-label">' . al_h($r['label']) . '</span>'
            . '<span class="dr-bar-track"><span class="dr-bar-fill" style="width:' . max(4, (int) round($r['count'] / $max * 100)) . '%"></span></span>'
            . '<span class="dr-bar-value">' . number_format($r['count']) . '</span></a>';
    }
    return $h . '</div></div>';
}

/** A count that links to its filtered list; zero stays plain text. */
function pr_count_link(int $count, string $href): string
{
    if ($count === 0) return '<span class="dr-zero">0</span>';
    return '<a href="' . al_h($href) . '">' . number_format($count) . '</a>';
}

/** Search box that lands on a module's list page (hidden fields keep the state). */
function pr_search(array $module, array $state, string $buttonLabel, string $id): string
{
    $h = '<form class="dr-search" method="GET" action="' . al_h($module['page']) . '" role="search">';
    foreach (al_state_params($state) as $k => $v) {
        $h .= '<input type="hidden" name="' . al_h($k) . '" value="' . al_h($v) . '">';
    }
    return $h . '<div class="search-field">' . al_icon('search', 17)
        . '<label class="sr-only" for="' . al_h($id) . '">' . al_h($buttonLabel) . '</label>'
        . '<input id="' . al_h($id) . '" type="search" name="q" maxlength="' . AL_TEXT_MAX . '" placeholder="' . al_h($module['search']['placeholder']) . '">'
        . '</div><button type="submit" class="btn btn-primary">' . al_h($buttonLabel) . '</button></form>';
}

/** Open / Generate Report / Export PDF buttons for one module + state. */
function pr_section_actions(array $module, array $state, string $openLabel, string $icon, string $moduleKey): string
{
    $report = ['module' => $moduleKey] + al_state_params($state);
    return '<a class="btn btn-secondary" href="' . al_h(pr_url($module, $state)) . '">' . al_icon($icon, 16) . ' ' . al_h($openLabel) . '</a>'
        . '<a class="btn btn-secondary" target="_blank" rel="noopener" href="' . al_h(al_url('report-print.php', $report)) . '">' . al_icon('file', 16) . ' Generate Report</a>'
        . '<a class="btn btn-primary" target="_blank" rel="noopener" href="' . al_h(al_url('report-print.php', $report + ['autoprint' => 1])) . '">' . al_icon('download', 16) . ' Export PDF</a>';
}

// ---- Headline cards --------------------------------------------------------
$monthState = ['q' => '', 'filters' => [], 'range' => al_date_range(['range' => 'month', 'month' => date('Y-m')]), 'sort' => '', 'page' => 1];
$topCards = pr_metric_card($conn, $medicines, 'total')
    . pr_metric_card($conn, $medicines, 'attention', 'Need Attention')
    . pr_metric_card($conn, $batches, 'expired', 'Expired Batches in Stock')
    . pr_count_card($conn, $issues, $monthState, 'Stock Issues This Month', 'blue', 'file');

// ---- Inventory ---------------------------------------------------------------
$inventoryCards = pr_count_card($conn, $medicines, $snapshot, 'Low Stock', 'amber', 'alert', ['stock' => 'low'])
    . pr_count_card($conn, $medicines, $snapshot, 'Out of Stock', 'red', 'x', ['stock' => 'out'])
    . pr_count_card($conn, $medicines, $snapshot, 'Expired Medicines', 'red', 'clock', ['expiry' => 'expired'])
    . pr_count_card($conn, $medicines, $snapshot, 'Expiring Soon', 'amber', 'calendar', ['expiry' => 'soon']);
$invByStock = pr_breakdown($conn, $medicines, $snapshot, 'stock', ['at_or_below']);
$invByExpiry = pr_breakdown($conn, $medicines, $snapshot, 'expiry');
$invBySource = pr_breakdown($conn, $medicines, $snapshot, 'source');

// ---- Expiry --------------------------------------------------------------
$expiryCards = pr_metric_card($conn, $batches, 'expired')
    . pr_metric_card($conn, $batches, 'critical')
    . pr_metric_card($conn, $batches, 'warning')
    . pr_metric_card($conn, $batches, 'safe');
$expByStatus = pr_breakdown($conn, $batches, $snapshot, 'expiry');
$expBySource = pr_breakdown($conn, $batches, $snapshot, 'source');
// FEFO Dispense Order card removed with its Expiry Tracking section (2026-10-14).
$expiryWarningDays = (int) get_setting_int($conn, 'expiry_warning_days', 30);
$expiryCriticalDays = (int) get_setting_int($conn, 'expiry_critical_days', 7);

// ---- Stock movement (period) ------------------------------------------------
$issueTotal = al_count($conn, $issues, $issueState);
$reasonKeys = array_keys(al_filter_options($conn, $issues['filters']['reason']));
$movementCards = pr_count_card($conn, $issues, $issueState, 'Stock Issues', 'blue', 'file');
$reasonCardSpec = [
    'prescription' => ['From Prescriptions', 'teal', 'file'],
    'discharge'    => ['Discharge Medication', 'amber', 'bed'],
    'manual'       => ['Recorded at Counter', 'green', 'box'],
];
foreach ($reasonKeys as $reasonKey) {
    [$label, $accent, $icon] = $reasonCardSpec[$reasonKey] ?? [(string) $reasonKey, 'teal', 'box'];
    $movementCards .= pr_count_card($conn, $issues, $issueState, $label, $accent, $icon, ['reason' => (string) $reasonKey]);
}
$movByReason = pr_breakdown($conn, $issues, $issueState, 'reason');
$movByStaff = pr_breakdown($conn, $issues, $issueState, 'staff');

// Batches received per month: counts only - no pharmacist list shows every
// batch ever received (Expiry Tracking lists batches still in stock), so
// this isn't a link. Deliveries only: count adjustments are not received stock.
$receivedStmt = $conn->prepare(
    "SELECT COUNT(*) AS c FROM medicine_batches
     WHERE source <> 'count_adjustment' AND received_at >= ? AND received_at < DATE_ADD(?, INTERVAL 1 DAY)"
);
$currentMonthKey = date('Y-m');
$monthRows = [];
for ($i = 0; $i < 6; $i++) {
    $key = date('Y-m', strtotime("$currentMonthKey-01 -$i month"));
    $mRange = al_date_range(['range' => 'month', 'month' => $key]);
    $mState = ['q' => '', 'filters' => [], 'range' => $mRange, 'sort' => '', 'page' => 1];
    $receivedStmt->bind_param('ss', $mRange['start'], $mRange['end']);
    $receivedStmt->execute();
    $row = [
        'label' => $mRange['label'],
        'received' => (int) $receivedStmt->get_result()->fetch_assoc()['c'],
        'issues' => al_count($conn, $issues, $mState),
        'issues_url' => pr_url($issues, $mState),
        'reasons' => [],
        'final' => $key < $currentMonthKey,
    ];
    foreach ($reasonKeys as $reasonKey) {
        $row['reasons'][] = [
            al_count($conn, $issues, $mState, ['reason' => (string) $reasonKey]),
            pr_url($issues, $mState, ['reason' => (string) $reasonKey]),
        ];
    }
    $monthRows[] = $row;
}
$receivedStmt->close();

// ---- Inventory counts ------------------------------------------------------
$countActivity = ['pending' => 0, 'submitted' => 0, 'confirmed' => 0];
$res = $conn->query("SELECT status, COUNT(*) AS c FROM inventory_count_batches GROUP BY status");
while ($res && ($row = $res->fetch_assoc())) {
    if (isset($countActivity[$row['status']])) $countActivity[$row['status']] = (int) $row['c'];
}
// Saved snapshots: the pharmacist's own, same rule report-export.php enforces.
$savedReports = [];
$stmt = $conn->prepare(
    "SELECT r.report_id, r.report_name, r.saved_at, r.total_items, r.total_count
     FROM inventory_count_reports r
     WHERE r.saved_by = ?
     ORDER BY r.saved_at DESC, r.report_id DESC"
);
$stmt->bind_param('i', $pharmacistId);
$stmt->execute();
$savedReports = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$current_page = 'reports';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/pharmacist-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css">
    <link rel="stylesheet" href="../assets/css/doctor-records.css">
    <link rel="stylesheet" href="../assets/css/doctor-reports.css">
    <style>
        .sr-only {
            position: absolute;
            width: 1px;
            height: 1px;
            padding: 0;
            margin: -1px;
            overflow: hidden;
            clip: rect(0, 0, 0, 0);
            border: 0;
        }

        .pr-export-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        .pr-count-grid {
            display: grid;
            grid-template-columns: minmax(240px, 1fr) minmax(0, 2fr);
            gap: 18px;
        }

        @media (max-width: 900px) {
            .pr-count-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Reports</h1>
                    <p class="page-subtitle">Inventory, expiry, stock movement and inventory counts at a glance. Click any number to see the records behind it.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo al_h($today); ?></span>
                </div>
            </header>

            <!-- Headline cards -->
            <section class="al-metrics" aria-label="Report summary">
                <?php echo $topCards; ?>
            </section>

            <!-- ============ Inventory reports ============ -->
            <section class="card dr-section" id="inventory-reports">
                <div class="dr-section-head">
                    <div class="dr-section-title">
                        <span class="dr-section-icon dr-icon-teal"><?php echo al_icon('box', 24); ?></span>
                        <div>
                            <h2>Inventory Reports</h2>
                            <p>Every medicine in the pharmacy. Current snapshot &mdash; not tied to the period below.</p>
                        </div>
                    </div>
                    <div class="dr-section-actions">
                        <?php echo pr_section_actions($medicines, $snapshot, 'Open Inventory View', 'box', 'inventory'); ?>
                    </div>
                </div>
                <?php echo pr_search($medicines, $snapshot, 'Search medicines', 'inventory-q'); ?>
                <div class="al-metrics"><?php echo $inventoryCards; ?></div>
                <div class="dr-breakdown-grid">
                    <?php echo pr_breakdown_html('By Stock Level', $invByStock); ?>
                    <?php echo pr_breakdown_html('By Expiry', $invByExpiry); ?>
                    <?php echo pr_breakdown_html('By Funding Source', $invBySource); ?>
                </div>
            </section>

            <!-- ============ Expiry reports ============ -->
            <section class="card dr-section" id="expiry-reports">
                <div class="dr-section-head">
                    <div class="dr-section-title">
                        <span class="dr-section-icon dr-icon-red"><?php echo al_icon('calendar', 24); ?></span>
                        <div>
                            <h2>Expiry Reports</h2>
                            <p>Batches still in stock, by expiry risk. Warning starts <?php echo $expiryWarningDays; ?> days before expiry, Critical <?php echo $expiryCriticalDays; ?> days before (System Settings).</p>
                        </div>
                    </div>
                    <div class="dr-section-actions">
                        <?php echo pr_section_actions($batches, $snapshot, 'Open Expiry Tracking', 'calendar', 'stock-batches'); ?>
                    </div>
                </div>
                <?php echo pr_search($batches, $snapshot, 'Search batches', 'expiry-q'); ?>
                <div class="al-metrics"><?php echo $expiryCards; ?></div>
                <div class="dr-breakdown-grid">
                    <?php echo pr_breakdown_html('By Expiry Status', $expByStatus); ?>
                    <?php echo pr_breakdown_html('By Funding Source', $expBySource); ?>
                </div>
            </section>

            <!-- ============ Stock movement (period) ============ -->
            <section class="card dr-section" id="stock-movement">
                <div class="dr-section-head">
                    <div class="dr-section-title">
                        <span class="dr-section-icon dr-icon-blue"><?php echo al_icon('file', 24); ?></span>
                        <div>
                            <h2>Stock Movement</h2>
                            <p>Stock issued &mdash; <strong><?php echo al_h($range['label']); ?></strong> (<?php echo number_format($issueTotal); ?> stock issue<?php echo $issueTotal === 1 ? '' : 's'; ?>).</p>
                        </div>
                    </div>
                    <div class="dr-section-actions">
                        <?php echo pr_section_actions($issues, $issueState, 'Open Stock Issued', 'file', 'stock-issued'); ?>
                    </div>
                </div>
                <!-- Period: same date-range picker as the records pages -->
                <form class="al-toolbar dr-period" method="GET" action="reports.php#stock-movement" data-al-form>
                    <?php echo al_render_date_range($issues, $range); ?>
                    <div class="al-toolbar-actions">
                        <button type="submit" class="btn btn-primary">Apply</button>
                        <a class="btn btn-secondary" href="reports.php#stock-movement">This month</a>
                    </div>
                </form>
                <?php if (!empty($range['error'])): ?>
                    <p class="al-notice"><?php echo al_h($range['error']); ?></p>
                <?php endif; ?>
                <?php echo pr_search($issues, $issueState, 'Search stock issued', 'movement-q'); ?>
                <div class="al-metrics"><?php echo $movementCards; ?></div>
                <div class="dr-breakdown-grid">
                    <?php echo pr_breakdown_html('By Reason', $movByReason); ?>
                    <?php echo pr_breakdown_html('Released By', $movByStaff); ?>
                </div>

                <h3 class="dr-table-title">Monthly Summary &mdash; last 6 months</h3>
                <div class="table-wrap">
                    <table class="records-table dr-table">
                        <thead>
                            <tr>
                                <th>Month</th>
                                <th>Batches Received</th>
                                <th>Stock Issues</th>
                                <?php foreach ($reasonKeys as $reasonKey): ?>
                                    <th><?php echo al_h($reasonCardSpec[$reasonKey][0] ?? (string) $reasonKey); ?></th>
                                <?php endforeach; ?>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($monthRows as $m): ?>
                                <tr>
                                    <td data-label="Month"><?php echo al_h($m['label']); ?></td>
                                    <td data-label="Batches Received"><?php echo number_format($m['received']); ?></td>
                                    <td data-label="Stock Issues"><?php echo pr_count_link($m['issues'], $m['issues_url']); ?></td>
                                    <?php foreach ($m['reasons'] as $i => [$n, $url]): ?>
                                        <td data-label="<?php echo al_h($reasonCardSpec[$reasonKeys[$i]][0] ?? (string) $reasonKeys[$i]); ?>"><?php echo pr_count_link($n, $url); ?></td>
                                    <?php endforeach; ?>
                                    <td data-label="Status">
                                        <span class="status-pill <?php echo $m['final'] ? 'status-checked-in' : 'status-waiting'; ?>"><?php echo $m['final'] ? 'Finalized' : 'In progress'; ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="dr-table-note">A month is Finalized once it has ended. This table always shows the last six months, whatever period is chosen above. Batches Received counts deliveries recorded that month (count adjustments excluded).</p>
            </section>

            <!-- ============ Inventory count reports ============ -->
            <section class="card dr-section" id="count-reports">
                <div class="dr-section-head">
                    <div class="dr-section-title">
                        <span class="dr-section-icon dr-icon-teal"><?php echo al_icon('check', 24); ?></span>
                        <div>
                            <h2>Inventory Count Reports</h2>
                            <p>Counting activity and your saved count snapshots. A snapshot is a fixed record of a confirmed count.</p>
                        </div>
                    </div>
                    <div class="dr-section-actions">
                        <a class="btn btn-secondary" href="inventory-count-history.php"><?php echo al_icon('check', 16); ?> Open Assignment History</a>
                    </div>
                </div>
                <div class="pr-count-grid">
                    <div class="dr-breakdown">
                        <h3>Counting Activity</h3>
                        <div class="dr-simple-list">
                            <div><span>Assignments not started</span><strong><?php echo number_format($countActivity['pending']); ?></strong></div>
                            <div><span>Submitted for review</span><strong><?php echo number_format($countActivity['submitted']); ?></strong></div>
                            <div><span>Confirmed</span><strong><?php echo number_format($countActivity['confirmed']); ?></strong></div>
                            <div><span>Saved count reports</span><strong><?php echo number_format(count($savedReports)); ?></strong></div>
                        </div>
                    </div>
                    <div class="dr-breakdown">
                        <h3>Saved Count Reports</h3>
                        <?php if (empty($savedReports)): ?>
                            <p class="dr-empty">No saved reports yet. Reports are created when you confirm an inventory count batch.</p>
                        <?php else: ?>
                            <div class="table-wrap">
                                <table class="records-table dr-table">
                                    <thead>
                                        <tr>
                                            <th>Report</th>
                                            <th>Saved</th>
                                            <th>Items</th>
                                            <th>Total Counted</th>
                                            <th>Export</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($savedReports as $report): ?>
                                            <tr>
                                                <td data-label="Report"><strong><?php echo al_h($report['report_name']); ?></strong></td>
                                                <td data-label="Saved"><?php echo al_h(date('M j, Y g:i A', strtotime($report['saved_at']))); ?></td>
                                                <td data-label="Items"><?php echo (int) $report['total_items']; ?></td>
                                                <td data-label="Total Counted"><?php echo number_format((int) $report['total_count']); ?></td>
                                                <td data-label="Export">
                                                    <div class="pr-export-actions">
                                                        <?php foreach (['excel' => 'Excel', 'word' => 'Word', 'pdf' => 'PDF'] as $format => $label): ?>
                                                            <a class="btn btn-secondary btn-sm" href="report-export.php?report_id=<?php echo (int) $report['report_id']; ?>&amp;format=<?php echo $format; ?>" <?php echo $format === 'pdf' ? ' target="_blank" rel="noopener" title="Opens a print-ready page. Choose Save as PDF in the print dialog."' : ''; ?>><?php echo $label; ?></a>
                                                        <?php endforeach; ?>
                                                        <a class="btn btn-secondary btn-sm" href="print-rpci.php?report_id=<?php echo (int) $report['report_id']; ?>" target="_blank" rel="noopener" title="Report on the Physical Count of Inventories (COA form)">RPCI</a>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </section>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>

    <script src="../assets/js/admin-list.js" defer></script>
</body>

</html>