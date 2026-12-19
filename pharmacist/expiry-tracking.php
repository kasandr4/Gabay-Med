<?php
// pharmacist/expiry-tracking.php
// Module 3.8 — Expiry Tracking.
//
// FEFO DISPENSE ORDER REMOVED (2026-10-14, panel revision): the card below
// the list that grouped medicines with 2+ batches and ranked them "Use
// First / Use Next" is gone. Dispensing still draws the soonest-expiring
// batch first on its own; the list itself sorts soonest expiry first.
//
// REBUILT 2026-09-24: the batch list is now the shared records engine
// (search, filters, sort, detail drawer, Generate Report / Export PDF),
// module pharmacist/includes/records/stock-batches.php - batches still in
// stock, in the same Expired / Critical / Warning / Safe bands from the
// admin's Expiry Alert settings (System Settings > Inventory), Batch
// Number = the automatic STK-##### reference. The cards above the list are
// the engine's clickable metric cards for those bands.
//
// Kept as before: the Expiry Alert Rules card (moved ABOVE the list on
// 2026-09-28) - it isn't list data, so the engine doesn't render it.
// The previous hand-built batch table is in git history.
//
// NOT EXPIRED ONLY (2026-09-27): expired batches moved to their own page,
// Expired Medicines (expired-medicines.php), and are taken out of usable
// stock by includes/expiry_sweep.php, run below before anything is read.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/system_settings.php';
require_once '../includes/admin_list_ui.php';
require_once '../includes/expiry_sweep.php';

run_expiry_sweep($conn);

$module = al_load_module('stock-batches', 'pharmacist');
if (!$module) {
    http_response_code(500);
    exit('Expiry tracking module is not installed.');
}
$state = al_state($conn, $module, $_GET);

// Alert-rule thresholds (admin-editable, System Settings > Inventory).
$expiry_warning_days = get_setting_int($conn, 'expiry_warning_days', 30);
$expiry_critical_days = get_setting_int($conn, 'expiry_critical_days', 7);

$current_page = 'expiry-tracking';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Expiry Tracking - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/pharmacist-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css">
    <link rel="stylesheet" href="../assets/css/doctor-records.css">
    <style>
        /* Batch no. on one line (PR-2026-0009-02 / STK-00921B), 2026-10-14 */
        .al-table tbody td:first-child {
            white-space: nowrap;
        }
    </style>
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Expiry Tracking</h1>
                    <p class="page-subtitle">Batches still in stock, by how soon they expire. Warning starts <?php echo (int) $expiry_warning_days; ?> days before expiry, Critical <?php echo (int) $expiry_critical_days; ?> days before.</p>
                </div>
            </header>

            <!-- Expiry Alert Rules - above the list since 2026-09-28, so the
                 bands are explained before the batches that use them. -->
            <section class="card expiry-rules-card" style="margin-top: 0; margin-bottom: 20px;">
                <div class="card-header">
                    <h2>Expiry Alert Rules</h2>
                    <span class="card-subtitle">Set by the admin in System Settings &gt; Inventory</span>
                </div>
                <div class="expiry-rules-list">
                    <div class="expiry-rule-row">
                        <span class="status-pill status-expiry-warning">Warning</span>
                        <span>A batch enters Warning <?php echo (int) $expiry_warning_days; ?> days before its expiry date.</span>
                    </div>
                    <div class="expiry-rule-row">
                        <span class="status-pill status-expiry-critical">Critical</span>
                        <span>A batch enters Critical <?php echo (int) $expiry_critical_days; ?> days before its expiry date.</span>
                    </div>
                    <div class="expiry-rule-row">
                        <span class="status-pill status-expiry-expired">Expired</span>
                        <span>Past its expiry date &mdash; taken out of stock automatically and listed in <a href="expired-medicines.php">Expired Medicines</a>.</span>
                    </div>
                </div>
            </section>

            <?php echo al_render_module($conn, $module, $state); ?>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>

    <script src="../assets/js/admin-list.js" defer></script>
</body>

</html>