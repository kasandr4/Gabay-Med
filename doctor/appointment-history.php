<?php
// doctor/appointment-history.php
// Appointment History — Doctor Portal.
//
// 2026-09-25: opens on MY PATIENTS - every patient the logged-in doctor
// has consulted (a completed appointment; 2026-12-15), each listed ONCE, with visits,
// last visit and next appointment (doctor/includes/records/my-patients.php).
// 2026-12-15: one view, no tabs. The per-appointment list
// (appointment-visits.php) is no longer a tab; it is only the page the
// dashboard's No Shows card, the no-show activity items and My Reports'
// appointment tab open. Each patient's visits are in their pop-up.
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
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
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
                    <p class="page-subtitle">Every patient you have consulted, listed once.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                    <a class="btn btn-secondary" href="my-schedule.php">My Schedule</a>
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