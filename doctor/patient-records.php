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
require_once '../includes/doctor_portal.php';

// Anesthesiologists (2026-12-08, includes/doctor_portal.php) see only the
// patients of surgeries assigned to them (surgery_schedules.anesthesiologist_id,
// includes/surgery.php) - a plain list linking to each surgery's evaluation
// page - instead of the hospital-wide records (the drawer endpoint
// doctor/records-actions.php isn't open to them either).
$isAnes = is_anesthesiologist($conn, (int) $_SESSION['user_id']);
$anesPatients = [];
if ($isAnes) {
    require_once '../includes/surgery.php';
    require_once '../includes/surgery_tracker.php';
    $stmt = $conn->prepare("SELECT surgery_id FROM surgery_schedules WHERE anesthesiologist_id = ? ORDER BY scheduled_start DESC");
    $anesId = (int) $_SESSION['user_id'];
    $stmt->bind_param('i', $anesId);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $s = get_surgery($conn, (int) $r['surgery_id']);
        $anesPatients[(int) $s['patient_id']][] = $s;
    }
    $stmt->close();
}

$module = $isAnes ? null : al_load_module('patients', 'doctor');
if (!$isAnes && !$module) {
    http_response_code(500);
    exit('Patient records module is not installed.');
}

$state = $isAnes ? [] : al_state($conn, $module, $_GET);
$today = date('F j, Y');
$current_page = 'patient-records';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Patient Records - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css">
    <link rel="stylesheet" href="../assets/css/doctor-records.css">
    <link rel="stylesheet" href="../assets/css/anes-portal.css?v=<?php echo @filemtime(__DIR__ . '/../assets/css/anes-portal.css'); ?>">
    <?php if ($isAnes): ?><link rel="stylesheet" href="../assets/css/surgery-workflow.css?v=<?php echo @filemtime(__DIR__ . '/../assets/css/surgery-workflow.css'); ?>"><?php endif; ?>
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">

            <header class="page-header">
                <div>
                    <h1>Patient Records</h1>
                    <p class="page-subtitle"><?php echo $isAnes ? 'Patients of the surgeries assigned to you.' : 'Search, filter and report on every patient in the hospital.'; ?></p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                </div>
            </header>

            <?php if ($isAnes): ?>
                <?php if (!$anesPatients): ?>
                    <section class="card anes-empty">
                        <h2>No patients yet</h2>
                        <p>Patients of the surgeries assigned to you will show here.</p>
                    </section>
                <?php else: ?>
                    <section class="card">
                        <table class="sx-table">
                            <thead>
                                <tr><th>Patient</th><th>Surgeries assigned to you</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($anesPatients as $pSurgeries): $p = $pSurgeries[0]; ?>
                                    <tr>
                                        <td><b><?php echo htmlspecialchars($p['patient_name']); ?></b>
                                            <small><?php echo htmlspecialchars(implode(' · ', array_filter([
                                                        !empty($p['patient_dob']) ? (new DateTime($p['patient_dob']))->diff(new DateTime())->y . ' yrs' : null,
                                                        !empty($p['patient_sex']) ? ucfirst($p['patient_sex']) : null,
                                                        $p['discharge_date'] === null ? 'Confined' . ($p['room_location'] ? ' · ' . $p['room_location'] : '') : 'Discharged',
                                                    ]))); ?></small></td>
                                        <td>
                                            <?php foreach ($pSurgeries as $s): ?>
                                                <div style="margin-bottom:6px;">
                                                    <a href="anesthesia-evaluation.php?surgery_id=<?php echo (int) $s['surgery_id']; ?>"><?php echo htmlspecialchars($s['procedure_name']); ?></a>
                                                    · <?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($s['scheduled_start']))); ?>
                                                    · <?php echo htmlspecialchars($s['surgeon_name']); ?>
                                                    <?php echo surgery_status_pill($s['status']); ?>
                                                </div>
                                            <?php endforeach; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </section>
                <?php endif; ?>
            <?php else: ?>
                <?php echo al_render_module($conn, $module, $state); ?>
            <?php endif; ?>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <script src="../assets/js/doctor-dashboard.js"></script>
    <script src="../assets/js/admin-list.js" defer></script>
</body>

</html>