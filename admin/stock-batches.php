<?php
// admin/stock-batches.php
// Stock Batches — Admin Portal. CHECKPOINT 6, 2026-09-22.
//
// Read-only view built entirely from the shared records engine
// (includes/admin_list.php + admin_list_ui.php) and the module definition
// in admin/includes/records/stock-batches.php, so this file is just the page
// shell.
//
// Stock is written by the pharmacist (Record Stock Batch, dispensing) and
// restock requests are raised by inventory staff; this page reports on
// them rather than duplicating them. Inventory spans several grains -
// medicine, batch, issue, request - and each has its own page rather than
// one page mixing rows that mean different things.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/admin_list_ui.php';

$module = al_load_module('stock-batches');
if (!$module) {
    http_response_code(500);
    exit('Stock Batches module is not installed.');
}

$state = al_state($conn, $module, $_GET);
$today = date('F j, Y');
$current_page = 'stock-batches';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Stock Batches - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css">
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">

            <header class="page-header">
                <div>
                    <h1>Stock Batches</h1>
                    <p class="page-subtitle">Every stock batch received, with its funding source, expiry and units remaining.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                    <a class="btn btn-secondary" href="inventory.php">Medicine Stock</a>
                    <a class="btn btn-secondary" href="stock-issued.php">Stock Issued</a>
                </div>
            </header>

            <?php echo al_render_module($conn, $module, $state); ?>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <script src="../assets/js/admin-list.js" defer></script>
    <script src="../assets/js/admin-filter-toast.js" defer></script>
</body>

</html>