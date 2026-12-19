<?php
// admin/laboratory.php
// Laboratory Records — Admin Portal. CHECKPOINT 5, 2026-09-22.
//
// Read-only hospital-wide laboratory record built entirely from the
// shared records engine (includes/admin_list.php + admin_list_ui.php) and
// the module definition in admin/includes/records/laboratory.php, so this
// file is just the page shell.
//
// Accepting and completing requests stays in laboratory/queue.php and
// ordering stays with the doctor; this page reports on them rather than
// duplicating them.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/admin_list_ui.php';

$module = al_load_module('laboratory');
if (!$module) {
    http_response_code(500);
    exit('Laboratory records module is not installed.');
}

$state = al_state($conn, $module, $_GET);
$today = date('F j, Y');
$current_page = 'laboratory';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Laboratory Records - GabayMed</title>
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
                    <h1>Laboratory Records</h1>
                    <p class="page-subtitle">Search, filter and report on every laboratory request in the hospital.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                    <a class="btn btn-secondary" href="patients.php">Patient Records</a>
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