<?php
// doctor/patient-records.php
// Patient Records — Doctor Portal. Rebuilt 2026-09-23 on the admin
// portal's layout.
//
// This page is now the same thing as admin/patients.php: metric cards,
// search, filters, date range, the patient table, the detail drawer and
// Generate Report / Export PDF - all rendered by the shared records engine
// (includes/admin_list.php + admin_list_ui.php) from
// doctor/includes/records/patients.php, which reuses the admin module
// definition unchanged. So the two portals can't drift apart.
//
// Scope: hospital-wide and read-only, same as before (spec 2.7 - a doctor
// may look up any patient). The drawer is served by
// doctor/records-actions.php and reports by doctor/report-print.php.
// The admin page's "Manage Accounts" button is left out: account actions
// are admin-only (admin/user-management.php).
//
// Replaces the old search-then-directory page and its modal
// (doctor/patient-record-ajax.php + assets/js/patient-records.js, the
// latter still used by admin/hospital-census.php).

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/admin_list_ui.php';

$module = al_load_module('patients', 'doctor');
if (!$module) {
    http_response_code(500);
    exit('Patient records module is not installed.');
}

$state = al_state($conn, $module, $_GET);
$today = date('F j, Y');
$current_page = 'patient-records';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Patient Records - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css">
    <link rel="stylesheet" href="../assets/css/doctor-records.css">
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">

            <header class="page-header">
                <div>
                    <h1>Patient Records</h1>
                    <p class="page-subtitle">Search, filter and report on every patient in the hospital.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                </div>
            </header>

            <?php echo al_render_module($conn, $module, $state); ?>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <script src="../assets/js/doctor-dashboard.js"></script>
    <script src="../assets/js/admin-list.js" defer></script>
</body>

</html>