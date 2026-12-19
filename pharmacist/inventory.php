<?php
// pharmacist/inventory.php
// Module 3.5 — Inventory View.
//
// Read-only by design — per 3.5, stock only ever changes through an actual
// action (Dispense, Record Stock Batch), never a manual override field
// here, to preserve the audit trail.
//
// REBUILT 2026-09-24 on the shared records engine (includes/admin_list*.php)
// - the same search, filters, sort, detail drawer and Generate Report /
// Export PDF as the admin portal's Medicine Records. The module is
// pharmacist/includes/records/inventory.php (admin Medicines module +
// Medicine ID, Batch Number and a "Needs Attention" filter); see its
// header for how status rules now match the dashboard and admin portal.
// The previous hand-built page is in git history.
//
// OLD LINKS KEEP WORKING: ?filter=<status> (e.g. the Dashboard's alert
// banner, inventory.php?filter=flagged, and its Low Stock card,
// ?filter=low_stock) is translated to the engine's filters before the page
// state is built - each to the same definition the Dashboard counts with.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/expiry_sweep.php';
// Expired batches out of stock before this page reads any stock numbers
// (2026-09-27, includes/expiry_sweep.php).
run_expiry_sweep($conn);
require_once '../includes/admin_list_ui.php';

$module = al_load_module('inventory', 'pharmacist');
if (!$module) {
    http_response_code(500);
    exit('Inventory module is not installed.');
}

$get = $_GET;
$legacyFilters = [
    'flagged'      => ['attention' => 'yes'],
    'low_stock'    => ['stock' => 'at_or_below'],   // Dashboard: stock <= minimum, incl. out of stock
    'out_of_stock' => ['stock' => 'out'],
    'expired'      => ['expiry' => 'expired'],
    'near_expiry'  => ['near_expiry' => 'yes'],      // Dashboard: within the window, incl. expired
];
// Expired stock has its own page since 2026-09-27 (nothing in stock is
// expired any more), so an old ?filter=expired link goes there.
if (($get['filter'] ?? '') === 'expired') {
    header('Location: expired-medicines.php');
    exit;
}
if (isset($get['filter'])) {
    $get += $legacyFilters[(string) $get['filter']] ?? [];
    unset($get['filter']);
}

$state = al_state($conn, $module, $get);
$current_page = 'inventory';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Inventory View - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/pharmacist-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css">
    <link rel="stylesheet" href="../assets/css/doctor-records.css">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Inventory View</h1>
                    <p class="page-subtitle">Current stock levels &mdash; read-only. Stock goes in only through Incoming Stock (checked by the Storage Inspector, confirmed by you) and goes out through dispensing.</p>
                </div>
                <div class="header-actions">
                    <a class="btn btn-secondary" href="expiry-tracking.php">Expiry Tracking</a>
                </div>
            </header>

            <?php echo al_render_module($conn, $module, $state); ?>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>

    <script src="../assets/js/admin-list.js" defer></script>
</body>

</html>