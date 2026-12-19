<?php
// pharmacist/notifications.php - Notifications (2026-12-17)
//
// Every notification this account has received, with search, kind and time
// filters and mark read / unread - the "View all notifications" page the
// bell panel links to. The page itself is shared by all six portals:
// includes/notifications_page.php (+ assets/js/notifications-page.js,
// assets/css/notifications-page.css); this file is the pharmacist portal's shell.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/notifications_page.php';

$userId = (int) $_SESSION['user_id'];
$current_page = 'notifications';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Notifications - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/pharmacist-dashboard.css">
    <link rel="stylesheet" href="../assets/css/notifications-page.css?v=<?= @filemtime(__DIR__ . '/../assets/css/notifications-page.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <?php render_notifications_page($conn, $userId); ?>
            <footer class="page-footer">
                <p>&copy; <?= date('Y') ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>
    <script src="../assets/js/doctor-dashboard.js"></script>
</body>

</html>
