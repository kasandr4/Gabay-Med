<?php
// pharmacist/dispense-log.php
// Stock Issued - read-only oversight of every stock issue (prescriptions,
// discharge medication, counter dispenses).
//
// REBUILT 2026-09-24 on the shared records engine (search, date range,
// reason / staff filters, detail drawer, Generate Report / Export PDF),
// module pharmacist/includes/records/stock-issued.php - the admin Stock
// Issues module plus the STK-##### Batch Number. Paginated instead of the
// old 500-row cap. Older medicine_exit_log rows that predate batch
// tracking simply show no batch. The previous page is in git history.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/admin_list_ui.php';

$module = al_load_module('stock-issued', 'pharmacist');
if (!$module) {
    http_response_code(500);
    exit('Stock issued module is not installed.');
}

// Old links used ?search=&from=&to=; map them onto the engine's params.
$get = $_GET;
if (isset($get['search']) && !isset($get['q'])) {
    $get['q'] = $get['search'];
}
if ((($get['from'] ?? '') !== '' || ($get['to'] ?? '') !== '') && !isset($get['range'])) {
    $get['range'] = 'custom';
}

$state = al_state($conn, $module, $get);
$current_page = 'dispense-log';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Stock Issued - GabayMed</title>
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
                    <h1>Stock Issued</h1>
                    <p class="page-subtitle">Every unit that left the pharmacy &mdash; prescriptions, discharge medication and counter dispenses.</p>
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