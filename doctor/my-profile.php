<?php
// doctor/my-profile.php - My Profile
//
// REDESIGN (2026-10-15, panel revision): the same profile page as every other
// staff-side account - built by includes/my_account.php. The doctor's page also shows PRC / PTR No. and My duty this week from the real schedule (it used to have forms that saved nothing, a made-up Specialty list and bio, dummy activity and the old duty list).
// The person can change their mobile number, email and password here; name,
// role and work details stay with the admin (User Management).

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/my_account.php';

$userId = (int) $_SESSION['user_id'];
my_account_handle_post($conn, $userId, 'my-profile.php');
my_account_take_flash();
$current_page = 'profile';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>My Profile - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inspector.css">
    <link rel="stylesheet" href="../assets/css/my-account.css?v=<?= @filemtime(__DIR__ . '/../assets/css/my-account.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content ma-page">
            <?php my_account_render($conn, $userId, ['title' => 'My Profile']); ?>
            <footer class="page-footer">
                <p>&copy; <?= date("Y") ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>
    <script src="../assets/js/doctor-dashboard.js"></script>
    <!-- +63 mobile box and "passwords don't match" (input-guard.js), password checklist (my-account.js). -->
    <script src="../assets/js/input-guard.js"></script>
    <script src="../assets/js/my-account.js?v=<?= @filemtime(__DIR__ . '/../assets/js/my-account.js') ?>"></script>
</body>

</html>