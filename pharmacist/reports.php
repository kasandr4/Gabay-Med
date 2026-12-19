<?php
// pharmacist/reports.php
// My Reports - Head Pharmacist (redesigned 2026-12-08 like the Doctor's My
// Reports, doctor/reports.php; mock-up docs/pharma-reports-header-draft.html).
// One tab per report (?tab=<key>):
//
//   stock    Medicine Stock     module 'inventory'          Open: Inventory View
//   batches  Stock Batches      module 'stock-batches'      Open: Expiry Tracking
//   issued   Stock Issued       module 'stock-issued'       Open: Dispense Log
//                               (opens on the current month)
//   expired  Expired Medicines  module 'expired-medicines'  Open: Expired Medicines
//   counts   Inventory Counts   module 'inventory-counts'   Open: Inventory Count
//                               (new module; each confirmed count keeps its
//                               Excel / Word / PDF / RPCI exports in its row)
//
// Each tab is the SAME list its Open page shows, drawn by the shared records
// engine (includes/admin_list*.php) from the PHARMACIST registry
// (pharmacist/includes/records/<module>.php) - so search, filters, counts,
// the View panel and the reports match that page. This file builds no SQL.
//
// The engine builds its links and its filter form from $module['page'];
// here that is reports.php, and $module['carry'] = ['tab' => ...] keeps every
// link, chip, Reset and page number on the chosen tab (al_page_url()).
//   layout = 'grid'            -> search + labelled filters + Sort by + period
//   hide_metrics               -> no stat cards on this page
//   hide_report_buttons        -> Generate Report / Export PDF are drawn in the
//                                 tab's card header below instead
//
// Generate Report / Export PDF open report-print.php with the tab's module,
// the filters on screen and named=1: titled "<Report> as of <period>" with
// the shared letterhead (includes/report_header.php) and "Prepared by:
// <name>, Head Pharmacist".
//
// REMOVED (2026-12-08): the hub layout - headline cards, metric cards,
// "By ..." breakdown bars, the separate sections and the 6-month summary.
// Old links still work: ?tab=inventory -> the Inventory Counts tab;
// ?tab=backup / archive / monthly / overview -> this page.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/admin_list_ui.php';

// ---- Old tab links -------------------------------------------------------
$legacy = [
    'inventory' => 'reports.php?tab=counts', // the old "Inventory Count Reports" section
    'backup'    => 'reports.php',            // Backup & Archive was removed (2026-10-16)
    'archive'   => 'reports.php',
    'monthly'   => 'reports.php',            // Monthly Inventory Report (removed 2026-09-24)
    'overview'  => 'reports.php',
];
$tab = (string) ($_GET['tab'] ?? 'stock');
if (isset($legacy[$tab])) {
    header('Location: ' . $legacy[$tab]);
    exit;
}

// tab => [tab name, module key, Open page, Open label, icon, description].
// The tab name is also the module's 'report_name' (the printed title).
// Only the chosen tab's module is loaded: Expiry Tracking and Expired
// Medicines both build on the admin stock-batches file, which can be
// loaded once per request.
$tabs = [
    'stock'   => ['Medicine Stock', 'inventory', 'inventory.php', 'Open Inventory View', 'box', 'Every medicine and how much is left.'],
    'batches' => ['Stock Batches', 'stock-batches', 'expiry-tracking.php', 'Open Expiry Tracking', 'calendar', 'Batches in stock, with batch number and expiry date.'],
    'issued'  => ['Stock Issued', 'stock-issued', 'dispense-log.php', 'Open Dispense Log', 'file', 'Medicines given out in the period. Opens on the current month.'],
    'expired' => ['Expired Medicines', 'expired-medicines', 'expired-medicines.php', 'Open Expired Medicines', 'x', 'Batches that expired and how much was taken out of stock.'],
    'counts'  => ['Inventory Counts', 'inventory-counts', 'inventory-count.php', 'Open Inventory Count', 'check', 'The counts you assigned, with status, variance and exports.'],
];
if (!isset($tabs[$tab])) {
    $tab = 'stock';
}
[$reportName, $moduleKey, $openPage, $openLabel, $openIcon, $description] = $tabs[$tab];

$module = al_load_module($moduleKey, 'pharmacist');
if (!$module) {
    http_response_code(500);
    exit('Report modules are not installed.');
}
$module['page'] = 'reports.php';
$module['carry'] = ['tab' => $tab];
$module['layout'] = 'grid';
$module['hide_metrics'] = true;
$module['hide_report_buttons'] = true;

// Stock Issued: no ?range in the URL -> the current month (Reset returns to
// it); "All dates" stays all dates while paging (keep_all).
$get = $_GET;
if ($tab === 'issued' && !isset($get['range'])) {
    $get['range'] = 'month';
    $get['month'] = date('Y-m');
}
$state = al_state($conn, $module, $get);
if ($tab === 'issued') {
    $state['keep_all'] = true;
}

// The card's buttons carry the state the list below is showing.
$stateParams = al_state_params($state);
$reportParams = ['module' => $moduleKey] + $stateParams + ['named' => 1];
// The Inventory Count page has no filters of its own: it just opens.
$openHref = $tab === 'counts' ? $openPage : al_url($openPage, $stateParams);

$today = date('F j, Y');
$current_page = 'reports';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>My Reports - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/pharmacist-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css">
    <link rel="stylesheet" href="../assets/css/doctor-records.css">
    <link rel="stylesheet" href="../assets/css/doctor-reports.css">
    <style>
        .rp-head-text p {
            margin: 4px 0 0;
            font-size: 13.5px;
            color: var(--text-secondary);
        }
    </style>
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">

            <header class="page-header">
                <div>
                    <nav class="rp-bc" aria-label="Breadcrumb">
                        <a href="dashboard.php">Home</a><span aria-hidden="true">&rsaquo;</span>
                        <a href="reports.php">My Reports</a><span aria-hidden="true">&rsaquo;</span>
                        <span aria-current="page"><?php echo al_h($reportName); ?></span>
                    </nav>
                    <h1>My Reports</h1>
                    <p class="page-subtitle">Pick a report, filter it, then generate it or export it as a PDF.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo al_h($today); ?></span>
                </div>
            </header>

            <nav class="rp-tabs" aria-label="Report type">
                <?php foreach ($tabs as $key => $t): ?>
                    <a class="rp-tab<?php echo $key === $tab ? ' on' : ''; ?>" href="reports.php?tab=<?php echo al_h($key); ?>" <?php echo $key === $tab ? 'aria-current="page"' : ''; ?>><?php echo al_h($t[0]); ?></a>
                <?php endforeach; ?>
            </nav>

            <section class="card dr-section rp-panel">
                <div class="rp-head">
                    <div class="rp-head-text">
                        <h2><?php echo al_h($reportName); ?></h2>
                        <p><?php echo al_h($description); ?></p>
                    </div>
                    <div class="rp-head-actions">
                        <a class="btn btn-secondary" href="<?php echo al_h($openHref); ?>"><?php echo al_icon($openIcon, 16); ?> <?php echo al_h($openLabel); ?></a>
                        <a class="btn btn-secondary" target="_blank" rel="noopener" href="<?php echo al_h(al_url('report-print.php', $reportParams)); ?>"><?php echo al_icon('file', 16); ?> Generate Report</a>
                        <a class="btn btn-primary" target="_blank" rel="noopener" href="<?php echo al_h(al_url('report-print.php', $reportParams + ['autoprint' => 1])); ?>"><?php echo al_icon('download', 16); ?> Export PDF</a>
                    </div>
                </div>
                <div class="rp-inner">
                    <?php echo al_render_module($conn, $module, $state); ?>
                </div>
            </section>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>

    <script src="../assets/js/admin-list.js" defer></script>
    <script src="../assets/js/admin-filter-toast.js" defer></script>
</body>

</html>
