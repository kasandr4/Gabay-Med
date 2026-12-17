<?php
// doctor/appointment-visits.php
// Appointment History > All Visits — Doctor Portal (2026-09-25).
//
// One row per APPOINTMENT booked with the logged-in doctor: the list that
// used to be appointment-history.php (built 2026-09-23 on the admin
// Appointment Records layout), moved here unchanged when Appointment
// History became the one-row-per-patient "My Patients" list. My Reports
// and the dashboard's No-Shows card link here with their filters.
//
// SCOPE: only this doctor's appointments, enforced server-side in
// doctor/includes/records/appointments.php (base_where on every list,
// count, metric and report query, plus an ownership check on the drawer).
require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/admin_list_ui.php';

$module = al_load_module('appointments', 'doctor');
if (!$module) {
    http_response_code(500);
    exit('Appointment history module is not installed.');
}
$state = al_state($conn, $module, $_GET);
$today = date('F j, Y');
$current_page = 'appointment-history';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Appointment History - GabayMed</title>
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
                    <h1>Appointment History</h1>
                    <p class="page-subtitle">Every appointment booked with you.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                    <a class="btn btn-secondary" href="my-schedule.php">My Schedule</a>
                </div>
            </header>
            <nav class="tabs-nav records-tabs" aria-label="Appointment History views">
                <a class="tab-btn" href="appointment-history.php">My Patients</a>
                <a class="tab-btn active" href="appointment-visits.php" aria-current="page">All Visits</a>
            </nav>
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
