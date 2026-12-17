<?php
// doctor/appointment-history.php
// Appointment History — Doctor Portal.
//
// 2026-09-25: opens on MY PATIENTS - every patient who has had an
// appointment with the logged-in doctor, each listed ONCE, with visits,
// last visit and next appointment (doctor/includes/records/my-patients.php).
// The per-appointment list moved to the "All Visits" tab,
// appointment-visits.php, unchanged; My Reports and the dashboard's
// No-Shows card link there.
//
// SCOPE: only this doctor's patients, enforced server-side in the module
// (base_where on every list/count/card/report query + an ownership check
// on the drawer). Patient Records remains the hospital-wide lookup.
require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/surgery.php';
redirect_surgeon_to_surgery_schedule($conn); // surgeons: Surgery Schedule instead (2026-10-16)
require_once '../includes/admin_list_ui.php';

$module = al_load_module('my-patients', 'doctor');
if (!$module) {
    http_response_code(500);
    exit('My Patients module is not installed.');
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
                    <p class="page-subtitle">Every patient who has had an appointment with you, listed once.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                    <a class="btn btn-secondary" href="my-schedule.php">My Schedule</a>
                </div>
            </header>
            <nav class="tabs-nav records-tabs" aria-label="Appointment History views">
                <a class="tab-btn active" href="appointment-history.php" aria-current="page">My Patients</a>
                <a class="tab-btn" href="appointment-visits.php">All Visits</a>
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