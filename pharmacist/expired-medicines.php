<?php
// pharmacist/expired-medicines.php
// Expired Medicines (2026-09-27, panel revision): every batch that has
// expired, kept separate from Expiry Tracking (which now shows only
// batches that haven't expired yet).
//
// Expired stock is not "in stock": includes/expiry_sweep.php - run below,
// before anything is read - moves an expired batch's remaining quantity
// out of units_remaining (and out of the medicine's current stock) into
// expired_units, so it can't be dispensed, and records it in the audit
// trail. This page lists those batches: quantity expired, expiry date,
// when it was taken out of stock. Search, filters, drawer and Generate
// Report / Export PDF come from the shared records engine
// (pharmacist/includes/records/expired-medicines.php).

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/admin_list_ui.php';
require_once '../includes/expiry_sweep.php';

run_expiry_sweep($conn);

$module = al_load_module('expired-medicines', 'pharmacist');
if (!$module) {
    http_response_code(500);
    exit('Expired Medicines module is not installed.');
}
$state = al_state($conn, $module, $_GET);

// Totals for the header line (all expired batches, not just this page).
$totals = $conn->query(
    "SELECT COUNT(*) AS batches, COUNT(DISTINCT medicine_id) AS medicines, COALESCE(SUM(expired_units), 0) AS units
     FROM medicine_batches WHERE expired_units > 0"
)->fetch_assoc();

$current_page = 'expired-medicines';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Expired Medicines - GabayMed</title>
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
                    <h1>Expired Medicines</h1>
                    <p class="page-subtitle">
                        Batches past their expiry date. Their stock was taken out of inventory automatically, so they can't be dispensed.
                        <?php if ((int) $totals['batches'] > 0): ?>
                            <strong><?php echo number_format((int) $totals['units']); ?> units</strong> across
                            <?php echo (int) $totals['batches']; ?> batch<?php echo (int) $totals['batches'] === 1 ? '' : 'es'; ?>
                            (<?php echo (int) $totals['medicines']; ?> medicine<?php echo (int) $totals['medicines'] === 1 ? '' : 's'; ?>).
                        <?php endif; ?>
                    </p>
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