<?php
// patient/notifications.php - Notifications (2026-12-17)
//
// Every notification this account has received (including the ones about
// family members), with search, kind and time filters and mark read /
// unread - the "View all notifications" page the bell panel links to. The
// page itself is shared by all six portals: includes/notifications_page.php
// (+ assets/js/notifications-page.js, assets/css/notifications-page.css);
// this file is the patient portal's shell.

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_active_patient($conn);
require_once '../includes/notifications_page.php';

$userId = (int) $_SESSION['user_id'];
$active_page = 'notifications';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Notifications - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/patient-portal.css?v=<?= @filemtime(__DIR__ . '/../assets/css/patient-portal.css') ?>">
    <link rel="stylesheet" href="../assets/css/notifications-page.css?v=<?= @filemtime(__DIR__ . '/../assets/css/notifications-page.css') ?>">
</head>

<body>
    <div class="app-layout">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content pp-page">
            <?php render_notifications_page($conn, $userId); ?>
        </main>
    </div>
</body>

</html>
