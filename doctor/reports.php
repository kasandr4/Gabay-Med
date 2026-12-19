<?php
// doctor/reports.php
// My Reports — Doctor Portal. Tabbed (2026-12-05): Patient Reports and
// Appointment Reports, one tab each (?tab=patients | appointments).
//
// Each tab is the SAME list the doctor's own record pages show, drawn by the
// shared records engine (includes/admin_list*.php) from the DOCTOR module:
//   * patients     -> doctor/includes/records/my-patients.php (the doctor's
//                     patients only; "Priority" is called Classification and
//                     the age filter is a custom from-to range)
//   * appointments -> doctor/includes/records/appointments.php (only
//                     appointments booked with the logged-in doctor)
// So search, filters, counts, the View pop-up and Generate Report / Export
// PDF all match those pages, and scope is enforced server-side by each
// module's base_where - this file builds no patient/appointment SQL of its own.
//
// The engine builds its links and its filter form from $module['page'];
// here that is reports.php, and $module['carry'] = ['tab' => ...] keeps every
// link, chip, Reset and page number on the chosen tab (al_page_url()).
//   layout = 'grid'            -> the tidy search + labelled-filter layout
//   hide_metrics               -> no clickable stat cards on this page
//   hide_report_buttons        -> Generate Report / Export PDF are drawn in
//                                 the panel header below instead
//
// Period: the Appointment tab opens on the current month (no ?range in the
// URL, and Reset returns to it); "All dates" and the other ranges are in the
// date picker. The Patient tab's date is Last Visit and starts on all dates.
//
// "Clinical Activity" (consultations, prescriptions, confinements, discharge
// outcomes) stays as counts only, under the Appointment tab, for that tab's
// period: those record types have no records module, so they can't be
// drilled into or exported.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/surgery.php';
redirect_surgeon_to_surgery_schedule($conn); // surgeons: Surgery Schedule instead (2026-10-16)
require_once '../includes/admin_list_ui.php';

$doctorId = (int) $_SESSION['user_id'];
$today = date('F j, Y');
$current_page = 'reports';

// tab => [tab label, module key, subtitle]
$tabs = [
    'patients'     => ['Patient Reports', 'my-patients', 'Patients who have had an appointment with you. Search, filter, then view or print.'],
    'appointments' => ['Appointment Reports', 'appointments', 'Appointments booked with you. Search, filter, then view or print.'],
];
$tab = (string) ($_GET['tab'] ?? 'patients');
if (!isset($tabs[$tab])) {
    $tab = 'patients';
}

$module = al_load_module($tabs[$tab][1], 'doctor');
if (!$module) {
    http_response_code(500);
    exit('Report modules are not installed.');
}
$module['page'] = 'reports.php';
$module['carry'] = ['tab' => $tab];
$module['layout'] = 'grid';
$module['hide_metrics'] = true;
$module['hide_report_buttons'] = true;

// Appointments: no ?range in the URL -> the current month.
$get = $_GET;
if ($tab === 'appointments' && !isset($get['range'])) {
    $get['range'] = 'month';
    $get['month'] = date('Y-m');
}
// An age range typed backwards (from 40 to 20) is read as 20 to 40.
if (
    $tab === 'patients' && ctype_digit((string) ($get['age_from'] ?? '')) && ctype_digit((string) ($get['age_to'] ?? ''))
    && (int) $get['age_from'] > (int) $get['age_to']
) {
    [$get['age_from'], $get['age_to']] = [$get['age_to'], $get['age_from']];
}
$state = al_state($conn, $module, $get);

// Header buttons carry the state the list below is showing.
$stateParams = al_state_params($state);
$reportParams = ['module' => $module['key']] + $stateParams;
$openHref = $tab === 'patients'
    ? 'appointment-history.php'
    : al_url('appointment-visits.php', $stateParams);
$openLabel = $tab === 'patients' ? 'Open Appointment History' : 'Open visit list';
$openIcon = $tab === 'patients' ? 'users' : 'calendar';

// ------------------------------------------------------------------
// Clinical activity (Appointment tab; counts only, same period)
// ------------------------------------------------------------------

/** Appends "AND <col> within the period" to a raw SQL string. */
function dr_period_sql(string $sql, string $col, array $range, string &$types, array &$params): string
{
    if ($range['start'] === null) return $sql;
    $types .= 'ss';
    $params[] = $range['start'];
    $params[] = $range['end'];
    return $sql . " AND $col >= ? AND $col < DATE_ADD(?, INTERVAL 1 DAY)";
}

function dr_activity_count(mysqli $conn, string $table, string $doctorCol, string $dateCol, int $doctorId, array $range): int
{
    $types = 'i';
    $params = [$doctorId];
    // The date column must be set for the row to count at all (matters for
    // "All dates", where no period clause would otherwise filter it: an
    // undischarged confinement has no discharge_date and is not a discharge).
    $sql = dr_period_sql("SELECT COUNT(*) AS c FROM $table WHERE $doctorCol = ? AND $dateCol IS NOT NULL", $dateCol, $range, $types, $params);
    return (int) (al_exec($conn, $sql, $types, $params)->fetch_assoc()['c'] ?? 0);
}

$showActivity = $tab === 'appointments';
if ($showActivity) {
    $range = $state['range'];
    $consultations = dr_activity_count($conn, 'consultations', 'doctor_id', 'created_at', $doctorId, $range);
    $prescriptions = dr_activity_count($conn, 'prescriptions', 'doctor_id', 'created_at', $doctorId, $range);
    $admitted = dr_activity_count($conn, 'confinements', 'attending_doctor_id', 'date_confined', $doctorId, $range);
    $discharged = dr_activity_count($conn, 'confinements', 'attending_doctor_id', 'discharge_date', $doctorId, $range);

    $outcomeLabels = ['recovered' => 'Recovered', 'transferred' => 'Transferred', 'dama' => 'DAMA', 'deceased' => 'Deceased'];
    $outcomeCounts = array_fill_keys(array_keys($outcomeLabels), 0);
    $oTypes = 'i';
    $oParams = [$doctorId];
    $oSql = dr_period_sql(
        'SELECT discharge_status, COUNT(*) AS c FROM confinements WHERE attending_doctor_id = ? AND discharge_status IS NOT NULL',
        'discharge_date',
        $range,
        $oTypes,
        $oParams
    ) . ' GROUP BY discharge_status';
    $oRes = al_exec($conn, $oSql, $oTypes, $oParams);
    while ($row = $oRes->fetch_assoc()) {
        if (isset($outcomeCounts[$row['discharge_status']])) {
            $outcomeCounts[$row['discharge_status']] = (int) $row['c'];
        }
    }

    // Snapshot, not period: this doctor's patients still in the hospital now.
    $stmt = $conn->prepare('SELECT COUNT(*) AS c FROM confinements WHERE attending_doctor_id = ? AND discharge_date IS NULL');
    $stmt->bind_param('i', $doctorId);
    $stmt->execute();
    $currentlyConfined = (int) $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>My Reports - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css">
    <link rel="stylesheet" href="../assets/css/doctor-records.css">
    <link rel="stylesheet" href="../assets/css/doctor-reports.css">
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">

            <header class="page-header">
                <div>
                    <nav class="rp-bc" aria-label="Breadcrumb">
                        <a href="dashboard.php">Home</a><span aria-hidden="true">&rsaquo;</span>
                        <a href="reports.php">My Reports</a><span aria-hidden="true">&rsaquo;</span>
                        <span aria-current="page"><?php echo al_h($tabs[$tab][0]); ?></span>
                    </nav>
                    <h1>My Reports</h1>
                    <p class="page-subtitle"><?php echo al_h($tabs[$tab][2]); ?></p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo al_h($today); ?></span>
                </div>
            </header>

            <nav class="rp-tabs" aria-label="Report type">
                <?php foreach ($tabs as $key => $t): ?>
                    <a class="rp-tab<?php echo $key === $tab ? ' on' : ''; ?>" href="reports.php?tab=<?php echo al_h($key); ?>" <?php echo $key === $tab ? 'aria-current="page"' : ''; ?>><?php echo al_h($t[0]); ?></a>
                <?php endforeach; ?>
            </nav>

            <section class="card dr-section rp-panel">
                <div class="rp-head">
                    <h2><?php echo al_h($tabs[$tab][0]); ?></h2>
                    <div class="rp-head-actions">
                        <a class="btn btn-secondary" href="<?php echo al_h($openHref); ?>"><?php echo al_icon($openIcon, 16); ?> <?php echo al_h($openLabel); ?></a>
                        <a class="btn btn-secondary" target="_blank" rel="noopener" href="<?php echo al_h(al_url('report-print.php', $reportParams)); ?>"><?php echo al_icon('file', 16); ?> Generate Report</a>
                        <a class="btn btn-primary" target="_blank" rel="noopener" href="<?php echo al_h(al_url('report-print.php', $reportParams + ['autoprint' => 1])); ?>"><?php echo al_icon('download', 16); ?> Export PDF</a>
                    </div>
                </div>
                <div class="rp-inner">
                    <?php echo al_render_module($conn, $module, $state); ?>
                </div>
            </section>

            <?php if ($showActivity): ?>
                <!-- ============ Clinical activity (counts only) ============ -->
                <section class="card dr-section" id="clinical-activity">
                    <div class="dr-section-head">
                        <div class="dr-section-title">
                            <span class="dr-section-icon dr-icon-blue"><?php echo al_icon('bed', 24); ?></span>
                            <div>
                                <h2>Clinical Activity</h2>
                                <p>Your consultations, prescriptions and confinements for <strong><?php echo al_h($range['label']); ?></strong>. Counts only &mdash; these have no searchable record list.</p>
                            </div>
                        </div>
                    </div>

                    <div class="dr-breakdown-grid">
                        <div class="dr-breakdown">
                            <h3>Activity</h3>
                            <div class="dr-simple-list">
                                <div><span>Consultations</span><strong><?php echo number_format($consultations); ?></strong></div>
                                <div><span>Prescriptions issued</span><strong><?php echo number_format($prescriptions); ?></strong></div>
                                <div><span>Patients admitted</span><strong><?php echo number_format($admitted); ?></strong></div>
                                <div><span>Patients discharged</span><strong><?php echo number_format($discharged); ?></strong></div>
                                <a href="confined-patients.php"><span>Currently confined under you (now)</span><strong><?php echo number_format($currentlyConfined); ?></strong></a>
                            </div>
                        </div>
                        <div class="dr-breakdown">
                            <h3>Discharge Outcomes</h3>
                            <div class="dr-simple-list">
                                <?php foreach ($outcomeLabels as $k => $label): ?>
                                    <div><span><?php echo al_h($label); ?></span><strong><?php echo number_format($outcomeCounts[$k]); ?></strong></div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </section>
            <?php endif; ?>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <script src="../assets/js/doctor-dashboard.js"></script>
    <script src="../assets/js/admin-list.js" defer></script>
    <script src="../assets/js/admin-filter-toast.js" defer></script>
</body>

</html>