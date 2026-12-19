<?php
// doctor/diagnosis-suggestions.php
// Diagnosis Suggestions editor (2026-10-05): the medicines suggested to
// doctors per diagnosis on the consultation page. Only doctors may edit
// (decision 2026-10-05) - includes/diagnosis_editor.php,
// assets/js/diagnosis-editor.js.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/surgery.php';
redirect_surgeon_to_surgery_schedule($conn); // surgeons: Surgery Schedule instead (2026-10-16)
require_once '../includes/csrf.php';
require_once '../includes/diagnosis_editor.php';

$current_page = 'diagnosis-suggestions';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Diagnosis - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">

</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <?php dx_editor_render($conn, 'diagnosis-suggestions-actions.php'); ?>
            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>
    <script src="../assets/js/diagnosis-editor.js?v=<?= @filemtime(__DIR__ . '/../assets/js/diagnosis-editor.js') ?>"></script>
</body>

</html>