<?php
// staff/submitted-inventory.php
// Read-only history of every inventory batch submitted by this staff member.
//
// 2026-12-07: the list is drawn by the shared records engine (grid filter,
// as in the other portals) from staff/includes/records/submitted-inventory.php:
// search by batch no. or a medicine counted in the batch, Status, Submitted
// date, Sort by, filter chips and pagination - all server-side, and always
// limited to this staff member's own submitted batches (the module's
// base_where). Blind count: nothing on this page selects or shows a system,
// expected or final count.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('inventory');
require_once '../config/db.php';
require_once '../includes/admin_list_ui.php';

$module = al_load_module('submitted-inventory', 'staff');
if (!$module) {
    http_response_code(500);
    exit('The Submitted Inventory list is not installed.');
}
$state = al_state($conn, $module, $_GET);

// Everything this staff member has submitted (no filters) - for the
// subtitle, and to tell "nothing submitted yet" apart from "no match".
$submittedTotal = al_count($conn, $module, al_state($conn, $module, []));

$total = al_count($conn, $module, $state);
$perPage = al_per_page($module);
$pages = max(1, (int) ceil($total / $perPage));
if ($state['page'] > $pages) {
    $state['page'] = $pages;
}
$rows = al_rows($conn, $module, $state, $perPage, ($state['page'] - 1) * $perPage);

$current_page = 'submitted-inventory';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Submitted Inventory - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inventory-count.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Submitted Inventory</h1>
                    <p class="page-subtitle">Review the inventory counts you have submitted for pharmacist review.</p>
                </div>
                <a class="btn btn-secondary" href="inventory-count.php">Back to Assignments</a>
            </header>

            <section class="card al-card">
                <div class="card-header">
                    <div>
                        <h2>Submission History</h2>
                        <span class="card-subtitle"><?php echo (int) $submittedTotal; ?> submitted batch<?php echo $submittedTotal === 1 ? '' : 'es'; ?></span>
                    </div>
                </div>
                <?php if ($submittedTotal === 0): ?>
                    <div class="empty-state">
                        <p>You have not submitted any inventory counts yet.</p>
                    </div>
                <?php else: ?>
                    <?php
                    echo al_render_toolbar($conn, $module, $state);
                    echo al_render_result_bar($conn, $module, $state, $total);
                    echo al_render_table($module, $rows);
                    echo al_render_pagination($module, $state, $total);
                    ?>
                <?php endif; ?>
            </section>
        </main>
    </div>
    <script src="../assets/js/doctor-dashboard.js"></script>
    <script src="../assets/js/admin-list.js" defer></script>
</body>

</html>
